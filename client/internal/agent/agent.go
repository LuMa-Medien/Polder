// Package agent ist der Dienst: Heartbeat, Einstellungen, Befehle, Zeitplan, Backups,
// Datei-Sync und Wiederherstellungen (Konzept 5.6). Offline-tolerant: Ist der Server nicht
// erreichbar, versucht der Agent es weiter und stürzt nicht ab.
package agent

import (
	"context"
	"crypto/subtle"
	"errors"
	"fmt"
	"log/slog"
	"net/url"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/backup"
	"github.com/LuMa-Medien/polder/client/internal/browse"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/databases"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/metrics"
	"github.com/LuMa-Medien/polder/client/internal/pairing"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/proxyjobs"
	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
	"github.com/LuMa-Medien/polder/client/internal/serverops"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

// staleAccept: so oft nacheinander muss der Server eine ältere settingsVersion liefern, bis sie gilt.
const staleAccept = 3

// Fehler der Agent-Aktionen.
var (
	ErrNotPaired     = errors.New("device is not paired")
	ErrBackupRunning = errors.New("a backup is already running")
	ErrOffline       = errors.New("Polder server not reachable")
	// ErrBackupModuleOff: Der Server hat das Modul „Backups“ abgeschaltet (Verwaltung → Module). Bestehende
	// Sicherungen und Einstellungen bleiben unverändert; geplante und manuelle Sicherungen pausieren.
	ErrBackupModuleOff = errors.New("the \"Backups\" module is not enabled on the server - nothing is backed up")
	// ErrDriveModuleOff: Das Modul „Drive“ ist abgeschaltet – keine Sync-Ordner, kein Datei-Sync.
	ErrDriveModuleOff = errors.New("the \"Drive\" module is not enabled on the server - no file sync")
	// ErrServerKind: Polder führt das Gerät als Server. Umstellen auf PC nur durch erneutes Koppeln (Freigabe
	// im Web mit dem Backup-Passwort) – ein PC darf die Backups anderer PCs lesen, das darf das Agent-Token
	// allein nicht freischalten.
	ErrServerKind = errors.New("Polder treats this device as a server - to use sync folders, pair it again as a PC: " +
		"polder-agent pair --force --kind desktop (device, settings and backups are kept)")
)

// AwaitingConfirmationMessage steht im Zustand, solange die Backup-Einstellungen im Web nicht bestätigt sind.
const AwaitingConfirmationMessage = "Waiting for the settings to be confirmed in the web app - the first backup starts afterwards"

// Agent ist der laufende Dienst.
type Agent struct {
	Store *config.Store
	Dirs  platform.Dirs
	Log   *slog.Logger
	// OnAC meldet den Netzteil-Status (Standard platform.OnACPower).
	OnAC func() bool
	// Zeiten (Tests verkürzen sie).
	HeartbeatIdle time.Duration // 20 s, solange der Server keinen Takt vorgibt (nextHeartbeatSeconds)
	HeartbeatBusy time.Duration // 10 s während Backup/Sync/Wiederherstellung (höchstens)
	TokenPoll     time.Duration // 5 s: auf Kopplung warten
	// BrowseOptions überschreibt die Geräte-Beschreibung für die Ordnerauswahl (Tests).
	BrowseOptions func() browse.Options
	// DisableSync schaltet den Datei-Sync ab (Tests).
	DisableSync bool
	// ResticEnv wird an restic weitergegeben (Tests).
	ResticEnv []string
	// Metrics sammelt die Messwerte fürs Dashboard (nil = keine); MetricsEvery: höchstens so oft
	// im Heartbeat mitsenden (Vertrag: höchstens alle 20 s).
	Metrics      *metrics.Sampler
	MetricsEvery time.Duration
	// Ops sammelt die Betriebsdaten eines Linux-Servers (Dienste, Webserver, Datenbanken, TLS, Updates; nil = keine).
	Ops *serverops.Collector
	// DBScan überschreibt das Erkennen der Datenbanken (Tests; nil = Linux: databases-Paket, sonst keins).
	DBScan func(ctx context.Context, ac *api.AgentConfig) (*api.DbInventory, error)
	// LoadGuard baut den Lastschutz (nil = für dieses System, siehe load.go; Tests: Ergebnis nil = ohne).
	LoadGuard func(config.Limits) *loadguard.Guard

	mu sync.Mutex
	// fetchMu: höchstens ein FetchConfig gleichzeitig (Antworten werden in Abrufreihenfolge übernommen)
	fetchMu    sync.Mutex
	cfg        *config.Config
	token      string
	revoked    bool
	client     *api.Client
	agentCfg   *api.AgentConfig
	cfgVersion int
	// staleVersion/staleHits: zuletzt verworfene ältere settingsVersion und wie oft nacheinander (siehe FetchConfig)
	staleVersion  int
	staleHits     int
	secretVersion int
	// modules: aktive Module laut Server (GET /agent/config, Heartbeat); nil = unbekannt/älterer Server = alle
	modules       []string
	online        bool
	lastContact   *time.Time
	lastError     string
	resticBin     string
	resticVersion string
	resticErr     string

	backupRunning  bool
	backupManual   bool
	backupCancel   context.CancelFunc
	backupProgress *api.Progress
	backupStarted  *time.Time
	backupTrigger  chan bool
	doneCmds       map[string]bool
	pendingAcks    []string
	// nextHeartbeat: vom Server gewünschter Takt in Sekunden (0 = keiner)
	nextHeartbeat int
	// lastMetrics: Zeitpunkt der letzten mitgesendeten Messwerte
	lastMetrics time.Time
	// Ordnerauswahl: laufende und erledigte Anfragen (doppelt gelieferte nur einmal), Parallelität
	browseRunning map[string]bool
	browseDone    map[string]time.Time
	browseSlots   chan struct{}
	browseStarts  []time.Time // Beginn der Anfragen der letzten Minute (Ratenbegrenzung)

	// Datenbanken: Bestand beim Start einmal melden; höchstens ein Einlesen gleichzeitig
	dbReported bool
	dbScanning bool
	// ignoredSync: Paare des Servers ohne lokale Freigabe (ID → Pfad), je Paar einmal protokolliert
	ignoredSync map[string]string

	syncMgr  *filesync.Manager
	restores *restore.Manager
	// proxy erzeugt 360°-Abspielversionen (nur PCs, siehe proxyjobs.go)
	proxy    *proxyjobs.Runner
	pair     pairing.Session
	sched    *scheduler.Store
	decision scheduler.Decision
	// deferral: seit wann ein fälliges, geplantes Backup wegen hoher Last wartet
	deferral loadguard.Deferral
	wake     chan struct{}
	up, down *ratelimit.Limiter
	runCtx   context.Context
	// startedAt: Start des Agents; conn: fehlgeschlagene Verbindungsversuche zur Cloud (connstats.go)
	startedAt time.Time
	conn      connStats
}

// New erzeugt einen Agent.
func New(store *config.Store, log *slog.Logger) *Agent {
	a := &Agent{
		Store: store, Dirs: store.Dirs, Log: log, OnAC: platform.OnACPower,
		HeartbeatIdle: 20 * time.Second, HeartbeatBusy: 10 * time.Second, TokenPoll: 5 * time.Second,
		backupTrigger: make(chan bool, 1), doneCmds: map[string]bool{}, wake: make(chan struct{}, 1),
		browseRunning: map[string]bool{}, browseDone: map[string]time.Time{}, browseSlots: make(chan struct{}, maxBrowse),
		sched: scheduler.NewStore(store.Dirs.Data), up: ratelimit.New(0), down: ratelimit.New(0),
		restores: restore.NewManager(), Metrics: metrics.New(), MetricsEvery: 20 * time.Second, startedAt: time.Now().UTC().Truncate(time.Second),
	}
	a.restores.OnChange = a.wakeUp
	a.Ops = serverops.New(log, databases.OSExec{})
	// Betriebsdaten nur für Server und nur mit dem Modul Dashboard
	a.Ops.Enabled = func() bool { return a.isServer() && a.ModuleEnabled(api.ModDashboard) && a.opsAllowed() }
	a.Ops.Detector = a.opsDetector
	a.Ops.Filesystems = a.Metrics.LastFilesystems
	a.proxy = a.newProxyRunner()
	return a
}

// isServer: Betriebsdaten nur für Geräte der Art „server“ (lokal festgelegt, siehe DeviceKind).
func (a *Agent) isServer() bool {
	return a.DeviceKind() == config.KindServer
}

// opsDetector: Datenbank-Erkennung mit den im Web hinterlegten Zugangsdaten (wie bei den Dumps).
func (a *Agent) opsDetector() *databases.Detector {
	ac := a.AgentConfig()
	if ac == nil {
		return nil
	}
	r := &backup.Runner{Dirs: a.Dirs}
	return r.DatabaseBackup(ac).Detector
}

// LoadCredentials liest Konfiguration und Token.
func (a *Agent) LoadCredentials() error {
	c, err := a.Store.EnsureSaved()
	if err != nil {
		return err
	}
	tok, err := a.Store.Token()
	if err != nil {
		return err
	}
	if tok != "" && c.DeviceKind == "" {
		// Bestandsinstallation: Geräteart einmalig lokal festlegen (im Zweifel „server“, siehe DeriveKind)
		hasSync := filesync.HasState(a.Dirs.Data)
		kind := config.DeriveKind(platformGOOS(), c, hasSync)
		if c2, err := a.Store.Update(func(c *config.Config) error {
			if c.DeviceKind == "" {
				c.DeviceKind = kind
			}
			return nil
		}); err == nil {
			c = c2
			if kind == config.KindDesktop && hasSync && config.DeriveKind(platformGOOS(), c, false) != kind {
				a.Log.Warn("Geräteart lokal auf „desktop“ festgelegt, weil auf diesem Gerät schon Sync-Ordner liefen "+
					"(ohne Desktop-Oberfläche) – ist es ein Server, umstellen mit: polder-agent kind server", "art", c.DeviceKind)
			} else {
				a.Log.Info("Geräteart lokal festgelegt", "art", c.DeviceKind)
			}
		}
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	if tok != a.token || a.cfg == nil || c.ServerURL != a.cfg.ServerURL || c.DeviceKind != a.cfg.DeviceKind || c.DeviceID != a.cfg.DeviceID {
		a.revoked = false
		a.agentCfg = nil
		a.cfgVersion = 0 // anderes Gerät bzw. anderer Server: Versionen beginnen neu
	}
	a.cfg, a.token = c, tok
	a.client = api.New(c.ServerURL, tok)
	return nil
}

// Client liefert den API-Client (nil, wenn nicht gekoppelt).
func (a *Agent) Client() *api.Client {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.token == "" {
		return nil
	}
	return a.client
}

// Paired meldet, ob ein Token vorhanden ist.
func (a *Agent) Paired() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.token != "" && !a.revoked
}

func (a *Agent) wakeUp() {
	select {
	case a.wake <- struct{}{}:
	default:
	}
}

// FetchConfig lädt /agent/config und übernimmt die Einstellungen. Abrufe laufen nacheinander; eine Antwort
// mit älterer settingsVersion als die zuletzt übernommene (überholter Abruf) wird verworfen – sie könnte
// sonst z. B. ein gerade bestätigtes Sync-Paar als „beim Server entfernt“ erscheinen lassen. Dann liefert
// FetchConfig den zuletzt übernommenen Stand.
func (a *Agent) FetchConfig(ctx context.Context) (*api.AgentConfig, error) {
	a.fetchMu.Lock()
	defer a.fetchMu.Unlock()
	c := a.Client()
	if c == nil {
		return nil, ErrNotPaired
	}
	ac, err := c.AgentConfig(ctx)
	a.noteContact(err)
	if err != nil {
		a.devicesOff(err)
		return nil, err
	}
	a.mu.Lock()
	if a.agentCfg != nil && ac.SettingsVersion < a.cfgVersion {
		if ac.SettingsVersion != a.staleVersion {
			a.staleVersion, a.staleHits = ac.SettingsVersion, 0
		}
		a.staleHits++
		// Liefert der Server dieselbe ältere Version mehrmals nacheinander, gilt sie (z. B. Datenbank des
		// Servers zurückgespielt) – sonst bliebe der Agent für immer beim alten Stand.
		if a.staleHits < staleAccept {
			cur := *a.agentCfg
			a.mu.Unlock()
			a.Log.Warn("Veraltete Einstellungen vom Server verworfen", "settingsVersion", ac.SettingsVersion, "aktuell", cur.SettingsVersion)
			return &cur, nil
		}
		a.Log.Warn("Einstellungsversion beim Server zurückgesetzt – übernommen", "settingsVersion", ac.SettingsVersion)
	}
	a.staleVersion, a.staleHits = 0, 0
	a.agentCfg = ac
	a.cfgVersion = ac.SettingsVersion
	a.secretVersion = ac.SecretVersion
	if !api.SameModules(a.modules, ac.Modules) {
		a.Log.Info("Module des Servers", "aktiv", ac.Modules, "alle", ac.Modules == nil)
	}
	a.modules = ac.Modules
	nameChanged := ac.Device.Name != "" && a.cfg != nil && ac.Device.Name != a.cfg.DeviceName
	a.mu.Unlock()
	if nameChanged {
		if c2, err := a.Store.Update(func(c *config.Config) error { c.DeviceName = ac.Device.Name; return nil }); err == nil {
			a.mu.Lock()
			a.cfg = c2
			a.mu.Unlock()
		}
	}
	s := ac.Settings.Normalized()
	a.up.SetKBps(s.UploadLimitKBps)
	a.down.SetKBps(s.DownloadLimitKBps)
	// Nur lokal freigegebene Paare (Server: keine) – siehe ApprovedSyncFolders
	folders := a.ApprovedSyncFolders(s.SyncFolders)
	if !ac.ModuleEnabled(api.ModDrive) {
		folders = nil // Modul Drive abgeschaltet: kein Datei-Sync (die Paare bleiben beim Server gespeichert)
	}
	if sm := a.syncManager(); sm != nil {
		sm.Apply(folders, s.UploadLimitKBps, s.DownloadLimitKBps)
	}
	a.proxy.Wake() // settings.proxyJobs kann sich geändert haben
	return ac, nil
}

func (a *Agent) noteContact(err error) {
	a.conn.record(err, time.Now())
	a.mu.Lock()
	defer a.mu.Unlock()
	switch {
	case err == nil:
		now := time.Now().UTC()
		a.online, a.lastContact, a.lastError = true, &now, ""
	case api.IsModuleDisabled(err):
		// Der Server antwortet, nur dieser Bereich ist dort abgeschaltet: Verbindung ist in Ordnung
		now := time.Now().UTC()
		a.online, a.lastContact = true, &now
	case api.IsUnauthorized(err):
		a.online, a.revoked = true, true
		a.lastError = "Device was removed in Polder or the token is invalid - please pair again (polder-agent pair)"
	case api.IsTemporary(err):
		a.online, a.lastError = false, "Polder server not reachable: "+err.Error()
	default:
		a.lastError = err.Error()
	}
}

// AgentConfig liefert die zuletzt geladene Konfiguration (Kopie, ggf. nil).
func (a *Agent) AgentConfig() *api.AgentConfig {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.agentCfg == nil {
		return nil
	}
	cp := *a.agentCfg
	return &cp
}

// devicesOff: Antwortet /agent/config bzw. /agent/heartbeat mit 404 module_disabled, hat der Server die Basis
// „Geräte“ abgeschaltet (weder Backups noch Dashboard aktiv): Der Agent pausiert alles und meldet sich weiter beim
// Server, bis er wieder eingeschaltet ist (der Heartbeat liefert dann die Module und löst das Neuladen aus).
func (a *Agent) devicesOff(err error) {
	if !api.IsModuleDisabled(err) {
		return
	}
	if a.setModules([]string{}) {
		a.Log.Warn("Der Server hat die Module für Geräte (Backups, Dashboard) abgeschaltet – der Agent pausiert")
		if sm := a.syncManager(); sm != nil {
			sm.Apply(nil, 0, 0)
		}
	}
	a.mu.Lock()
	a.lastError = "The Polder server has turned off the modules for devices (backups, dashboard) - the agent is pausing"
	a.mu.Unlock()
}

// ModuleEnabled: Ist das Modul laut Server aktiv? Ohne Angabe (älterer Server, noch keine Konfiguration) ja.
func (a *Agent) ModuleEnabled(name string) bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return api.ModuleEnabled(a.modules, name)
}

