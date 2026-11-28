package platform

import (
	"os"
	"path/filepath"
	"testing"
)

// Ausweg ohne renameat2: über einen harten Link, ebenfalls ohne Ersetzen.
func TestLinkNoReplace(t *testing.T) {
	dir := t.TempDir()
	a, b, c := filepath.Join(dir, "a"), filepath.Join(dir, "b"), filepath.Join(dir, "c")
	_ = os.WriteFile(a, []byte("neu"), 0o600)
	_ = os.WriteFile(b, []byte("vorhanden"), 0o600)
	if err := linkNoReplace(a, b); err == nil {
		t.Fatal("vorhandenes Ziel ersetzt")
	}
	if got, _ := os.ReadFile(b); string(got) != "vorhanden" {
		t.Fatalf("Ziel verändert: %q", got)
	}
	if err := linkNoReplace(a, c); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Lstat(a); err == nil {
		t.Fatal("Quelle noch da")
	}
}

func TestIsMountPoint(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "ordner")
	if err := os.Mkdir(dir, 0o755); err != nil {
		t.Fatal(err)
	}
	if m, err := IsMountPoint(dir); err != nil || m {
		t.Fatalf("gewöhnlicher Ordner: %v %v", m, err)
	}
	if _, err := os.Stat("/proc/self"); err == nil {
		if m, err := IsMountPoint("/proc"); err != nil || !m {
			t.Fatalf("/proc: %v %v", m, err)
		}
	}
	if _, err := IsMountPoint(filepath.Join(dir, "fehlt")); err == nil {
		t.Fatal("fehlender Ordner ohne Fehler")
	}
}
