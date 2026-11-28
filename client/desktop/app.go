package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	goruntime "runtime"
	"strings"
	"sync"
	"time"

	wruntime "github.com/wailsapp/wails/v2/pkg/runtime"

	"github.com/LuMa-Medien/polder/client/desktop/internal/agentapi"
	"github.com/LuMa-Medien/polder/client/desktop/internal/autostart"
	"github.com/LuMa-Medien/polder/client/desktop/internal/guiconfig"
	"github.com/LuMa-Medien/polder/client/desktop/internal/links"
	"github.com/LuMa-Medien/polder/client/desktop/internal/monitor"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
	"github.com/LuMa-Medien/polder/client/internal/pairing"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

// macFullDiskAccessURL öffnet Systemeinstellungen → Datenschutz & Sicherheit → Festplattenvollzugriff.
const macFullDiskAccessURL = "x-apple.systempreferences:com.apple.preference.security?Privacy_AllFiles"

// EventState ist der Name des Ereignisses, mit dem die Go-Seite den Zustand an die Webansicht meldet.
const EventState = "state"

// App ist die an die Webansicht gebundene Seite der Oberfläche. Jede exportierte Methode ist aus
// JavaScript als window.go.main.App.<Name>() aufrufbar. Die Webansicht spricht nur über diese
// Methoden mit der Außenwelt – nie direkt mit dem Netzwerk.
type App struct {
	ctx    context.Context
	client *agentapi.Client
	poll   *monitor.Poller
	auto   autostart.Manager
	exe    string

	mu       sync.Mutex
	tray     tray
	trayOK   bool
	quitting bool
	// pairServer: Server der zuletzt gestarteten Kopplung (dessen Link darf geöffnet werden)
	pairServer string
}

// State ist der Zustand des Dienstes für die Webansicht (Aufruf GetState und Ereignis „state“).
type State struct {
	Status      json.RawMessage       `json:"status"` // unveränderte Antwort von GET /v1/status
	Summary     monitor.Summary       `json:"summary"`
	Unavailable *agentapi.Unavailable `json:"unavailable"`
	At          time.Time             `json:"at"`
}

// Info beschreibt die Oberfläche selbst (Einstellungsseite, Fehlerseite).
type Info struct {
	Version      string `json:"version"`
	Platform     string `json:"platform"` // windows | macos | linux
	Exe          string `json:"exe"`
	TokenPath    string `json:"tokenPath"`
	Addr         string `json:"addr"`
	LogPath      string `json:"logPath"`
	Tray         bool   `json:"tray"`      // Symbol im Infobereich aktiv
	Autostart    bool   `json:"autostart"` // Autostart schaltbar
	Minimized    bool   `json:"minimized"` // mit --minimized gestartet
	GUIVersion   string `json:"guiVersion"`
	ServiceHint  string `json:"serviceHint"`  // Befehl zum Starten des Dienstes
	InstallHint  string `json:"installHint"`  // Befehl zum Einrichten des Dienstes
	ConfigFolder string `json:"configFolder"` // Konfigurationsordner des Dienstes
}

// NewApp erzeugt die Anwendung.
func NewApp() *App {
	dirs := platform.DefaultDirs()
	exe := executablePath()
	a := &App{
		client: agentapi.New(agentapi.FileLocator{ConfigDir: dirs.Config}),
		auto:   autostart.New(exe),
		exe:    exe,
	}
	a.poll = &monitor.Poller{
		Fetch:    a.client.FetchStatus,
		OnUpdate: a.onUpdate,
	}
	return a
}

// executablePath ist der Pfad der laufenden Programmdatei (Symlinks aufgelöst).
func executablePath() string {
	exe, _ := os.Executable()
	if r, err := filepath.EvalSymlinks(exe); err == nil {
		exe = r
	}
	return exe
}

// startup wird von Wails aufgerufen, sobald das Fenster existiert.
func (a *App) startup(ctx context.Context) {
	a.mu.Lock()
	a.ctx = ctx
	a.mu.Unlock()
	go a.poll.Run(ctx)
}

// shutdown wird beim Beenden aufgerufen.
func (a *App) shutdown(_ context.Context) {
	a.mu.Lock()
	t := a.tray
	a.mu.Unlock()
	if t != nil {
		t.Stop()
	}
}

// beforeClose: Mit Symbol im Infobereich wird das Fenster nur versteckt, sonst beendet.
func (a *App) beforeClose(_ context.Context) (prevent bool) {
	a.mu.Lock()
	hide := a.trayOK && !a.quitting
	a.mu.Unlock()
	if hide {
		a.HideWindow()
		return true
	}
	return false
}

func (a *App) context() context.Context {
	a.mu.Lock()
	defer a.mu.Unlock()
	return a.ctx
}