// metricsAllowed, opsAllowed: Rechte des Kontos laut Server (ohne Angabe alles erlaubt).
func (a *Agent) metricsAllowed() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.agentCfg.MetricsAllowed()
}

func (a *Agent) opsAllowed() bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.agentCfg.OpsAllowed()
}

// Modules liefert die wirksamen Module (immer gefüllt: ohne Angabe des Servers alle).
func (a *Agent) Modules() []string {
	a.mu.Lock()
	defer a.mu.Unlock()
	if a.modules == nil {
		return append([]string{}, api.AllModules...)
	}
	return append([]string{}, a.modules...)
}

// setModules übernimmt die Angabe des Servers; true, wenn sie sich geändert hat.
func (a *Agent) setModules(m []string) bool {
	a.mu.Lock()
	defer a.mu.Unlock()
	if api.SameModules(a.modules, m) {
		return false
	}
	a.modules = nil
	if m != nil {
		a.modules = append([]string{}, m...) // leere Liste bleibt leer (nicht nil): „nichts aktiv“
	}
	return true
}

// CheckRestic sucht restic und prüft die Version.
func (a *Agent) CheckRestic(ctx context.Context) (string, error) {
	a.mu.Lock()
	configured := ""
	if a.cfg != nil {
		configured = a.cfg.ResticPath
	}
	a.mu.Unlock()
	bin, err := restic.Find(configured, platform.ExecutableDir())
	ver := ""
	if err == nil {
		r := &restic.Runner{Bin: bin}
		var v restic.Version
		v, err = r.Version(ctx)
		ver = v.String()
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	a.resticBin, a.resticVersion = bin, ver
	if err != nil {
		a.resticErr = err.Error()
		return "", err
	}
	a.resticErr = ""
	return bin, nil
}

// ResticRunner baut einen restic-Aufruf mit Cache, Bandbreitengrenzen und begrenzten Kernen (load.go).
func (a *Agent) ResticRunner(bin string) *restic.Runner {
	l := a.limits()
	r := &restic.Runner{Bin: bin, CacheDir: a.Dirs.Data + string(osSep()) + "restic-cache", Logger: a.Log, ExtraEnv: a.ResticEnv,
		MaxProcs: l.ResticProcs(runtime.NumCPU())}
	if ac := a.AgentConfig(); ac != nil {
		s := ac.Settings.Normalized()
		r.LimitUploadKBps, r.LimitDownloadKBps = l.UploadKBps(s.UploadLimitKBps, a.isServer()), s.DownloadLimitKBps
	}
	return r
}

// RestoreService liefert den Dienst für Snapshots/ls/Wiederherstellung.
func (a *Agent) RestoreService(ctx context.Context) (*restore.Service, error) {
	c := a.Client()
	if c == nil {
		return nil, ErrNotPaired
	}
	bin, err := a.CheckRestic(ctx)
	if err != nil {
		return nil, err
	}
	a.mu.Lock()
	devID := a.cfg.DeviceID
	tok := a.token
	a.mu.Unlock()
	return &restore.Service{API: c, Restic: a.ResticRunner(bin), DeviceID: devID, Token: tok, OwnKind: a.DeviceKind()}, nil
}

// VerifyBackupPassword vergleicht in konstanter Zeit mit dem Backup-Passwort vom Server.
func (a *Agent) VerifyBackupPassword(ctx context.Context, pw string) (bool, error) {
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		if ac = a.AgentConfig(); ac == nil {
			return false, err
		}
	}
	if ac.ResticPassword == nil || *ac.ResticPassword == "" {
		return false, errors.New("backup password not set yet")
	}
	return subtle.ConstantTimeCompare([]byte(pw), []byte(*ac.ResticPassword)) == 1, nil
}

