// Package localapi ist die lokale HTTP-Schnittstelle für die Desktop-Oberfläche
// (127.0.0.1:47613, Bearer-Token aus localapi.token). Beschreibung: docs/AGENT-LOCAL-API.md.
package localapi

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/logging"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

// Zeiten der Backup-Entsperrung.
var (
	UnlockDuration = 15 * time.Minute // bei Nutzung verlängert
	FailWindow     = 5 * time.Minute
	MaxFails       = 5
	// VersionsTimeout begrenzt restic find für die Versionen einer Datei.
	VersionsTimeout = 5 * time.Minute
)

// Server ist die lokale Schnittstelle.
type Server struct {
	Agent *agent.Agent
	Token string
	Log   *slog.Logger
	Now   func() time.Time

	mu            sync.Mutex
	unlockedUntil time.Time
	fails         []time.Time
}

// New erzeugt die Schnittstelle.
func New(a *agent.Agent, token string, log *slog.Logger) *Server {
	return &Server{Agent: a, Token: token, Log: log, Now: time.Now}
}

// ListenAndServe lauscht auf addr, bis ctx endet.
func (s *Server) ListenAndServe(ctx context.Context, addr string) error {
	host, _, err := net.SplitHostPort(addr)
	if err != nil {
		return err
	}
	if ip := net.ParseIP(host); ip == nil || !ip.IsLoopback() {
		return errors.New("lokale Schnittstelle nur auf 127.0.0.1/::1 erlaubt")
	}
	ln, err := net.Listen("tcp", addr)
	if err != nil {
		return err
	}
	srv := &http.Server{Handler: s.Handler(), ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 2 * time.Minute}
	go func() {
		<-ctx.Done()
		sctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		_ = srv.Shutdown(sctx)
	}()
	s.Log.Info("Lokale Schnittstelle bereit", "adresse", addr)
	if err := srv.Serve(ln); err != nil && !errors.Is(err, http.ErrServerClosed) {
		return err
	}
	return nil
}

// Fehler im Format der Polder-API.
type apiError struct {
	status     int
	code, msg  string
	retryAfter int
}

func (e *apiError) Error() string { return e.msg }

func errf(status int, code, msg string) *apiError {
	return &apiError{status: status, code: code, msg: msg}
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	if v != nil {
		_ = json.NewEncoder(w).Encode(v)
	}
}

func writeError(w http.ResponseWriter, err error) {
	var ae *apiError
	switch {
	case errors.As(err, &ae):
	case errors.Is(err, agent.ErrNotPaired):
		ae = errf(409, "not_paired", err.Error())
	case errors.Is(err, agent.ErrBackupRunning):
		ae = errf(409, "backup_running", err.Error())
	case errors.Is(err, agent.ErrBackupModuleOff), errors.Is(err, agent.ErrDriveModuleOff):
		ae = errf(409, "module_disabled", err.Error())
	case errors.Is(err, agent.ErrNotDesktop):
		ae = errf(409, "not_desktop", err.Error())
	default:
		if e, ok := api.AsError(err); ok {
			switch {
			case e.Status == 404:
				ae = errf(404, "not_found", e.Error())
			case e.Status == 401:
				ae = errf(409, "not_paired", "Token invalid - please pair again")
			case e.Status == 409 || e.Status == 422:
				ae = errf(e.Status, e.Code, e.Message)
			default:
				ae = errf(502, "server_error", e.Error())
			}
		} else if restic.ExitCode(err) >= 0 {
			ae = errf(502, "restic_error", err.Error())
		} else if api.IsTemporary(err) && isNetErr(err) {
			ae = errf(503, "offline", "Polder server not reachable: "+err.Error())
		} else {
			ae = errf(422, "failed", err.Error())
		}
	}
	if ae.retryAfter > 0 {
		w.Header().Set("Retry-After", strconv.Itoa(ae.retryAfter))
	}
	writeJSON(w, ae.status, map[string]any{"error": map[string]string{"code": ae.code, "message": ae.msg}})
}

func isNetErr(err error) bool {
	var ne net.Error
	return errors.As(err, &ne) || strings.Contains(err.Error(), "connection refused") || strings.Contains(err.Error(), "no such host")
}

