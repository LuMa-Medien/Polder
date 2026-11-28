//go:build !windows

package filesync

import (
	"context"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"testing"
	"time"
)

// Ein in der Cloud gelöschter Ordner geht nur dann als Ganzes in den Papierkorb, wenn er nichts enthält, was es
// nur lokal gibt: Verknüpfungen und vom Sync ausgeschlossene Dateien bleiben samt Ordner liegen, abgeglichene
// Dateien gehen einzeln in den Papierkorb, der Ordner wird in der Cloud neu angelegt.
func TestRemoteFolderDeletedKeepsLocalOnlyEntries(t *testing.T) {
	h := newHarness(t)
	h.write("ordner/alt.txt", "alt")
	h.write("ordner/notiz.tmp", "nur lokal")
	must(t, os.Symlink("/etc/hostname", filepath.Join(h.root, "ordner", "link")))
	must(t, syscall.Mkfifo(filepath.Join(h.root, "ordner", "fifo"), 0o600))
	h.pass()
	equal(t, h.srv.Tree(h.rootID), []string{"ordner/", "ordner/alt.txt"})
	fo, _ := h.srv.Lookup(h.rootID, "ordner")
	h.srv.Trash(fo.ID)
	h.pass()
	h.pass()
	equal(t, h.localTree(), []string{"ordner/", "ordner/fifo", "ordner/link", "ordner/notiz.tmp"})
	equal(t, h.trashd, []string{"alt.txt"})
	equal(t, h.srv.Tree(h.rootID), []string{"ordner/"})
}

// Beiwerk (.DS_Store, Thumbs.db, desktop.ini) hält einen gelöschten Ordner nicht fest.
func TestRemoteFolderDeletedWithJunkOnly(t *testing.T) {
	h := newHarness(t)
	h.write("ordner/alt.txt", "alt")
	h.write("ordner/.DS_Store", "x")
	h.write("ordner/Thumbs.db", "x")
	h.pass()
	fo, _ := h.srv.Lookup(h.rootID, "ordner")
	h.srv.Trash(fo.ID)
	st := h.pass()
	if st.TrashedLocal != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.localTree(), nil)
	equal(t, h.trashd, []string{"ordner"})
}

// Der lokale Stand kann veraltet sein (kein Scan seit der letzten Änderung, z. B. ohne Dateisystem-Ereignisse).
// Eine inzwischen angelegte Datei geht trotzdem nicht mit dem in der Cloud gelöschten Ordner in den Papierkorb.
func TestRemoteFolderDeletedStaleScanKeepsNewFile(t *testing.T) {
	h := newHarness(t)
	h.write("ordner/alt.txt", "alt")
	h.pass()
	h.pass() // ohne Änderungen: der Scan bleibt für den nächsten Durchlauf stehen
	fo, _ := h.srv.Lookup(h.rootID, "ordner")
	h.srv.Trash(fo.ID)
	h.write("ordner/neu.txt", "neu, noch nicht in der Cloud")
	st, err := h.eng.Pass(context.Background(), false)
	must(t, err)
	if c, ok := h.read("ordner/neu.txt"); !ok || c != "neu, noch nicht in der Cloud" {
		t.Fatalf("neue Datei weg (%+v, Papierkorb %v)", st, h.trashd)
	}
	for i := 0; i < 3; i++ {
		_, err = h.eng.Pass(context.Background(), false)
		must(t, err)
	}
	equal(t, h.localTree(), []string{"ordner/", "ordner/neu.txt"})
	equal(t, h.srv.Tree(h.rootID), []string{"ordner/", "ordner/neu.txt"})
	equal(t, h.trashd, []string{"alt.txt"})
}

// An die Stelle einer lokalen Verknüpfung schreibt der Sync keine Datei aus der Cloud.
func TestRemoteFileDoesNotReplaceLocalSymlink(t *testing.T) {
	h := newHarness(t)
	must(t, os.Symlink("/etc/hostname", filepath.Join(h.root, "link")))
	h.srv.PutFile(h.rootID, "link", []byte("vom Server"), time.Now())
	h.pass()
	h.pass()
	fi, err := os.Lstat(filepath.Join(h.root, "link"))
	if err != nil || fi.Mode()&os.ModeSymlink == 0 {
		t.Fatalf("Verknüpfung ersetzt: %v %v", fi, err)
	}
}

// Wird in der Cloud aus einem Ordner eine Datei, während der lokale Ordner noch eine neue Datei enthält, bleibt
// der lokale Ordner als Konfliktkopie erhalten (statt samt neuer Datei in den Papierkorb zu gehen).
func TestRemoteFolderReplacedByFileKeepsLocalFolder(t *testing.T) {
	h := newHarness(t)
	h.write("x/a.txt", "a")
	h.pass()
	fo, _ := h.srv.Lookup(h.rootID, "x")
	h.srv.Trash(fo.ID)
	h.srv.PutFile(h.rootID, "x", []byte("jetzt eine Datei"), time.Now())
	h.write("x/neu.txt", "neu")
	// der erste Durchlauf endet mit einem Fehler beim Hochladen von x/neu.txt (x ist nun eine Datei), der zweite
	// lädt die Konfliktkopie hoch
	_, _ = h.eng.Pass(context.Background(), true)
	h.pass()
	if c, _ := h.read("x"); c != "jetzt eine Datei" {
		t.Fatalf("Fernstand nicht am Originalnamen: %q", c)
	}
	var kopie string
	for _, p := range h.localTree() {
		if strings.HasPrefix(p, "x (Konflikt Laptop ") && strings.HasSuffix(p, "/neu.txt") {
			kopie = p
		}
	}
	if kopie == "" {
		t.Fatalf("Konfliktkopie des Ordners fehlt: %v", h.localTree())
	}
	if c, ok := h.remoteContent(kopie); !ok || c != "neu" {
		t.Fatalf("Konfliktkopie nicht hochgeladen: %v", h.srv.Tree(h.rootID))
	}
	sort.Strings(h.trashd)
	for _, n := range h.trashd {
		if n != "a.txt" {
			t.Fatalf("Papierkorb: %v", h.trashd)
		}
	}
}
