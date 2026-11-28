package proxyjobs

import (
	"errors"
	"os"
	"path/filepath"
	"slices"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

func touch(t *testing.T, p string, age time.Duration) {
	t.Helper()
	if err := os.WriteFile(p, []byte("x"), 0o600); err != nil {
		t.Fatal(err)
	}
	mt := time.Now().Add(-age)
	if err := os.Chtimes(p, mt, mt); err != nil {
		t.Fatal(err)
	}
}

func names(t *testing.T, dir string) []string {
	t.Helper()
	ents, _ := os.ReadDir(dir)
	var out []string
	for _, e := range ents {
		out = append(out, e.Name())
	}
	slices.Sort(out)
	return out
}

func TestCleanupAfterCrash(t *testing.T) {
	dir := t.TempDir()
	// junger angefangener Download (bleibt), alter (weg), Ausgaben und Fremdes (weg)
	touch(t, filepath.Join(dir, "job-a.orig"), time.Minute)
	touch(t, filepath.Join(dir, "job-a.orig.json"), time.Minute)
	touch(t, filepath.Join(dir, "job-a.out.mp4"), time.Minute)
	touch(t, filepath.Join(dir, "job-b.orig"), 7*time.Hour)
	touch(t, filepath.Join(dir, "job-b.orig.json"), 7*time.Hour)
	touch(t, filepath.Join(dir, "job-c.orig"), time.Minute) // ohne Metadaten
	touch(t, filepath.Join(dir, "job-a.orig.json.tmp"), time.Minute)
	touch(t, filepath.Join(dir, "irgendwas.tmp"), time.Minute)
	if err := os.Mkdir(filepath.Join(dir, "ordner"), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := Cleanup(dir, "", time.Now()); err != nil {
		t.Fatal(err)
	}
	if got := names(t, dir); !slices.Equal(got, []string{"job-a.orig", "job-a.orig.json"}) {
		t.Fatalf("nach dem Start: %v", got)
	}
	// neuer Auftrag: nur dessen Download bleibt
	touch(t, filepath.Join(dir, "job-d.orig"), time.Minute)
	touch(t, filepath.Join(dir, "job-d.orig.json"), time.Minute)
	if err := Cleanup(dir, "job-d", time.Now()); err != nil {
		t.Fatal(err)
	}
	if got := names(t, dir); !slices.Equal(got, []string{"job-d.orig", "job-d.orig.json"}) {
		t.Fatalf("neuer Auftrag: %v", got)
	}
	if err := Cleanup(filepath.Join(dir, "fehlt"), "", time.Now()); err != nil {
		t.Fatalf("fehlendes Verzeichnis: %v", err)
	}
	w := Work{Dir: dir, JobID: "job-d"}
	if err := w.Remove(); err != nil || len(names(t, dir)) != 0 {
		t.Fatalf("Remove: %v %v", err, names(t, dir))
	}
}

func TestValidJobID(t *testing.T) {
	for _, ok := range []string{"00000000-0000-4000-8000-000000000001", "abc_1"} {
		if !ValidJobID(ok) {
			t.Errorf("%q abgelehnt", ok)
		}
	}
	for _, bad := range []string{"", "../x", "a/b", `a\b`, ".x", "a b"} {
		if ValidJobID(bad) {
			t.Errorf("%q angenommen", bad)
		}
	}
}

func TestSpaceCheck(t *testing.T) {
	const gib = 1 << 30
	// 25 GB Original, nichts geladen, 10 min: Rest + 10 % (Abspielversion ~0,9 GB passt in den Puffer)
	if n := NeedBytes(25*gib, 0, 600_000); n != 25*gib+25*gib/10 {
		t.Fatalf("Bedarf %d", n)
	}
	// halb geladen: nur noch der Rest
	if n := NeedBytes(10*gib, 5*gib, 0); n != 5*gib+gib {
		t.Fatalf("halb: %d", n)
	}
	// kurzes Original, lange Dauer: geschätzte Abspielversion zählt
	if n := NeedBytes(100<<20, 0, 3_600_000); n < 6*gib {
		t.Fatalf("Schätzung %d", n)
	}
	disk := func(free uint64) func(string) (loadguard.Disk, error) {
		return func(string) (loadguard.Disk, error) { return loadguard.Disk{Total: 1000 * gib, Free: free}, nil }
	}
	lim := loadguard.Limits{MinFreeDiskMB: 1024} // 1 GiB müssen frei bleiben
	if err := CheckSpace("/x", 10*gib, lim, disk(12*gib)); err != nil {
		t.Fatalf("genug: %v", err)
	}
	err := CheckSpace("/x", 10*gib, lim, disk(10*gib+gib/2))
	var se *SpaceError
	if !errors.As(err, &se) || se.Need != 11*gib {
		t.Fatalf("zu wenig: %v", err)
	}
	if err := CheckSpace("/x", 10*gib, lim, func(string) (loadguard.Disk, error) { return loadguard.Disk{}, errors.New("x") }); err != nil {
		t.Fatalf("nicht messbar: %v", err)
	}
}