// Handler liefert die Routen.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	h := func(pattern string, fn func(w http.ResponseWriter, r *http.Request) error) {
		mux.HandleFunc(pattern, func(w http.ResponseWriter, r *http.Request) {
			if err := fn(w, r); err != nil {
				writeError(w, err)
			}
		})
	}
	locked := func(pattern string, fn func(w http.ResponseWriter, r *http.Request) error) {
		h(pattern, func(w http.ResponseWriter, r *http.Request) error {
			if !s.touchUnlock() {
				return errf(403, "backup_locked", "Backups are locked - please unlock them with the backup password")
			}
			return fn(w, r)
		})
	}
	h("GET /v1/status", s.status)
	h("POST /v1/pair", s.pairStart)
	h("GET /v1/pair", func(w http.ResponseWriter, _ *http.Request) error {
		writeJSON(w, 200, s.Agent.PairingStatus())
		return nil
	})
	h("DELETE /v1/pair", func(w http.ResponseWriter, _ *http.Request) error {
		s.Agent.CancelPairing()
		w.WriteHeader(204)
		return nil
	})
	h("POST /v1/backup/now", func(w http.ResponseWriter, _ *http.Request) error {
		if err := s.Agent.BackupNow(); err != nil {
			return err
		}
		writeJSON(w, 202, map[string]bool{"accepted": true})
		return nil
	})
	h("POST /v1/backup/cancel", func(w http.ResponseWriter, _ *http.Request) error {
		if !s.Agent.CancelBackup() {
			return errf(409, "not_running", "No backup is running")
		}
		writeJSON(w, 202, map[string]bool{"accepted": true})
		return nil
	})
	h("POST /v1/sync/now", func(w http.ResponseWriter, _ *http.Request) error {
		if !s.Agent.Paired() {
			return agent.ErrNotPaired
		}
		s.Agent.SyncNow()
		writeJSON(w, 202, map[string]bool{"accepted": true})
		return nil
	})
	h("GET /v1/settings", s.settings)
	h("GET /v1/sync/folders", s.syncFolders)
	h("POST /v1/sync/folders", s.addSyncFolder)
	h("DELETE /v1/sync/folders/{id}", func(w http.ResponseWriter, r *http.Request) error {
		if err := s.Agent.RemoveSyncFolder(r.Context(), r.PathValue("id")); err != nil {
			return err
		}
		w.WriteHeader(204)
		return nil
	})
	h("GET /v1/remote/folders/{id}", s.remoteFolders)
	h("GET /v1/proxy-jobs", func(w http.ResponseWriter, _ *http.Request) error {
		writeJSON(w, 200, s.Agent.ProxyJobsView())
		return nil
	})
	h("POST /v1/proxy-jobs/settings", s.proxyJobsSettings)
	h("GET /v1/logs", s.logs)

	h("GET /v1/backup/unlock", func(w http.ResponseWriter, _ *http.Request) error {
		writeJSON(w, 200, s.unlockView())
		return nil
	})
	h("POST /v1/backup/unlock", s.unlock)
	h("POST /v1/backup/lock", func(w http.ResponseWriter, _ *http.Request) error {
		s.mu.Lock()
		s.unlockedUntil = time.Time{}
		s.mu.Unlock()
		w.WriteHeader(204)
		return nil
	})
	locked("GET /v1/devices", s.devices)
	locked("GET /v1/devices/{id}/snapshots", s.snapshots)
	locked("GET /v1/devices/{id}/snapshots/{sid}/ls", s.ls)
	locked("GET /v1/devices/{id}/versions", s.versions)
	locked("POST /v1/restores", s.startRestore)
	locked("GET /v1/restores", func(w http.ResponseWriter, _ *http.Request) error {
		writeJSON(w, 200, map[string]any{"restores": s.Agent.Restores().List()})
		return nil
	})
	locked("GET /v1/restores/{id}", func(w http.ResponseWriter, r *http.Request) error {
		j, ok := s.Agent.Restores().Get(r.PathValue("id"))
		if !ok {
			return errf(404, "not_found", "Restore not found")
		}
		writeJSON(w, 200, j)
		return nil
	})
	locked("POST /v1/restores/{id}/cancel", func(w http.ResponseWriter, r *http.Request) error {
		if !s.Agent.Restores().Cancel(r.PathValue("id")) {
			return errf(404, "not_found", "Restore not found")
		}
		writeJSON(w, 202, map[string]bool{"accepted": true})
		return nil
	})
	return s.guard(mux)
}

