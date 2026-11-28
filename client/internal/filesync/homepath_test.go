package filesync

import (
	"errors"
	"path/filepath"
	"testing"
)

// Benutzerordner selbst und Einstellungs-/Autostart-Ordner darin sind als Sync-Ordner gesperrt.
func TestHomeReason(t *testing.T) {
	forbidden := map[string][]string{
		"linux": {"/home/max", "/home/max/.config/autostart", "/home/max/.ssh", "/home/max/.local/share/applications",
			"/var/home/max", "/var/home/max/.bashrc.d"},
		"darwin": {"/Users/max", "/Users/max/Library/LaunchAgents", "/users/MAX/library", "/Users/max/.zshrc.d"},
		"windows": {`C:\Users\Max`, `C:\Users\Max\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup`,
			`d:/users/max/appdata`, `C:\Users\Max\.ssh`},
	}
	allowed := map[string][]string{
		"linux":   {"/home/max/Dokumente", "/home/max/Projekte/.git", "/srv/daten", "/home"},
		"darwin":  {"/Users/max/Documents", "/Volumes/Daten/Fotos"},
		"windows": {`C:\Users\Max\Documents`, `D:\Projekte`, `C:\Users`},
	}
	for goos, list := range forbidden {
		for _, p := range list {
			if homeReason(goos, p) == "" {
				t.Errorf("%s %s erlaubt", goos, p)
			}
		}
	}
	for goos, list := range allowed {
		for _, p := range list {
			if r := homeReason(goos, p); r != "" {
				t.Errorf("%s %s gesperrt: %s", goos, p, r)
			}
		}
	}
}

func TestCheckHomePath(t *testing.T) {
	home := filepath.Join(t.TempDir(), "max")
	for _, p := range []string{home, filepath.Join(home, ".config", "autostart"), filepath.Join(home, "Library"), filepath.Dir(home)} {
		if err := CheckHomePath(p, home); !errors.Is(err, ErrLocalForbidden) {
			t.Errorf("%s: %v", p, err)
		}
	}
	if err := CheckHomePath(filepath.Join(home, "Dokumente"), home); err != nil {
		t.Error(err)
	}
	if err := CheckLocalPath("/home/max/.config/autostart"); !errors.Is(err, ErrLocalForbidden) {
		t.Error(err)
	}
}
