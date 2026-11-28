package filesync

import (
	"bytes"
	"context"
	"errors"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

type harness struct {
	t      *testing.T
	srv    *fakeserver.Server
	root   string // lokaler Sync-Ordner
	trash  string // Test-Papierkorb
	rootID string // Fern-Ordner
	eng    *Engine
	now    time.Time
	trashd []string
	ci     bool
}

func newHarness(t *testing.T) *harness {
	t.Helper()
	h := &harness{t: t, srv: fakeserver.New()}
	t.Cleanup(h.srv.Close)
	dir := t.TempDir()
	h.root = filepath.Join(dir, "lokal")
	h.trash = filepath.Join(dir, "papierkorb")
	must(t, os.MkdirAll(h.root, 0o755))
	must(t, os.MkdirAll(h.trash, 0o755))
	h.rootID = h.srv.MkdirAll("", "Sync/Projekte")
	h.now = time.Now().Add(time.Hour) // Dateien gelten als „fertig geschrieben“
	h.open(filepath.Join(dir, "state.db"))
	return h
}

func (h *harness) open(db string) {
	ci := h.ci
	client := api.New(h.srv.URL(), fakeserver.Token)
	eng, err := Open(Config{ID: "paar1", LocalPath: h.root, RemoteFolderID: h.rootID, DBPath: db, DeviceName: "Laptop"},
		Deps{API: client, Logger: slog.New(slog.NewTextHandler(io.Discard, nil)), Now: func() time.Time { return h.now },
			CaseInsensitive: &ci,
			Trash: func(p, _ string) (string, error) {
				dst := filepath.Join(h.trash, filepath.Base(p)+"-"+time.Now().Format("150405.000000000"))
				h.trashd = append(h.trashd, filepath.Base(p))
				return dst, os.Rename(p, dst)
			}})
	must(h.t, err)
	h.t.Cleanup(func() { eng.Close() })
	h.eng = eng
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func (h *harness) write(rel, content string) {
	h.t.Helper()
	p := filepath.Join(h.root, filepath.FromSlash(rel))
	must(h.t, os.MkdirAll(filepath.Dir(p), 0o755))
	must(h.t, os.WriteFile(p, []byte(content), 0o644))
	// eindeutige, ältere mtime (sonst erkennt der Test gleiche mtime nicht als Änderung)
	mt := time.Now().Add(-time.Duration(len(content)+1) * time.Minute).Add(time.Duration(time.Now().UnixNano() % 1e9))
	must(h.t, os.Chtimes(p, mt, mt))
}

func (h *harness) read(rel string) (string, bool) {
	b, err := os.ReadFile(filepath.Join(h.root, filepath.FromSlash(rel)))
	if err != nil {
		return "", false
	}
	return string(b), true
}

func (h *harness) pass() Stats {
	h.t.Helper()
	st, err := h.eng.Pass(context.Background(), true)
	if err != nil {
		h.t.Fatalf("Pass: %v", err)
	}
	return st
}

func (h *harness) localTree() []string {
	var out []string
	_ = filepath.WalkDir(h.root, func(p string, d os.DirEntry, err error) error {
		if err != nil || p == h.root {
			return nil
		}
		rel, _ := filepath.Rel(h.root, p)
		rel = filepath.ToSlash(rel)
		if d.IsDir() {
			rel += "/"
		}
		out = append(out, rel)
		return nil
	})
	sort.Strings(out)
	return out
}

func (h *harness) remoteContent(rel string) (string, bool) {
	fi, ok := h.srv.Lookup(h.rootID, rel)
	if !ok {
		return "", false
	}
	return string(fi.Content), true
}

func (h *harness) countRequests(prefix string) int {
	h.srv.Mu.Lock()
	defer h.srv.Mu.Unlock()
	n := 0
	for _, r := range h.srv.RequestLog {
		if strings.HasPrefix(r, prefix) {
			n++
		}
	}
	return n
}

func equal(t *testing.T, got, want []string) {
	t.Helper()
	if strings.Join(got, "|") != strings.Join(want, "|") {
		t.Fatalf("\n got: %v\nwant: %v", got, want)
	}
}

func TestInitialSyncBothDirections(t *testing.T) {
	h := newHarness(t)
	h.write("a.txt", "lokal A")
	h.write("ordner/b.txt", "lokal B")
	h.write("leer/.keep", "")
	h.srv.PutFile(h.rootID, "c.txt", []byte("fern C"), time.Date(2024, 5, 1, 8, 0, 0, 0, time.UTC))
	h.srv.PutFile(h.rootID, "fern/d.txt", []byte("fern D"), time.Now())

	st := h.pass()
	if st.Uploaded != 3 || st.Downloaded != 2 {
		t.Fatalf("Stats: %+v", st)
	}
	want := []string{"a.txt", "c.txt", "fern/", "fern/d.txt", "leer/", "leer/.keep", "ordner/", "ordner/b.txt"}
	equal(t, h.localTree(), want)
	equal(t, h.srv.Tree(h.rootID), want)
	if c, _ := h.read("c.txt"); c != "fern C" {
		t.Fatalf("c.txt = %q", c)
	}
	fi, _ := os.Stat(filepath.Join(h.root, "c.txt"))
	if !fi.ModTime().Equal(time.Date(2024, 5, 1, 8, 0, 0, 0, time.UTC)) {
		t.Fatalf("mtime nicht übernommen: %v", fi.ModTime())
	}
	if c, _ := h.remoteContent("ordner/b.txt"); c != "lokal B" {
		t.Fatalf("ordner/b.txt fern = %q", c)
	}

	// zweiter Durchlauf: nichts zu tun
	before := h.countRequests("POST /api/v1/files/uploads")
	st = h.pass()
	if st.Changed() || st.Deferred != 0 {
		t.Fatalf("zweiter Durchlauf hat etwas getan: %+v", st)
	}
	if h.countRequests("POST /api/v1/files/uploads") != before {
		t.Fatal("unnötiger Upload")
	}
}

func TestLocalChangeUploadsNewVersion(t *testing.T) {
	h := newHarness(t)
	h.write("doc.txt", "v1")
	h.pass()
	v1, _ := h.srv.Lookup(h.rootID, "doc.txt")
	h.write("doc.txt", "version 2")
	st := h.pass()
	if st.Uploaded != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	v2, _ := h.srv.Lookup(h.rootID, "doc.txt")
	if v2.ID != v1.ID || v2.VersionID == v1.VersionID || string(v2.Content) != "version 2" {
		t.Fatalf("keine neue Version: %+v → %+v", v1, v2)
	}
}

func TestOnlyMtimeChangedNoUpload(t *testing.T) {
	h := newHarness(t)
	h.write("doc.txt", "gleich")
	h.pass()
	p := filepath.Join(h.root, "doc.txt")
	mt := time.Now().Add(-3 * time.Hour)
	must(t, os.Chtimes(p, mt, mt))
	st := h.pass()
	if st.Changed() {
		t.Fatalf("nur mtime geändert, trotzdem übertragen: %+v", st)
	}
}

func TestRemoteChangeDownloads(t *testing.T) {
	h := newHarness(t)
	h.write("doc.txt", "v1")
	h.pass()
	h.srv.PutFile(h.rootID, "doc.txt", []byte("vom Handy"), time.Date(2025, 1, 2, 3, 4, 5, 0, time.UTC))
	st := h.pass()
	if st.Downloaded != 1 || st.Uploaded != 0 {
		t.Fatalf("Stats: %+v", st)
	}
	if c, _ := h.read("doc.txt"); c != "vom Handy" {
		t.Fatalf("Inhalt %q", c)
	}
	if st := h.pass(); st.Changed() {
		t.Fatalf("danach unruhig: %+v", st)
	}
}

func TestConflictBothChanged(t *testing.T) {
	h := newHarness(t)
	h.write("bericht.docx", "basis")
	h.pass()
	h.srv.PutFile(h.rootID, "bericht.docx", []byte("fern geändert"), time.Now())
	h.write("bericht.docx", "lokal geändert")
	st := h.pass()
	if st.Conflicts != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	if c, _ := h.read("bericht.docx"); c != "fern geändert" {
		t.Fatalf("Original hat %q", c)
	}
	var conflictName string
	for _, p := range h.localTree() {
		if strings.HasPrefix(p, "bericht (Konflikt Laptop ") && strings.HasSuffix(p, ").docx") {
			conflictName = p
		}
	}
	if conflictName == "" {
		t.Fatalf("keine Konfliktkopie: %v", h.localTree())
	}
	if c, _ := h.read(conflictName); c != "lokal geändert" {
		t.Fatalf("Konfliktkopie hat %q", c)
	}
	if c, ok := h.remoteContent(conflictName); !ok || c != "lokal geändert" {
		t.Fatalf("Konfliktkopie nicht hochgeladen: %q %v", c, ok)
	}
	if c, _ := h.remoteContent("bericht.docx"); c != "fern geändert" {
		t.Fatalf("Fernstand überschrieben: %q", c)
	}
	if st := h.pass(); st.Changed() {
		t.Fatalf("danach unruhig: %+v", st)
	}
}

func TestBothCreatedSameContentNoConflict(t *testing.T) {
	h := newHarness(t)
	h.write("x.txt", "gleich")
	h.srv.PutFile(h.rootID, "x.txt", []byte("gleich"), time.Now())
	st := h.pass()
	if st.Conflicts != 0 || st.Uploaded != 0 || st.Downloaded != 0 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.localTree(), []string{"x.txt"})
}

func TestLocalDeleteTrashesRemote(t *testing.T) {
	h := newHarness(t)
	h.write("weg.txt", "x")
	h.write("bleibt.txt", "y")
	h.pass()
	must(t, os.Remove(filepath.Join(h.root, "weg.txt")))
	st := h.pass()
	if st.DeletedRemote != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"bleibt.txt"})
}

