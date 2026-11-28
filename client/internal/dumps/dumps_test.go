package dumps

import (
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

type fakeRunner struct {
	have  map[string]bool
	fail  map[string]bool
	calls []string
}

func (f *fakeRunner) LookPath(name string) (string, error) {
	if f.have[name] {
		return "/usr/bin/" + name, nil
	}
	return "", exec.ErrNotFound
}

func (f *fakeRunner) Run(_ context.Context, out io.Writer, name string, args ...string) error {
	call := name + " " + strings.Join(args, " ")
	f.calls = append(f.calls, call)
	for k := range f.fail {
		if strings.Contains(call, k) {
			return errors.New("kaputt")
		}
	}
	switch name {
	case "pg_lsclusters":
		fmt.Fprintln(out, "17  main    5432 online postgres /var/lib/postgresql/17/main /var/log/postgresql/postgresql-17-main.log")
		fmt.Fprintln(out, "16  alt     5433 down   postgres /var/lib/postgresql/16/alt /var/log/postgresql/postgresql-16-alt.log")
	case "systemctl":
		return nil
	default:
		fmt.Fprintf(out, "-- Ausgabe von %s\n", call)
	}
	return nil
}

func readGz(t *testing.T, p string) string {
	f, err := os.Open(p)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	zr, err := gzip.NewReader(f)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := io.ReadAll(zr)
	return string(b)
}

func TestPackagesAndCleanup(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "polder-agent")
	r := &fakeRunner{have: map[string]bool{"pg_lsclusters": true, "mariadb-dump": true, "systemctl": true, "dpkg": true, "apt-mark": true}}
	// Datenbank-Dumps früherer Versionen werden entfernt (Datenbanken gehen jetzt direkt nach restic)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	_ = os.WriteFile(filepath.Join(dir, "postgresql-15-weg.sql.gz"), []byte("alt"), 0o600)
	_ = os.WriteFile(filepath.Join(dir, "mysql.sql.gz"), []byte("alt"), 0o600)
	res, err := (&Dumper{Dir: dir, Runner: r}).Run(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Warnings) != 0 || len(res.Files) != 2 {
		t.Fatalf("%+v", res)
	}
	for _, n := range []string{"postgresql-15-weg.sql.gz", "mysql.sql.gz"} {
		if _, err := os.Stat(filepath.Join(dir, n)); !os.IsNotExist(err) {
			t.Fatal("alter Dump nicht entfernt", n)
		}
	}
	fi, _ := os.Stat(dir)
	if fi.Mode().Perm() != 0o700 {
		t.Fatalf("Rechte %v", fi.Mode().Perm())
	}
	for _, c := range r.calls {
		if strings.Contains(c, "dump") || strings.Contains(c, "pg_") {
			t.Fatal("Datenbank-Programm aufgerufen:", c)
		}
	}
}

func TestPackageFailureKeepsOldAndWarns(t *testing.T) {
	dir := t.TempDir()
	_ = os.WriteFile(filepath.Join(dir, "apt-manual.txt"), []byte("letzter guter Stand"), 0o600)
	r := &fakeRunner{have: map[string]bool{"apt-mark": true}, fail: map[string]bool{"apt-mark": true}}
	res, err := (&Dumper{Dir: dir, Runner: r}).Run(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Warnings) != 1 || !strings.Contains(res.Warnings[0], "apt-mark") {
		t.Fatalf("%+v", res)
	}
	b, _ := os.ReadFile(filepath.Join(dir, "apt-manual.txt"))
	if string(b) != "letzter guter Stand" {
		t.Fatal("alte Liste überschrieben")
	}
	entries, _ := os.ReadDir(dir)
	for _, e := range entries {
		if strings.HasSuffix(e.Name(), ".tmp") {
			t.Fatal("Temp-Datei übrig")
		}
	}
}

func TestNothingInstalled(t *testing.T) {
	res, err := (&Dumper{Dir: t.TempDir(), Runner: &fakeRunner{}}).Run(context.Background())
	if err != nil || len(res.Files) != 0 || len(res.Warnings) != 0 {
		t.Fatal(res, err)
	}
}
