// Package fakeserver ist ein In-Memory-Nachbau der Polder-API (Ausschnitt „Dateien“ und
// „Geräte und Backups“) für Tests. Er hält sich an docs/API.md und erlaubt gezielte Fehler.
package fakeserver

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"net/http/httputil"
	"net/url"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Token ist das Agent-Token, das der Fake nach der Kopplung ausgibt und erwartet.
const Token = "lmc_testtoken"

type node struct {
	ID         string
	ParentID   string
	Kind       string
	Name       string
	VersionID  string
	SHA        string
	Size       int64
	ModifiedAt time.Time
	CreatedAt  time.Time
	UpdatedAt  time.Time
	TrashedAt  *time.Time
	Origin     string
}

type upload struct {
	ID   string
	Req  uploadReq
	Data []byte
	// Proxy: Upload einer vom PC erzeugten Abspielversion (sonst nil)
	Proxy *proxyUpload
}

type uploadReq struct {
	SHA256        string    `json:"sha256"`
	Size          int64     `json:"size"`
	ParentID      *string   `json:"parentId"`
	Name          string    `json:"name"`
	ModifiedAt    time.Time `json:"modifiedAt"`
	MimeType      string    `json:"mimeType"`
	OnConflict    string    `json:"onConflict"`
	BaseVersionID *string   `json:"baseVersionId"`
	Origin        string    `json:"origin"`
	DeviceName    string    `json:"deviceName"`
}

type change struct {
	seq     int64
	id      string
	deleted bool
}

// Pairing ist eine laufende Kopplung.
type Pairing struct {
	ID, Code, PollToken string
	Name                string
	Approved, Expired   bool
}

// Run ist ein vom Agent gemeldeter Lauf.
type Run struct {
	ID      string
	Kind    string
	Trigger string // manual | schedule | "" (ältere Agents)
	Status  string
	Update  map[string]any
}

// Server ist der Fake. Felder mit großem Anfangsbuchstaben dürfen Tests unter Lock (Mu) lesen/ändern.
type Server struct {
	Mu  sync.Mutex
	TS  *httptest.Server
	seq int64
	ids int64

	nodes    map[string]*node
	contents map[string][]byte
	uploads  map[string]*upload
	changes  []change

	// Geräte/Agent
	DeviceID        string
	DeviceName      string
	DeviceKind      string // "" = server
	Settings        map[string]any
	SettingsVersion int
	// BackupConfirmed: nil = Feld nicht senden (älterer Server); false = Einrichtung offen wie beim echten Server:
	// /agent/config liefert paused, POST /agent/runs ohne trigger=manual → 409 backup_not_confirmed
	BackupConfirmed *bool
	// Modules: aktive Module in /agent/config und im Heartbeat (nil = Feld nicht senden, älterer Server).
	// DevicesOff: weder Backups noch Dashboard aktiv – /agent/config und /agent/heartbeat antworten 404 module_disabled.
	Modules []string
	// Allowed, Limits: Rechte und Limits des Kontos in /agent/config (nil = Felder nicht senden, älterer Server).
	Allowed         map[string]any
	Limits          map[string]any
	DevicesOff      bool
	RepoID          string
	RepoURL         string
	RepoInitialized bool
	ResticPassword  *string
	Commands        []map[string]string
	DoneCommands    []string
	Heartbeats      []map[string]any
	// Ordnerauswahl: NextHeartbeatSeconds (0 = nicht senden), offene Anfragen und Antworten je ID
	NextHeartbeatSeconds int
	BrowseRequests       []map[string]string
	BrowseAnswers        map[string]map[string]any
	// DefaultExcludes ersetzt defaults.excludes in /agent/config (nil = Standard des Fakes)
	DefaultExcludes map[string][]string
	Runs            []*Run
	// Datenbanken: gemeldete Bestände (PUT /agent/databases), Zugangsdaten und letzte Inhalts-Dumps für /agent/config
	DbInventories   []map[string]any
	DbCredentials   []map[string]string
	LastContentDump map[string]string
	Pairings        []*Pairing
	OtherDevices    []map[string]any
	PatchedSettings []map[string]any

	// Fehler einbauen
	FailPatch     func(uploadID string, offset int64) bool // true → 500 ohne Annahme
	PatchCount    int
	CompleteCount int
	BytesReceived int64
	ChunkSize     int64
	Offline       bool // alle Anfragen 503
	// ResticBackend: URL eines rest-servers; /restic/<repo>/… wird wie von nginx dorthin
	// weitergeleitet (Basic-Auth = Geräte-ID + Token, Schreiben nur ins eigene Repo).
	ResticBackend  string
	RequestLog     []string
	UnauthorizedOn map[string]bool

	// 360°-Abspielversionen (proxyjobs.go): Aufträge, Medien-Originale (ID → SHA-256), Range-Kopfzeilen der
	// Original-Abrufe; ProxyUploadUnavailable: so oft liefert POST …/upload 503 mit Retry-After 1;
	// DownloadCut: nächste ganze Antwort eines Originals nach so vielen Bytes abbrechen; ProxyJobsMissing: Server
	// ohne die Endpunkte (404).
	ProxyJobsList          []*ProxyJob
	Media                  map[string]string
	OriginalRequests       []string
	ProxyUploadUnavailable int
	DownloadCut            int64
	ProxyJobsMissing       bool
}