func TestLocalFolderDeleteOneRequest(t *testing.T) {
	h := newHarness(t)
	h.write("alt/a.txt", "a")
	h.write("alt/sub/b.txt", "b")
	h.pass()
	must(t, os.RemoveAll(filepath.Join(h.root, "alt")))
	before := h.countRequests("DELETE ")
	st := h.pass()
	if got := h.countRequests("DELETE ") - before; got != 1 {
		t.Fatalf("%d DELETE-Anfragen statt 1 (%+v)", got, st)
	}
	equal(t, h.srv.Tree(h.rootID), nil)
}

func TestRemoteDeleteMovesToTrash(t *testing.T) {
	h := newHarness(t)
	h.write("x.txt", "x")
	h.write("ordner/y.txt", "y")
	h.pass()
	fi, _ := h.srv.Lookup(h.rootID, "x.txt")
	h.srv.Trash(fi.ID)
	fo, _ := h.srv.Lookup(h.rootID, "ordner")
	h.srv.Trash(fo.ID)
	st := h.pass()
	if st.TrashedLocal != 2 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.localTree(), nil)
	sort.Strings(h.trashd)
	equal(t, h.trashd, []string{"ordner", "x.txt"})
}

func TestRemoteFolderDeletedButLocalNewFileKept(t *testing.T) {
	h := newHarness(t)
	h.write("ordner/alt.txt", "alt")
	h.pass()
	fo, _ := h.srv.Lookup(h.rootID, "ordner")
	h.srv.Trash(fo.ID)
	h.write("ordner/neu.txt", "neu")
	h.pass()
	h.pass()
	equal(t, h.localTree(), []string{"ordner/", "ordner/neu.txt"})
	equal(t, h.srv.Tree(h.rootID), []string{"ordner/", "ordner/neu.txt"})
}

