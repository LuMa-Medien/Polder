// Package filesync gleicht einen lokalen Ordner beidseitig mit einem Ordner in „Dateien“ ab
// (Konzept 5.9): Zustand je Paar in SQLite, Fernänderungen über GET /files/changes, lokale
// über Dateisystem-Ereignisse und Vollscan, Drei-Wege-Abgleich mit Konfliktkopien.
package filesync

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"mime"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"golang.org/x/text/unicode/norm"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
)

// Fehler, bei denen ein Paar nicht abgeglichen wird (nichts wird gelöscht).
var (
	ErrLocalMissing  = errors.New("Lokaler Ordner fehlt oder ist nicht erreichbar")
	ErrRemoteMissing = errors.New("Ordner in Polder fehlt oder liegt im Papierkorb")
)

// Config beschreibt ein Sync-Paar.
type Config struct {
	ID             string
	LocalPath      string
	RemoteFolderID string // "" = eigene Wurzel in „Dateien“
	DBPath         string
	DeviceName     string
	// Protected: Verzeichnisse des Agents, die nicht im Sync-Ordner liegen dürfen (CheckLocalPath).
	Protected []string
}

// Deps sind die Abhängigkeiten der Engine.
type Deps struct {
	API    *api.Client
	Up     *ratelimit.Limiter
	Down   *ratelimit.Limiter
	Logger *slog.Logger
	Now    func() time.Time
	// MinAge: so lange muss eine Datei unverändert sein, bevor sie hochgeladen wird
	// (Datei noch in Bearbeitung → später). Standard 3 s.
	MinAge time.Duration
	// Trash verschiebt in den Papierkorb (Standard: platform.MoveToTrash).
	Trash func(path, syncRoot string) (string, error)
	// CaseInsensitive: lokales Dateisystem unterscheidet nicht nach Groß-/Kleinschreibung
	// (Standard: Windows und macOS).
	CaseInsensitive *bool
	// GOOS für die geschützten Orte (Standard: runtime.GOOS; Tests).
	GOOS string
	// IsMountPoint meldet, ob der Sync-Ordner ein Einhängepunkt ist (Standard: platform.IsMountPoint; Tests).
	IsMountPoint func(path string) (bool, error)
}

// Stats zählt, was ein Durchlauf getan hat.
type Stats struct {
	Uploaded      int `json:"uploaded"`
	Downloaded    int `json:"downloaded"`
	DeletedRemote int `json:"deletedRemote"`
	TrashedLocal  int `json:"trashedLocal"`
	FoldersMade   int `json:"foldersCreated"`
	Conflicts     int `json:"conflicts"`
	Deferred      int `json:"deferred"`
	// Blocked: Einträge aus der Cloud, die an geschützten Orten nicht angelegt wurden (protected.go);
	// die Pfade stehen in Warnings.
	Blocked  int      `json:"blocked"`
	Warnings []string `json:"warnings,omitempty"`
}

// Changed meldet, ob überhaupt etwas übertragen oder geändert wurde.
func (s Stats) Changed() bool {
	return s.Uploaded+s.Downloaded+s.DeletedRemote+s.TrashedLocal+s.FoldersMade+s.Conflicts > 0
}

// Engine gleicht ein Paar ab. Ein Durchlauf (Pass) läuft nie parallel zu einem anderen.
type Engine struct {
	cfg  Config
	deps Deps
	db   *stateDB

	passMu sync.Mutex
	base   map[string]*baseEntry
	remote map[string]*remoteNode
	hashes map[string]hashEntry
	cursor string
	local  *scanResult
	owner  platform.Owner
	fsys   *os.Root // Sync-Ordner während eines Durchlaufs (siehe safefs.go)

	curMu   sync.Mutex
	current string
	dirty   atomic.Bool
	tracked atomic.Int64
	// remoteRefresh: ein Upload ist auf einen unbekannten Fernstand gestoßen.
	remoteRefresh bool
	// blockedLogged: geschützte Orte, die schon protokolliert wurden (je Pfad einmal)
	blockedLogged map[string]bool
}

// Open öffnet (bzw. erstellt) den Zustand eines Paars.
func Open(cfg Config, deps Deps) (*Engine, error) {
	if deps.Now == nil {
		deps.Now = time.Now
	}
	if deps.MinAge == 0 {
		deps.MinAge = 3 * time.Second
	}
	if deps.Trash == nil {
		deps.Trash = platform.MoveToTrash
	}
	if deps.Logger == nil {
		deps.Logger = slog.Default()
	}
	if deps.CaseInsensitive == nil {
		ci := runtime.GOOS == "windows" || runtime.GOOS == "darwin"
		deps.CaseInsensitive = &ci
	}
	if deps.GOOS == "" {
		deps.GOOS = runtime.GOOS
	}
	if deps.IsMountPoint == nil {
		deps.IsMountPoint = platform.IsMountPoint
	}
	db, err := openState(cfg.DBPath)
	if err != nil {
		return nil, err
	}
	e := &Engine{cfg: cfg, deps: deps, db: db}
	// Wechselt der Fern-Ordner oder der lokale Ordner eines Paars, beginnt der Abgleich von vorn. local_root
	// bindet die Zustandsdatei außerdem an den lokalen Ordner (einmalige Übernahme, agent.migratable).
	prevRemote, _ := db.getMeta("remote_root")
	prevLocal, _ := db.getMeta("local_root")
	if prevRemote != cfg.RemoteFolderID || (prevLocal != "" && !sameRoot(prevLocal, cfg.LocalPath, *deps.CaseInsensitive)) {
		for _, q := range []string{`DELETE FROM base`, `DELETE FROM remote`, `DELETE FROM hashes`, `DELETE FROM meta`} {
			if _, err := db.db.Exec(q); err != nil {
				db.Close()
				return nil, err
			}
		}
		if err := db.setMeta("remote_root", cfg.RemoteFolderID); err != nil {
			db.Close()
			return nil, err
		}
		prevLocal = ""
	}
	if prevLocal != filepath.Clean(cfg.LocalPath) {
		if err := db.setMeta("local_root", filepath.Clean(cfg.LocalPath)); err != nil {
			db.Close()
			return nil, err
		}
	}
	if e.base, err = db.loadBase(); err == nil {
		if e.remote, err = db.loadRemote(); err == nil {
			if e.hashes, err = db.loadHashes(); err == nil {
				e.cursor, err = db.getMeta("cursor")
			}
		}
	}
	if err != nil {
		db.Close()
		return nil, err
	}
	return e, nil
}

