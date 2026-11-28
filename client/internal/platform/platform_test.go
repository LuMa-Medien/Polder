package platform

import (
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func writeSupply(t *testing.T, root, name string, kv map[string]string) {
	t.Helper()
	d := filepath.Join(root, name)
	if err := os.MkdirAll(d, 0o755); err != nil {
		t.Fatal(err)
	}
	for k, v := range kv {
		if err := os.WriteFile(filepath.Join(d, k), []byte(v+"\n"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

func TestLinuxOnAC(t *testing.T) {
	root := t.TempDir()
	if !linuxOnAC(root) {
		t.Fatal("ohne Stromquellen (Server) = Netzteil")
	}
	writeSupply(t, root, "BAT0", map[string]string{"type": "Battery", "status": "Discharging"})
	writeSupply(t, root, "AC", map[string]string{"type": "Mains", "online": "0"})
	if linuxOnAC(root) {
		t.Fatal("Akku entlädt sich")
	}
	writeSupply(t, root, "AC", map[string]string{"type": "Mains", "online": "1"})
	if !linuxOnAC(root) {
		t.Fatal("Netzteil angeschlossen")
	}
	root2 := t.TempDir()
	writeSupply(t, root2, "hidpp_battery_0", map[string]string{"type": "Battery", "scope": "Device", "status": "Discharging"})
	if !linuxOnAC(root2) {
		t.Fatal("Maus-Akku zählt nicht")
	}
	if !linuxOnAC(filepath.Join(root, "gibtsnicht")) {
		t.Fatal("unbekannt = Netzteil")
	}
}

func TestDarwinOnAC(t *testing.T) {
	if darwinOnAC("Now drawing from 'Battery Power'\n -InternalBattery-0 (id=1)\t80%; discharging") {
		t.Fatal("Akku")
	}
	if !darwinOnAC("Now drawing from 'AC Power'\n") {
		t.Fatal("Netzteil")
	}
}

func TestWriteSecretFile(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("Unix-Rechte")
	}
	p := filepath.Join(t.TempDir(), "token")
	if err := WriteSecretFile(p, []byte("geheim"), Readers{}); err != nil {
		t.Fatal(err)
	}
	fi, _ := os.Stat(p)
	if fi.Mode().Perm() != 0o600 {
		t.Fatalf("Rechte %v", fi.Mode().Perm())
	}
	// überschreiben ist atomar
	if err := WriteSecretFile(p, []byte("neu"), Readers{}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(p); string(b) != "neu" {
		t.Fatal(string(b))
	}
	if os.Geteuid() == 0 {
		if err := WriteSecretFile(p, []byte("x"), Readers{Group: "root"}); err != nil {
			t.Fatal(err)
		}
		fi, _ = os.Stat(p)
		if fi.Mode().Perm() != 0o640 {
			t.Fatalf("mit Gruppe: %v", fi.Mode().Perm())
		}
	}
	if err := WriteSecretFile(p, []byte("x"), Readers{Group: "gibt-es-nicht-xyz"}); err == nil {
		t.Fatal("unbekannte Gruppe")
	}
}

func TestFallbackTrash(t *testing.T) {
	root := t.TempDir()
	f := filepath.Join(root, "a.txt")
	_ = os.WriteFile(f, []byte("x"), 0o644)
	dst, err := fallbackTrash(f, root)
	if err != nil || !strings.Contains(dst, FallbackTrashDir) {
		t.Fatal(dst, err)
	}
}

func TestDirsEnvOverride(t *testing.T) {
	t.Setenv(EnvHome, "/tmp/x")
	d := DefaultDirs()
	if d.Config != filepath.Join("/tmp/x", "config") || d.Data != filepath.Join("/tmp/x", "data") {
		t.Fatalf("%+v", d)
	}
}

func TestCheckProtectedExecutable(t *testing.T) {
	if runtime.GOOS == "windows" || os.Geteuid() != 0 {
		t.Skip("nur Unix als root")
	}
	dir := t.TempDir()
	exe := filepath.Join(dir, "polder-agent")
	if err := os.WriteFile(exe, []byte("x"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := CheckProtectedExecutable(exe); err != nil {
		t.Fatalf("geschützt abgelehnt: %v", err)
	}
	_ = os.Chmod(dir, 0o777)
	if CheckProtectedExecutable(exe) == nil {
		t.Fatal("Ordner für alle schreibbar angenommen")
	}
	_ = os.Chmod(dir, 0o755)
	_ = os.Chown(exe, 1000, 1000)
	if CheckProtectedExecutable(exe) == nil {
		t.Fatal("Programm eines Benutzers angenommen")
	}
}