func TestLocalDeletedRemoteChangedRestores(t *testing.T) {
	h := newHarness(t)
	h.write("x.txt", "v1")
	h.pass()
	must(t, os.Remove(filepath.Join(h.root, "x.txt")))
	h.srv.PutFile(h.rootID, "x.txt", []byte("v2 fern"), time.Now())
	h.pass()
	if c, _ := h.read("x.txt"); c != "v2 fern" {
		t.Fatalf("nicht wiederhergestellt: %q", c)
	}
}

func TestRemoteDeletedLocalChangedReuploads(t *testing.T) {
	h := newHarness(t)
	h.write("x.txt", "v1")
	h.pass()
	fi, _ := h.srv.Lookup(h.rootID, "x.txt")
	h.srv.Trash(fi.ID)
	h.write("x.txt", "lokal weiter bearbeitet")
	h.pass()
	if c, ok := h.remoteContent("x.txt"); !ok || c != "lokal weiter bearbeitet" {
		t.Fatalf("nicht neu hochgeladen: %q", c)
	}
	if len(h.trashd) != 0 {
		t.Fatal("lokale Fassung im Papierkorb")
	}
}

func TestLocalRenameDeduplicates(t *testing.T) {
	h := newHarness(t)
	big := strings.Repeat("0123456789", 100000)
	h.write("alt.bin", big)
	h.pass()
	h.srv.Mu.Lock()
	sent := h.srv.BytesReceived
	h.srv.Mu.Unlock()
	must(t, os.Rename(filepath.Join(h.root, "alt.bin"), filepath.Join(h.root, "neu.bin")))
	st := h.pass()
	if st.Uploaded != 1 || st.DeletedRemote != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	h.srv.Mu.Lock()
	got := h.srv.BytesReceived
	h.srv.Mu.Unlock()
	if got != sent {
		t.Fatalf("Umbenennen hat %d Bytes übertragen", got-sent)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"neu.bin"})
}