// ---------------------------------------------------------------------------------------
// Dienst
// ---------------------------------------------------------------------------------------

// Run läuft, bis ctx endet.
func (a *Agent) Run(ctx context.Context) error {
	if err := a.Dirs.Ensure(); err != nil {
		return err
	}
	if err := a.LoadCredentials(); err != nil {
		return err
	}
	a.mu.Lock()
	a.runCtx = ctx
	a.mu.Unlock()
	a.mu.Lock()
	devName := a.cfg.DeviceName
	a.mu.Unlock()
	if !a.DisableSync {
		m := filesync.NewManager(ctx, filesync.Options{API: a.Client(), DataDir: a.Dirs.Data,
			DeviceName: devName, Logger: a.Log, Up: a.up, Down: a.down, Protected: a.protectedDirs()})
		a.mu.Lock()
		a.syncMgr = m
		a.mu.Unlock()
	}
	if _, err := a.CheckRestic(ctx); err != nil {
		a.Log.Warn("restic nicht verfügbar – Backups nicht möglich", "err", err)
	}
	a.Log.Info("Polder Agent gestartet", "version", version.String(), "server", a.cfg.ServerURL, "gekoppelt", a.Paired())

	go a.backupWorker(ctx)
	go a.proxy.Run(ctx)
	if a.Metrics != nil {
		go a.Metrics.Run(ctx)
	}
	if a.Ops != nil {
		go a.Ops.Run(ctx)
	}
	defer func() {
		if sm := a.syncManager(); sm != nil {
			sm.Stop()
		}
		a.restores.CancelAll()
	}()

	for {
		delay := a.tick(ctx)
		t := time.NewTimer(delay)
		select {
		case <-ctx.Done():
			t.Stop()
			a.Log.Info("Polder Agent wird beendet")
			a.CancelBackup()
			return nil
		case <-a.wake:
		case <-t.C:
		}
		t.Stop()
	}
}

