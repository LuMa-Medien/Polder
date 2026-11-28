//go:build windows

package main

import (
	"embed"
	"log"
	"runtime"
	"sync"
	"time"

	"fyne.io/systray"

	"github.com/LuMa-Medien/polder/client/desktop/internal/monitor"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

//go:embed assets/tray/*.ico
var trayIcons embed.FS

// winTray ist das Symbol im Infobereich der Taskleiste. fyne.io/systray läuft hier mit eigenem
// Fenster und eigener Nachrichtenschleife auf einem eigenen, festen Betriebssystem-Thread – unabhängig
// von der Schleife von Wails (Aufruf von systray.Run in einer Goroutine).
type winTray struct {
	app *App

	ready chan struct{}
	once  sync.Once

	mu       sync.Mutex
	level    string
	open     *systray.MenuItem
	quitItem *systray.MenuItem
	status   *systray.MenuItem
	backup   *systray.MenuItem
	quitOnce sync.Once
}

// initTray startet das Symbol und wartet kurz, bis es steht. Gelingt das nicht, bleibt das
// Fenster sichtbar (Rückgabe false) – sonst wäre die Oberfläche nach „Schließen“ nicht mehr erreichbar.
func (a *App) initTray() bool {
	t := &winTray{app: a, ready: make(chan struct{})}
	go func() {
		runtime.LockOSThread()
		defer func() {
			if r := recover(); r != nil {
				log.Printf("tray: crash: %v", r)
			}
		}()
		systray.Run(t.onReady, func() {})
	}()
	select {
	case <-t.ready:
	case <-time.After(5 * time.Second):
		log.Printf("tray: icon not ready in time - window stays visible")
		return false
	}
	a.mu.Lock()
	a.tray, a.trayOK = t, true
	a.mu.Unlock()
	return true
}

func (t *winTray) onReady() {
	t.setIcon(monitor.LevelOffline)
	systray.SetTooltip(i18n.T("tray.tooltip"))
	systray.SetOnTapped(func() { t.app.ShowWindow() })

	t.open = systray.AddMenuItem(i18n.T("tray.open"), i18n.T("tray.open.tip"))
	open := t.open
	systray.AddSeparator()
	t.status = systray.AddMenuItem(i18n.T("tray.polling"), "")
	t.status.Disable()
	t.backup = systray.AddMenuItem(i18n.T("tray.backup"), i18n.T("tray.backup.tip"))
	systray.AddSeparator()
	t.quitItem = systray.AddMenuItem(i18n.T("tray.quit"), i18n.T("tray.quit.tip"))
	quit := t.quitItem

	go func() {
		for {
			select {
			case <-open.ClickedCh:
				t.app.ShowWindow()
			case <-t.backup.ClickedCh:
				go func() {
					if err := t.app.backupNow(); err != nil {
						log.Printf("back up now: %v", err)
						t.app.ShowWindow()
					}
				}()
			case <-quit.ClickedCh:
				t.app.Quit()
				return
			}
		}
	}()
	t.once.Do(func() { close(t.ready) })
}

func (t *winTray) setIcon(level string) {
	b, err := trayIcons.ReadFile("assets/tray/" + level + ".ico")
	if err != nil {
		b, err = trayIcons.ReadFile("assets/tray/offline.ico")
		if err != nil {
			return
		}
	}
	systray.SetIcon(b)
}

// Update setzt Symbol, Tooltip und Statuszeile (Aufruf aus dem Poller).
func (t *winTray) Update(s monitor.Summary) {
	t.mu.Lock()
	changed := s.Level != t.level
	t.level = s.Level
	t.mu.Unlock()
	if changed {
		t.setIcon(s.Level)
	}
	systray.SetTooltip(s.Tooltip())
	if t.status != nil {
		title := s.Title
		if s.Detail != "" {
			title += " – " + s.Detail
		}
		r := []rune(title)
		if len(r) > 80 {
			title = string(r[:79]) + "…"
		}
		t.status.SetTitle(title)
	}
	if t.backup != nil {
		if s.Running || !s.Paired {
			t.backup.Disable()
		} else {
			t.backup.Enable()
		}
	}
}

// Relabel setzt die Beschriftungen nach einem Sprachwechsel neu (die Statuszeile folgt dem nächsten Update).
func (t *winTray) Relabel() {
	if t.open == nil {
		return
	}
	t.open.SetTitle(i18n.T("tray.open"))
	t.open.SetTooltip(i18n.T("tray.open.tip"))
	t.backup.SetTitle(i18n.T("tray.backup"))
	t.backup.SetTooltip(i18n.T("tray.backup.tip"))
	t.quitItem.SetTitle(i18n.T("tray.quit"))
	t.quitItem.SetTooltip(i18n.T("tray.quit.tip"))
}

// Stop entfernt das Symbol.
func (t *winTray) Stop() {
	t.quitOnce.Do(systray.Quit)
}
