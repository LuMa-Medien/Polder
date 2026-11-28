//go:build linux

package platform

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

var homeTrash = []string{".local", "share", "Trash"}

func TestFreedesktopTrash(t *testing.T) {
	dir := t.TempDir()
	home := filepath.Join(dir, "home")
	must := func(err error) {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
	}
	must(os.MkdirAll(home, 0o755))
	f := filepath.Join(dir, "sync", "Bericht 1.txt")
	must(os.MkdirAll(filepath.Dir(f), 0o755))
	for i := 0; i < 2; i++ {
		must(os.WriteFile(f, []byte("x"), 0o644))
		dst, err := freedesktopTrash(f, os.Getuid(), os.Getgid(), home, homeTrash)
		must(err)
		if _, err := os.Stat(dst); err != nil {
			t.Fatal(err)
		}
	}
	info, err := os.ReadFile(filepath.Join(home, ".local/share/Trash/info/Bericht 1.txt.trashinfo"))
	must(err)
	if !strings.Contains(string(info), "Path="+trashPathEscape(f)) || !strings.Contains(string(info), "%20") {
		t.Fatalf("%s", info)
	}
	if _, err := os.Stat(filepath.Join(home, ".local/share/Trash/files/Bericht 1.2.txt")); err != nil {
		t.Fatal("zweite Datei mit neuem Namen erwartet", err)
	}
}

// Verknüpfungen, die der Benutzer im Papierkorb-Pfad anlegt, werden nicht verfolgt (der Agent läuft als
// root und würde sonst z. B. Info-Dateien in /etc anlegen oder Dateien dorthin verschieben).
func TestTrashRefusesSymlinks(t *testing.T) {
	for _, link := range []string{".local", ".local/share/Trash", ".local/share/Trash/info", ".local/share/Trash/files"} {
		t.Run(link, func(t *testing.T) {
			dir := t.TempDir()
			home := filepath.Join(dir, "home")
			outside := filepath.Join(dir, "outside")
			for _, d := range []string{filepath.Join(home, ".local/share/Trash"), outside} {
				if err := os.MkdirAll(d, 0o755); err != nil {
					t.Fatal(err)
				}
			}
			lp := filepath.Join(home, link)
			_ = os.RemoveAll(lp)
			if err := os.Symlink(outside, lp); err != nil {
				t.Fatal(err)
			}
			f := filepath.Join(dir, "sync", "x.txt")
			_ = os.MkdirAll(filepath.Dir(f), 0o755)
			_ = os.WriteFile(f, []byte("x"), 0o644)
			if _, err := freedesktopTrash(f, os.Getuid(), os.Getgid(), home, homeTrash); err == nil {
				t.Fatal("Fehler erwartet")
			}
			if e, _ := os.ReadDir(outside); len(e) != 0 {
				t.Fatalf("Ziel der Verknüpfung beschrieben: %v", e)
			}
			if _, err := os.Stat(f); err != nil {
				t.Fatal("Datei sollte bleiben", err)
			}
		})
	}
}

func TestFallbackTrashRefusesSymlink(t *testing.T) {
	root := t.TempDir()
	outside := t.TempDir()
	if err := os.Symlink(outside, filepath.Join(root, FallbackTrashDir)); err != nil {
		t.Fatal(err)
	}
	f := filepath.Join(root, "a.txt")
	_ = os.WriteFile(f, []byte("x"), 0o644)
	if _, err := fallbackTrash(f, root); err == nil {
		t.Fatal("Fehler erwartet")
	}
	if e, _ := os.ReadDir(outside); len(e) != 0 {
		t.Fatalf("Ziel der Verknüpfung beschrieben: %v", e)
	}
}

// Als root: ein Papierkorb-Ordner eines anderen Benutzers wird nicht verwendet.
func TestTrashRefusesForeignOwner(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root")
	}
	dir := t.TempDir()
	home := filepath.Join(dir, "home")
	if err := os.MkdirAll(filepath.Join(home, ".local/share/Trash"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Chown(filepath.Join(home, ".local/share/Trash"), 2000, 2000); err != nil {
		t.Fatal(err)
	}
	f := filepath.Join(dir, "x.txt")
	_ = os.WriteFile(f, []byte("x"), 0o644)
	if _, err := freedesktopTrash(f, 1000, 1000, home, homeTrash); err == nil {
		t.Fatal("Fehler erwartet")
	}
}
