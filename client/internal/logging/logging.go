// Package logging richtet das Protokoll des Agents ein: Text-Logs (slog) gleichzeitig auf
// stdout und in eine rotierende Datei (agent.log, 10 MB, 5 alte Dateien).
package logging

import (
	"bufio"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sync"
)

// Standardwerte der Rotation.
const (
	DefaultMaxBytes = 10 << 20
	DefaultKeep     = 5
	FileName        = "agent.log"
)

// RotatingFile ist ein io.Writer, der bei Überschreiten von MaxBytes rotiert
// (agent.log → agent.log.1 → … → agent.log.<Keep>).
type RotatingFile struct {
	Path     string
	MaxBytes int64
	Keep     int

	mu   sync.Mutex
	f    *os.File
	size int64
}

// OpenRotating öffnet (bzw. erstellt) die Logdatei.
func OpenRotating(path string, maxBytes int64, keep int) (*RotatingFile, error) {
	r := &RotatingFile{Path: path, MaxBytes: maxBytes, Keep: keep}
	if err := r.open(); err != nil {
		return nil, err
	}
	return r, nil
}

func (r *RotatingFile) open() error {
	if err := os.MkdirAll(filepath.Dir(r.Path), 0o750); err != nil {
		return err
	}
	f, err := os.OpenFile(r.Path, os.O_WRONLY|os.O_CREATE|os.O_APPEND, 0o640)
	if err != nil {
		return err
	}
	fi, err := f.Stat()
	if err != nil {
		f.Close()
		return err
	}
	r.f, r.size = f, fi.Size()
	return nil
}

// Write schreibt und rotiert bei Bedarf vorher.
func (r *RotatingFile) Write(p []byte) (int, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.f == nil {
		if err := r.open(); err != nil {
			return 0, err
		}
	}
	if r.MaxBytes > 0 && r.size+int64(len(p)) > r.MaxBytes && r.size > 0 {
		if err := r.rotate(); err != nil {
			return 0, err
		}
	}
	n, err := r.f.Write(p)
	r.size += int64(n)
	return n, err
}

func (r *RotatingFile) rotate() error {
	r.f.Close()
	r.f = nil
	for i := r.Keep; i >= 1; i-- {
		src := r.Path
		if i > 1 {
			src = fmt.Sprintf("%s.%d", r.Path, i-1)
		}
		dst := fmt.Sprintf("%s.%d", r.Path, i)
		if i == r.Keep {
			_ = os.Remove(dst)
		}
		_ = os.Rename(src, dst)
	}
	if r.Keep <= 0 {
		_ = os.Remove(r.Path)
	}
	return r.open()
}

// Close schließt die Datei.
func (r *RotatingFile) Close() error {
	r.mu.Lock()
	defer r.mu.Unlock()
	if r.f == nil {
		return nil
	}
	err := r.f.Close()
	r.f = nil
	return err
}

// Setup erzeugt einen Logger auf stdout (bzw. nur Datei, wenn quiet) und in dir/agent.log.
// Kann die Datei nicht geöffnet werden, wird nur auf stdout protokolliert.
func Setup(dir string, debug, quiet bool) (*slog.Logger, io.Closer) {
	level := slog.LevelInfo
	if debug {
		level = slog.LevelDebug
	}
	var writers []io.Writer
	if !quiet {
		writers = append(writers, os.Stdout)
	}
	var closer io.Closer = io.NopCloser(nil)
	if dir != "" {
		if rf, err := OpenRotating(filepath.Join(dir, FileName), DefaultMaxBytes, DefaultKeep); err == nil {
			writers = append(writers, rf)
			closer = rf
		} else {
			fmt.Fprintf(os.Stderr, "Logdatei nicht beschreibbar: %v\n", err)
		}
	}
	if len(writers) == 0 {
		writers = append(writers, io.Discard)
	}
	h := slog.NewTextHandler(io.MultiWriter(writers...), &slog.HandlerOptions{Level: level})
	return slog.New(h), closer
}

// Tail liefert die letzten n Zeilen der Logdatei (inklusive rotierter Vorgänger, falls nötig).
func Tail(dir string, n int) ([]string, error) {
	path := filepath.Join(dir, FileName)
	var lines []string
	files := []string{path}
	for i := 1; i <= DefaultKeep; i++ {
		files = append(files, fmt.Sprintf("%s.%d", path, i))
	}
	for _, p := range files {
		ls, err := readLines(p)
		if err != nil {
			if p == path {
				return nil, err
			}
			break
		}
		lines = append(ls, lines...)
		if len(lines) >= n {
			break
		}
	}
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return lines, nil
}

func readLines(path string) ([]string, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	var out []string
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64*1024), 1024*1024)
	for sc.Scan() {
		out = append(out, sc.Text())
	}
	return out, sc.Err()
}