// tick: Kopplung prüfen, Konfiguration/Heartbeat, Zeitplan. Liefert die Wartezeit.
func (a *Agent) tick(ctx context.Context) time.Duration {
	// Token kann sich ändern (polder-agent pair in einem anderen Prozess)
	prevTok := a.currentToken()
	if err := a.LoadCredentials(); err != nil {
		a.Log.Error("Konfiguration nicht lesbar", "err", err)
		return a.TokenPoll
	}
	if sm := a.syncManager(); a.currentToken() != prevTok && sm != nil {
		sm.SetAPI(a.Client())
	}
	if !a.Paired() {
		if sm := a.syncManager(); sm != nil && len(sm.Status()) > 0 {
			sm.Apply(nil, 0, 0)
		}
		return a.TokenPoll
	}
	if a.AgentConfig() == nil {
		if _, err := a.FetchConfig(ctx); err != nil {
			a.Log.Warn("Konfiguration vom Server nicht ladbar", "err", err)
			return a.retryDelay()
		}
	}
	a.heartbeat(ctx)
	a.mu.Lock()
	startScan := !a.dbReported
	a.dbReported = true
	a.mu.Unlock()
	if startScan {
		a.ScanDatabases(ctx) // Bestand beim Start melden (im Hintergrund)
	}
	a.checkSchedule()
	return a.heartbeatDelay(a.busy())
}

// heartbeatDelay: Takt laut Server (1…300 s, sonst HeartbeatIdle); während Backup/Sync/
// Wiederherstellung höchstens HeartbeatBusy (Fortschritt, schnelle Reaktion auf „cancel“).
func (a *Agent) heartbeatDelay(busy bool) time.Duration {
	a.mu.Lock()
	secs := a.nextHeartbeat
	a.mu.Unlock()
	d := a.HeartbeatIdle
	if secs > 0 {
		d = time.Duration(min(max(secs, 1), 300)) * time.Second
	}
	if busy && a.HeartbeatBusy < d {
		d = a.HeartbeatBusy
	}
	return d
}

func (a *Agent) retryDelay() time.Duration {
	if a.HeartbeatIdle < 30*time.Second {
		return a.HeartbeatIdle
	}
	return 30 * time.Second
}

func (a *Agent) syncManager() *filesync.Manager {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.syncMgr
}

func (a *Agent) currentToken() string {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.token
}

func (a *Agent) busy() bool {
	a.mu.Lock()
	running := a.backupRunning
	a.mu.Unlock()
	if running {
		return true
	}
	if r, _ := a.restores.Running(); r {
		return true
	}
	if sm := a.syncManager(); sm != nil {
		if b, _ := sm.Busy(); b {
			return true
		}
	}
	return false
}