// guard prüft Host (Schutz vor DNS-Rebinding), Origin/Sec-Fetch (keine Browser-Seiten) und Token.
func (s *Server) guard(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		host := r.Host
		if h, _, err := net.SplitHostPort(host); err == nil {
			host = h
		}
		if host != "127.0.0.1" && host != "localhost" && host != "::1" && host != "[::1]" {
			writeError(w, errf(403, "forbidden", "Only reachable via 127.0.0.1"))
			return
		}
		// Browser schicken bei Aufrufen aus einer Seite Origin (auch „null“ aus Sandbox-iframes) bzw.
		// Sec-Fetch-*; die Oberfläche ruft die Schnittstelle aus Go auf und schickt beides nie.
		if r.Header.Get("Origin") != "" || r.Header.Get("Sec-Fetch-Site") != "" || r.Header.Get("Sec-Fetch-Mode") != "" {
			writeError(w, errf(403, "forbidden", "Calls from a web page are not allowed"))
			return
		}
		auth := r.Header.Get("Authorization")
		tok, ok := strings.CutPrefix(auth, "Bearer ")
		if !ok || subtle.ConstantTimeCompare([]byte(strings.TrimSpace(tok)), []byte(s.Token)) != 1 {
			writeError(w, errf(401, "unauthorized", "Token missing or wrong (localapi.token)"))
			return
		}
		r.Body = http.MaxBytesReader(w, r.Body, 1<<20)
		next.ServeHTTP(w, r)
	})
}

func decode(r *http.Request, v any) error {
	if err := json.NewDecoder(r.Body).Decode(v); err != nil && !errors.Is(err, io.EOF) {
		return errf(400, "bad_request", "Invalid JSON: "+err.Error())
	}
	return nil
}

// --- Status, Kopplung, Einstellungen -------------------------------------------------------

type statusView struct {
	agent.Status
	BackupUnlocked      bool       `json:"backupUnlocked"`
	BackupUnlockedUntil *time.Time `json:"backupUnlockedUntil"`
}

func (s *Server) status(w http.ResponseWriter, _ *http.Request) error {
	u := s.unlockView()
	writeJSON(w, 200, statusView{Status: s.Agent.Status(), BackupUnlocked: u.Unlocked, BackupUnlockedUntil: u.UnlockedUntil})
	return nil
}

func (s *Server) pairStart(w http.ResponseWriter, r *http.Request) error {
	var body struct {
		ServerURL string `json:"serverUrl"`
		Name      string `json:"name"`
		Force     bool   `json:"force"`
	}
	if err := decode(r, &body); err != nil {
		return err
	}
	if s.Agent.Paired() && !body.Force {
		return errf(409, "already_paired", "Device is already paired (force: true pairs again)")
	}
	v, err := s.Agent.StartPairing(r.Context(), body.ServerURL, body.Name)
	if err != nil {
		return err
	}
	writeJSON(w, 201, v)
	return nil
}

func (s *Server) settings(w http.ResponseWriter, r *http.Request) error {
	if !s.Agent.Paired() {
		return agent.ErrNotPaired
	}
	ac, err := s.Agent.FetchConfig(r.Context())
	if err != nil {
		if ac = s.Agent.AgentConfig(); ac == nil {
			return err
		}
	}
	st := s.Agent.Status()
	writeJSON(w, 200, map[string]any{
		"device":          ac.Device,
		"settings":        ac.Settings,
		"settingsVersion": ac.SettingsVersion,
		"passwordSet":     ac.ResticPassword != nil && *ac.ResticPassword != "",
		"webUrl":          strings.TrimRight(st.ServerURL, "/") + "/#/geraete/" + ac.Device.ID,
	})
	return nil
}

func (s *Server) syncFolders(w http.ResponseWriter, r *http.Request) error {
	if !s.Agent.Paired() {
		return agent.ErrNotPaired
	}
	ac := s.Agent.AgentConfig()
	if ac == nil {
		var err error
		if ac, err = s.Agent.FetchConfig(r.Context()); err != nil {
			return err
		}
	}
	// approved: lokal freigegeben (nur solche gleicht der Agent ab); Paare, die allein der Server kennt,
	// erscheinen mit approved=false
	type folderView struct {
		api.SyncFolder
		Approved bool `json:"approved"`
	}
	ok := map[string]bool{}
	for _, f := range s.Agent.ApprovedSyncFolders(ac.Settings.SyncFolders) {
		ok[f.ID] = true
	}
	folders := []folderView{}
	for _, f := range ac.Settings.SyncFolders {
		folders = append(folders, folderView{SyncFolder: f, Approved: ok[f.ID]})
	}
	writeJSON(w, 200, map[string]any{"folders": folders, "status": s.Agent.SyncStatus()})
	return nil
}

func (s *Server) addSyncFolder(w http.ResponseWriter, r *http.Request) error {
	var body struct {
		LocalPath      string `json:"localPath"`
		RemoteFolderID string `json:"remoteFolderId"`
		RemotePath     string `json:"remotePath"`
	}
	if err := decode(r, &body); err != nil {
		return err
	}
	f, err := s.Agent.AddSyncFolder(r.Context(), body.LocalPath, body.RemoteFolderID, body.RemotePath)
	if err != nil {
		return err
	}
	writeJSON(w, 201, f)
	return nil
}

