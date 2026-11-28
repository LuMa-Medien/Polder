//go:build !windows

package filesync

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// Ein Unterordner, den der Benutzer durch eine Verknüpfung ersetzt, darf nicht dazu führen, dass der
// Agent (root) außerhalb des Sync-Ordners schreibt.
func TestSymlinkedSubfolderNotFollowed(t *testing.T) {
	h := newHarness(t)
	outside := t.TempDir()
	h.write("sub/a.txt", "a")
	h.pass()

	must(t, os.RemoveAll(filepath.Join(h.root, "sub")))
	must(t, os.Symlink(outside, filepath.Join(h.root, "sub")))
	h.srv.PutFile(h.rootID, "sub/neu.txt", []byte("vom Server"), time.Now())

	_, _ = h.eng.Pass(context.Background(), true)
	_, _ = h.eng.Pass(context.Background(), true)
	entries, _ := os.ReadDir(outside)
	if len(entries) != 0 {
		t.Fatalf("außerhalb des Sync-Ordners geschrieben: %v", entries)
	}
}

// Wird der Sync-Ordner selbst durch eine Verknüpfung eines Benutzers ersetzt, gleicht der Agent nicht ab.
func TestSyncRootReplacedBySymlink(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root aussagekräftig (Verknüpfungen von root gelten als vertrauenswürdig)")
	}
	h := newHarness(t)
	h.write("a.txt", "a")
	h.pass()
	outside := t.TempDir()
	must(t, os.WriteFile(filepath.Join(outside, "geheim.txt"), []byte("nur root"), 0o600))
	h.srv.PutFile(h.rootID, "neu.txt", []byte("vom Server"), time.Now())

	moved := h.root + "-alt"
	must(t, os.Rename(h.root, moved))
	must(t, os.Symlink(outside, h.root))
	must(t, os.Lchown(h.root, 1000, 1000)) // Verknüpfung eines normalen Benutzers

	_, err := h.eng.Pass(context.Background(), true)
	if err == nil {
		t.Fatal("Abgleich über eine Verknüpfung des Benutzers erwartet einen Fehler")
	}
	if _, err := os.Stat(filepath.Join(outside, "neu.txt")); err == nil {
		t.Fatal("Datei in das Ziel der Verknüpfung geschrieben")
	}
	if _, ok := h.remoteContent("geheim.txt"); ok {
		t.Fatal("Datei aus dem Ziel der Verknüpfung hochgeladen")
	}
}

// Verknüpfungen von root (z. B. /var → /private/var auf macOS) bleiben erlaubt.
func TestSyncRootBehindRootSymlink(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root aussagekräftig")
	}
	h := newHarness(t)
	link := filepath.Join(t.TempDir(), "verknuepfung")
	must(t, os.Symlink(filepath.Dir(h.root), link))
	if err := platform.CheckTrustedDir(filepath.Join(link, filepath.Base(h.root))); err != nil {
		t.Fatalf("Verknüpfung von root abgelehnt: %v", err)
	}
	must(t, os.Lchown(link, 1000, 1000))
	err := platform.CheckTrustedDir(filepath.Join(link, filepath.Base(h.root)))
	if err == nil || !strings.Contains(err.Error(), "Verknüpfung") {
		t.Fatalf("Verknüpfung eines Benutzers erwartet einen Fehler, bekam %v", err)
	}
}

// Eine Datei, die zwischen Scan und Upload durch eine Verknüpfung ersetzt wird, wird nicht gelesen.
func TestOpenReadRefusesSymlink(t *testing.T) {
	h := newHarness(t)
	outside := filepath.Join(t.TempDir(), "geheim.txt")
	must(t, os.WriteFile(outside, []byte("nur root"), 0o600))
	must(t, os.Symlink(outside, filepath.Join(h.root, "x.txt")))
	r, err := os.OpenRoot(h.root)
	must(t, err)
	defer r.Close()
	h.eng.fsys = r
	defer func() { h.eng.fsys = nil }()
	if f, err := h.eng.openRead(filepath.Join(h.root, "x.txt")); err == nil {
		f.Close()
		t.Fatal("Verknüpfung wurde geöffnet")
	}
}

// Der Agent schreibt als root nur in Ordner, die dem Besitzer des Sync-Ordners gehören – wie der Besitzer
// selbst. Ein Unterordner von root (oder einem anderen Benutzer) im Sync-Ordner bleibt unangetastet.
func TestNoWriteIntoForeignOwnedSubfolder(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root aussagekräftig")
	}
	h := newHarness(t)
	must(t, os.Chown(h.root, 65534, 65534))
	must(t, os.Mkdir(filepath.Join(h.root, "vonroot"), 0o755)) // gehört root
	h.srv.PutFile(h.rootID, "vonroot/neu.txt", []byte("vom Server"), time.Now())
	h.srv.PutFile(h.rootID, "eigen.txt", []byte("vom Server"), time.Now())
	_, _ = h.eng.Pass(context.Background(), true)
	_, _ = h.eng.Pass(context.Background(), true)
	if _, err := os.Stat(filepath.Join(h.root, "vonroot", "neu.txt")); err == nil {
		t.Fatal("in einen Ordner von root geschrieben")
	}
	fi, err := os.Stat(filepath.Join(h.root, "eigen.txt"))
	if err != nil {
		t.Fatalf("Datei im eigenen Ordner fehlt: %v", err)
	}
	if platform.OwnerOf(filepath.Join(h.root, "eigen.txt")).UID != 65534 {
		t.Fatalf("Besitzer nicht übergeben: %v", fi.Sys())
	}
}