// Close schließt die Datenbank.
func (e *Engine) Close() error { return e.db.Close() }

// Current liefert die Datei, die gerade übertragen wird.
func (e *Engine) Current() string {
	e.curMu.Lock()
	defer e.curMu.Unlock()
	return e.current
}

func (e *Engine) setCurrent(s string) {
	e.curMu.Lock()
	e.current = s
	e.curMu.Unlock()
}

// TrackedCount liefert die Anzahl abgeglichener Einträge.
func (e *Engine) TrackedCount() int { return int(e.tracked.Load()) }

// MarkLocalDirty erzwingt beim nächsten Durchlauf einen lokalen Scan.
func (e *Engine) MarkLocalDirty() { e.dirty.Store(true) }

// Pass führt einen Abgleich durch. rescan erzwingt einen lokalen Vollscan; sonst wird der
// letzte Scan verwendet (lokale Ereignisse rufen MarkLocalDirty auf).
func (e *Engine) Pass(ctx context.Context, rescan bool) (Stats, error) {
	e.passMu.Lock()
	defer e.passMu.Unlock()
	defer e.setCurrent("")
	defer func() { e.tracked.Store(int64(len(e.base))) }()
	var st Stats

	if err := e.openFS(); err != nil {
		return st, err
	}
	defer e.closeFS()
	if err := e.checkMount(); err != nil {
		return st, err
	}
	e.owner = platform.OwnerOf(e.cfg.LocalPath)

	if err := e.pullRemote(ctx); err != nil {
		return st, err
	}
	if e.dirty.Swap(false) || rescan || e.local == nil {
		res, err := scanLocal(e.cfg.LocalPath)
		if err != nil {
			return st, ErrLocalMissing
		}
		e.local = res
		e.cleanupTemp()
	}
	e.remoteRefresh = false
	st.Warnings = append(st.Warnings, e.local.Warnings...)

	decisions, unknown, warn := e.plan()
	st.Warnings = append(st.Warnings, warn...)
	_ = unknown
	err := e.execute(ctx, decisions, &st)
	if rescan && err == nil {
		keep := map[string]bool{}
		for k := range e.local.Entries {
			keep[k] = true
		}
		for k := range e.hashes {
			if !keep[k] {
				delete(e.hashes, k)
			}
		}
		_ = e.db.pruneHashes(keep)
	}
	if st.Deferred > 0 || st.Changed() {
		// Nach eigenen Änderungen den lokalen Stand beim nächsten Mal neu lesen.
		e.local = nil
	}
	return st, err
}

// errUnmounted: Der Sync-Ordner war ein Einhängepunkt und ist es nicht mehr.
var errUnmounted = fmt.Errorf("%w: Laufwerk des Sync-Ordners ist nicht eingehängt", ErrLocalMissing)

// checkMount: Liegt der Sync-Ordner auf einem eigenen Laufwerk (zweite Platte, Netzlaufwerk), das gerade nicht
// eingehängt ist, sähe der leere Ordner darunter wie „alles gelöscht“ aus – die Löschungen gingen in die Cloud
// und von dort an alle anderen Geräte, Downloads landeten auf dem falschen Laufwerk. War der Ordner schon einmal
// ein Einhängepunkt (gemerkt in der Zustandsdatei) und ist es jetzt nicht, gleicht der Agent nicht ab.
func (e *Engine) checkMount() error {
	mount, err := e.deps.IsMountPoint(e.cfg.LocalPath)
	if err != nil {
		return fmt.Errorf("%w: %v", ErrLocalMissing, err)
	}
	was, _ := e.db.getMeta("root_mount")
	switch {
	case was == "1" && !mount:
		return errUnmounted
	case mount && was != "1":
		return e.db.setMeta("root_mount", "1")
	}
	return nil
}

// cleanupTemp entfernt liegengebliebene Temp-Dateien abgebrochener Downloads.
func (e *Engine) cleanupTemp() {
	_ = filepath.WalkDir(e.cfg.LocalPath, func(p string, d os.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		name := d.Name()
		if d.IsDir() && p != e.cfg.LocalPath && (name == platform.FallbackTrashDir) {
			return filepath.SkipDir
		}
		if !d.IsDir() && strings.HasPrefix(name, ".polder-sync-") && strings.HasSuffix(name, ".tmp") {
			if rel, err := e.guard(p); err == nil {
				_ = e.fsys.Remove(rel)
			}
		}
		return nil
	})
}

// ---------------------------------------------------------------------------------------
// Fernstand
// ---------------------------------------------------------------------------------------

func (e *Engine) pullRemote(ctx context.Context) error {
	if e.cursor == "" {
		return e.fullRemote(ctx)
	}
	for {
		page, err := e.deps.API.FileChanges(ctx, e.cursor)
		if api.IsCode(err, "cursor_invalid") {
			e.deps.Logger.Info("Sync-Cursor ungültig – Fern-Ordner wird neu gelesen", "paar", e.cfg.ID)
			return e.fullRemote(ctx)
		}
		if err != nil {
			return err
		}
		ups, dels, err := e.applyChanges(ctx, page)
		if err != nil {
			return err
		}
		if err := e.db.saveRemote(ups, dels, page.Cursor, false); err != nil {
			return err
		}
		e.cursor = page.Cursor
		if !page.HasMore || len(page.Nodes)+len(page.Deleted) == 0 {
			return nil
		}
	}
}

func (e *Engine) fullRemote(ctx context.Context) error {
	start, err := e.deps.API.FileChanges(ctx, "")
	if err != nil {
		return err
	}
	if e.cfg.RemoteFolderID != "" {
		root, err := e.deps.API.Node(ctx, e.cfg.RemoteFolderID)
		if api.IsNotFound(err) {
			return ErrRemoteMissing
		}
		if err != nil {
			return err
		}
		if root.TrashedAt != nil || !root.IsFolder() {
			return ErrRemoteMissing
		}
	}
	nodes := map[string]*remoteNode{}
	if err := e.listTree(ctx, e.cfg.RemoteFolderID, nodes); err != nil {
		return err
	}
	ups := make([]*remoteNode, 0, len(nodes))
	for _, n := range nodes {
		ups = append(ups, n)
	}
	if err := e.db.saveRemote(ups, nil, start.Cursor, true); err != nil {
		return err
	}
	e.remote = nodes
	e.cursor = start.Cursor
	return nil
}

