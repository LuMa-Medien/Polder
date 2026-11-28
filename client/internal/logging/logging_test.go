package logging

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestRotationAndTail(t *testing.T) {
	dir := t.TempDir()
	r, err := OpenRotating(filepath.Join(dir, FileName), 200, 2)
	if err != nil {
		t.Fatal(err)
	}
	for i := 0; i < 30; i++ {
		fmt.Fprintf(r, "Zeile %02d ............\n", i)
	}
	r.Close()
	if _, err := os.Stat(filepath.Join(dir, FileName+".2")); err != nil {
		t.Fatal("rotierte Datei fehlt")
	}
	if _, err := os.Stat(filepath.Join(dir, FileName+".3")); !os.IsNotExist(err) {
		t.Fatal("mehr als Keep Dateien")
	}
	lines, err := Tail(dir, 12)
	if err != nil {
		t.Fatal(err)
	}
	if len(lines) != 12 || !strings.HasPrefix(lines[11], "Zeile 29") || !strings.HasPrefix(lines[0], "Zeile 18") {
		t.Fatalf("%q", lines)
	}
}

func TestSetupWritesFile(t *testing.T) {
	dir := t.TempDir()
	log, c := Setup(dir, false, true)
	log.Info("Hallo", "x", 1)
	c.Close()
	b, _ := os.ReadFile(filepath.Join(dir, FileName))
	if !strings.Contains(string(b), "Hallo") {
		t.Fatal(string(b))
	}
}
