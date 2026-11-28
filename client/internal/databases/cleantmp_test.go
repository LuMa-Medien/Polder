package databases

import (
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"
)

// Liegengebliebene Zugangs- und Auftragsdateien verschwinden beim Start, laufende (junge) und fremde bleiben.
func TestCleanTmp(t *testing.T) {
	dir := t.TempDir()
	old := time.Now().Add(-2 * time.Hour)
	for _, n := range []string{"my-a.cnf", "pgpass-b", "job-c.json", "anderes.txt", "my-jung.cnf"} {
		p := filepath.Join(dir, n)
		if err := os.WriteFile(p, []byte("geheim"), 0o600); err != nil {
			t.Fatal(err)
		}
		if n != "my-jung.cnf" {
			_ = os.Chtimes(p, old, old)
		}
	}
	CleanTmp(dir, time.Hour)
	entries, _ := os.ReadDir(dir)
	var got []string
	for _, e := range entries {
		got = append(got, e.Name())
	}
	sort.Strings(got)
	if strings.Join(got, "|") != "anderes.txt|my-jung.cnf" {
		t.Fatalf("übrig: %v", got)
	}
	CleanTmp(filepath.Join(dir, "fehlt"), time.Hour) // kein Fehler ohne Verzeichnis
}
