package config

import (
	"os"
	"path/filepath"
	"runtime"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/platform"
)

func newStore(t *testing.T) *Store {
	d := t.TempDir()
	return NewStore(platform.Dirs{Config: filepath.Join(d, "c"), Data: filepath.Join(d, "d"), Log: filepath.Join(d, "l")})
}

func TestDefaultsAndStableInstallationID(t *testing.T) {
	s := newStore(t)
	c, err := s.EnsureSaved()
	if err != nil {
		t.Fatal(err)
	}
	if c.ServerURL != "" || c.LocalAPI.Addr != DefaultLocalAPIAddr || len(c.InstallationID) != 36 {
		t.Fatalf("%+v", c)
	}
	c2, _ := s.Load()
	if c2.InstallationID != c.InstallationID {
		t.Fatal("Installations-ID nicht stabil")
	}
	if _, err := s.Update(func(c *Config) error { c.DeviceID = "d1"; return nil }); err != nil {
		t.Fatal(err)
	}
	c3, _ := s.Load()
	if c3.DeviceID != "d1" || c3.InstallationID != c.InstallationID {
		t.Fatalf("%+v", c3)
	}
}

func TestToken(t *testing.T) {
	s := newStore(t)
	if tok, err := s.Token(); err != nil || tok != "" {
		t.Fatal(tok, err)
	}
	if err := s.SaveToken("lmc_abc"); err != nil {
		t.Fatal(err)
	}
	if tok, _ := s.Token(); tok != "lmc_abc" {
		t.Fatal(tok)
	}
	if runtime.GOOS != "windows" {
		fi, _ := os.Stat(filepath.Join(s.Dirs.Config, "token"))
		if fi.Mode().Perm() != 0o600 {
			t.Fatalf("Token-Rechte %v", fi.Mode().Perm())
		}
	}
	if err := s.DeleteToken(); err != nil {
		t.Fatal(err)
	}
	if tok, _ := s.Token(); tok != "" {
		t.Fatal("nicht gelöscht")
	}
}

func TestLocalAPIToken(t *testing.T) {
	s := newStore(t)
	c, _ := s.Load()
	a, err := s.EnsureLocalAPIToken(c)
	if err != nil || len(a) != 64 {
		t.Fatal(a, err)
	}
	b, _ := s.EnsureLocalAPIToken(c)
	if a != b {
		t.Fatal("Token muss stabil bleiben")
	}
	if r, _ := s.ReadLocalAPIToken(); r != a {
		t.Fatal(r)
	}
}

func TestNormalizeServerURL(t *testing.T) {
	cases := map[string]string{
		"cloud.example.org":                   "https://cloud.example.org",
		"https://cloud.example.org/":          "https://cloud.example.org",
		"https://cloud.example.org/api/v1":    "https://cloud.example.org",
		"http://127.0.0.1:8080/api/v1/":       "http://127.0.0.1:8080",
		"https://cloud.example.org/#/geraete": "https://cloud.example.org",
	}
	for in, want := range cases {
		got, err := NormalizeServerURL(in)
		if err != nil || got != want {
			t.Errorf("%q → %q (%v), erwartet %q", in, got, err, want)
		}
	}
	for _, bad := range []string{"ftp://x", "http://cloud.example.org", "https://u:p@cloud.example.org"} {
		if _, err := NormalizeServerURL(bad); err == nil {
			t.Error(bad)
		}
	}
	if APIBase("https://a/") != "https://a/api/v1" {
		t.Error("APIBase")
	}
}