// listTree liest einen Ordner rekursiv in nodes ein.
func (e *Engine) listTree(ctx context.Context, folderID string, nodes map[string]*remoteNode) error {
	items, _, err := e.deps.API.AllChildren(ctx, folderID)
	if err != nil {
		return err
	}
	for _, it := range items {
		if it.TrashedAt != nil {
			continue
		}
		n := toRemote(it, folderID)
		nodes[n.ID] = n
		if n.Kind == "folder" {
			if err := e.listTree(ctx, n.ID, nodes); err != nil {
				return err
			}
		}
	}
	return nil
}

func toRemote(n api.FileNode, parent string) *remoteNode {
	p := n.ParentID
	if p == "" {
		p = parent
	}
	return &remoteNode{ID: n.ID, ParentID: p, Name: n.Name, Kind: n.Kind, VersionID: n.VersionID,
		SHA256: n.SHA256, Size: n.Size, ModifiedAt: n.ModifiedAt}
}

// applyChanges übernimmt eine Seite des Änderungsprotokolls in den Fern-Spiegel.
func (e *Engine) applyChanges(ctx context.Context, page *api.Changes) (ups []*remoteNode, dels []string, err error) {
	children := map[string][]string{}
	for id, n := range e.remote {
		children[n.ParentID] = append(children[n.ParentID], id)
	}
	var remove func(id string)
	remove = func(id string) {
		for _, c := range children[id] {
			if _, ok := e.remote[c]; ok {
				remove(c)
			}
		}
		delete(children, id)
		if _, ok := e.remote[id]; ok {
			delete(e.remote, id)
			dels = append(dels, id)
		}
	}
	root := e.cfg.RemoteFolderID
	for _, n := range page.Nodes {
		if root != "" && n.ID == root {
			if n.TrashedAt != nil {
				return nil, nil, ErrRemoteMissing
			}
			continue
		}
		_, parentKnown := e.remote[n.ParentID]
		inTree := n.ParentID == root || parentKnown
		if n.TrashedAt != nil || !inTree {
			remove(n.ID)
			continue
		}
		old, known := e.remote[n.ID]
		rn := toRemote(n, root)
		if known && old.ParentID != rn.ParentID {
			// verschoben innerhalb des Baums: Kinderliste anpassen
			list := children[old.ParentID]
			for i, c := range list {
				if c == n.ID {
					children[old.ParentID] = append(list[:i], list[i+1:]...)
					break
				}
			}
		}
		if !known || old.ParentID != rn.ParentID {
			children[rn.ParentID] = append(children[rn.ParentID], rn.ID)
		}
		e.remote[rn.ID] = rn
		ups = append(ups, rn)
		if rn.Kind == "folder" && !known {
			// Neu im Baum (angelegt oder hineinverschoben): Inhalt einlesen
			sub := map[string]*remoteNode{}
			if err := e.listTree(ctx, rn.ID, sub); err != nil {
				return nil, nil, err
			}
			for _, s := range sub {
				e.remote[s.ID] = s
				children[s.ParentID] = append(children[s.ParentID], s.ID)
				ups = append(ups, s)
			}
		}
	}
	for _, id := range page.Deleted {
		if root != "" && id == root {
			return nil, nil, ErrRemoteMissing
		}
		remove(id)
	}
	// gelöschte Knoten nicht wieder einfügen
	if len(dels) > 0 {
		gone := map[string]bool{}
		for _, d := range dels {
			gone[d] = true
		}
		kept := ups[:0]
		for _, u := range ups {
			if !gone[u.ID] {
				kept = append(kept, u)
			}
		}
		ups = kept
	}
	return ups, dels, nil
}

// remotePaths baut Schlüssel → Fernknoten. Namen, die lokal nicht angelegt werden können,
// landen in unknown.
func (e *Engine) remotePaths() (map[string]*remoteNode, []string, []string) {
	paths := map[string]*remoteNode{}
	memo := map[string]string{}
	bad := map[string]bool{}
	var unknown, warn []string
	var pathOf func(id string, depth int) (string, bool)
	pathOf = func(id string, depth int) (string, bool) {
		if id == e.cfg.RemoteFolderID {
			return "", true
		}
		if p, ok := memo[id]; ok {
			return p, !bad[id]
		}
		n := e.remote[id]
		if n == nil || depth > 256 {
			return "", false
		}
		pp, ok := pathOf(n.ParentID, depth+1)
		if !ok {
			bad[id] = true
			memo[id] = ""
			return "", false
		}
		name := norm.NFC.String(n.Name)
		p := name
		if pp != "" {
			p = pp + "/" + name
		}
		memo[id] = p
		if !localNameOK(n.Name) {
			bad[id] = true
			unknown = append(unknown, p)
			warn = append(warn, "Name lokal nicht möglich: "+p)
			return p, false
		}
		return p, true
	}
	for id, n := range e.remote {
		p, ok := pathOf(id, 0)
		if !ok || p == "" {
			continue
		}
		paths[p] = n
	}
	return paths, unknown, warn
}

// ---------------------------------------------------------------------------------------
// Planung (Drei-Wege-Abgleich)
// ---------------------------------------------------------------------------------------

type action int

const (
	actNone action = iota
	actBaseUpdate
	actBaseDrop
	actUpload
	actDownload
	actMkdirLocal
	actMkdirRemote
	actDeleteRemote
	actTrashLocal
	actConflict
	actDefer
	actBlocked // geschützter Ort: nicht aus der Cloud übernehmen (protected.go)
)

type decision struct {
	key     string
	act     action
	b       *baseEntry
	l       *localEntry
	r       *remoteNode
	fresh   bool   // ohne Basisversion hochladen bzw. Ordner neu anlegen
	replace bool   // vorher den Eintrag der Gegenseite (anderer Typ) entfernen
	blocked string // geschützter Ort (Grund), siehe protected.go
}

func depth(key string) int { return strings.Count(key, "/") }

