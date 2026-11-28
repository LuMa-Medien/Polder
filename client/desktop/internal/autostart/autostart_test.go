//go:build !windows

package autostart

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLinuxAutostartRoundTrip(t *testing.T) {
	home := t.TempDir()
	exe := `/opt/Polder/polder "cloud"`
	m := newForHome(exe, home, "", false)

	if on, err := m.Enabled(); err != nil || on {
		t.Fatalf("Anfang: %v %v", on, err)
	}
	if err := m.Set(true); err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(home, ".config", "autostart", LinuxFile)
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(b), `Exec="/opt/Polder/polder \"cloud\"" --minimized`) {
		t.Errorf("Exec-Zeile falsch:\n%s", b)
	}
	if on, _ := m.Enabled(); !on {
		t.Error("sollte eingeschaltet sein")
	}
	if err := m.Set(true); err != nil { // idempotent
		t.Fatal(err)
	}
	if err := m.Set(false); err != nil {
		t.Fatal(err)
	}
	if on, _ := m.Enabled(); on {
		t.Error("sollte ausgeschaltet sein")
	}
	if err := m.Set(false); err != nil { // idempotent
		t.Fatal(err)
	}
	if _, err := os.Stat(path + ".tmp"); err == nil {
		t.Error("temporäre Datei übrig")
	}
}

func TestXDGConfigHome(t *testing.T) {
	home, xdg := t.TempDir(), t.TempDir()
	m := newForHome("/x/polder", home, xdg, false)
	if err := m.Set(true); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(xdg, "autostart", LinuxFile)); err != nil {
		t.Error(err)
	}
	// relative Werte ignoriert die Spezifikation
	m = newForHome("/x/polder", home, "relativ", false)
	if err := m.Set(true); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(home, ".config", "autostart", LinuxFile)); err != nil {
		t.Error(err)
	}
}

func TestMacLaunchAgent(t *testing.T) {
	home := t.TempDir()
	exe := "/Applications/Polder.app/Contents/MacOS/Polder"
	m := newForHome(exe, home, "", true)
	if err := m.Set(true); err != nil {
		t.Fatal(err)
	}
	b, err := os.ReadFile(filepath.Join(home, "Library", "LaunchAgents", MacLabel+".plist"))
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"<string>" + MacLabel + "</string>", "<string>" + exe + "</string>", "<string>--minimized</string>", "<key>RunAtLoad</key>", "Aqua"} {
		if !strings.Contains(string(b), want) {
			t.Errorf("plist ohne %q:\n%s", want, b)
		}
	}
	if on, _ := m.Enabled(); !on {
		t.Error("sollte eingeschaltet sein")
	}
}

func TestMacPlistEscapesXML(t *testing.T) {
	if p := MacPlist("/a&b/<x>"); !strings.Contains(p, "/a&amp;b/&lt;x&gt;") {
		t.Errorf("nicht maskiert:\n%s", p)
	}
}

func TestApprovedValue(t *testing.T) {
	if !ApprovedDisabled(ApprovedValue(true)) || ApprovedDisabled(ApprovedValue(false)) {
		t.Error("ApprovedValue/ApprovedDisabled passen nicht zusammen")
	}
	// reale Werte des Task-Managers
	for b, want := range map[byte]bool{0x02: false, 0x06: false, 0x03: true, 0x07: true} {
		if got := ApprovedDisabled([]byte{b, 0, 0, 0}); got != want {
			t.Errorf("0x%02x: %v", b, got)
		}
	}
	if ApprovedDisabled(nil) {
		t.Error("leer = aktiv")
	}
	if len(ApprovedValue(true)) != 12 {
		t.Error("12 Byte erwartet")
	}
}
