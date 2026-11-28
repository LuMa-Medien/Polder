package filesync

import (
	"os"
	"path/filepath"
	"testing"
)

// Zustandsdatei bindet Zielordner und lokalen Ordner (einmalige Übernahme bestehender Paare).
func TestStateMatchesLocalRoot(t *testing.T) {
	data, a, b := t.TempDir(), t.TempDir(), t.TempDir()
	open := func(local string) *Engine {
		e, err := Open(Config{ID: "p", LocalPath: local, RemoteFolderID: "r", DBPath: DBPath(data, "p")}, Deps{})
		must(t, err)
		return e
	}
	e := open(a)
	must(t, e.Close())
	if !StateMatches(data, "p", "r", a) || StateMatches(data, "p", "r", b) || StateMatches(data, "p", "r2", a) || StateMatches(data, "fehlt", "r", a) {
		t.Fatal("Bindung an Zielordner/lokalen Ordner falsch")
	}
	// Ältere Zustandsdatei ohne local_root: nur, wenn der Ordner schon abgeglichene Dateien enthält
	e = open(a)
	must(t, os.WriteFile(filepath.Join(a, "x.txt"), []byte("abc"), 0o644))
	fi, _ := os.Stat(filepath.Join(a, "x.txt"))
	must(t, e.db.putBase(&baseEntry{Path: "x.txt", Kind: "file", NodeID: "n", VersionID: "v", SHA256: "s", Size: 3, MTime: fi.ModTime().UnixNano()}))
	_, err := e.db.db.Exec(`DELETE FROM meta WHERE key = 'local_root'`)
	must(t, err)
	must(t, e.Close())
	if !StateMatches(data, "p", "r", a) {
		t.Fatal("Altbestand mit passenden Dateien nicht übernommen")
	}
	if StateMatches(data, "p", "r", b) || StateMatches(data, "p", "r", filepath.Join(a, "fehlt")) {
		t.Fatal("Altbestand an anderen Ordner gebunden")
	}
	// Öffnen schreibt local_root nach; ein anderer lokaler Ordner beginnt von vorn (kein Abgleich gegen fremden Stand)
	e = open(a)
	if len(e.base) != 1 {
		t.Fatalf("Stand verloren: %d", len(e.base))
	}
	must(t, e.Close())
	e = open(b)
	defer e.Close()
	if len(e.base) != 0 || !StateMatches(data, "p", "r", b) || StateMatches(data, "p", "r", a) {
		t.Fatalf("Stand nicht verworfen: %d", len(e.base))
	}
}