func (e *Engine) plan() ([]*decision, []string, []string) {
	rpaths, unknown, warn := e.remotePaths()
	unknown = append(unknown, e.local.Unknown...)
	local := e.local.Entries

	// Groß-/Kleinschreibung: lokale Einträge auf die Schreibweise des Servers abbilden
	if *e.deps.CaseInsensitive {
		lower := map[string]string{}
		for k := range rpaths {
			lower[strings.ToLower(k)] = k
		}
		mapped := map[string]*localEntry{}
		for k, l := range local {
			if _, ok := rpaths[k]; !ok {
				if rk, ok := lower[strings.ToLower(k)]; ok {
					if _, taken := local[rk]; !taken {
						cp := *l
						cp.Path = rk
						mapped[rk] = &cp
						continue
					}
				}
			}
			mapped[k] = l
		}
		local = mapped
	}

	keys := map[string]bool{}
	for k := range e.base {
		keys[k] = true
	}
	for k := range local {
		keys[k] = true
	}
	for k := range rpaths {
		keys[k] = true
	}
	// unknownSet: Teilbäume ohne Entscheidung; holds: Ordner, unter denen solche liegen (bleiben erhalten)
	unknownSet, holds := map[string]bool{}, map[string]bool{}
	for _, u := range unknown {
		unknownSet[u] = true
		for p := parentKey(u); p != ""; p = parentKey(p) {
			holds[p] = true
		}
	}
	sorted := make([]string, 0, len(keys))
	for k := range keys {
		skip := false
		for p := k; p != "" && !skip; p = parentKey(p) {
			skip = unknownSet[p]
		}
		if !skip {
			sorted = append(sorted, k)
		}
	}
	sort.Strings(sorted)

	var out []*decision
	byKey := map[string]*decision{}
	for _, k := range sorted {
		d := e.decide(k, e.base[k], local[k], rpaths[k])
		if d.act == actNone {
			continue
		}
		out = append(out, d)
		byKey[k] = d
	}

	// Ordner als Ganzes löschen nur, wenn nichts darunter erhalten bleiben muss – weder eine Änderung noch ein
	// Eintrag ohne Entscheidung (nur lokal bzw. nur in der Cloud vorhanden). Das gilt auch, wenn ein lokaler Ordner
	// einer Datei aus der Cloud weichen soll (dann Konflikt: der Ordner bleibt unter neuem Namen).
	for _, d := range out {
		replaceDir := d.act == actDownload && d.replace && d.l != nil && d.l.Kind == "folder"
		if d.act != actTrashLocal && d.act != actDeleteRemote && !replaceDir {
			continue
		}
		isFolder := (d.l != nil && d.l.Kind == "folder") || (d.r != nil && d.r.Kind == "folder")
		if !isFolder {
			continue
		}
		keep := holds[d.key]
		for _, c := range out {
			if keep {
				break
			}
			if c == d || !under(c.key, d.key) {
				continue
			}
			keep = !(c.act == actBaseDrop || c.act == d.act || (replaceDir && c.act == actTrashLocal))
		}
		if keep {
			switch d.act {
			case actTrashLocal:
				d.act, d.fresh = actMkdirRemote, true // Ordner in der Cloud neu anlegen
			case actDeleteRemote:
				d.act = actMkdirLocal // lokal wieder anlegen
			default:
				d.act, d.replace = actConflict, false
			}
		}
	}

	// Geschützte Orte: nichts aus der Cloud anlegen oder überschreiben (Hochladen bleibt möglich)
	for _, d := range out {
		if !writesLocal(d.act) {
			continue
		}
		reason := blockedReason(e.deps.GOOS, e.cfg.LocalPath, d.key)
		if reason == "" {
			continue
		}
		d.blocked = reason
		if d.act == actConflict && d.l != nil && d.r != nil && d.l.Kind == "file" && d.r.Kind == "file" {
			// beide geändert: lokale Fassung als neue Version hochladen statt Konfliktkopie + Download
			d.act, d.fresh, d.replace = actUpload, false, false
			continue
		}
		d.act = actBlocked
	}
	// Unter einem übersprungenen Ordner nur diesen melden
	blockedDirs := map[string]bool{}
	for _, d := range out {
		if d.act == actBlocked {
			blockedDirs[d.key] = true
		}
	}
	if len(blockedDirs) > 0 {
		kept := out[:0]
		for _, d := range out {
			covered := false
			for p := parentKey(d.key); p != "" && !covered; p = parentKey(p) {
				covered = blockedDirs[p]
			}
			if !covered || d.act != actBlocked {
				kept = append(kept, d)
			}
		}
		out = kept
	}
	return out, unknown, warn
}

// localSHA liefert den Hash einer lokalen Datei (aus dem Cache, wenn Größe/mtime passen).
func (e *Engine) localSHA(l *localEntry) (string, error) {
	if h, ok := e.hashes[l.Path]; ok && h.Size == l.Size && h.MTime == l.MTime {
		return h.SHA, nil
	}
	sha, n, err := e.hashFile(l.OSPath)
	if err != nil {
		return "", err
	}
	if n != l.Size {
		return "", errors.New("Datei ändert sich gerade")
	}
	h := hashEntry{Size: l.Size, MTime: l.MTime, SHA: sha}
	e.hashes[l.Path] = h
	_ = e.db.putHash(l.Path, h)
	return sha, nil
}

func (e *Engine) decide(key string, b *baseEntry, l *localEntry, r *remoteNode) *decision {
	d := &decision{key: key, b: b, l: l, r: r}
	lChanged, touch := false, false
	switch {
	case (l != nil) != (b != nil):
		lChanged = true
	case l != nil:
		if l.Kind != b.Kind {
			lChanged = true
		} else if l.Kind == "file" && (l.Size != b.Size || l.MTime != b.MTime) {
			sha, err := e.localSHA(l)
			if err != nil {
				d.act = actDefer
				return d
			}
			if sha != b.SHA256 {
				lChanged = true
			} else {
				touch = true
			}
		}
	}
	rChanged := false
	switch {
	case (r != nil) != (b != nil):
		rChanged = true
	case r != nil:
		rChanged = r.Kind != b.Kind || r.ID != b.NodeID || (r.Kind == "file" && r.VersionID != b.VersionID)
	}

	switch {
	case !lChanged && !rChanged:
		switch {
		case l == nil && r == nil && b != nil:
			d.act = actBaseDrop
		case touch:
			d.act = actBaseUpdate
		}
	case lChanged && !rChanged:
		if l == nil {
			d.act = actDeleteRemote
			return d
		}
		d.replace = r != nil && r.Kind != l.Kind
		d.fresh = r == nil || d.replace
		if l.Kind == "folder" {
			d.act = actMkdirRemote
		} else {
			d.act = actUpload
		}
	case !lChanged && rChanged:
		if r == nil {
			d.act = actTrashLocal
			return d
		}
		d.replace = l != nil && l.Kind != r.Kind
		if r.Kind == "folder" {
			if l != nil && l.Kind == "folder" {
				d.act = actBaseUpdate
			} else {
				d.act = actMkdirLocal
			}
		} else {
			d.act = actDownload
		}
	default: // beide Seiten geändert
		switch {
		case l != nil && r != nil:
			switch {
			case l.Kind == "folder" && r.Kind == "folder":
				d.act = actBaseUpdate
			case l.Kind == "file" && r.Kind == "file":
				sha, err := e.localSHA(l)
				if err != nil {
					d.act = actDefer
				} else if sha == r.SHA256 {
					d.act = actBaseUpdate
				} else {
					d.act = actConflict
				}
			default:
				d.act = actConflict
			}
		case l != nil: // fern gelöscht, lokal geändert → lokale Fassung bleibt und kommt neu hoch
			d.fresh = true
			if l.Kind == "folder" {
				d.act = actMkdirRemote
			} else {
				d.act = actUpload
			}
		case r != nil: // lokal gelöscht, fern geändert → Fernstand wiederherstellen
			if r.Kind == "folder" {
				d.act = actMkdirLocal
			} else {
				d.act = actDownload
			}
		default:
			d.act = actBaseDrop
		}
	}
	return d
}