func TestRemoteRename(t *testing.T) {
	h := newHarness(t)
	h.write("a.txt", "inhalt")
	h.pass()
	fi, _ := h.srv.Lookup(h.rootID, "a.txt")
	sub := h.srv.MkdirAll(h.rootID, "unterordner")
	h.srv.Rename(fi.ID, sub, "b.txt")
	h.pass()
	equal(t, h.localTree(), []string{"unterordner/", "unterordner/b.txt"})
}

func TestResumeAfterAbort(t *testing.T) {
	h := newHarness(t)
	h.srv.Mu.Lock()
	h.srv.ChunkSize = 1 << 20
	h.srv.Mu.Unlock()
	data := bytes.Repeat([]byte("Polder"), (3<<20)/4+1000) // ~3 MiB
	p := filepath.Join(h.root, "gross.bin")
	must(t, os.WriteFile(p, data, 0o644))
	mt := time.Now().Add(-time.Hour)
	must(t, os.Chtimes(p, mt, mt))

	ctx, cancel := context.WithCancel(context.Background())
	h.srv.Mu.Lock()
	h.srv.FailPatch = func(_ string, off int64) bool {
		if off >= 2<<20 {
			cancel() // Verbindung bricht ab, nachdem 2 MiB angekommen sind
			return true
		}
		return false
	}
	h.srv.Mu.Unlock()
	if _, err := h.eng.Pass(ctx, true); err == nil {
		t.Fatal("Abbruch erwartet")
	}
	h.srv.Mu.Lock()
	h.srv.FailPatch = nil
	got := h.srv.BytesReceived
	h.srv.Mu.Unlock()
	if got != 2<<20 {
		t.Fatalf("vor dem Abbruch %d Bytes", got)
	}
	h.pass()
	h.srv.Mu.Lock()
	total := h.srv.BytesReceived
	h.srv.Mu.Unlock()
	if total != int64(len(data)) {
		t.Fatalf("insgesamt %d Bytes übertragen, erwartet %d (Wiederaufnahme)", total, len(data))
	}
	if c, _ := h.remoteContent("gross.bin"); c != string(data) {
		t.Fatal("Inhalt fern falsch")
	}
}

func TestFileInProgressDeferred(t *testing.T) {
	h := newHarness(t)
	h.now = time.Now() // echte Zeit: frisch geschriebene Datei ist „in Bearbeitung“
	p := filepath.Join(h.root, "schreibt.log")
	must(t, os.WriteFile(p, []byte("..."), 0o644))
	st := h.pass()
	if st.Deferred != 1 || st.Uploaded != 0 {
		t.Fatalf("Stats: %+v", st)
	}
	h.now = time.Now().Add(time.Minute)
	st = h.pass()
	if st.Uploaded != 1 {
		t.Fatalf("später nicht hochgeladen: %+v", st)
	}
}

func TestExcludedFilesIgnored(t *testing.T) {
	h := newHarness(t)
	h.write("~$bericht.docx", "lock")
	h.write("notiz.tmp", "tmp")
	h.write(".DS_Store", "x")
	h.write("Thumbs.db", "x")
	h.write("desktop.ini", "x")
	h.write(".~lock.tabelle.ods#", "x")
	h.write("echt.txt", "echt")
	h.pass()
	equal(t, h.srv.Tree(h.rootID), []string{"echt.txt"})
}

func TestStaleTempFilesRemoved(t *testing.T) {
	h := newHarness(t)
	must(t, os.WriteFile(filepath.Join(h.root, ".polder-sync-abc.tmp"), []byte("halb"), 0o600))
	h.pass()
	if _, err := os.Stat(filepath.Join(h.root, ".polder-sync-abc.tmp")); !os.IsNotExist(err) {
		t.Fatal("Temp-Datei nicht entfernt")
	}
}