// heartbeat meldet den Zustand und verarbeitet die Antwort.
func (a *Agent) heartbeat(ctx context.Context) {
	c := a.Client()
	if c == nil {
		return
	}
	// offene Quittungen nachholen
	a.mu.Lock()
	acks := a.pendingAcks
	a.pendingAcks = nil
	a.mu.Unlock()
	for _, id := range acks {
		a.ack(ctx, c, id)
	}
	// Dashboard abgeschaltet: keine Messwerte und Betriebsdaten senden
	dash := a.ModuleEnabled(api.ModDashboard)
	// Rechte des Kontos: ohne Recht auf Messwerte bzw. Betriebsdetails werden sie nicht gesendet
	metricsOK, opsOK := a.metricsAllowed(), a.opsAllowed()
	hb := api.Heartbeat{Status: sanitizeStatus(a.reportStatus()), AgentVersion: version.String(), OSVersion: platform.OSVersion(),
		DeviceKind: a.DeviceKind(), Connectivity: a.connectivityReport(time.Now())}
	if dash && metricsOK {
		hb.Metrics = a.collectMetrics()
	}
	var opsKey string
	if a.Ops != nil && dash && opsOK {
		hb.Ops, opsKey = a.Ops.Report()
	}
	res, err := c.Heartbeat(ctx, hb)
	a.noteContact(err)
	if err == nil && a.Ops != nil {
		a.Ops.Sent(opsKey)
	}
	if err != nil {
		a.devicesOff(err)
		a.mu.Lock()
		a.nextHeartbeat = 0 // ohne Server zurück zum Standardtakt
		a.mu.Unlock()
		a.Log.Debug("Heartbeat fehlgeschlagen", "err", err)
		return
	}
	a.mu.Lock()
	a.nextHeartbeat = res.NextHeartbeatSeconds
	a.mu.Unlock()
	// Ordnerauswahl sofort und parallel (blockiert weder Heartbeat noch Backup)
	a.startBrowse(ctx, c, res.BrowseRequests)
	a.mu.Lock()
	reload := res.SettingsVersion != a.cfgVersion || res.SecretVersion != a.secretVersion
	// Auswahl der Module hat sich geändert (Verwaltung → Module): Konfiguration neu laden, Sync/Backup richten sich danach
	if !api.SameModules(a.modules, res.Modules) && (res.Modules != nil || a.modules != nil) {
		reload = true
	}
	a.mu.Unlock()
	if reload {
		a.Log.Info("Neue Einstellungen vom Server", "settingsVersion", res.SettingsVersion)
		if _, err := a.FetchConfig(ctx); err != nil {
			a.Log.Warn("Einstellungen nicht ladbar", "err", err)
		}
	}
	for _, cmd := range res.Commands {
		a.mu.Lock()
		seen := a.doneCmds[cmd.ID]
		a.doneCmds[cmd.ID] = true
		a.mu.Unlock()
		if !seen {
			a.execCommand(cmd)
		}
		a.ack(ctx, c, cmd.ID)
	}
}

// collectMetrics liefert die Messwerte, wenn seit den letzten mindestens MetricsEvery vergangen
// ist (der Heartbeat läuft während der Ordnerauswahl im Sekundentakt); sonst nil.
func (a *Agent) collectMetrics() *api.Metrics {
	if a.Metrics == nil {
		return nil
	}
	now := time.Now()
	a.mu.Lock()
	// 10 % Spielraum: ein Heartbeat, der ein paar Millisekunden früher läuft, soll nicht ausfallen
	due := a.lastMetrics.IsZero() || now.Sub(a.lastMetrics) >= a.MetricsEvery-a.MetricsEvery/10
	if due {
		a.lastMetrics = now
	}
	a.mu.Unlock()
	if !due {
		return nil
	}
	m := a.Metrics.Collect()
	if a.Ops != nil && m != nil {
		m.Web, m.PhpFpm, m.Databases = a.Ops.Fast()
	}
	return m
}

func (a *Agent) ack(ctx context.Context, c *api.Client, id string) {
	if err := c.CommandDone(ctx, id); err != nil && !api.IsNotFound(err) {
		a.mu.Lock()
		a.pendingAcks = append(a.pendingAcks, id)
		a.mu.Unlock()
	}
}

func (a *Agent) execCommand(cmd api.Command) {
	a.Log.Info("Befehl vom Server", "typ", cmd.Type, "id", cmd.ID)
	switch cmd.Type {
	case "backup_now":
		if err := a.BackupNow(); err != nil {
			a.Log.Info("Befehl backup_now", "hinweis", err)
		}
	case "sync_now":
		if a.ModuleEnabled(api.ModDrive) {
			a.SyncNow()
		}
	case "cancel":
		a.CancelBackup()
	case "db_scan":
		a.mu.Lock()
		ctx := a.runCtx
		a.mu.Unlock()
		if ctx == nil {
			ctx = context.Background()
		}
		a.ScanDatabases(ctx)
	default:
		a.Log.Warn("Unbekannter Befehl", "typ", cmd.Type)
	}
}

// reportStatus baut den Zustand für den Heartbeat (Meldungstext englisch; der Server zeigt ihn an).
func (a *Agent) reportStatus() api.AgentStatus {
	st, _ := a.reportStatusNote()
	return st
}

// StatusNote ist die maschinenlesbare Form der Meldung des Zustands (für die Übersetzung in den Oberflächen).
type StatusNote struct {
	Code string            `json:"code"` // passwordMissing | resticError | backupError | syncError | awaitingConfirmation
	Args map[string]string `json:"args,omitempty"`
}