// ---------------------------------------------------------------------------------------
// Ausführung
// ---------------------------------------------------------------------------------------

type execState struct {
	rpaths map[string]*remoteNode // wird während der Ausführung ergänzt
	gone   []string               // gelöschte Teilbäume (lokal oder fern)
}

func (e *Engine) execute(ctx context.Context, ds []*decision, st *Stats) error {
	rp, _, _ := e.remotePaths()
	xs := &execState{rpaths: rp}

	var phase1, phase2, phase3 []*decision
	for _, d := range ds {
		switch d.act {
		case actDeleteRemote, actTrashLocal:
			phase1 = append(phase1, d)
		case actMkdirLocal, actMkdirRemote:
			phase2 = append(phase2, d)
		case actConflict:
			if (d.r != nil && d.r.Kind == "folder") || (d.l != nil && d.l.Kind == "folder") {
				phase2 = append(phase2, d)
			} else {
				phase3 = append(phase3, d)
			}
		case actDefer:
			st.Deferred++
		case actBlocked:
			st.Blocked++
			st.Warnings = append(st.Warnings, "Aus Sicherheitsgründen nicht aus der Cloud übernommen ("+d.blocked+"): "+d.key)
			if !e.blockedLogged[d.key] {
				if e.blockedLogged == nil {
					e.blockedLogged = map[string]bool{}
				}
				e.blockedLogged[d.key] = true
				e.deps.Logger.Warn("Sync: geschützter Ort – nicht aus der Cloud übernommen", "paar", e.cfg.ID, "pfad", d.key, "grund", d.blocked)
			}
		default:
			phase3 = append(phase3, d)
		}
	}
	byDepth := func(list []*decision) {
		sort.SliceStable(list, func(i, j int) bool {
			if depth(list[i].key) != depth(list[j].key) {
				return depth(list[i].key) < depth(list[j].key)
			}
			return list[i].key < list[j].key
		})
	}
	byDepth(phase1)
	byDepth(phase2)

	run := func(list []*decision) error {
		for _, d := range list {
			if err := ctx.Err(); err != nil {
				return err
			}
			covered := false
			for _, g := range xs.gone {
				if under(d.key, g) && d.key != g {
					covered = true
					break
				}
			}
			if covered {
				continue
			}
			if err := e.apply(ctx, d, xs, st); err != nil {
				if errors.Is(err, errDefer) {
					st.Deferred++
					continue
				}
				if ctx.Err() != nil || abortsPass(err) {
					return err
				}
				st.Warnings = append(st.Warnings, d.key+": "+err.Error())
				e.deps.Logger.Warn("Sync: Eintrag übersprungen", "paar", e.cfg.ID, "pfad", d.key, "err", err)
			}
		}
		return nil
	}
	for _, list := range [][]*decision{phase1, phase2, phase3} {
		if err := run(list); err != nil {
			return err
		}
	}
	return nil
}

// abortsPass: Netzwerk-/Serverfehler beenden den Durchlauf (später erneut), Fehler einzelner
// Dateien (Rechte, ungültige Namen …) werden nur protokolliert.
func abortsPass(err error) bool {
	if errors.Is(err, ErrLocalMissing) {
		return true
	}
	if e, ok := api.AsError(err); ok {
		return e.Status >= 500 || e.Status == http.StatusTooManyRequests || e.Status == http.StatusUnauthorized
	}
	var ue *url.Error
	var ne net.Error
	return errors.As(err, &ue) || errors.As(err, &ne) || errors.Is(err, io.ErrUnexpectedEOF)
}

// errDefer: später erneut versuchen (Datei in Bearbeitung, Fernstand unbekannt …).
var errDefer = errors.New("später")

func (e *Engine) apply(ctx context.Context, d *decision, xs *execState, st *Stats) error {
	switch d.act {
	case actBaseUpdate:
		return e.recordBase(d.key, d.l, d.r)
	case actBaseDrop:
		delete(e.base, d.key)
		return e.db.deleteBaseTree(d.key)
	case actDeleteRemote:
		return e.deleteRemote(ctx, d, xs, st)
	case actTrashLocal:
		return e.trashLocal(d, xs, st)
	case actMkdirLocal:
		return e.mkdirLocal(ctx, d, xs, st)
	case actMkdirRemote:
		return e.mkdirRemote(ctx, d, xs, st)
	case actUpload:
		if d.blocked != "" {
			st.Warnings = append(st.Warnings, "Geschützter Ort ("+d.blocked+"): lokale Fassung hochgeladen, die aus der Cloud bleibt dort als frühere Version: "+d.key)
		}
		if d.replace && d.r != nil {
			if err := e.removeRemote(ctx, d.r, d.key, xs); err != nil {
				return err
			}
		}
		return e.upload(ctx, d.key, d.l, d.r, d.fresh, xs, st)
	case actDownload:
		if d.replace && d.l != nil {
			if d.l.Kind == "folder" {
				if err := e.folderUnchanged(d.l.OSPath); err != nil {
					return err
				}
			}
			if err := e.trashPath(d.l.OSPath, d.key); err != nil {
				return err
			}
			d.l = nil
		}
		return e.download(ctx, d.key, d.l, d.r, st)
	case actConflict:
		return e.conflict(ctx, d, xs, st)
	}
	return nil
}

func (e *Engine) recordBase(key string, l *localEntry, r *remoteNode) error {
	b := &baseEntry{Path: key, Kind: r.Kind, NodeID: r.ID, VersionID: r.VersionID, SHA256: r.SHA256, Size: r.Size}
	if l != nil {
		b.MTime = l.MTime
		if l.Kind == "file" {
			b.Size = l.Size
		}
	}
	e.base[key] = b
	return e.db.putBase(b)
}

