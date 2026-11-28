// Package platform kapselt alles, was sich zwischen Linux, macOS und Windows unterscheidet:
// Verzeichnisse, Betriebssystem-Infos, Netzteil-Status, Dateirechte, Papierkorb und Besitzer.
package platform

import (
	"fmt"
	"os"
	"path/filepath"
	"runtime"
)

// Dirs sind die Verzeichnisse des Agents (Konzept Abschnitt 6).
type Dirs struct {
	Config string // config.json, token, localapi.token
	Data   string // Zustand (state.json, Sync-Datenbanken, restic-Cache)
	Log    string // agent.log (rotierend)
}

// EnvHome überschreibt alle Verzeichnisse (Entwicklung, Tests, Betrieb ohne root):
// $POLDER_AGENT_HOME/{config,data,log}.
const EnvHome = "POLDER_AGENT_HOME"

// DefaultDirs liefert die Verzeichnisse der Plattform bzw. aus POLDER_AGENT_HOME.
func DefaultDirs() Dirs {
	if home := os.Getenv(EnvHome); home != "" {
		return Dirs{
			Config: filepath.Join(home, "config"),
			Data:   filepath.Join(home, "data"),
			Log:    filepath.Join(home, "log"),
		}
	}
	return systemDirs()
}

// Ensure legt die Verzeichnisse an. Konfiguration und Daten sind nur für root/Administratoren
// beschreibbar; das Konfigurationsverzeichnis bleibt lesbar (config.json enthält keine Geheimnisse,
// die Token-Dateien schützen sich selbst). Auf Windows werden Besitzer und Zugriffsliste bei jedem
// Start neu gesetzt (%ProgramData% vererbt sonst „Benutzer dürfen Dateien anlegen“).
func (d Dirs) Ensure() error {
	for _, dir := range []struct {
		path string
		mode os.FileMode
	}{{d.Config, 0o755}, {d.Data, 0o700}, {d.Log, 0o750}} {
		if err := os.MkdirAll(dir.path, dir.mode); err != nil {
			return err
		}
		switch {
		case runtime.GOOS != "windows":
			_ = os.Chmod(dir.path, dir.mode)
		case !IsElevated():
		case dir.path == d.Config:
			if err := RestrictConfigDir(dir.path); err != nil {
				return fmt.Errorf("Rechte von %s: %w", dir.path, err)
			}
		default:
			if err := RestrictDir(dir.path); err != nil {
				return fmt.Errorf("Rechte von %s: %w", dir.path, err)
			}
		}
	}
	return nil
}

// Platform liefert den Plattformnamen laut API: windows | macos | linux.
func Platform() string {
	switch runtime.GOOS {
	case "darwin":
		return "macos"
	case "windows":
		return "windows"
	default:
		return "linux"
	}
}

// DefaultKind: Linux-Rechner ohne grafische Sitzung gelten als Server, alles andere als Desktop.
func DefaultKind() string {
	if runtime.GOOS == "linux" && !HasDesktop() {
		return "server"
	}
	return "desktop"
}

// HasDesktop meldet, ob vermutlich eine grafische Oberfläche vorhanden ist (Link im Browser öffnen).
func HasDesktop() bool {
	switch runtime.GOOS {
	case "windows", "darwin":
		return true
	default:
		return os.Getenv("DISPLAY") != "" || os.Getenv("WAYLAND_DISPLAY") != ""
	}
}

// Hostname des Rechners (leer bei Fehler).
func Hostname() string {
	h, err := os.Hostname()
	if err != nil {
		return ""
	}
	return h
}

// ExecutableDir ist das Verzeichnis der laufenden Programmdatei (Symlinks aufgelöst).
func ExecutableDir() string {
	exe, err := os.Executable()
	if err != nil {
		return ""
	}
	if r, err := filepath.EvalSymlinks(exe); err == nil {
		exe = r
	}
	return filepath.Dir(exe)
}