// reportStatusNote wie reportStatus; zusätzlich der Code der Meldung (nil ohne Meldung).
func (a *Agent) reportStatusNote() (api.AgentStatus, *StatusNote) {
	a.mu.Lock()
	running, prog := a.backupRunning, a.backupProgress
	resticErr := a.resticErr
	ac := a.agentCfg
	a.mu.Unlock()
	if running {
		var p *api.Progress
		if prog != nil {
			cp := *prog
			p = &cp
		}
		return api.AgentStatus{State: "backing_up", Progress: p}, nil
	}
	if r, rp := a.restores.Running(); r {
		st := api.AgentStatus{State: "restoring"}
		if rp != nil {
			st.Progress = &api.Progress{Percent: rp.Percent, FilesDone: rp.FilesRestored + rp.FilesSkipped,
				TotalFiles: rp.TotalFiles, BytesDone: rp.BytesRestored + rp.BytesSkipped, TotalBytes: rp.TotalBytes}
		}
		return st, nil
	}
	if sm := a.syncManager(); sm != nil {
		if b, file := sm.Busy(); b {
			return api.AgentStatus{State: "syncing", Progress: &api.Progress{CurrentFile: file}}, nil
		}
	}
	msg := func(s string) *string { return &s }
	// Backups abgeschaltet: Meldungen zu Passwort, restic und letztem Lauf entfallen (nichts davon ist gerade relevant)
	backups := a.ModuleEnabled(api.ModBackup)
	if backups && ac != nil && (ac.ResticPassword == nil || *ac.ResticPassword == "") {
		return api.AgentStatus{State: "error", Message: msg("Backup password missing - please set it in the web app")}, &StatusNote{Code: "passwordMissing"}
	}
	if backups && resticErr != "" {
		return api.AgentStatus{State: "error", Message: msg(resticErr)}, &StatusNote{Code: "resticError", Args: map[string]string{"text": resticErr}}
	}
	if st, err := a.sched.Load(); err == nil && backups && st.LastRunStatus == backup.StatusError && st.LastError != "" {
		return api.AgentStatus{State: "error", Message: msg(firstLine(st.LastError))}, &StatusNote{Code: "backupError", Args: map[string]string{"text": firstLine(st.LastError)}}
	}
	if sm := a.syncManager(); sm != nil {
		for _, p := range sm.Status() {
			if p.State == "error" {
				return api.AgentStatus{State: "error", Message: msg("Sync " + p.LocalPath + ": " + p.LastError)}, &StatusNote{Code: "syncError", Args: map[string]string{"path": p.LocalPath, "text": p.LastError}}
			}
		}
	}
	if backups && ac.AwaitingConfirmation() {
		return api.AgentStatus{State: "idle", Message: msg(AwaitingConfirmationMessage)}, &StatusNote{Code: "awaitingConfirmation"}
	}
	return api.AgentStatus{State: "idle"}, nil
}

// sanitizeStatus hält die Grenzen des Vertrags ein (percent 0…100, message ≤ 500 Zeichen).
func sanitizeStatus(st api.AgentStatus) api.AgentStatus {
	if st.Message != nil {
		m := cutRunes(*st.Message, 500)
		st.Message = &m
	}
	if st.Progress != nil {
		p := *st.Progress
		p.Percent = max(0, min(100, p.Percent))
		p.FilesDone, p.TotalFiles = max(0, p.FilesDone), max(0, p.TotalFiles)
		p.BytesDone, p.TotalBytes = max(0, p.BytesDone), max(0, p.TotalBytes)
		p.CurrentFile = cutRunes(p.CurrentFile, 1000)
		st.Progress = &p
	}
	return st
}

func cutRunes(s string, n int) string {
	r := []rune(s)
	if len(r) <= n {
		return s
	}
	return string(r[:n-1]) + "…"
}

func firstLine(s string) string {
	s, _, _ = strings.Cut(s, "\n")
	return s
}

// checkSchedule startet ein fälliges Backup.
func (a *Agent) checkSchedule() {
	ac := a.AgentConfig()
	if ac == nil {
		return
	}
	st, err := a.sched.Load()
	if err != nil {
		a.Log.Warn("Zustand nicht lesbar", "err", err)
	}
	onAC := true
	if ac.Settings.OnlyOnAC && a.OnAC != nil {
		onAC = a.OnAC()
	}
	now := time.Now()
	d := scheduler.DecideConfig(now, ac, st, onAC, scheduler.Spread(ac.Device.ID, spreadMax))
	a.mu.Lock()
	running := a.backupRunning
	a.mu.Unlock()
	if d.Due && !running {
		// fällig, aber das System ist ausgelastet: verschieben (load.go)
		if reason, hold := a.deferForLoad(now); hold {
			d.Due, d.Reason, d.Code = false, reason, "load"
		}
	}
	a.mu.Lock()
	a.decision = d
	a.mu.Unlock()
	if d.Due && !running {
		select {
		case a.backupTrigger <- false:
		default:
		}
	}
}

// BackupNow startet sofort ein Backup (auch wenn pausiert).
func (a *Agent) BackupNow() error {
	if !a.Paired() {
		return ErrNotPaired
	}
	if !a.ModuleEnabled(api.ModBackup) {
		return ErrBackupModuleOff
	}
	a.mu.Lock()
	running := a.backupRunning
	a.mu.Unlock()
	if running {
		return ErrBackupRunning
	}
	select {
	case a.backupTrigger <- true:
	default:
	}
	return nil
}

// CancelBackup bricht ein laufendes Backup ab (false: keins aktiv).
func (a *Agent) CancelBackup() bool {
	a.mu.Lock()
	cancel := a.backupCancel
	a.mu.Unlock()
	if cancel == nil {
		return false
	}
	a.Log.Info("Backup wird abgebrochen")
	cancel()
	return true
}

// SyncNow stößt den Datei-Sync an.
func (a *Agent) SyncNow() {
	if sm := a.syncManager(); sm != nil {
		sm.SyncNow()
	}
}

func (a *Agent) backupWorker(ctx context.Context) {
	for {
		select {
		case <-ctx.Done():
			return
		case manual := <-a.backupTrigger:
			a.RunBackup(ctx, manual)
			a.wakeUp()
		}
	}
}