func TestCursorInvalidRelists(t *testing.T) {
	h := newHarness(t)
	h.write("a.txt", "a")
	h.pass()
	must(t, h.eng.db.setMeta("cursor", "999999"))
	h.eng.cursor = "999999"
	h.srv.PutFile(h.rootID, "b.txt", []byte("b"), time.Now())
	st := h.pass()
	if st.Downloaded != 1 || st.Uploaded != 0 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.localTree(), []string{"a.txt", "b.txt"})
}

func TestRemoteRootMissingDeletesNothing(t *testing.T) {
	h := newHarness(t)
	h.write("wichtig.txt", "x")
	h.pass()
	h.srv.Trash(h.rootID)
	_, err := h.eng.Pass(context.Background(), true)
	if !errors.Is(err, ErrRemoteMissing) {
		t.Fatalf("Fehler %v", err)
	}
	equal(t, h.localTree(), []string{"wichtig.txt"})
}

func TestLocalRootMissingDeletesNothing(t *testing.T) {
	h := newHarness(t)
	h.write("wichtig.txt", "x")
	h.pass()
	must(t, os.RemoveAll(h.root))
	_, err := h.eng.Pass(context.Background(), true)
	if !errors.Is(err, ErrLocalMissing) {
		t.Fatalf("Fehler %v", err)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"wichtig.txt"})
}

func TestStateSurvivesRestart(t *testing.T) {
	h := newHarness(t)
	h.write("a.txt", "a")
	h.pass()
	db := h.eng.cfg.DBPath
	h.eng.Close()
	h.open(db)
	st := h.pass()
	if st.Changed() {
		t.Fatalf("nach Neustart: %+v", st)
	}
	h.srv.PutFile(h.rootID, "a.txt", []byte("neu"), time.Now())
	if st := h.pass(); st.Downloaded != 1 {
		t.Fatalf("Änderung nach Neustart nicht erkannt: %+v", st)
	}
}

func TestKindChangeFileToFolder(t *testing.T) {
	h := newHarness(t)
	h.write("ding", "datei")
	h.pass()
	must(t, os.Remove(filepath.Join(h.root, "ding")))
	h.write("ding/innen.txt", "jetzt Ordner")
	h.pass()
	h.pass()
	equal(t, h.srv.Tree(h.rootID), []string{"ding/", "ding/innen.txt"})
}

func TestConflictName(t *testing.T) {
	ts := time.Date(2026, 10, 16, 14, 3, 0, 0, time.Local)
	cases := map[string]string{
		"Bericht.docx": "Bericht (Konflikt Laptop 2026-10-16 14-03).docx",
		"README":       "README (Konflikt Laptop 2026-10-16 14-03)",
		".bashrc":      ".bashrc (Konflikt Laptop 2026-10-16 14-03)",
		"a.tar.gz":     "a.tar (Konflikt Laptop 2026-10-16 14-03).gz",
	}
	for in, want := range cases {
		if got := ConflictName(in, "Laptop", ts); got != want {
			t.Errorf("%s → %s, erwartet %s", in, got, want)
		}
	}
	if got := ConflictName("x.txt", `PC/1:2`, ts); !strings.Contains(got, "PC-1-2") {
		t.Errorf("Gerätename nicht bereinigt: %s", got)
	}
}

func TestManagerRunsPairAndSyncNow(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	rootID := srv.MkdirAll("", "Sync")
	dir := t.TempDir()
	local := filepath.Join(dir, "lokal")
	must(t, os.MkdirAll(local, 0o755))
	p := filepath.Join(local, "a.txt")
	must(t, os.WriteFile(p, []byte("a"), 0o644))
	mt := time.Now().Add(-time.Hour)
	must(t, os.Chtimes(p, mt, mt))
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	data := t.TempDir() // Datenverzeichnis des Agents liegt nie über einem Sync-Ordner
	m := NewManager(ctx, Options{API: api.New(srv.URL(), fakeserver.Token), DataDir: data, DeviceName: "PC",
		Logger: slog.New(slog.NewTextHandler(io.Discard, nil))})
	m.Apply([]api.SyncFolder{{ID: "p1", LocalPath: local, RemoteFolderID: rootID}}, 0, 0)
	waitFor(t, func() bool { _, ok := srv.Lookup(rootID, "a.txt"); return ok })
	srv.PutFile(rootID, "b.txt", []byte("b"), time.Now())
	m.SyncNow()
	waitFor(t, func() bool { _, err := os.Stat(filepath.Join(local, "b.txt")); return err == nil })
	st := m.Status()
	if len(st) != 1 || st[0].ID != "p1" {
		t.Fatalf("Status: %+v", st)
	}
	m.Apply(nil, 0, 0)
	if len(m.Status()) != 0 {
		t.Fatal("Paar nicht entfernt")
	}
	if _, err := os.Stat(DBPath(data, "p1")); !os.IsNotExist(err) {
		t.Fatal("Zustand des entfernten Paars nicht gelöscht")
	}
	m.Stop()
}

