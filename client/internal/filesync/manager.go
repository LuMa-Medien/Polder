package filesync

import (
	"context"
	"errors"
	"log/slog"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
)

// watcher liefert ein Signal bei lokalen Änderungen.
type watcher interface {
	Events() <-chan struct{}
	Close()
}

// Zeiten des Abgleichs.
var (
	PollInterval     = 30 * time.Second // Fernänderungen abfragen
	FullScanInterval = 10 * time.Minute // lokaler Vollscan (Konzept 5.9)
	DeferredRetry    = 10 * time.Second // Datei in Bearbeitung → erneut
	Debounce         = 2 * time.Second  // Ereignisse sammeln
)

// PairStatus ist der Zustand eines Sync-Paars (lokale Schnittstelle, Heartbeat).
type PairStatus struct {
	ID             string     `json:"id"`
	LocalPath      string     `json:"localPath"`
	RemoteFolderID string     `json:"remoteFolderId"`
	State          string     `json:"state"` // starting | idle | syncing | paused | error
	LastSyncAt     *time.Time `json:"lastSyncAt"`
	LastError      string     `json:"lastError,omitempty"`
	CurrentFile    string     `json:"currentFile,omitempty"`
	Tracked        int        `json:"trackedItems"`
	Pending        int        `json:"pending"`
	Conflicts      int        `json:"conflicts"` // seit Start des Agents
	LastStats      *Stats     `json:"lastStats,omitempty"`
}

// Manager verwaltet die Sync-Paare laut settings.syncFolders.
type Manager struct {
	API        *api.Client
	DataDir    string
	DeviceName string
	Logger     *slog.Logger
	Up, Down   *ratelimit.Limiter
	// Protected: Verzeichnisse des Agents (dürfen weder Sync-Ordner sein noch in einem liegen).
	Protected []string

	mu    sync.Mutex
	pairs map[string]*pairRunner
	ctx   context.Context
}

type pairRunner struct {
	cfg    api.SyncFolder
	engine *Engine
	cancel context.CancelFunc
	done   chan struct{}
	now    chan struct{}

	mu     sync.Mutex
	status PairStatus
}

// Options für NewManager.
type Options struct {
	API        *api.Client
	DataDir    string
	DeviceName string
	Logger     *slog.Logger
	Up, Down   *ratelimit.Limiter
	Protected  []string
}

// NewManager erzeugt einen Manager; ctx beendet alle Paare.
func NewManager(ctx context.Context, m Options) *Manager {
	mm := &Manager{API: m.API, DataDir: m.DataDir, DeviceName: m.DeviceName, Logger: m.Logger, Up: m.Up, Down: m.Down,
		Protected: m.Protected, pairs: map[string]*pairRunner{}, ctx: ctx}
	if mm.Logger == nil {
		mm.Logger = slog.Default()
	}
	if mm.Up == nil {
		mm.Up = ratelimit.New(0)
	}
	if mm.Down == nil {
		mm.Down = ratelimit.New(0)
	}
	return mm
}

var safeID = regexp.MustCompile(`[^A-Za-z0-9_-]`)

// DBPath liefert die Zustandsdatei eines Paars.
func DBPath(dataDir, id string) string {
	return filepath.Join(dataDir, "sync", safeID.ReplaceAllString(id, "_")+".db")
}

// Apply gleicht die laufenden Paare mit den Einstellungen ab.
func (m *Manager) Apply(folders []api.SyncFolder, upKBps, downKBps int) {
	m.Up.SetKBps(upKBps)
	m.Down.SetKBps(downKBps)
	m.mu.Lock()
	defer m.mu.Unlock()
	want := map[string]api.SyncFolder{}
	for _, f := range folders {
		if f.ID == "" || f.LocalPath == "" {
			continue
		}
		want[f.ID] = f
	}
	for id, p := range m.pairs {
		w, ok := want[id]
		if ok && w.LocalPath == p.cfg.LocalPath && w.RemoteFolderID == p.cfg.RemoteFolderID {
			p.mu.Lock()
			p.cfg.Paused = w.Paused
			p.mu.Unlock()
			if !w.Paused {
				p.trigger()
			}
			continue
		}
		p.stop()
		delete(m.pairs, id)
		if !ok {
			// Paar entfernt: Zustand verwerfen (ein späteres Paar beginnt neu)
			_ = os.Remove(DBPath(m.DataDir, id))
			_ = os.Remove(DBPath(m.DataDir, id) + "-wal")
			_ = os.Remove(DBPath(m.DataDir, id) + "-shm")
			m.Logger.Info("Sync-Paar entfernt", "paar", id)
		}
	}
	for id, f := range want {
		if _, ok := m.pairs[id]; ok {
			continue
		}
		m.start(f)
	}
}