// RunBackup führt ein Backup im aktuellen Goroutine aus (Dienst und Kommandozeile).
func (a *Agent) RunBackup(ctx context.Context, manual bool) backup.Outcome {
	if !a.ModuleEnabled(api.ModBackup) {
		// Nichts anmelden und den Zeitplan-Zustand nicht verändern: nach dem Wiedereinschalten geht alles weiter
		return backup.Outcome{Status: backup.StatusError, Error: ErrBackupModuleOff.Error()}
	}
	a.mu.Lock()
	if a.backupRunning {
		a.mu.Unlock()
		return backup.Outcome{Status: backup.StatusError, Error: ErrBackupRunning.Error()}
	}
	bctx, cancel := context.WithCancel(ctx)
	now := time.Now().UTC()
	a.backupRunning, a.backupManual, a.backupCancel, a.backupProgress, a.backupStarted = true, manual, cancel, nil, &now
	a.mu.Unlock()
	defer func() {
		cancel()
		a.mu.Lock()
		a.backupRunning, a.backupCancel, a.backupProgress = false, nil, nil
		a.mu.Unlock()
	}()
	a.wakeUp() // Heartbeat „backing_up“ sofort
	out := a.runBackup(bctx)

	fin := time.Now().UTC()
	_, err := a.sched.Update(func(st *scheduler.State) {
		st.LastAttemptAt = &now
		st.LastFinishedAt = &fin
		st.LastRunStatus = out.Status
		st.LastError = out.Error
		if out.Error == "" && len(out.Warnings) > 0 {
			st.LastError = strings.Join(out.Warnings, "\n")
		}
		st.NeedsUnlock = out.Status == backup.StatusCancelled
		switch out.Status {
		case backup.StatusSuccess, backup.StatusWarning:
			st.LastSuccessAt = &fin
			st.Failures = 0
			st.LastSnapshotID = out.SnapshotID
		default:
			st.Failures++
		}
	})
	if err != nil {
		a.Log.Error("Zustand nicht speicherbar", "err", err)
	}
	switch out.Status {
	case backup.StatusSuccess:
		a.Log.Info("Backup erfolgreich", "snapshot", out.SnapshotID)
	case backup.StatusWarning:
		a.Log.Warn("Backup mit Warnungen", "snapshot", out.SnapshotID, "warnungen", len(out.Warnings), "erste", firstOf(out.Warnings))
	case backup.StatusCancelled:
		a.Log.Warn("Backup abgebrochen")
	default:
		a.Log.Error("Backup fehlgeschlagen", "fehler", out.Error)
	}
	return out
}

func firstOf(l []string) string {
	if len(l) == 0 {
		return ""
	}
	return l[0]
}

func (a *Agent) runBackup(ctx context.Context) backup.Outcome {
	c := a.Client()
	if c == nil {
		return backup.Outcome{Status: backup.StatusError, Error: ErrNotPaired.Error()}
	}
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		return backup.Outcome{Status: backup.StatusError, Error: "Konfiguration: " + err.Error()}
	}
	bin, err := a.CheckRestic(ctx)
	if err != nil {
		return backup.Outcome{Status: backup.StatusError, Error: err.Error()}
	}
	st, _ := a.sched.Load()
	a.mu.Lock()
	devID, tok, name, manual := a.cfg.DeviceID, a.token, a.cfg.DeviceName, a.backupManual
	a.mu.Unlock()
	if name == "" {
		name = ac.Device.Name
	}
	if devID == "" {
		devID = ac.Device.ID
	}
	r := &backup.Runner{API: c, Restic: a.ResticRunner(bin), Dirs: a.Dirs, DeviceID: devID, Token: tok,
		DeviceName: name, Logger: a.Log, Reload: a.FetchConfig, OnDatabases: a.reportDatabases, Guard: a.runGuard(manual),
		Manual: manual}
	return r.Run(ctx, ac, st.NeedsUnlock, func(p api.Progress) {
		a.mu.Lock()
		cp := p
		a.backupProgress = &cp
		a.mu.Unlock()
	})
}

// ScanDatabases liest den Datenbank-Bestand im Hintergrund neu und meldet ihn (Start, Befehl db_scan).
// Läuft gerade ein Einlesen oder ein Backup (das den Bestand selbst meldet), passiert nichts.
func (a *Agent) ScanDatabases(ctx context.Context) {
	if !a.ModuleEnabled(api.ModBackup) {
		return // Datenbank-Bestand und Dumps gehören zum Modul Backups
	}
	scan := a.DBScan
	if scan == nil {
		if platformGOOS() != "linux" {
			return
		}
		scan = a.scanDatabases
	}
	a.mu.Lock()
	if a.dbScanning || a.backupRunning {
		a.mu.Unlock()
		return
	}
	a.dbScanning = true
	a.mu.Unlock()
	go func() {
		defer func() {
			a.mu.Lock()
			a.dbScanning = false
			a.mu.Unlock()
		}()
		ac, err := a.FetchConfig(ctx)
		if err != nil {
			if ac = a.AgentConfig(); ac == nil {
				a.Log.Warn("Datenbanken: Konfiguration nicht ladbar", "err", err)
				return
			}
		}
		inv, err := scan(ctx, ac)
		if err != nil || inv == nil {
			a.Log.Warn("Datenbanken nicht einlesbar", "err", err)
			return
		}
		a.reportDatabases(ctx, *inv)
	}()
}

func (a *Agent) scanDatabases(ctx context.Context, ac *api.AgentConfig) (*api.DbInventory, error) {
	r := &backup.Runner{Dirs: a.Dirs}
	inv := r.DatabaseBackup(ac).Scan(ctx)
	return &inv, nil
}

// reportDatabases meldet den Bestand (PUT /agent/databases); Fehler nur ins Protokoll.
func (a *Agent) reportDatabases(ctx context.Context, inv api.DbInventory) {
	c := a.Client()
	if c == nil {
		return
	}
	rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Minute)
	defer cancel()
	err := c.PutDatabases(rctx, inv)
	a.noteContact(err)
	if err != nil {
		a.Log.Warn("Datenbank-Bestand nicht gemeldet", "err", err)
		return
	}
	a.Log.Info("Datenbank-Bestand gemeldet", "instanzen", len(inv.Instances))
}

// StartPairing beginnt die Kopplung (lokale Schnittstelle). serverURL "" = konfigurierter Server.
func (a *Agent) StartPairing(ctx context.Context, serverURL, name string) (pairing.SessionView, error) {
	c, err := a.Store.EnsureSaved()
	if err != nil {
		return pairing.SessionView{}, err
	}
	if serverURL == "" {
		serverURL = c.ServerURL
	}
	serverURL, err = config.NormalizeServerURL(serverURL)
	if err != nil {
		return pairing.SessionView{}, err
	}
	// Über die Oberfläche nur https (Token und Backup-Passwort laufen über diese Verbindung);
	// http nur für einen Server auf diesem Rechner (Entwicklung).
	if u, err := url.Parse(serverURL); err != nil || (u.Scheme != "https" && !config.IsLoopbackHost(u.Hostname())) {
		return pairing.SessionView{}, errors.New("Server-Adresse muss mit https:// beginnen")
	}
	// Über die lokale Schnittstelle koppelt die Desktop-Oberfläche – also ein PC
	req := pairing.Request(c, name, config.KindDesktop)
	client := api.New(serverURL, "")
	return a.pair.Start(ctx, client, req, func(res *api.PairPoll) error {
		if err := pairing.Save(a.Store, serverURL, req.Name, req.Kind, res); err != nil {
			return err
		}
		a.Log.Info("Gerät gekoppelt", "geraet", res.DeviceID)
		a.wakeUp()
		return nil
	})
}