func (e *Engine) deleteRemote(ctx context.Context, d *decision, xs *execState, st *Stats) error {
	r := d.r
	if r == nil {
		delete(e.base, d.key)
		return e.db.deleteBaseTree(d.key)
	}
	if err := e.removeRemote(ctx, r, d.key, xs); err != nil {
		return err
	}
	xs.gone = append(xs.gone, d.key)
	st.DeletedRemote++
	e.deps.Logger.Info("Sync: in der Cloud gelöscht (Papierkorb)", "paar", e.cfg.ID, "pfad", d.key)
	return nil
}

// removeRemote verschiebt einen Fernknoten in den Papierkorb und räumt Spiegel und Basis auf.
func (e *Engine) removeRemote(ctx context.Context, r *remoteNode, key string, xs *execState) error {
	e.setCurrent(key)
	if _, err := e.deps.API.DeleteNode(ctx, r.ID); err != nil && !api.IsNotFound(err) {
		return err
	}
	e.dropRemoteTree(r.ID)
	for k := range xs.rpaths {
		if under(k, key) {
			delete(xs.rpaths, k)
		}
	}
	for k := range e.base {
		if under(k, key) {
			delete(e.base, k)
		}
	}
	return e.db.deleteBaseTree(key)
}

func (e *Engine) dropRemoteTree(id string) {
	var dels []string
	var walk func(id string)
	walk = func(id string) {
		for cid, n := range e.remote {
			if n.ParentID == id {
				walk(cid)
			}
		}
		if _, ok := e.remote[id]; ok {
			delete(e.remote, id)
			dels = append(dels, id)
		}
	}
	walk(id)
	_ = e.db.saveRemote(nil, dels, e.cursor, false)
}

func (e *Engine) trashLocal(d *decision, xs *execState, st *Stats) error {
	l := d.l
	if l == nil {
		delete(e.base, d.key)
		return e.db.deleteBaseTree(d.key)
	}
	if l.Kind == "file" {
		cur, err := statLocal(l.Path, l.OSPath)
		if err != nil {
			return err
		}
		if cur == nil {
			return errDefer
		}
		if cur.Size != l.Size || cur.MTime != l.MTime {
			return errDefer // inzwischen geändert → nächster Durchlauf entscheidet neu
		}
	} else if err := e.folderUnchanged(l.OSPath); err != nil {
		return err
	}
	if err := e.trashPath(l.OSPath, d.key); err != nil {
		return err
	}
	xs.gone = append(xs.gone, d.key)
	st.TrashedLocal++
	return nil
}

// folderUnchanged prüft unmittelbar vor dem Löschen eines ganzen lokalen Ordners, dass er nur abgeglichene,
// unveränderte Einträge (und Beiwerk, junkName) enthält; sonst errDefer (der nächste Durchlauf liest neu und
// entscheidet je Eintrag). Der Plan beruht auf dem letzten Scan, und der kann älter sein als der Ordnerinhalt
// (Ereignisse fehlen, z. B. bei ausgeschöpften inotify-Grenzen oder unter macOS bis zum nächsten Vollscan):
// eine inzwischen angelegte Datei ginge sonst mit in den Papierkorb, obwohl sie nie in der Cloud war.
func (e *Engine) folderUnchanged(osPath string) error {
	rel, err := e.guardRead(osPath)
	if err != nil {
		return err
	}
	var lower map[string]*baseEntry
	if *e.deps.CaseInsensitive {
		lower = make(map[string]*baseEntry, len(e.base))
		for k, b := range e.base {
			lower[strings.ToLower(k)] = b
		}
	}
	lookup := func(key string) *baseEntry {
		if b, ok := e.base[key]; ok || lower == nil {
			return b
		}
		return lower[strings.ToLower(key)]
	}
	top := filepath.ToSlash(rel)
	return fs.WalkDir(e.fsys.FS(), top, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return errDefer
		}
		if p == top || (!d.IsDir() && junkName(d.Name())) {
			return nil
		}
		b := lookup(normKey(p))
		switch {
		case b == nil:
			return errDefer
		case d.IsDir():
			if b.Kind != "folder" {
				return errDefer
			}
			return nil
		case d.Type().IsRegular():
			info, err := d.Info()
			if err != nil || b.Kind != "file" || info.Size() != b.Size || info.ModTime().UnixNano() != b.MTime {
				return errDefer
			}
			return nil
		}
		return errDefer // Verknüpfung o. Ä. – gibt es nur lokal
	})
}

func (e *Engine) trashPath(osPath, key string) error {
	e.setCurrent(key)
	if _, err := e.guard(osPath); err != nil {
		return fmt.Errorf("in den Papierkorb verschieben: %w", err)
	}
	dst, err := e.deps.Trash(osPath, e.cfg.LocalPath)
	if err != nil {
		return fmt.Errorf("in den Papierkorb verschieben: %w", err)
	}
	e.deps.Logger.Info("Sync: lokal in den Papierkorb", "paar", e.cfg.ID, "pfad", key, "ziel", dst)
	for k := range e.base {
		if under(k, key) {
			delete(e.base, k)
		}
	}
	if e.local != nil {
		for k := range e.local.Entries {
			if under(k, key) {
				delete(e.local.Entries, k)
			}
		}
	}
	return e.db.deleteBaseTree(key)
}

// remoteParent liefert die ID des Fern-Elternordners eines Schlüssels.
func (e *Engine) remoteParent(key string, xs *execState) (string, bool) {
	p := parentKey(key)
	if p == "" {
		return e.cfg.RemoteFolderID, true
	}
	n, ok := xs.rpaths[p]
	if !ok || n.Kind != "folder" {
		return "", false
	}
	return n.ID, true
}

func (e *Engine) mkdirLocal(_ context.Context, d *decision, xs *execState, st *Stats) error {
	r := d.r
	p := osPathFor(e.cfg.LocalPath, d.key)
	if d.l != nil {
		p = d.l.OSPath
		if d.l.Kind != "folder" {
			if err := e.trashPath(d.l.OSPath, d.key); err != nil {
				return err
			}
		}
	}
	rel, err := e.guard(p)
	if err != nil {
		return errDefer
	}
	if err := e.fsys.Mkdir(rel, 0o755); err != nil && !os.IsExist(err) {
		return err
	} else if err == nil {
		// Rechte und Besitzer über den geöffneten Ordner (folgt keiner Verknüpfung)
		if f, err := e.fsys.Open(rel); err == nil {
			if fi, err := f.Stat(); err == nil && fi.IsDir() {
				_ = f.Chmod(0o755) // unabhängig von der umask des Dienstes
				_ = e.owner.ApplyFile(f)
			}
			f.Close()
		}
	}
	cur, _ := statLocal(d.key, p)
	if cur == nil || cur.Kind != "folder" {
		return errDefer
	}
	if e.local != nil {
		e.local.Entries[d.key] = cur
	}
	st.FoldersMade++
	xs.rpaths[d.key] = r
	return e.recordBase(d.key, cur, r)
}