func (s *Server) remoteFolders(w http.ResponseWriter, r *http.Request) error {
	c := s.Agent.Client()
	if c == nil {
		return agent.ErrNotPaired
	}
	id := r.PathValue("id")
	if id == "root" {
		id = ""
	}
	items, page, err := c.AllChildren(r.Context(), id)
	if err != nil {
		return err
	}
	folders := []api.FileNode{}
	for _, it := range items {
		if it.IsFolder() {
			folders = append(folders, it)
		}
	}
	writeJSON(w, 200, map[string]any{"folder": page.Folder, "path": page.Path, "items": folders})
	return nil
}

func (s *Server) logs(w http.ResponseWriter, r *http.Request) error {
	n := 200
	if v, err := strconv.Atoi(r.URL.Query().Get("lines")); err == nil && v > 0 {
		n = min(v, 5000)
	}
	lines, err := logging.Tail(s.Agent.Dirs.Log, n)
	if err != nil {
		lines = []string{}
	}
	writeJSON(w, 200, map[string]any{"lines": lines})
	return nil
}

// --- Entsperren der Backups ------------------------------------------------------------------

type unlockView struct {
	Unlocked      bool       `json:"unlocked"`
	UnlockedUntil *time.Time `json:"unlockedUntil"`
}

func (s *Server) unlockView() unlockView {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.Now().Before(s.unlockedUntil) {
		t := s.unlockedUntil.UTC()
		return unlockView{Unlocked: true, UnlockedUntil: &t}
	}
	return unlockView{}
}

// touchUnlock prüft die Entsperrung und verlängert sie bei Nutzung.
func (s *Server) touchUnlock() bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.Now()
	if !now.Before(s.unlockedUntil) {
		return false
	}
	s.unlockedUntil = now.Add(UnlockDuration)
	return true
}