// PairingStatus liefert den Stand der Kopplung.
func (a *Agent) PairingStatus() pairing.SessionView { return a.pair.View() }

// CancelPairing bricht eine Kopplung ab.
func (a *Agent) CancelPairing() { a.pair.Cancel() }

// Restores liefert den Manager der Wiederherstellungen.
func (a *Agent) Restores() *restore.Manager { return a.restores }

// StartRestore startet eine Wiederherstellung im Hintergrund.
func (a *Agent) StartRestore(ctx context.Context, req restore.Request) (restore.JobView, error) {
	if !a.ModuleEnabled(api.ModBackup) {
		return restore.JobView{}, ErrBackupModuleOff
	}
	svc, err := a.RestoreService(ctx)
	if err != nil {
		return restore.JobView{}, err
	}
	if _, err := restore.BuildPlan(platformGOOS(), "x", req); err != nil {
		return restore.JobView{}, err
	}
	if !req.ToOriginal && !filepath.IsAbs(req.Target) {
		return restore.JobView{}, errors.New("Zielordner muss ein absoluter Pfad sein")
	}
	runAs, err := a.restoreGuard(req)
	if err != nil {
		return restore.JobView{}, err
	}
	svc.Restic.RunAs = runAs
	a.mu.Lock()
	parent := a.runCtx
	a.mu.Unlock()
	if parent == nil {
		parent = context.Background()
	}
	return a.restores.Start(parent, svc, req), nil
}

// SyncStatus liefert den Zustand der Sync-Paare.
func (a *Agent) SyncStatus() []filesync.PairStatus {
	sm := a.syncManager()
	if sm == nil {
		return nil
	}
	return sm.Status()
}

// AddSyncFolder legt ein Sync-Paar an: lokal freigeben (sync-approved.json), dann per PATCH /devices/{id}
// zum Server schreiben. remoteFolderID oder remotePath („/Dokumente/Projekte“, wird angelegt) bestimmt das
// Ziel. Nur über die lokale Schnittstelle bzw. die Kommandozeile – der Server kann keine Paare anlegen.
func (a *Agent) AddSyncFolder(ctx context.Context, localPath, remoteFolderID, remotePath string) (*api.SyncFolder, error) {
	c := a.Client()
	if c == nil {
		return nil, ErrNotPaired
	}
	if !a.ModuleEnabled(api.ModDrive) {
		return nil, ErrDriveModuleOff
	}
	if a.DeviceKind() != config.KindDesktop {
		return nil, errors.New("servers have no sync folders (change the device type locally: polder-agent kind desktop)")
	}
	if ac, err := a.FetchConfig(ctx); err != nil {
		return nil, err
	} else if ac.Device.Kind == config.KindServer {
		return nil, ErrServerKind
	}
	if err := a.checkLocalSyncPath(localPath); err != nil {
		return nil, err
	}
	localPath = filepath.Clean(localPath)
	if remoteFolderID == "" {
		p := strings.Trim(strings.ReplaceAll(remotePath, `\`, "/"), "/")
		if p == "" {
			return nil, errors.New("Zielordner in Polder fehlt")
		}
		n, err := c.EnsureFolder(ctx, "", p)
		if err != nil {
			return nil, fmt.Errorf("Zielordner anlegen: %w", err)
		}
		remoteFolderID = n.ID
	} else {
		n, err := c.Node(ctx, remoteFolderID)
		if err != nil {
			return nil, fmt.Errorf("Zielordner: %w", err)
		}
		if !n.IsFolder() || n.Role == "viewer" {
			return nil, errors.New("target folder is not a folder or is shared read-only")
		}
	}
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		return nil, err
	}
	s := ac.Settings
	approved, _, err := a.Store.LoadSyncApprovals()
	if err != nil {
		return nil, err
	}
	existing := append([]string{}, approvedPaths(approved)...)
	for _, f := range s.SyncFolders {
		existing = append(existing, f.LocalPath)
	}
	for _, p := range existing {
		if samePath(p, localPath) {
			return nil, errors.New("this folder is already being synced")
		}
		if pathInside(localPath, p) || pathInside(p, localPath) {
			return nil, errors.New("sync folders must not be nested")
		}
	}
	nf := api.SyncFolder{ID: config.NewUUID(), LocalPath: localPath, RemoteFolderID: remoteFolderID}
	if err := a.approveSyncFolder(nf); err != nil {
		return nil, err
	}
	folders := append(append([]api.SyncFolder{}, s.SyncFolders...), nf)
	if _, err := c.PatchSyncFolders(ctx, ac.Device.ID, folders); err != nil {
		a.revokeSyncApproval(nf.ID)
		return nil, fmt.Errorf("Sync-Ordner beim Server speichern: %w", err)
	}
	a.Log.Info("Sync-Ordner lokal freigegeben", "paar", nf.ID, "lokal", nf.LocalPath)
	if _, err := a.FetchConfig(ctx); err != nil {
		a.Log.Warn("Einstellungen nach Änderung nicht ladbar", "err", err)
	}
	return &nf, nil
}

// RemoveSyncFolder entfernt ein Sync-Paar (lokale Dateien und Cloud-Dateien bleiben). Die lokale Freigabe
// verfällt sofort – auch wenn der Server nicht erreichbar ist oder das Paar nicht mehr kennt.
func (a *Agent) RemoveSyncFolder(ctx context.Context, id string) error {
	c := a.Client()
	if c == nil {
		return ErrNotPaired
	}
	hadApproval := a.revokeSyncApproval(id)
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		if hadApproval {
			a.applyApproved() // lokal sofort beenden
			return nil
		}
		return err
	}
	s := ac.Settings
	var kept []api.SyncFolder
	found := false
	for _, f := range s.SyncFolders {
		if f.ID == id {
			found = true
			continue
		}
		kept = append(kept, f)
	}
	if !found {
		if hadApproval {
			return nil
		}
		return &api.Error{Status: 404, Code: "not_found", Message: "Sync folder not found"}
	}
	if _, err := c.PatchSyncFolders(ctx, ac.Device.ID, kept); err != nil {
		return err
	}
	_, err = a.FetchConfig(ctx)
	return err
}
