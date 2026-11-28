//go:build !windows

package config

import (
	"os"
	"path/filepath"
	"testing"
)

// Eine vorab angelegte Temp-Datei (oder Verknüpfung) darf beim Speichern nicht beschrieben werden
// (Windows: unter %ProgramData% darf jeder Benutzer Dateien anlegen).
func TestSaveIgnoresPlantedTempFile(t *testing.T) {
	s := newStore(t)
	if _, err := s.EnsureSaved(); err != nil {
		t.Fatal(err)
	}
	outside := filepath.Join(t.TempDir(), "fremd")
	if err := os.WriteFile(outside, []byte("unverändert"), 0o666); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(outside, filepath.Join(s.Dirs.Config, "config.json.tmp")); err != nil {
		t.Fatal(err)
	}
	if _, err := s.Update(func(c *Config) error { c.DeviceName = "neu"; return nil }); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(outside); string(b) != "unverändert" {
		t.Fatalf("Ziel der Temp-Datei beschrieben: %q", b)
	}
	fi, err := os.Lstat(filepath.Join(s.Dirs.Config, "config.json"))
	if err != nil || !fi.Mode().IsRegular() {
		t.Fatalf("config.json: %v %v", fi, err)
	}
}

// Als root: config.json und token, die ein anderer Benutzer schreiben kann, werden nicht verwendet
// (resticPath, serverUrl, localApi.allowUser bzw. ein fremdes Token).
func TestUntrustedFilesIgnored(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root")
	}
	s := newStore(t)
	if err := os.MkdirAll(s.Dirs.Config, 0o755); err != nil {
		t.Fatal(err)
	}
	cfg := filepath.Join(s.Dirs.Config, "config.json")
	if err := os.WriteFile(cfg, []byte(`{"serverUrl":"https://boese.example","resticPath":"/tmp/x"}`), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.Chown(cfg, 1000, 1000); err != nil {
		t.Fatal(err)
	}
	tok := filepath.Join(s.Dirs.Config, "token")
	if err := os.WriteFile(tok, []byte("lmc_fremd\n"), 0o666); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(tok, 0o666); err != nil {
		t.Fatal(err)
	}
	c, err := s.Load()
	if err != nil {
		t.Fatal(err)
	}
	if c.ResticPath != "" || c.ServerURL != "" {
		t.Fatalf("ungeschützte config.json verwendet: %+v", c)
	}
	if got, _ := s.Token(); got != "" {
		t.Fatalf("ungeschütztes Token verwendet: %q", got)
	}
	if len(s.Quarantined()) != 2 {
		t.Fatalf("Quarantäne: %v", s.Quarantined())
	}
}
