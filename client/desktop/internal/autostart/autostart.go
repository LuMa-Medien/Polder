// Package autostart schaltet den Start der Oberfläche beim Anmelden ein und aus
// (Windows: Run-Schlüssel, macOS: LaunchAgent, Linux: XDG-Autostart).
//
// Die Oberfläche startet dabei mit „--minimized“: ohne Fenster im Infobereich (Windows) bzw. als
// minimiertes Fenster (macOS/Linux). Die Sicherung selbst läuft im Dienst und ist davon unabhängig.
package autostart

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
)

// MinimizedFlag startet die Oberfläche ohne sichtbares Fenster.
const MinimizedFlag = "--minimized"

// Namen der Einträge.
const (
	// WindowsValue ist der Name des Run-Eintrags (Installer und Oberfläche verwenden denselben).
	WindowsValue = "Polder"
	// MacLabel ist das Label des LaunchAgents.
	MacLabel = "com.lumamedien.polder"
	// LinuxFile ist die .desktop-Datei im Autostart-Ordner.
	LinuxFile = "polder.desktop"
)

// Manager schaltet den Autostart.
type Manager interface {
	// Enabled meldet, ob die Oberfläche beim Anmelden startet.
	Enabled() (bool, error)
	// Set schaltet den Autostart ein oder aus.
	Set(enabled bool) error
}

// MacPlist liefert den LaunchAgent (startet die Programmdatei direkt, minimiert, nur in der grafischen Sitzung).
func MacPlist(exe string) string {
	esc := func(s string) string {
		return strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;").Replace(s)
	}
	return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>Label</key>
	<string>` + MacLabel + `</string>
	<key>ProgramArguments</key>
	<array>
		<string>` + esc(exe) + `</string>
		<string>` + MinimizedFlag + `</string>
	</array>
	<key>RunAtLoad</key>
	<true/>
	<key>KeepAlive</key>
	<false/>
	<key>LimitLoadToSessionType</key>
	<string>Aqua</string>
	<key>ProcessType</key>
	<string>Interactive</string>
</dict>
</plist>
`
}

// DesktopEntry liefert die .desktop-Datei für den XDG-Autostart.
func DesktopEntry(exe string) string {
	// Exec: Leerzeichen/Sonderzeichen in Anführungszeichen, \ und " maskieren (Desktop-Entry-Spezifikation)
	q := `"` + strings.NewReplacer(`\`, `\\`, `"`, `\"`, "`", "\\`", "$", `\$`).Replace(exe) + `"`
	return "[Desktop Entry]\nType=Application\nName=Polder\nComment=Backups und Datei-Sync für Polder\n" +
		"Exec=" + q + " " + MinimizedFlag + "\nIcon=polder\nTerminal=false\nX-GNOME-Autostart-enabled=true\n"
}

// ApprovedDisabled wertet einen Wert unter …\Explorer\StartupApproved\Run aus: Windows (Task-Manager,
// Einstellungen → Apps → Autostart) merkt sich dort je Benutzer, ob ein Run-Eintrag – auch einer aus
// HKLM – ausgeschaltet wurde. Erstes Byte: 02/06 = aktiv, 03 (ungerade) = deaktiviert.
func ApprovedDisabled(b []byte) bool { return len(b) > 0 && b[0]&1 == 1 }

// ApprovedValue ist der 12-Byte-Wert für „deaktiviert“ (Byte 0 = 3, danach FILETIME; 0 genügt).
func ApprovedValue(disabled bool) []byte {
	b := make([]byte, 12)
	if disabled {
		b[0] = 3
	} else {
		b[0] = 2
	}
	return b
}

// FileManager hält eine Datei vor (macOS/Linux): vorhanden = Autostart an.
type FileManager struct {
	Path    string
	Content func() string
}

// Enabled: Datei vorhanden.
func (m FileManager) Enabled() (bool, error) {
	_, err := os.Stat(m.Path)
	switch {
	case err == nil:
		return true, nil
	case errors.Is(err, fs.ErrNotExist):
		return false, nil
	default:
		return false, err
	}
}

// Set legt die Datei an (atomar) bzw. löscht sie.
func (m FileManager) Set(enabled bool) error {
	if !enabled {
		if err := os.Remove(m.Path); err != nil && !errors.Is(err, fs.ErrNotExist) {
			return err
		}
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(m.Path), 0o755); err != nil {
		return err
	}
	tmp := m.Path + ".tmp"
	if err := os.WriteFile(tmp, []byte(m.Content()), 0o644); err != nil {
		return err
	}
	if err := os.Rename(tmp, m.Path); err != nil {
		_ = os.Remove(tmp)
		return fmt.Errorf("autostart entry not writable: %w", err)
	}
	return nil
}