func (m *Manager) start(f api.SyncFolder) {
	p := &pairRunner{cfg: f, done: make(chan struct{}), now: make(chan struct{}, 1),
		status: PairStatus{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID, State: "starting"}}
	ctx, cancel := context.WithCancel(m.ctx)
	p.cancel = cancel
	m.pairs[f.ID] = p
	if err := CheckLocalPath(f.LocalPath, m.protected()...); err != nil {
		p.status.State, p.status.LastError = "error", err.Error()
		close(p.done)
		m.Logger.Error("Sync-Paar abgelehnt", "paar", f.ID, "lokal", f.LocalPath, "err", err)
		return
	}
	eng, err := Open(Config{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID,
		DBPath: DBPath(m.DataDir, f.ID), DeviceName: m.DeviceName, Protected: m.protected()},
		Deps{API: m.API, Up: m.Up, Down: m.Down, Logger: m.Logger})
	if err != nil {
		p.status.State, p.status.LastError = "error", err.Error()
		close(p.done)
		m.Logger.Error("Sync-Paar nicht startbar", "paar", f.ID, "err", err)
		return
	}
	p.engine = eng
	m.Logger.Info("Sync-Paar aktiv", "paar", f.ID, "lokal", f.LocalPath, "fern", f.RemoteFolderID)
	go p.loop(ctx, m.Logger)
}

// protected: Verzeichnisse des Agents (mindestens das Datenverzeichnis).
func (m *Manager) protected() []string {
	return append([]string{m.DataDir}, m.Protected...)
}

func (p *pairRunner) trigger() {
	select {
	case p.now <- struct{}{}:
	default:
	}
}

func (p *pairRunner) stop() {
	p.cancel()
	<-p.done
	if p.engine != nil {
		_ = p.engine.Close()
	}
}

func (p *pairRunner) setStatus(fn func(*PairStatus)) {
	p.mu.Lock()
	fn(&p.status)
	p.mu.Unlock()
}

func (p *pairRunner) loop(ctx context.Context, log *slog.Logger) {
	defer close(p.done)
	var events <-chan struct{}
	if w, err := newWatcher(p.cfg.LocalPath, log); err == nil && w != nil {
		defer w.Close()
		events = w.Events()
	} else if err != nil {
		log.Warn("Dateisystem-Ereignisse nicht verfügbar – nur Vollscan", "paar", p.cfg.ID, "err", err)
	}
	fullEvery := FullScanInterval
	if events == nil {
		fullEvery = time.Duration(platformFullScanSeconds()) * time.Second
	}
	var lastFull time.Time
	delay := time.Duration(0)
	errDelay := 30 * time.Second
	full := true
	for {
		timer := time.NewTimer(delay)
		select {
		case <-ctx.Done():
			timer.Stop()
			return
		case <-p.now:
			full = true
		case <-events:
			// weitere Ereignisse kurz sammeln
			deb := time.NewTimer(Debounce)
		collect:
			for {
				select {
				case <-events:
				case <-deb.C:
					break collect
				case <-ctx.Done():
					deb.Stop()
					timer.Stop()
					return
				}
			}
			p.engine.MarkLocalDirty()
		case <-timer.C:
		}
		timer.Stop()

		p.mu.Lock()
		paused := p.cfg.Paused
		p.mu.Unlock()
		if paused {
			p.setStatus(func(s *PairStatus) { s.State = "paused"; s.CurrentFile = "" })
			delay = PollInterval
			continue
		}
		if time.Since(lastFull) >= fullEvery {
			full = true
		}
		p.setStatus(func(s *PairStatus) { s.State = "syncing" })
		stats, err := p.engine.Pass(ctx, full)
		if ctx.Err() != nil {
			return
		}
		now := time.Now().UTC()
		if err == nil && full {
			lastFull = now
		}
		full = false
		p.setStatus(func(s *PairStatus) {
			s.CurrentFile = ""
			s.Tracked = p.engine.TrackedCount()
			s.Pending = stats.Deferred
			s.Conflicts += stats.Conflicts
			st := stats
			s.LastStats = &st
			if err != nil {
				s.State, s.LastError = "error", err.Error()
				return
			}
			s.State, s.LastError, s.LastSyncAt = "idle", "", &now
		})
		switch {
		case err != nil:
			lvl := slog.LevelWarn
			if errors.Is(err, ErrLocalMissing) || errors.Is(err, ErrRemoteMissing) {
				lvl = slog.LevelError
			}
			log.Log(ctx, lvl, "Sync fehlgeschlagen", "paar", p.cfg.ID, "err", err)
			delay = errDelay
			errDelay = min(errDelay*2, 10*time.Minute)
			full = true
		case stats.Deferred > 0:
			delay, errDelay = DeferredRetry, 30*time.Second
		default:
			delay, errDelay = PollInterval, 30*time.Second
		}
		if stats.Changed() {
			log.Info("Sync abgeschlossen", "paar", p.cfg.ID, "hoch", stats.Uploaded, "runter", stats.Downloaded,
				"geloescht_fern", stats.DeletedRemote, "papierkorb_lokal", stats.TrashedLocal, "konflikte", stats.Conflicts)
		}
	}
}