func (a *App) onUpdate(u monitor.Update) {
	a.mu.Lock()
	t := a.tray
	a.mu.Unlock()
	if t != nil {
		t.Update(u.Summary)
	}
	if ctx := a.context(); ctx != nil {
		wruntime.EventsEmit(ctx, EventState, a.stateFrom(u))
	}
}

func (a *App) stateFrom(u monitor.Update) State {
	st := State{Status: u.Raw, Summary: u.Summary, At: u.At}
	if u.Err != nil {
		st.Unavailable = a.client.Describe(u.Err)
	}
	return st
}

// --- an die Webansicht gebundene Methoden -----------------------------------------------------

// GetState liefert den letzten bekannten Zustand (fragt den Dienst, falls es noch keinen gibt).
func (a *App) GetState() State {
	if u, ok := a.poll.Last(); ok {
		return a.stateFrom(u)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
	defer cancel()
	return a.stateFrom(a.poll.Poll(ctx))
}

// Refresh fragt den Dienst sofort erneut und liefert den Zustand.
func (a *App) Refresh() State {
	ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
	defer cancel()
	return a.stateFrom(a.poll.Poll(ctx))
}

// Call ruft die lokale Schnittstelle des Dienstes auf (docs/AGENT-LOCAL-API.md). Erlaubt sind nur
// GET/POST/DELETE auf „/v1/…“; body ist JSON-Text oder leer.
func (a *App) Call(method, path, body string) agentapi.Result {
	if strings.EqualFold(method, "POST") && path == "/v1/pair" {
		var b struct {
			ServerURL string `json:"serverUrl"`
		}
		if json.Unmarshal([]byte(body), &b) == nil {
			s := strings.TrimSpace(b.ServerURL)
			if s != "" && !strings.Contains(s, "://") {
				s = "https://" + s
			}
			a.mu.Lock()
			a.pairServer = s
			a.mu.Unlock()
		}
	}
	res := a.client.Call(context.Background(), method, path, body)
	// Nach Aktionen den Zustand zügig aktualisieren (Fortschritt, Schaltflächen)
	if strings.ToUpper(method) != "GET" && res.Unavailable == nil {
		a.poll.Kick()
	}
	return res
}

// LanguageInfo beschreibt die Sprache der Oberfläche (Einstellungsseite, Start).
type LanguageInfo struct {
	Preference string `json:"preference"` // Auswahl: system | en | de
	Effective  string `json:"effective"`  // wirksame Sprache: en | de
	System     string `json:"system"`     // Systemsprache (leer, wenn nicht ermittelbar oder nicht unterstützt)
}

// GetLanguage liefert die gewählte und die wirksame Sprache.
func (a *App) GetLanguage() LanguageInfo {
	pref := guiconfig.Load(guiconfig.Path()).Language
	li := LanguageInfo{Preference: pref, Effective: string(guiconfig.Effective(pref))}
	if l, ok := i18n.SystemLang(); ok {
		li.System = string(l)
	}
	return li
}

// SetLanguage speichert die Auswahl (system | en | de) in gui.json und stellt die Sprache um (Symbol im
// Infobereich, Meldungen); die Webansicht lädt sich danach neu.
func (a *App) SetLanguage(pref string) error {
	pref = guiconfig.NormalizePreference(pref)
	if err := guiconfig.Save(guiconfig.Path(), guiconfig.Config{Language: pref}); err != nil {
		return err
	}
	i18n.Set(guiconfig.Effective(pref))
	a.mu.Lock()
	t := a.tray
	a.mu.Unlock()
	if r, ok := t.(interface{ Relabel() }); ok {
		r.Relabel()
	}
	a.poll.Kick()
	return nil
}

// Info liefert Angaben zur Oberfläche.
func (a *App) Info() Info {
	loc := a.client.Locator()
	a.mu.Lock()
	trayOK := a.trayOK
	a.mu.Unlock()
	dirs := platform.DefaultDirs()
	i := Info{
		Version:      version.String(),
		GUIVersion:   version.String(),
		Platform:     platform.Platform(),
		Exe:          a.exe,
		TokenPath:    loc.TokenPath(),
		Addr:         loc.Addr(),
		LogPath:      guiLogPath(),
		Tray:         trayOK,
		Autostart:    true,
		Minimized:    startedMinimized,
		ConfigFolder: dirs.Config,
	}
	switch goruntime.GOOS {
	case "windows":
		i.ServiceHint = `sc start PolderAgent`
		i.InstallHint = `"` + filepath.Join(filepath.Dir(a.exe), "polder-agent.exe") + `" install-service --gui-user %USERNAME%`
	case "darwin":
		i.ServiceHint = `sudo launchctl kickstart -k system/com.lumamedien.polder.agent`
		i.InstallHint = `sudo "/Library/Application Support/Polder Agent/polder-agent" install-service --gui-user "$USER"`
	default:
		i.ServiceHint = `sudo systemctl start polder-agent`
		i.InstallHint = `sudo polder-agent install-service --gui-user "$USER"`
	}
	return i
}

// PickFolder öffnet den nativen Ordnerdialog; leer = abgebrochen.
func (a *App) PickFolder(title, startDir string) (string, error) {
	ctx := a.context()
	if ctx == nil {
		return "", errors.New(i18n.T("app.windowNotReady"))
	}
	opts := wruntime.OpenDialogOptions{Title: title, CanCreateDirectories: true}
	if st, err := os.Stat(startDir); err == nil && st.IsDir() {
		opts.DefaultDirectory = startDir
	}
	return wruntime.OpenDirectoryDialog(ctx, opts)
}

// OpenURL öffnet eine Adresse des Polder-Servers im Standardbrowser (links.Check: https, Host des
// konfigurierten Servers bzw. des Servers einer laufenden Kopplung).
func (a *App) OpenURL(raw string) error {
	var servers []string
	if u, ok := a.poll.Last(); ok && u.Status != nil && u.Status.ServerURL != "" {
		servers = append(servers, u.Status.ServerURL)
	}
	a.mu.Lock()
	if a.pairServer != "" {
		servers = append(servers, a.pairServer)
	}
	a.mu.Unlock()
	u, err := links.Check(raw, servers...)
	if err != nil {
		return err
	}
	// Linux/macOS: Kopplungscode nicht als Programmargument an den Browser (für alle Benutzer lesbar)
	if u, err = url.Parse(pairing.BrowserURL(u.String())); err != nil {
		return err
	}
	ctx := a.context()
	if ctx == nil {
		return errors.New(i18n.T("app.windowNotReady"))
	}
	wruntime.BrowserOpenURL(ctx, u.String())
	return nil
}

// OpenFullDiskAccessSettings öffnet unter macOS die Systemeinstellung „Festplattenvollzugriff“.
func (a *App) OpenFullDiskAccessSettings() error {
	if goruntime.GOOS != "darwin" {
		return errors.New(i18n.T("app.macOnly"))
	}
	return exec.Command("/usr/bin/open", macFullDiskAccessURL).Start()
}

// CopyText legt Text in die Zwischenablage (Kopplungscode, Befehle).
func (a *App) CopyText(text string) error {
	ctx := a.context()
	if ctx == nil {
		return errors.New(i18n.T("app.windowNotReady"))
	}
	if len(text) > 4096 {
		return errors.New(i18n.T("app.textTooLong"))
	}
	return wruntime.ClipboardSetText(ctx, text)
}

// GetAutostart meldet, ob die Oberfläche beim Anmelden startet.
func (a *App) GetAutostart() (bool, error) { return a.auto.Enabled() }

// SetAutostart schaltet den Start der Oberfläche beim Anmelden.
func (a *App) SetAutostart(on bool) error { return a.auto.Set(on) }

// HideWindow versteckt das Fenster (Infobereich) bzw. minimiert es, wenn es kein Symbol gibt.
func (a *App) HideWindow() {
	ctx := a.context()
	if ctx == nil {
		return
	}
	a.mu.Lock()
	trayOK := a.trayOK
	a.mu.Unlock()
	if trayOK {
		wruntime.WindowHide(ctx)
	} else {
		wruntime.WindowMinimise(ctx)
	}
}

// ShowWindow holt das Fenster in den Vordergrund.
func (a *App) ShowWindow() {
	ctx := a.context()
	if ctx == nil {
		return
	}
	wruntime.WindowUnminimise(ctx)
	wruntime.WindowShow(ctx)
	// Windows holt ein verstecktes Fenster sonst nicht immer nach vorn
	wruntime.WindowSetAlwaysOnTop(ctx, true)
	wruntime.WindowSetAlwaysOnTop(ctx, false)
}

// Quit beendet die Oberfläche (der Dienst läuft weiter).
func (a *App) Quit() {
	a.mu.Lock()
	a.quitting = true
	a.mu.Unlock()
	if ctx := a.context(); ctx != nil {
		wruntime.Quit(ctx)
	} else {
		os.Exit(0)
	}
}

// BackupNow stößt eine Sicherung an (für das Menü im Infobereich).
func (a *App) backupNow() error {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	rep, err := a.client.BackupNow(ctx)
	if err != nil {
		return err
	}
	a.poll.Kick()
	if !rep.OK() {
		return fmt.Errorf("%s", rep.Message)
	}
	return nil
}