func (e *Engine) mkdirRemote(ctx context.Context, d *decision, xs *execState, st *Stats) error {
	if d.replace && d.r != nil {
		if err := e.removeRemote(ctx, d.r, d.key, xs); err != nil {
			return err
		}
	}
	parent, ok := e.remoteParent(d.key, xs)
	if !ok {
		return errDefer
	}
	e.setCurrent(d.key)
	n, err := e.deps.API.CreateFolder(ctx, parent, baseName(d.key), "reuse")
	if api.IsCode(err, "name_exists") || api.IsNotFound(err) {
		e.remoteRefresh = true
		return errDefer
	}
	if err != nil {
		return err
	}
	rn := toRemote(*n, parent)
	e.remote[rn.ID] = rn
	_ = e.db.saveRemote([]*remoteNode{rn}, nil, e.cursor, false)
	xs.rpaths[d.key] = rn
	st.FoldersMade++
	return e.recordBase(d.key, d.l, rn)
}

// upload lädt eine lokale Datei hoch (fresh: als neue Datei, sonst neue Version auf Basis von r).
func (e *Engine) upload(ctx context.Context, key string, l *localEntry, r *remoteNode, fresh bool, xs *execState, st *Stats) error {
	cur, err := statLocal(key, l.OSPath)
	if err != nil {
		return err
	}
	if cur == nil || cur.Kind != "file" {
		return errDefer
	}
	if e.deps.Now().Sub(time.Unix(0, cur.MTime)) < e.deps.MinAge {
		return errDefer // Datei wird vermutlich noch geschrieben
	}
	sha, err := e.localSHA(cur)
	if err != nil {
		return errDefer
	}
	parent, ok := e.remoteParent(key, xs)
	if !ok {
		return errDefer
	}
	f, err := e.openRead(cur.OSPath)
	if err != nil {
		return errDefer // z. B. von einem anderen Programm gesperrt (Windows)
	}
	defer f.Close()
	if after, _ := statLocal(key, cur.OSPath); after == nil || after.Size != cur.Size || after.MTime != cur.MTime {
		return errDefer
	}
	req := api.FileUploadRequest{
		SHA256: sha, Size: cur.Size, Name: baseName(key),
		ModifiedAt: time.Unix(0, cur.MTime).UTC(),
		MimeType:   mimeOf(key),
		Origin:     "sync", DeviceName: e.cfg.DeviceName,
	}
	if parent != "" {
		req.ParentID = &parent
	}
	if fresh || r == nil {
		req.OnConflict = "fail"
	} else {
		req.OnConflict = "version"
		v := r.VersionID
		req.BaseVersionID = &v
	}
	e.setCurrent(key)
	node, err := e.deps.API.UploadFile(ctx, req, f, e.deps.Up, nil)
	switch {
	case api.IsCode(err, "version_conflict"), api.IsCode(err, "name_exists"), api.IsNotFound(err):
		// Fernstand hat sich geändert → nächster Durchlauf mit aktuellem Stand (ggf. Konfliktkopie)
		e.remoteRefresh = true
		return errDefer
	case api.IsCode(err, "hash_mismatch"):
		delete(e.hashes, key)
		return errDefer
	case err != nil:
		return err
	}
	rn := toRemote(*node, parent)
	e.remote[rn.ID] = rn
	_ = e.db.saveRemote([]*remoteNode{rn}, nil, e.cursor, false)
	xs.rpaths[key] = rn
	st.Uploaded++
	e.deps.Logger.Info("Sync: hochgeladen", "paar", e.cfg.ID, "pfad", key, "bytes", cur.Size)
	b := &baseEntry{Path: key, Kind: "file", NodeID: rn.ID, VersionID: rn.VersionID, SHA256: sha, Size: cur.Size, MTime: cur.MTime}
	e.base[key] = b
	return e.db.putBase(b)
}