// SetAPI tauscht den API-Client (neues Token); laufende Paare werden beendet und beim
// nächsten Apply mit dem neuen Client gestartet.
func (m *Manager) SetAPI(c *api.Client) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for id, p := range m.pairs {
		p.stop()
		delete(m.pairs, id)
	}
	m.API = c
}

// SyncNow stößt einen sofortigen Abgleich aller Paare an (mit Vollscan).
func (m *Manager) SyncNow() {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, p := range m.pairs {
		p.trigger()
	}
}

// Status liefert den Zustand aller Paare.
func (m *Manager) Status() []PairStatus {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := make([]PairStatus, 0, len(m.pairs))
	for _, p := range m.pairs {
		p.mu.Lock()
		s := p.status
		p.mu.Unlock()
		if p.engine != nil && s.State == "syncing" {
			s.CurrentFile = p.engine.Current()
		}
		out = append(out, s)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].LocalPath < out[j].LocalPath })
	return out
}

// Busy meldet, ob gerade übertragen wird (für den Heartbeat-Zustand „syncing“).
func (m *Manager) Busy() (bool, string) {
	for _, s := range m.Status() {
		if s.State == "syncing" && s.CurrentFile != "" {
			return true, s.CurrentFile
		}
	}
	return false, ""
}

// Stop beendet alle Paare.
func (m *Manager) Stop() {
	m.mu.Lock()
	defer m.mu.Unlock()
	for id, p := range m.pairs {
		p.stop()
		delete(m.pairs, id)
	}
}

// RunOnce gleicht alle Paare einmal ab (Kommandozeile ohne laufenden Dienst).
func RunOnce(ctx context.Context, m *Manager, folders []api.SyncFolder) ([]PairStatus, error) {
	var out []PairStatus
	var firstErr error
	for _, f := range folders {
		st := PairStatus{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID}
		if f.Paused {
			st.State = "paused"
			out = append(out, st)
			continue
		}
		if err := CheckLocalPath(f.LocalPath, m.protected()...); err != nil {
			st.State, st.LastError = "error", err.Error()
			out = append(out, st)
			firstErr = errors.Join(firstErr, err)
			continue
		}
		eng, err := Open(Config{ID: f.ID, LocalPath: f.LocalPath, RemoteFolderID: f.RemoteFolderID,
			DBPath: DBPath(m.DataDir, f.ID), DeviceName: m.DeviceName, Protected: m.protected()},
			Deps{API: m.API, Up: m.Up, Down: m.Down, Logger: m.Logger})
		if err != nil {
			st.State, st.LastError = "error", err.Error()
			out = append(out, st)
			firstErr = errors.Join(firstErr, err)
			continue
		}
		stats, err := eng.Pass(ctx, true)
		st.Tracked = eng.TrackedCount()
		_ = eng.Close()
		st.LastStats = &stats
		st.Pending = stats.Deferred
		st.Conflicts = stats.Conflicts
		if err != nil {
			st.State, st.LastError = "error", err.Error()
			firstErr = errors.Join(firstErr, err)
		} else {
			now := time.Now().UTC()
			st.State, st.LastSyncAt = "idle", &now
		}
		out = append(out, st)
	}
	return out, firstErr
}