func waitFor(t *testing.T, cond func() bool) {
	t.Helper()
	deadline := time.Now().Add(15 * time.Second)
	for time.Now().Before(deadline) {
		if cond() {
			return
		}
		time.Sleep(50 * time.Millisecond)
	}
	t.Fatal("Zeitüberschreitung")
}

func TestCaseInsensitiveMatchesRemoteName(t *testing.T) {
	h := newHarness(t)
	h.ci = true
	h.eng.Close()
	h.open(h.eng.cfg.DBPath)
	h.write("Bericht.TXT", "gleich")
	h.srv.PutFile(h.rootID, "bericht.txt", []byte("gleich"), time.Now())
	st := h.pass()
	if st.Uploaded != 0 || st.Downloaded != 0 || st.Conflicts != 0 {
		t.Fatalf("Stats: %+v", st)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"bericht.txt"})
	// lokale Änderung landet als neue Version der vorhandenen Datei
	h.write("Bericht.TXT", "geändert lokal")
	if st := h.pass(); st.Uploaded != 1 {
		t.Fatalf("Stats: %+v", st)
	}
	if c, _ := h.remoteContent("bericht.txt"); c != "geändert lokal" {
		t.Fatal(c)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"bericht.txt"})
}

// Der Server lehnt mimeType mit Parametern („text/plain; charset=utf-8“) mit 422 ab; mime.TypeByExtension
// liefert sie für Texttypen. Sonst würde keine .txt-/.html-/.csv-Datei je hochgeladen.
func TestMimeOfOhneParameter(t *testing.T) {
	for _, name := range []string{"a.txt", "b.html", "c.css", "d.js", "e.json", "f.csv", "g.xml", "h.unbekannt123", "i"} {
		if m := mimeOf(name); m != "" && !mimeRe.MatchString(m) {
			t.Errorf("mimeOf(%q) = %q passt nicht zum Muster des Servers", name, m)
		}
	}
	if m := mimeOf("a.html"); m != "text/html" {
		t.Errorf("mimeOf(a.html) = %q", m)
	}
}

// War der Sync-Ordner ein Einhängepunkt und ist das Laufwerk nicht eingehängt, gleicht der Agent nicht ab: kein
// Löschen in der Cloud, kein Download auf das falsche Laufwerk. Wieder eingehängt läuft alles normal weiter.
func TestUnmountedSyncFolderDeletesNothing(t *testing.T) {
	h := newHarness(t)
	mounted := true
	h.eng.deps.IsMountPoint = func(string) (bool, error) { return mounted, nil }
	h.write("a.txt", "a")
	h.write("ordner/b.txt", "b")
	h.pass()
	// ausgehängt: der Einhängepunkt ist ein leerer Ordner
	tmp := filepath.Join(filepath.Dir(h.root), "platte")
	must(t, os.Rename(h.root, tmp))
	must(t, os.Mkdir(h.root, 0o755))
	mounted = false
	h.srv.PutFile(h.rootID, "neu.txt", []byte("neu"), time.Now())
	_, err := h.eng.Pass(context.Background(), true)
	if !errors.Is(err, ErrLocalMissing) {
		t.Fatalf("Fehler %v", err)
	}
	equal(t, h.srv.Tree(h.rootID), []string{"a.txt", "neu.txt", "ordner/", "ordner/b.txt"})
	equal(t, h.localTree(), nil)
	// wieder eingehängt
	must(t, os.Remove(h.root))
	must(t, os.Rename(tmp, h.root))
	mounted = true
	h.pass()
	equal(t, h.localTree(), []string{"a.txt", "neu.txt", "ordner/", "ordner/b.txt"})
	equal(t, h.srv.Tree(h.rootID), []string{"a.txt", "neu.txt", "ordner/", "ordner/b.txt"})
}
