package restic

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

func TestFindPattern(t *testing.T) {
	if got := FindPattern(`/C/Users/Plan [v2]*?.txt`, "windows"); got != `/C/Users/Plan [[]v2][*][?].txt` {
		t.Fatal(got)
	}
	if got := FindPattern(`/home/a\b*`, "linux"); got != `/home/a[\\]b[*]` {
		t.Fatal(got)
	}
	if got := FindPattern("/etc/hosts", "darwin"); got != "/etc/hosts" {
		t.Fatal(got)
	}
}

func TestFindFileArgsAndParsing(t *testing.T) {
	r, log := fakeRunner(t, "ok")
	hits, err := r.FindFile(context.Background(), repo, "/C/a [1].txt", "windows")
	if err != nil {
		t.Fatal(err)
	}
	// nur Dateien mit genau diesem Pfad (kein Ordner, kein gleichnamiger Pfad darunter)
	if len(hits) != 1 {
		t.Fatalf("%+v", hits)
	}
	h := hits[strings.Repeat("b", 64)]
	if h.Size != 7 || !h.MTime.Equal(time.Date(2026, 10, 2, 10, 0, 0, 0, time.UTC)) {
		t.Fatalf("%+v", h)
	}
	b, _ := os.ReadFile(log)
	if !strings.Contains(string(b), "ARGS find --json --no-lock /C/a [[]1].txt\n") {
		t.Fatal(string(b))
	}
	if strings.Contains(string(b), "sehr-geheim") || strings.Contains(string(b), "lmc_geheim") {
		t.Fatal("Zugangsdaten in den Argumenten")
	}
	if _, err := parseFind([]byte("[kaputt"), "/x"); err == nil {
		t.Fatal("kaputte Ausgabe nicht erkannt")
	}
	if h, err := parseFind([]byte("[]\n"), "/x"); err != nil || len(h) != 0 {
		t.Fatal(h, err)
	}
}

// Mit echtem restic (lokales Repository statt rest-server; übersprungen ohne restic bzw. unter Windows).
func TestFindFileWithRealRestic(t *testing.T) {
	bin, err := exec.LookPath("restic")
	if err != nil || runtime.GOOS == "windows" {
		t.Skip("restic nicht installiert")
	}
	dir := t.TempDir()
	src := filepath.Join(dir, "src")
	_ = os.MkdirAll(filepath.Join(src, "docs"), 0o755)
	// ExtraEnv steht zuletzt und gilt damit statt des REST-Repositorys
	r := &Runner{Bin: bin, CacheDir: filepath.Join(dir, "cache"), ExtraEnv: []string{"RESTIC_REPOSITORY=" + filepath.Join(dir, "repo")}}
	ctx := context.Background()
	local := Repo{URL: "unbenutzt", Password: "test-passwort"}
	if err := r.Init(ctx, local); err != nil {
		t.Fatal(err)
	}
	name := filepath.Join(src, "docs", "a [1]*.txt")
	backup := func() {
		t.Helper()
		if _, err := r.output(ctx, local, "backup", "--host", "pc", src); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.WriteFile(name, []byte("eins"), 0o644)
	_ = os.WriteFile(filepath.Join(src, "docs", "a [1]x.txt"), []byte("anders"), 0o644)
	backup()
	_ = os.WriteFile(name, []byte("zwei!"), 0o644)
	backup()
	hits, err := r.FindFile(ctx, local, filepath.ToSlash(name), runtime.GOOS)
	if err != nil {
		t.Fatal(err)
	}
	sizes := map[int64]bool{}
	for _, h := range hits {
		sizes[h.Size] = true
	}
	if len(hits) != 2 || !sizes[4] || !sizes[5] {
		t.Fatalf("%+v", hits)
	}
}
