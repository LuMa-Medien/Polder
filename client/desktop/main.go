// Polder – Desktop-Oberfläche (Wails) für den Dienst polder-agent.
//
// Die Oberfläche zeigt Zustand und Backups an und stößt Aktionen an. Sie spricht ausschließlich mit der
// lokalen Schnittstelle des Dienstes (http://127.0.0.1:47613/v1/…, docs/AGENT-LOCAL-API.md), nie
// direkt mit dem Polder-Server und nie mit restic. Backups, Sync und Wiederherstellung laufen im Dienst
// weiter, auch wenn die Oberfläche geschlossen ist.
package main

import (
	"embed"
	"fmt"
	"io/fs"
	"log"
	"os"
	"slices"

	"github.com/wailsapp/wails/v2"
	"github.com/wailsapp/wails/v2/pkg/logger"
	"github.com/wailsapp/wails/v2/pkg/options"
	"github.com/wailsapp/wails/v2/pkg/options/assetserver"
	"github.com/wailsapp/wails/v2/pkg/options/linux"
	"github.com/wailsapp/wails/v2/pkg/options/mac"
	"github.com/wailsapp/wails/v2/pkg/options/windows"

	"github.com/LuMa-Medien/polder/client/desktop/internal/autostart"
	"github.com/LuMa-Medien/polder/client/desktop/internal/guiconfig"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

//go:embed all:frontend
var frontend embed.FS

//go:embed assets/logo.png
var logoPNG []byte

// startedMinimized: mit --minimized gestartet (Autostart beim Anmelden).
var startedMinimized bool

// uniqueID kennzeichnet die Instanz (nur eine Oberfläche je Benutzer).
const uniqueID = "com.lumamedien.polder.desktop"

func main() {
	// Sprache der Oberfläche: Auswahl in gui.json, sonst Systemsprache, sonst Englisch
	i18n.Set(guiconfig.Effective(guiconfig.Load(guiconfig.Path()).Language))
	for _, a := range os.Args[1:] {
		switch a {
		case autostart.MinimizedFlag:
			startedMinimized = true
		case "--version", "-version":
			fmt.Println("Polder", version.String())
			return
		case "--enable-autostart", "--disable-autostart":
			// Ohne Fenster: Autostart des Benutzers schalten (macOS-Installer ruft das als angemeldeter Benutzer auf)
			on := a == "--enable-autostart"
			if err := autostart.New(executablePath()).Set(on); err != nil {
				fmt.Fprintln(os.Stderr, "Autostart:", err)
				os.Exit(1)
			}
			fmt.Println(map[bool]string{true: i18n.T("app.autostartOn"), false: i18n.T("app.autostartOff")}[on])
			return
		}
	}
	closeLog := initGUILog()
	defer closeLog()

	assets, err := fs.Sub(frontend, "frontend")
	if err != nil {
		log.Fatal(err)
	}
	app := NewApp()

	// Infobereich (nur Windows, siehe tray_windows.go). Ohne Symbol bleibt das Fenster sichtbar bzw. minimiert.
	trayOK := app.initTray()

	startHidden := startedMinimized && trayOK
	startState := options.Normal
	if startedMinimized && !trayOK {
		startState = options.Minimised
	}

	err = wails.Run(&options.App{
		Title:              "Polder",
		Width:              1100,
		Height:             760,
		MinWidth:           760,
		MinHeight:          560,
		StartHidden:        startHidden,
		WindowStartState:   startState,
		BackgroundColour:   options.NewRGB(0xf4, 0xf4, 0xf4),
		AssetServer:        &assetserver.Options{Assets: assets},
		OnStartup:          app.startup,
		OnShutdown:         app.shutdown,
		OnBeforeClose:      app.beforeClose,
		Bind:               []interface{}{app},
		LogLevel:           logger.INFO,
		LogLevelProduction: logger.ERROR,
		SingleInstanceLock: &options.SingleInstanceLock{
			UniqueId: uniqueID,
			OnSecondInstanceLaunch: func(d options.SecondInstanceData) {
				// ein zweiter Autostart (--minimized) soll das Fenster nicht aufspringen lassen
				if !slices.Contains(d.Args, autostart.MinimizedFlag) {
					app.ShowWindow()
				}
			},
		},
		Windows: &windows.Options{
			Theme:                windows.SystemDefault,
			WebviewIsTransparent: false,
			Messages: &windows.Messages{
				InstallationRequired: i18n.T("win.installRequired"),
				UpdateRequired:       i18n.T("win.updateRequired"),
				MissingRequirements:  i18n.T("win.missing"),
				Webview2NotInstalled: i18n.T("win.notInstalled"),
				Error:                i18n.T("win.error"),
				FailedToInstall:      i18n.T("win.failedInstall"),
				DownloadPage:         i18n.T("win.downloadPage"),
				PressOKToInstall:     i18n.T("win.pressOK"),
				ContactAdmin:         i18n.T("win.contactAdmin"),
				InvalidFixedWebview2: i18n.T("win.invalidFixed"),
				WebView2ProcessCrash: i18n.T("win.crash"),
			},
		},
		Mac: &mac.Options{
			About: &mac.AboutInfo{Title: "Polder", Message: i18n.T("app.aboutMessage", "version", version.String()), Icon: logoPNG},
		},
		Linux: &linux.Options{
			Icon:             logoPNG,
			ProgramName:      "polder",
			WebviewGpuPolicy: linux.WebviewGpuPolicyNever,
			Messages:         &linux.Messages{WebKit2GTKMinRequired: i18n.T("linux.webkit")},
		},
	})
	if err != nil {
		log.Printf("app stopped with an error: %v", err)
		os.Exit(1)
	}
}
