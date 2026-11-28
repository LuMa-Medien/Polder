package restic

import (
	"context"
	"os"
	"strings"
	"testing"
)

// Das Muster richtet sich nach dem Betriebssystem der Quelle (des gesicherten Geräts), nicht nach dem des Geräts,
// auf dem gesucht wird.
func TestFindFilePatternFollowsSource(t *testing.T) {
	if FindPattern(`/home/a\b`, "macos") != `/home/a[\\]b` || FindPattern(`/C/a\b`, "windows") != `/C/a\b` {
		t.Fatal("Muster je Quelle falsch")
	}
	old := runtimeGOOS
	defer func() { runtimeGOOS = old }()
	runtimeGOOS = "linux"
	r, log := fakeRunner(t, "ok")
	if _, err := r.FindFile(context.Background(), repo, `/home/max/a\b*.txt`, "linux"); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(log)
	if !strings.Contains(string(b), `ARGS find --json --no-lock /home/max/a[\\]b[*].txt`+"\n") {
		t.Fatal(string(b))
	}
	// unter Windows ist ein Backslash im Muster immer ein Trennzeichen: nicht suchbar, kein restic-Aufruf
	runtimeGOOS = "windows"
	r, log = fakeRunner(t, "ok")
	hits, err := r.FindFile(context.Background(), repo, `/home/max/a\b.txt`, "linux")
	if err != nil || len(hits) != 0 {
		t.Fatal(hits, err)
	}
	if b, _ := os.ReadFile(log); strings.Contains(string(b), "find") {
		t.Fatal(string(b))
	}
}
