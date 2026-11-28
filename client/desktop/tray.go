package main

import "github.com/LuMa-Medien/polder/client/desktop/internal/monitor"

// tray ist das Symbol im Infobereich. Es gibt es nur unter Windows (tray_windows.go): Auf macOS
// würde fyne.io/systray (Cocoa-Statusleiste) eine zweite Anwendungsschleife neben der von Wails
// starten, unter Linux hängt die Darstellung von der Desktopumgebung ab. Dort bleibt es bei einem
// normalen Fenster (Autostart startet minimiert) – siehe client/desktop/README.md.
type tray interface {
	// Update zeigt den Zustand (Symbol, Tooltip, Statuszeile im Menü).
	Update(s monitor.Summary)
	// Stop entfernt das Symbol.
	Stop()
}