// download lädt eine Fern-Datei atomar herunter (Temp-Datei + rename, mtime setzen).
// l ist der erwartete lokale Stand (nil = Datei darf lokal nicht existieren).
func (e *Engine) download(ctx context.Context, key string, l *localEntry, r *remoteNode, st *Stats) error {
	target := osPathFor(e.cfg.LocalPath, key)
	if l != nil {
		target = l.OSPath
	}
	dir := filepath.Dir(target)
	relDir, err := e.guard(filepath.Join(dir, "x"))
	if err != nil {
		return errDefer
	}
	relDir = filepath.Dir(relDir)
	if fi, err := e.fsys.Lstat(relDir); err != nil || !fi.IsDir() {
		return errDefer
	}
	var rnd [8]byte
	_, _ = rand.Read(rnd[:])
	tmpName := ".polder-sync-" + hex.EncodeToString(rnd[:]) + ".tmp"
	tmp := filepath.Join(dir, tmpName)
	relTmp := filepath.Join(relDir, tmpName)
	f, err := e.fsys.OpenFile(relTmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	ok, closed := false, false
	defer func() {
		if !ok {
			if !closed {
				f.Close()
			}
			_ = e.fsys.Remove(relTmp)
		}
	}()
	e.setCurrent(key)
	h := sha256.New()
	n, err := e.deps.API.DownloadContent(ctx, r.ID, r.VersionID, io.MultiWriter(f, h), e.deps.Down)
	if api.IsNotFound(err) {
		e.remoteRefresh = true
		return errDefer
	}
	if err != nil {
		return err
	}
	sum := hex.EncodeToString(h.Sum(nil))
	if r.SHA256 != "" && sum != r.SHA256 {
		e.remoteRefresh = true
		return errDefer
	}
	if err := f.Sync(); err != nil {
		return err
	}
	// Rechte, Zeit und Besitzer über die geöffnete Datei setzen: der Pfad der Temp-Datei liegt in
	// einem Ordner des Benutzers und könnte inzwischen auf etwas anderes zeigen.
	mode := os.FileMode(0o644)
	if l != nil {
		if fi, err := e.fsys.Lstat(filepath.Join(relDir, filepath.Base(target))); err == nil && fi.Mode().IsRegular() {
			mode = fi.Mode().Perm()
		}
	}
	_ = f.Chmod(mode)
	mt := r.ModifiedAt
	if mt.IsZero() {
		mt = e.deps.Now()
	}
	_ = platform.SetFileTimes(f, mt)
	_ = e.owner.ApplyFile(f)
	closed = true
	if err := f.Close(); err != nil {
		return err
	}

	// Hat sich lokal inzwischen etwas geändert, nicht überschreiben.
	cur, err := statLocal(key, target)
	if err != nil {
		return err
	}
	if (l == nil) != (cur == nil) || (l != nil && cur != nil && (cur.Kind != l.Kind || cur.Size != l.Size || cur.MTime != l.MTime)) {
		return errDefer
	}
	// Ohne erwarteten lokalen Stand darf das Umbenennen nichts ersetzen: eine Datei, die seit der Prüfung eben
	// unter diesem Namen entstanden ist, bliebe sonst nicht erhalten.
	mv := e.rename
	if l == nil {
		mv = e.renameNew
	}
	if err := mv(tmp, target); err != nil {
		return errDefer // Windows: Ziel gerade geöffnet; Ziel inzwischen vorhanden
	}
	ok = true
	after, _ := statLocal(key, target)
	if after == nil {
		return errDefer
	}
	st.Downloaded++
	e.deps.Logger.Info("Sync: heruntergeladen", "paar", e.cfg.ID, "pfad", key, "bytes", n)
	e.hashes[key] = hashEntry{Size: after.Size, MTime: after.MTime, SHA: sum}
	_ = e.db.putHash(key, e.hashes[key])
	if e.local != nil {
		e.local.Entries[key] = after
	}
	b := &baseEntry{Path: key, Kind: "file", NodeID: r.ID, VersionID: r.VersionID, SHA256: sum, Size: after.Size, MTime: after.MTime}
	e.base[key] = b
	return e.db.putBase(b)
}

// conflict: Fernstand gewinnt am Originalnamen, die lokale Fassung wird umbenannt in
// „Name (Konflikt <Gerät> <Datum>).ext“ und hochgeladen.
func (e *Engine) conflict(ctx context.Context, d *decision, xs *execState, st *Stats) error {
	l, r := d.l, d.r
	if l.Kind == "file" {
		cur, err := statLocal(d.key, l.OSPath)
		if err != nil {
			return err
		}
		if cur == nil || cur.Size != l.Size || cur.MTime != l.MTime {
			return errDefer
		}
		if e.deps.Now().Sub(time.Unix(0, cur.MTime)) < e.deps.MinAge {
			return errDefer
		}
	}
	dir := filepath.Dir(l.OSPath)
	name := ConflictName(filepath.Base(l.OSPath), e.cfg.DeviceName, e.deps.Now())
	conflictOS := filepath.Join(dir, name)
	for i := 2; ; i++ {
		rel, err := e.guard(conflictOS)
		if err != nil {
			return errDefer
		}
		if _, err := e.fsys.Lstat(rel); os.IsNotExist(err) {
			break
		}
		name = ConflictName(filepath.Base(l.OSPath), fmt.Sprintf("%s %d", e.cfg.DeviceName, i), e.deps.Now())
		conflictOS = filepath.Join(dir, name)
	}
	if err := e.renameNew(l.OSPath, conflictOS); err != nil {
		return errDefer
	}
	st.Conflicts++
	e.deps.Logger.Warn("Sync: Konflikt – lokale Fassung umbenannt", "paar", e.cfg.ID, "pfad", d.key, "kopie", name)
	conflictKey := normKey(filepath.Join(filepath.FromSlash(parentKey(d.key)), name))
	if parentKey(d.key) == "" {
		conflictKey = normKey(name)
	}
	if e.local != nil {
		delete(e.local.Entries, d.key)
	}
	delete(e.base, d.key)
	_ = e.db.deleteBaseTree(d.key)
	// Fernstand an den Originalnamen
	if r.Kind == "folder" {
		if err := e.mkdirLocal(ctx, &decision{key: d.key, r: r}, xs, st); err != nil && !errors.Is(err, errDefer) {
			return err
		}
	} else if err := e.download(ctx, d.key, nil, r, st); err != nil && !errors.Is(err, errDefer) {
		return err
	}
	// Konfliktkopie hochladen (Ordner folgen im nächsten Durchlauf als neue Einträge)
	if l.Kind == "file" {
		cl, err := statLocal(conflictKey, conflictOS)
		if err == nil && cl != nil {
			if e.local != nil {
				e.local.Entries[conflictKey] = cl
			}
			// mtime ist alt genug (geprüft), daher sofort möglich
			if err := e.upload(ctx, conflictKey, cl, nil, true, xs, st); err != nil && !errors.Is(err, errDefer) {
				return err
			}
		}
	}
	return nil
}

// mimeOf liefert den MIME-Typ zur Dateiendung – nur „typ/untertyp“. mime.TypeByExtension hängt bei
// Texttypen Parameter an („text/plain; charset=utf-8“); der Server lehnt solche Angaben mit
// 422 ab (Muster ^[a-z0-9.+-]+/[a-z0-9.+-]+$), die Datei würde nie hochgeladen.
func mimeOf(name string) string {
	t := mime.TypeByExtension(strings.ToLower(filepath.Ext(name)))
	if t == "" {
		return ""
	}
	mt, _, err := mime.ParseMediaType(t)
	if err != nil || !mimeRe.MatchString(mt) || len(mt) > 100 {
		return ""
	}
	return mt
}

var mimeRe = regexp.MustCompile(`(?i)^[a-z0-9.+-]+/[a-z0-9.+-]+$`)

// ConflictName bildet „Name (Konflikt <Gerät> <YYYY-MM-DD HH-MM>).ext“.
func ConflictName(name, device string, t time.Time) string {
	device = strings.Map(func(r rune) rune {
		if strings.ContainsRune(`/\:*?"<>|`, r) || r < 0x20 {
			return '-'
		}
		return r
	}, strings.TrimSpace(device))
	if device == "" {
		device = "Gerät"
	}
	ext := filepath.Ext(name)
	stem := strings.TrimSuffix(name, ext)
	if stem == "" { // „.bashrc“
		stem, ext = name, ""
	}
	return fmt.Sprintf("%s (Konflikt %s %s)%s", stem, device, t.Local().Format("2006-01-02 15-04"), ext)
}
