// Package dumps legt vor dem Backup die Paketlisten ab (Linux, Konzept 5.4: dpkg --get-selections,
// apt-mark showmanual). Ziel: /var/backups/polder-agent/ (0700). Fehler machen den Lauf zur Warnung.
//
// Datenbanken werden nicht mehr hier gedumpt, sondern je Datenbank direkt in restic gestreamt (Paket
// databases); Dump-Dateien früherer Versionen (*.sql.gz) entfernt cleanup.
package dumps

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

// DefaultDir ist das Zielverzeichnis der Dumps.
const DefaultDir = "/var/backups/polder-agent"

// Runner führt Programme aus (austauschbar für Tests).
type Runner interface {
	LookPath(name string) (string, error)
	// Run führt name aus; stdout geht nach out. Ein Exit-Code ≠ 0 ist ein Fehler mit stderr.
	Run(ctx context.Context, out io.Writer, name string, args ...string) error
}

// ExecRunner nutzt os/exec.
type ExecRunner struct{}

// LookPath sucht im PATH (zusätzlich in /usr/sbin und /sbin, die bei Diensten fehlen können).
func (ExecRunner) LookPath(name string) (string, error) {
	if p, err := exec.LookPath(name); err == nil {
		return p, nil
	}
	for _, dir := range []string{"/usr/sbin", "/sbin", "/usr/bin", "/bin"} {
		p := filepath.Join(dir, name)
		if fi, err := os.Stat(p); err == nil && !fi.IsDir() && fi.Mode()&0o111 != 0 {
			return p, nil
		}
	}
	return "", exec.ErrNotFound
}

// Run führt das Programm aus.
func (r ExecRunner) Run(ctx context.Context, out io.Writer, name string, args ...string) error {
	if p, err := r.LookPath(name); err == nil {
		name = p
	}
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Stdout = out
	var stderr bytes.Buffer
	cmd.Stderr = &limitedBuffer{buf: &stderr, max: 8192}
	cmd.WaitDelay = 10 * time.Second
	if err := cmd.Run(); err != nil {
		msg := strings.TrimSpace(stderr.String())
		if msg != "" {
			return fmt.Errorf("%s: %w: %s", filepath.Base(name), err, msg)
		}
		return fmt.Errorf("%s: %w", filepath.Base(name), err)
	}
	return nil
}

type limitedBuffer struct {
	buf *bytes.Buffer
	max int
}

func (l *limitedBuffer) Write(p []byte) (int, error) {
	if room := l.max - l.buf.Len(); room > 0 {
		if len(p) > room {
			l.buf.Write(p[:room])
		} else {
			l.buf.Write(p)
		}
	}
	return len(p), nil
}

// Result fasst die Dumps zusammen.
type Result struct {
	Files    []string // erzeugte Dateien
	Warnings []string // Fehlermeldungen (Lauf → warning)
}

// Dumper erstellt die Dumps.
type Dumper struct {
	Dir    string
	Runner Runner
}

// Run legt die Paketlisten ab. Nur Fehler beim Anlegen des Verzeichnisses
// werden als error geliefert; alles andere steht in Result.Warnings.
func (d *Dumper) Run(ctx context.Context) (*Result, error) {
	if d.Dir == "" {
		d.Dir = DefaultDir
	}
	if d.Runner == nil {
		d.Runner = ExecRunner{}
	}
	if err := os.MkdirAll(d.Dir, 0o700); err != nil {
		return nil, err
	}
	if err := os.Chmod(d.Dir, 0o700); err != nil {
		return nil, err
	}
	res := &Result{}
	keep := map[string]bool{}
	d.packages(ctx, res, keep)
	d.cleanup(keep)
	return res, nil
}

// cleanup entfernt Dateien, die es in diesem Lauf nicht mehr gab – auch Datenbank-Dumps früherer Versionen
// (*.sql.gz). Dateien, deren Erstellung fehlschlug, stehen in keep und bleiben als letzter guter Stand.
func (d *Dumper) cleanup(keep map[string]bool) {
	entries, err := os.ReadDir(d.Dir)
	if err != nil {
		return
	}
	for _, e := range entries {
		n := e.Name()
		ours := strings.HasSuffix(n, ".sql.gz") || n == "dpkg-selections.txt" || n == "apt-manual.txt" ||
			strings.HasSuffix(n, ".tmp")
		if ours && !keep[n] {
			_ = os.Remove(filepath.Join(d.Dir, n))
		}
	}
}

// write schreibt die Ausgabe eines Programms atomar (optional gzip) nach name.
func (d *Dumper) write(ctx context.Context, name string, gz bool, prog string, args ...string) error {
	final := filepath.Join(d.Dir, name)
	tmp := filepath.Join(d.Dir, "."+name+".tmp")
	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	var w io.Writer = f
	var zw *gzip.Writer
	if gz {
		zw, _ = gzip.NewWriterLevel(f, gzip.BestSpeed)
		w = zw
	}
	bw := bufio.NewWriterSize(w, 1<<20)
	runErr := d.Runner.Run(ctx, bw, prog, args...)
	flushErr := bw.Flush()
	var zErr error
	if zw != nil {
		zErr = zw.Close()
	}
	syncErr := f.Sync()
	closeErr := f.Close()
	if err := errors.Join(runErr, flushErr, zErr, syncErr, closeErr); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return os.Rename(tmp, final)
}

func (d *Dumper) packages(ctx context.Context, res *Result, keep map[string]bool) {
	if _, err := d.Runner.LookPath("dpkg"); err == nil {
		keep["dpkg-selections.txt"] = true
		if err := d.write(ctx, "dpkg-selections.txt", false, "dpkg", "--get-selections"); err != nil {
			res.Warnings = append(res.Warnings, "Paketliste: "+err.Error())
		} else {
			res.Files = append(res.Files, filepath.Join(d.Dir, "dpkg-selections.txt"))
		}
	}
	if _, err := d.Runner.LookPath("apt-mark"); err == nil {
		keep["apt-manual.txt"] = true
		if err := d.write(ctx, "apt-manual.txt", false, "apt-mark", "showmanual"); err != nil {
			res.Warnings = append(res.Warnings, "apt-mark: "+err.Error())
		} else {
			res.Files = append(res.Files, filepath.Join(d.Dir, "apt-manual.txt"))
		}
	}
}