// New startet einen Fake-Server.
func New() *Server {
	s := &Server{
		nodes:      map[string]*node{},
		contents:   map[string][]byte{},
		uploads:    map[string]*upload{},
		DeviceID:   "11111111-1111-4111-8111-111111111111",
		DeviceName: "Test-PC",
		RepoID:     "22222222-2222-4222-8222-222222222222",
		Settings: map[string]any{
			"paused": false, "intervalHours": 24, "window": nil, "uploadLimitKBps": 0, "downloadLimitKBps": 0,
			"onlyOnAC": false, "scope": "folders", "includePaths": []any{}, "excludePatterns": []any{},
			"excludeLargerThanMB": 0, "databaseDumps": false, "syncFolders": []any{},
		},
		SettingsVersion: 1,
		ChunkSize:       8 << 20,
	}
	pw := "test-backup-passwort"
	s.ResticPassword = &pw
	s.TS = httptest.NewServer(s)
	return s
}

// URL des Servers (ohne /api/v1).
func (s *Server) URL() string { return s.TS.URL }

// Close beendet den Server.
func (s *Server) Close() { s.TS.Close() }

func (s *Server) newID() string {
	s.ids++
	return fmt.Sprintf("00000000-0000-4000-8000-%012d", s.ids)
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func writeErr(w http.ResponseWriter, status int, code, msg string, extra map[string]any) {
	e := map[string]any{"code": code, "message": msg}
	for k, v := range extra {
		e[k] = v
	}
	writeJSON(w, status, map[string]any{"error": e})
}

// ServeHTTP verteilt die Anfragen.
func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if strings.HasPrefix(r.URL.Path, "/restic/") {
		s.proxyRestic(w, r)
		return
	}
	s.Mu.Lock()
	defer s.Mu.Unlock()
	s.RequestLog = append(s.RequestLog, r.Method+" "+r.URL.Path)
	if s.Offline {
		writeErr(w, 503, "storage_unavailable", "offline", nil)
		return
	}
	p := strings.TrimPrefix(r.URL.Path, "/api/v1")
	parts := strings.Split(strings.Trim(p, "/"), "/")
	pub := p == "/devices/pair" || p == "/devices/pair/poll"
	if !pub && r.Header.Get("Authorization") != "Bearer "+Token {
		writeErr(w, 401, "unauthorized", "Token ungültig", nil)
		return
	}
	if s.UnauthorizedOn[p] {
		writeErr(w, 401, "unauthorized", "widerrufen", nil)
		return
	}
	m := r.Method
	if s.proxyJobs(w, r, m, parts) {
		return
	}
	switch {
	case m == "GET" && len(parts) == 3 && parts[0] == "media" && parts[2] == "original":
		sha, ok := s.Media[parts[1]]
		if !ok {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		s.serveOriginal(w, r, sha)
	case m == "POST" && p == "/devices/pair":
		s.pair(w, r)
	case m == "POST" && p == "/devices/pair/poll":
		s.pairPoll(w, r)
	case s.DevicesOff && (p == "/agent/config" || p == "/agent/heartbeat"):
		writeJSON(w, 404, map[string]any{"error": map[string]any{"code": "module_disabled", "message": "Dieser Bereich ist auf diesem Server nicht aktiviert", "module": "devices"}})
	case m == "GET" && p == "/agent/config":
		s.agentConfig(w)
	case m == "POST" && p == "/agent/repo":
		s.RepoURL = s.TS.URL + "/restic/" + s.RepoID + "/"
		writeJSON(w, 200, s.repo())
	case m == "POST" && p == "/agent/repo/initialized":
		s.RepoInitialized = true
		w.WriteHeader(204)
	case m == "POST" && p == "/agent/heartbeat":
		var hb map[string]any
		_ = json.NewDecoder(r.Body).Decode(&hb)
		s.Heartbeats = append(s.Heartbeats, hb)
		cmds := []map[string]string{}
		for _, c := range s.Commands {
			if !contains(s.DoneCommands, c["id"]) {
				cmds = append(cmds, c)
			}
		}
		resp := map[string]any{"settingsVersion": s.SettingsVersion, "commands": cmds, "serverTime": time.Now().UTC()}
		if s.Modules != nil {
			resp["modules"] = s.Modules
		}
		if s.NextHeartbeatSeconds > 0 {
			resp["nextHeartbeatSeconds"] = s.NextHeartbeatSeconds
		}
		open := []map[string]string{}
		for _, b := range s.BrowseRequests {
			if _, answered := s.BrowseAnswers[b["id"]]; !answered {
				open = append(open, b)
			}
		}
		resp["browseRequests"] = open
		writeJSON(w, 200, resp)
	case m == "POST" && len(parts) == 3 && parts[0] == "agent" && parts[1] == "browse":
		known := false
		for _, b := range s.BrowseRequests {
			known = known || b["id"] == parts[2]
		}
		if !known {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		var body map[string]any
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeErr(w, 400, "bad_request", "Ungültiges JSON", nil)
			return
		}
		if _, answered := s.BrowseAnswers[parts[2]]; !answered {
			if s.BrowseAnswers == nil {
				s.BrowseAnswers = map[string]map[string]any{}
			}
			s.BrowseAnswers[parts[2]] = body
		}
		w.WriteHeader(204)
	case m == "PUT" && p == "/agent/databases":
		var inv map[string]any
		if err := json.NewDecoder(r.Body).Decode(&inv); err != nil {
			writeErr(w, 400, "bad_request", "Ungültiges JSON", nil)
			return
		}
		s.DbInventories = append(s.DbInventories, inv)
		w.WriteHeader(204)
	case m == "POST" && len(parts) == 4 && parts[0] == "agent" && parts[1] == "commands" && parts[3] == "done":
		s.DoneCommands = append(s.DoneCommands, parts[2])
		w.WriteHeader(204)
	case m == "POST" && p == "/agent/runs":
		var body map[string]string
		_ = json.NewDecoder(r.Body).Decode(&body)
		if s.BackupConfirmed != nil && !*s.BackupConfirmed && body["trigger"] != "manual" {
			writeErr(w, 409, "backup_not_confirmed", "Die erste Sicherung startet erst, wenn die Backup-Einstellungen im Web bestätigt sind", nil)
			return
		}
		run := &Run{ID: s.newID(), Kind: body["kind"], Trigger: body["trigger"], Status: "running"}
		s.Runs = append(s.Runs, run)
		writeJSON(w, 201, map[string]string{"id": run.ID})
	case m == "PATCH" && len(parts) == 3 && parts[0] == "agent" && parts[1] == "runs":
		var body map[string]any
		_ = json.NewDecoder(r.Body).Decode(&body)
		for _, run := range s.Runs {
			if run.ID == parts[2] {
				run.Update = body
				run.Status, _ = body["status"].(string)
			}
		}
		w.WriteHeader(204)
	case m == "GET" && p == "/devices":
		devs := []any{s.device()}
		for _, d := range s.OtherDevices {
			devs = append(devs, d)
		}
		writeJSON(w, 200, map[string]any{"devices": devs})
	case m == "GET" && len(parts) == 2 && parts[0] == "devices":
		if parts[1] == s.DeviceID {
			writeJSON(w, 200, s.device())
			return
		}
		for _, d := range s.OtherDevices {
			if d["id"] == parts[1] {
				writeJSON(w, 200, d)
				return
			}
		}
		writeErr(w, 404, "not_found", "nicht gefunden", nil)
	case m == "PATCH" && len(parts) == 2 && parts[0] == "devices":
		if parts[1] != s.DeviceID {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		var body struct {
			Settings map[string]any `json:"settings"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		s.PatchedSettings = append(s.PatchedSettings, body.Settings)
		if sf, ok := body.Settings["syncFolders"]; ok {
			s.Settings["syncFolders"] = sf
			s.SettingsVersion++
		}
		writeJSON(w, 200, s.device())
	default:
		s.files(w, r, m, p, parts)
	}
}

func (s *Server) proxyRestic(w http.ResponseWriter, r *http.Request) {
	s.Mu.Lock()
	backend, devID, own := s.ResticBackend, s.DeviceID, s.RepoID
	s.Mu.Unlock()
	if backend == "" {
		http.NotFound(w, r)
		return
	}
	user, pass, ok := r.BasicAuth()
	if !ok || user != devID || pass != Token {
		w.Header().Set("WWW-Authenticate", `Basic realm="restic"`)
		w.WriteHeader(401)
		return
	}
	rest := strings.TrimPrefix(r.URL.Path, "/restic")
	repo := strings.SplitN(strings.TrimPrefix(rest, "/"), "/", 2)[0]
	if r.Method != http.MethodGet && r.Method != http.MethodHead && repo != own {
		w.WriteHeader(403)
		return
	}
	target, err := url.Parse(backend)
	if err != nil {
		w.WriteHeader(502)
		return
	}
	p := httputil.NewSingleHostReverseProxy(target)
	r2 := r.Clone(r.Context())
	r2.URL.Path = rest
	r2.URL.RawPath = ""
	r2.Header.Del("Authorization")
	p.ServeHTTP(w, r2)
}

func contains(list []string, v string) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

func (s *Server) repo() any {
	if s.RepoURL == "" {
		return nil
	}
	return map[string]any{"id": s.RepoID, "url": s.RepoURL, "username": s.DeviceID, "initialized": s.RepoInitialized}
}

func (s *Server) device() map[string]any {
	kind := s.DeviceKind
	if kind == "" {
		kind = "server"
	}
	return map[string]any{
		"id": s.DeviceID, "type": "agent", "name": s.DeviceName, "platform": "linux", "kind": kind,
		"online": true, "settings": s.Settings, "settingsVersion": s.SettingsVersion,
		"backup": map[string]any{"repoId": s.RepoID, "snapshotCount": 0},
	}
}

func (s *Server) agentConfig(w http.ResponseWriter) {
	var ex any = map[string]any{"linux": []string{"/srv/cache"}, "windows": []string{}, "macos": []string{}}
	if s.DefaultExcludes != nil {
		ex = s.DefaultExcludes
	}
	creds := s.DbCredentials
	if creds == nil {
		creds = []map[string]string{}
	}
	last := s.LastContentDump
	if last == nil {
		last = map[string]string{}
	}
	out := map[string]any{
		"device": s.device(), "settings": s.Settings, "settingsVersion": s.SettingsVersion,
		"repo": s.repo(), "resticPassword": s.ResticPassword,
		"defaults":      map[string]any{"excludes": ex},
		"dbCredentials": creds, "lastContentDump": last,
	}
	if s.Allowed != nil {
		out["allowed"] = s.Allowed
	}
	if s.Limits != nil {
		out["limits"] = s.Limits
	}
	if s.Modules != nil {
		out["modules"] = s.Modules
	}
	if s.BackupConfirmed != nil {
		out["backupConfirmed"] = *s.BackupConfirmed
		if !*s.BackupConfirmed {
			// wie der Server: für ältere Agents „pausiert“, solange nicht bestätigt
			settings := map[string]any{}
			for k, v := range s.Settings {
				settings[k] = v
			}
			settings["paused"] = true
			out["settings"] = settings
		}
	}
	writeJSON(w, 200, out)
}

// AddBrowse stellt eine Anfrage der Ordnerauswahl bereit (wie das Web).
func (s *Server) AddBrowse(path string) string {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	id := s.newID()
	s.BrowseRequests = append(s.BrowseRequests, map[string]string{"id": id, "path": path})
	return id
}

func (s *Server) pair(w http.ResponseWriter, r *http.Request) {
	var body map[string]string
	_ = json.NewDecoder(r.Body).Decode(&body)
	p := &Pairing{ID: s.newID(), Code: fmt.Sprintf("ABCD-%04d", len(s.Pairings)+2345), PollToken: "poll-" + s.newID(), Name: body["name"]}
	s.Pairings = append(s.Pairings, p)
	writeJSON(w, 201, map[string]any{"pairingId": p.ID, "code": p.Code, "pollToken": p.PollToken,
		"expiresAt": time.Now().Add(15 * time.Minute).UTC(), "url": s.TS.URL + "/#/geraet-koppeln?code=" + p.Code})
}

func (s *Server) pairPoll(w http.ResponseWriter, r *http.Request) {
	var body map[string]string
	_ = json.NewDecoder(r.Body).Decode(&body)
	for _, p := range s.Pairings {
		if p.ID != body["pairingId"] || p.PollToken != body["pollToken"] {
			continue
		}
		switch {
		case p.Expired:
			writeJSON(w, 410, map[string]string{"state": "expired"})
		case p.Approved:
			p.Expired = true // einmalig
			writeJSON(w, 200, map[string]any{"state": "approved", "token": Token, "deviceId": s.DeviceID,
				"user": map[string]any{"id": 1, "email": "max@example.org", "displayName": "Max"}})
		default:
			writeJSON(w, 200, map[string]string{"state": "pending"})
		}
		return
	}
	writeErr(w, 404, "not_found", "unbekannt", nil)
}

// Approve bestätigt die letzte Kopplung (wie der Nutzer im Web).
func (s *Server) Approve() {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	if n := len(s.Pairings); n > 0 {
		s.Pairings[n-1].Approved = true
	}
}

// AddCommand stellt einen Befehl für den Agent bereit.
func (s *Server) AddCommand(typ string) string {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	id := s.newID()
	s.Commands = append(s.Commands, map[string]string{"id": id, "type": typ})
	return id
}

// --- Dateien -------------------------------------------------------------------------

func (s *Server) logChange(id string, deleted bool) {
	s.seq++
	s.changes = append(s.changes, change{seq: s.seq, id: id, deleted: deleted})
}

func (s *Server) nodeJSON(n *node) map[string]any {
	var parent, sha, ver any
	if n.ParentID != "" {
		parent = n.ParentID
	}
	if n.Kind == "file" {
		sha, ver = n.SHA, n.VersionID
	}
	return map[string]any{
		"id": n.ID, "parentId": parent, "kind": n.Kind, "name": n.Name, "size": n.Size,
		"mimeType": "application/octet-stream", "sha256": sha, "versionId": ver,
		"modifiedAt": n.ModifiedAt.UTC().Format(time.RFC3339Nano), "createdAt": n.CreatedAt.UTC(), "updatedAt": n.UpdatedAt.UTC(),
		"origin": n.Origin, "ownerId": 1, "role": "owner", "shared": false, "backupState": "verified",
		"trashedAt": n.TrashedAt, "purgeAt": nil,
	}
}

// trashed: Knoten oder ein Vorfahr liegt im Papierkorb.
func (s *Server) trashed(n *node) bool {
	for n != nil {
		if n.TrashedAt != nil {
			return true
		}
		if n.ParentID == "" {
			return false
		}
		n = s.nodes[n.ParentID]
	}
	return true
}

func (s *Server) child(parentID, name string) *node {
	for _, n := range s.nodes {
		if n.ParentID == parentID && n.TrashedAt == nil && strings.EqualFold(n.Name, name) {
			return n
		}
	}
	return nil
}

func validName(name string) bool {
	return name != "" && name != "." && name != ".." && !strings.ContainsAny(name, "/\\\x00") && len(name) <= 255
}

func (s *Server) parentOK(parentID string) bool {
	if parentID == "" {
		return true
	}
	p := s.nodes[parentID]
	return p != nil && p.Kind == "folder" && !s.trashed(p)
}

func (s *Server) files(w http.ResponseWriter, r *http.Request, m, p string, parts []string) {
	switch {
	case m == "GET" && len(parts) == 4 && parts[0] == "files" && parts[1] == "folders" && parts[3] == "children":
		id := parts[2]
		if id == "root" {
			id = ""
		}
		if !s.parentOK(id) {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		var items []*node
		for _, n := range s.nodes {
			if n.ParentID == id && n.TrashedAt == nil {
				items = append(items, n)
			}
		}
		sort.Slice(items, func(i, j int) bool {
			if items[i].Kind != items[j].Kind {
				return items[i].Kind == "folder"
			}
			return strings.ToLower(items[i].Name) < strings.ToLower(items[j].Name)
		})
		// Seiten zu 2 Einträgen, damit Tests das Blättern abdecken
		start, _ := strconv.Atoi(r.URL.Query().Get("cursor"))
		end := min(start+2, len(items))
		out := []any{}
		for _, n := range items[start:end] {
			out = append(out, s.nodeJSON(n))
		}
		var next any
		if end < len(items) {
			next = strconv.Itoa(end)
		}
		var folder any
		if id != "" {
			folder = s.nodeJSON(s.nodes[id])
		}
		writeJSON(w, 200, map[string]any{"folder": folder, "path": []any{}, "items": out, "nextCursor": next})
	case m == "GET" && len(parts) == 3 && parts[0] == "files" && parts[1] == "nodes":
		n := s.nodes[parts[2]]
		if n == nil {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		writeJSON(w, 200, s.nodeJSON(n))
	case m == "POST" && p == "/files/folders":
		var body struct {
			ParentID   *string `json:"parentId"`
			Name       string  `json:"name"`
			OnConflict string  `json:"onConflict"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		parent := ""
		if body.ParentID != nil {
			parent = *body.ParentID
		}
		if !validName(body.Name) {
			writeErr(w, 422, "validation_failed", "Name ungültig", map[string]any{"fields": map[string]string{"name": "ungültig"}})
			return
		}
		if !s.parentOK(parent) {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		if ex := s.child(parent, body.Name); ex != nil {
			if body.OnConflict == "reuse" && ex.Kind == "folder" {
				writeJSON(w, 200, s.nodeJSON(ex))
				return
			}
			writeErr(w, 409, "name_exists", "Name vergeben", map[string]any{"existingId": ex.ID})
			return
		}
		n := s.addFolder(parent, body.Name)
		writeJSON(w, 201, s.nodeJSON(n))
	case m == "POST" && p == "/files/folders/ensure":
		var body struct {
			ParentID *string `json:"parentId"`
			Path     string  `json:"path"`
		}
		_ = json.NewDecoder(r.Body).Decode(&body)
		parent := ""
		if body.ParentID != nil {
			parent = *body.ParentID
		}
		var cur *node
		for _, name := range strings.Split(strings.Trim(body.Path, "/"), "/") {
			if name == "" {
				continue
			}
			ex := s.child(parent, name)
			if ex == nil {
				ex = s.addFolder(parent, name)
			}
			cur, parent = ex, ex.ID
		}
		if cur == nil {
			writeErr(w, 422, "validation_failed", "Pfad leer", nil)
			return
		}
		writeJSON(w, 200, s.nodeJSON(cur))
	case m == "DELETE" && len(parts) == 3 && parts[0] == "files" && parts[1] == "nodes":
		n := s.nodes[parts[2]]
		if n == nil || s.trashed(n) {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		now := time.Now().UTC()
		n.TrashedAt = &now
		s.logChange(n.ID, false)
		writeJSON(w, 200, s.nodeJSON(n))
	case m == "GET" && p == "/files/changes":
		s.changesFeed(w, r)
	case m == "GET" && len(parts) == 4 && parts[0] == "files" && parts[1] == "nodes" && parts[3] == "content":
		n := s.nodes[parts[2]]
		if n == nil || n.Kind != "file" {
			writeErr(w, 404, "not_found", "nicht gefunden", nil)
			return
		}
		s.serveOriginal(w, r, n.SHA)
	case m == "POST" && p == "/files/uploads":
		s.startUpload(w, r)
	case (m == "PATCH" || m == "HEAD" || m == "GET") && len(parts) == 2 && parts[0] == "uploads":
		s.patchUpload(w, r, parts[1])
	case m == "POST" && len(parts) == 3 && parts[0] == "uploads" && parts[2] == "complete":
		s.completeUpload(w, parts[1])
	default:
		writeErr(w, 404, "not_found", "unbekannter Pfad "+m+" "+p, nil)
	}
}

func (s *Server) addFolder(parent, name string) *node {
	now := time.Now().UTC()
	n := &node{ID: s.newID(), ParentID: parent, Kind: "folder", Name: name, ModifiedAt: now, CreatedAt: now, UpdatedAt: now, Origin: "sync"}
	s.nodes[n.ID] = n
	s.logChange(n.ID, false)
	return n
}

func (s *Server) changesFeed(w http.ResponseWriter, r *http.Request) {
	cur := r.URL.Query().Get("cursor")
	if cur == "" {
		writeJSON(w, 200, map[string]any{"cursor": strconv.FormatInt(s.seq, 10), "hasMore": false, "nodes": []any{}, "deleted": []any{}})
		return
	}
	from, err := strconv.ParseInt(cur, 10, 64)
	if err != nil || from > s.seq {
		writeErr(w, 409, "cursor_invalid", "Cursor ungültig", nil)
		return
	}
	limit := 500
	if l, err := strconv.Atoi(r.URL.Query().Get("limit")); err == nil && l > 0 {
		limit = l
	}
	nodes := []any{}
	deleted := []any{}
	last := from
	count := 0
	for _, c := range s.changes {
		if c.seq <= from {
			continue
		}
		if count >= limit {
			break
		}
		last = c.seq
		count++
		if c.deleted {
			deleted = append(deleted, c.id)
			continue
		}
		if n := s.nodes[c.id]; n != nil {
			nodes = append(nodes, s.nodeJSON(n))
		}
	}
	writeJSON(w, 200, map[string]any{"cursor": strconv.FormatInt(last, 10), "hasMore": last < s.seq, "nodes": nodes, "deleted": deleted})
}

// applyFile legt Knoten/Version an (gemeinsam für „exists“ und „complete“).
func (s *Server) applyFile(w http.ResponseWriter, req uploadReq, status int) {
	parent := ""
	if req.ParentID != nil {
		parent = *req.ParentID
	}
	if !s.parentOK(parent) {
		writeErr(w, 404, "not_found", "Ordner nicht gefunden", nil)
		return
	}
	now := time.Now().UTC()
	name := req.Name
	ex := s.child(parent, name)
	if ex != nil && ex.Kind == "folder" {
		writeErr(w, 409, "name_exists", "Ordner gleichen Namens", map[string]any{"existingId": ex.ID})
		return
	}
	if ex != nil {
		if req.BaseVersionID != nil && *req.BaseVersionID != ex.VersionID {
			writeErr(w, 409, "version_conflict", "Version geändert", map[string]any{"currentVersionId": ex.VersionID})
			return
		}
		switch req.OnConflict {
		case "fail":
			writeErr(w, 409, "name_exists", "Name vergeben", map[string]any{"existingId": ex.ID})
			return
		case "rename":
			ext := ""
			if i := strings.LastIndex(name, "."); i > 0 {
				ext = name[i:]
			}
			stem := strings.TrimSuffix(name, ext)
			for i := 2; s.child(parent, name) != nil; i++ {
				name = fmt.Sprintf("%s (%d)%s", stem, i, ext)
			}
			ex = nil
		default:
			if ex.SHA != req.SHA256 {
				ex.SHA, ex.Size, ex.VersionID = req.SHA256, req.Size, s.newID()
			}
			ex.ModifiedAt, ex.UpdatedAt = req.ModifiedAt, now
			s.logChange(ex.ID, false)
			writeJSON(w, status, map[string]any{"status": "exists", "file": s.nodeJSON(ex)})
			return
		}
	} else if req.BaseVersionID != nil {
		// Basisversion angegeben, Datei gibt es aber nicht mehr → Konflikt (Datei gelöscht)
		writeErr(w, 409, "version_conflict", "Datei gelöscht", map[string]any{"currentVersionId": nil})
		return
	}
	n := &node{ID: s.newID(), ParentID: parent, Kind: "file", Name: name, VersionID: s.newID(), SHA: req.SHA256,
		Size: req.Size, ModifiedAt: req.ModifiedAt, CreatedAt: now, UpdatedAt: now, Origin: req.Origin}
	s.nodes[n.ID] = n
	s.logChange(n.ID, false)
	writeJSON(w, status, map[string]any{"status": "exists", "file": s.nodeJSON(n)})
}

// mimeRe ist das Muster des echten Servers für mimeType (kein „; charset=…“).
var mimeRe = regexp.MustCompile(`(?i)^[a-z0-9.+-]+/[a-z0-9.+-]+$`)

func (s *Server) startUpload(w http.ResponseWriter, r *http.Request) {
	var req uploadReq
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || len(req.SHA256) != 64 || req.Size < 0 || !validName(req.Name) ||
		(req.MimeType != "" && !mimeRe.MatchString(req.MimeType)) {
		writeErr(w, 422, "validation_failed", "ungültig", nil)
		return
	}
	if _, ok := s.contents[req.SHA256]; ok || req.Size == 0 {
		if req.Size == 0 {
			s.contents[req.SHA256] = []byte{}
		}
		s.applyFile(w, req, 200)
		return
	}
	// offenen Upload mit gleichem Hash fortsetzen
	for _, u := range s.uploads {
		if u.Req.SHA256 == req.SHA256 {
			u.Req = req
			writeJSON(w, 201, map[string]any{"status": "upload", "uploadId": u.ID, "offset": len(u.Data),
				"chunkSize": s.ChunkSize, "expiresAt": time.Now().Add(7 * 24 * time.Hour).UTC()})
			return
		}
	}
	u := &upload{ID: s.newID(), Req: req}
	s.uploads[u.ID] = u
	writeJSON(w, 201, map[string]any{"status": "upload", "uploadId": u.ID, "offset": 0, "chunkSize": s.ChunkSize,
		"expiresAt": time.Now().Add(7 * 24 * time.Hour).UTC()})
}

func (s *Server) patchUpload(w http.ResponseWriter, r *http.Request, id string) {
	u := s.uploads[id]
	if u == nil {
		writeErr(w, 404, "not_found", "Upload unbekannt", nil)
		return
	}
	if r.Method != "PATCH" {
		w.Header().Set("Upload-Offset", strconv.Itoa(len(u.Data)))
		w.Header().Set("Upload-Length", strconv.FormatInt(u.Req.Size, 10))
		if r.Method == "GET" {
			writeJSON(w, 200, map[string]any{"uploadId": u.ID, "offset": len(u.Data), "size": u.Req.Size})
			return
		}
		w.WriteHeader(200)
		return
	}
	s.PatchCount++
	off, _ := strconv.ParseInt(r.Header.Get("Upload-Offset"), 10, 64)
	if off != int64(len(u.Data)) {
		writeErr(w, 409, "offset_mismatch", "Offset passt nicht", map[string]any{"offset": len(u.Data)})
		return
	}
	if s.FailPatch != nil && s.FailPatch(id, off) {
		writeErr(w, 500, "internal", "absichtlicher Fehler", nil)
		return
	}
	b, _ := io.ReadAll(r.Body)
	if int64(len(u.Data)+len(b)) > u.Req.Size {
		writeErr(w, 413, "payload_too_large", "zu groß", nil)
		return
	}
	s.BytesReceived += int64(len(b))
	u.Data = append(u.Data, b...)
	w.Header().Set("Upload-Offset", strconv.Itoa(len(u.Data)))
	w.WriteHeader(204)
}

func (s *Server) completeUpload(w http.ResponseWriter, id string) {
	u := s.uploads[id]
	if u == nil {
		writeErr(w, 404, "not_found", "Upload unbekannt", nil)
		return
	}
	s.CompleteCount++
	if int64(len(u.Data)) != u.Req.Size {
		writeErr(w, 409, "upload_incomplete", "unvollständig", nil)
		return
	}
	sum := sha256.Sum256(u.Data)
	if hex.EncodeToString(sum[:]) != u.Req.SHA256 {
		delete(s.uploads, id)
		writeErr(w, 422, "hash_mismatch", "Hash passt nicht", nil)
		return
	}
	if u.Proxy != nil {
		s.completeProxy(w, u)
		return
	}
	s.contents[u.Req.SHA256] = u.Data
	delete(s.uploads, id)
	rec := httptest.NewRecorder()
	s.applyFile(rec, u.Req, 201)
	if rec.Code >= 400 {
		for k, v := range rec.Header() {
			w.Header()[k] = v
		}
		w.WriteHeader(rec.Code)
		_, _ = w.Write(rec.Body.Bytes())
		return
	}
	var out map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &out)
	writeJSON(w, 201, map[string]any{"file": out["file"]})
}

// --- Hilfen für Tests ----------------------------------------------------------------

// FileInfo beschreibt eine Datei für Tests.
type FileInfo struct {
	ID, VersionID, SHA string
	Content            []byte
	ModifiedAt         time.Time
	Kind               string
}

// Lookup sucht einen (nicht gelöschten) Knoten über den Pfad unterhalb von rootID.
func (s *Server) Lookup(rootID, path string) (FileInfo, bool) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	cur := rootID
	var n *node
	for _, name := range strings.Split(strings.Trim(path, "/"), "/") {
		n = s.child(cur, name)
		if n == nil {
			return FileInfo{}, false
		}
		cur = n.ID
	}
	if n == nil {
		return FileInfo{}, false
	}
	return FileInfo{ID: n.ID, VersionID: n.VersionID, SHA: n.SHA, Content: s.contents[n.SHA], ModifiedAt: n.ModifiedAt, Kind: n.Kind}, true
}

// Tree liefert alle nicht gelöschten Pfade unterhalb von rootID („a/b.txt“, Ordner mit „/“ am Ende).
func (s *Server) Tree(rootID string) []string {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	var out []string
	var walk func(id, prefix string)
	walk = func(id, prefix string) {
		for _, n := range s.nodes {
			if n.ParentID == id && n.TrashedAt == nil {
				if n.Kind == "folder" {
					out = append(out, prefix+n.Name+"/")
					walk(n.ID, prefix+n.Name+"/")
				} else {
					out = append(out, prefix+n.Name)
				}
			}
		}
	}
	walk(rootID, "")
	sort.Strings(out)
	return out
}

// MkdirAll legt Ordner unterhalb von parent an und liefert die ID des letzten.
func (s *Server) MkdirAll(parent, path string) string {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	for _, name := range strings.Split(strings.Trim(path, "/"), "/") {
		ex := s.child(parent, name)
		if ex == nil {
			ex = s.addFolder(parent, name)
		}
		parent = ex.ID
	}
	return parent
}

// PutFile legt eine Datei an oder schreibt eine neue Version (wie ein anderes Gerät).
func (s *Server) PutFile(parent, path string, content []byte, mtime time.Time) FileInfo {
	dir, name := "", path
	if i := strings.LastIndex(path, "/"); i >= 0 {
		dir, name = path[:i], path[i+1:]
	}
	if dir != "" {
		parent = s.MkdirAll(parent, dir)
	}
	s.Mu.Lock()
	sum := sha256.Sum256(content)
	sha := hex.EncodeToString(sum[:])
	s.contents[sha] = content
	p := parent
	req := uploadReq{SHA256: sha, Size: int64(len(content)), ParentID: &p, Name: name, ModifiedAt: mtime.UTC(), OnConflict: "version", Origin: "web"}
	s.applyFile(httptest.NewRecorder(), req, 200)
	s.Mu.Unlock()
	fi, _ := s.Lookup(parent, name)
	return fi
}

// Trash verschiebt einen Knoten in den Papierkorb (wie ein anderes Gerät).
func (s *Server) Trash(id string) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	if n := s.nodes[id]; n != nil {
		now := time.Now().UTC()
		n.TrashedAt = &now
		s.logChange(id, false)
	}
}

// Rename benennt einen Knoten um bzw. verschiebt ihn.
func (s *Server) Rename(id, parent, name string) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	if n := s.nodes[id]; n != nil {
		n.Name, n.ParentID = name, parent
		n.UpdatedAt = time.Now().UTC()
		s.logChange(id, false)
	}
}

// Purge löscht einen Knoten endgültig (erscheint in „deleted“).
func (s *Server) Purge(id string) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	delete(s.nodes, id)
	s.logChange(id, true)
}

// SetSyncFolders setzt settings.syncFolders und erhöht settingsVersion.
func (s *Server) SetSyncFolders(folders []map[string]any) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	list := make([]any, len(folders))
	for i, f := range folders {
		list[i] = f
	}
	s.Settings["syncFolders"] = list
	s.SettingsVersion++
}

// SetSetting setzt eine Einstellung und erhöht settingsVersion.
func (s *Server) SetSetting(key string, v any) {
	s.Mu.Lock()
	defer s.Mu.Unlock()
	s.Settings[key] = v
	s.SettingsVersion++
}