func (s *Server) unlock(w http.ResponseWriter, r *http.Request) error {
	var body struct {
		Password string `json:"password"`
	}
	if err := decode(r, &body); err != nil {
		return err
	}
	now := s.Now()
	s.mu.Lock()
	recent := s.fails[:0]
	for _, f := range s.fails {
		if now.Sub(f) < FailWindow {
			recent = append(recent, f)
		}
	}
	s.fails = recent
	if len(s.fails) >= MaxFails {
		wait := int(FailWindow-now.Sub(s.fails[0]))/int(time.Second) + 1
		s.mu.Unlock()
		e := errf(429, "rate_limited", "Too many failed attempts - please try again later")
		e.retryAfter = wait
		return e
	}
	s.mu.Unlock()
	if body.Password == "" {
		return errf(422, "validation_failed", "Passwort fehlt")
	}
	ok, err := s.Agent.VerifyBackupPassword(r.Context(), body.Password)
	if err != nil {
		return err
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if !ok {
		s.fails = append(s.fails, now)
		s.Log.Warn("Backup-Entsperrung: falsches Passwort")
		return errf(403, "wrong_password", "Backup password is wrong")
	}
	s.fails = nil
	s.unlockedUntil = now.Add(UnlockDuration)
	t := s.unlockedUntil.UTC()
	writeJSON(w, 200, unlockView{Unlocked: true, UnlockedUntil: &t})
	return nil
}

// --- Wiederherstellung (nur entsperrt) -------------------------------------------------------

func (s *Server) devices(w http.ResponseWriter, r *http.Request) error {
	c := s.Agent.Client()
	if c == nil {
		return agent.ErrNotPaired
	}
	all, err := c.Devices(r.Context())
	if err != nil {
		return err
	}
	out := []api.Device{}
	ownID, ownKind := s.Agent.Status().DeviceID, ""
	if ac := s.Agent.AgentConfig(); ac != nil {
		ownID, ownKind = ac.Device.ID, ac.Device.Kind
	}
	for _, d := range all {
		if d.Type != "agent" && d.Type != "" {
			continue
		}
		// nur Quellen, die der Server diesem Gerät zu lesen erlaubt (PC → PCs, Server → sich selbst)
		if d.ID != ownID && !restore.SourceAllowed(ownKind, d.Kind) {
			continue
		}
		d.Settings = nil
		out = append(out, d)
	}
	writeJSON(w, 200, map[string]any{"devices": out, "currentDeviceId": s.Agent.Status().DeviceID})
	return nil
}

type snapshotView struct {
	ID       string         `json:"id"`
	ShortID  string         `json:"shortId"`
	Time     time.Time      `json:"time"`
	Hostname string         `json:"hostname"`
	Paths    []string       `json:"paths"`
	Tags     []string       `json:"tags"`
	Summary  map[string]any `json:"summary"`
}

func (s *Server) target(r *http.Request) (*restore.Service, *restore.Target, error) {
	svc, err := s.Agent.RestoreService(r.Context())
	if err != nil {
		return nil, nil, err
	}
	t, err := svc.ResolveDevice(r.Context(), r.PathValue("id"))
	if err != nil {
		return nil, nil, err
	}
	return svc, t, nil
}

func (s *Server) snapshots(w http.ResponseWriter, r *http.Request) error {
	svc, t, err := s.target(r)
	if err != nil {
		return err
	}
	snaps, err := svc.Snapshots(r.Context(), t)
	if err != nil {
		return err
	}
	out := make([]snapshotView, 0, len(snaps))
	for _, sn := range snaps {
		v := snapshotView{ID: sn.ID, ShortID: sn.ShortID, Time: sn.Time.UTC(), Hostname: sn.Hostname, Paths: sn.Paths, Tags: sn.Tags}
		if v.ShortID == "" && len(sn.ID) >= 8 {
			v.ShortID = sn.ID[:8]
		}
		if sn.Summary != nil {
			v.Summary = map[string]any{"filesNew": sn.Summary.FilesNew, "filesChanged": sn.Summary.FilesChanged,
				"dataAdded": sn.Summary.DataAdded, "totalFilesProcessed": sn.Summary.TotalFilesProcessed,
				"totalBytesProcessed": sn.Summary.TotalBytesProcessed}
		}
		out = append(out, v)
	}
	writeJSON(w, 200, map[string]any{"device": t.Device.Name, "snapshots": out})
	return nil
}

func (s *Server) ls(w http.ResponseWriter, r *http.Request) error {
	svc, t, err := s.target(r)
	if err != nil {
		return err
	}
	p := r.URL.Query().Get("path")
	if p == "" {
		p = "/"
	}
	nodes, err := svc.Restic.Ls(r.Context(), t.Repo, r.PathValue("sid"), p)
	if err != nil {
		return err
	}
	type entry struct {
		Name  string    `json:"name"`
		Type  string    `json:"type"`
		Size  int64     `json:"size"`
		MTime time.Time `json:"mtime"`
		Path  string    `json:"path"`
	}
	out := make([]entry, 0, len(nodes))
	for _, n := range nodes {
		out = append(out, entry{Name: n.Name, Type: n.Type, Size: n.Size, MTime: n.MTime.UTC(), Path: n.Path})
	}
	writeJSON(w, 200, map[string]any{"path": p, "entries": out})
	return nil
}

// versions: alle Stände einer Datei über die Datei-Snapshots des Geräts (restic find, wie der Server).
func (s *Server) versions(w http.ResponseWriter, r *http.Request) error {
	p, ok := restore.NormalizePath(r.URL.Query().Get("path"))
	if !ok || p == "/" {
		return errf(400, "bad_request", "Parameter path invalid (absolute path of a file)")
	}
	svc, t, err := s.target(r)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(r.Context(), VersionsTimeout)
	defer cancel()
	list, err := svc.FileVersions(ctx, t, p)
	if errors.Is(err, restore.ErrNoVersions) {
		return errf(404, "not_found", err.Error())
	}
	if err != nil {
		return err
	}
	writeJSON(w, 200, list)
	return nil
}

func (s *Server) startRestore(w http.ResponseWriter, r *http.Request) error {
	var body struct {
		DeviceID   string     `json:"deviceId"`
		SnapshotID string     `json:"snapshotId"`
		Time       *time.Time `json:"time"`
		Paths      []string   `json:"paths"`
		Target     string     `json:"target"`
		ToOriginal bool       `json:"toOriginal"`
		Overwrite  string     `json:"overwrite"`
	}
	if err := decode(r, &body); err != nil {
		return err
	}
	if body.SnapshotID == "" && body.Time == nil {
		return errf(422, "validation_failed", "Specify snapshotId or time")
	}
	job, err := s.Agent.StartRestore(r.Context(), restore.Request{Device: body.DeviceID, SnapshotID: body.SnapshotID,
		Time: body.Time, Paths: body.Paths, Target: body.Target, ToOriginal: body.ToOriginal, Overwrite: body.Overwrite})
	if err != nil {
		return err
	}
	writeJSON(w, 202, job)
	return nil
}
