package proxyjobs

import (
	"archive/zip"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
)

func sha(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

// testArchive baut ein ZIP wie das gyan.dev-Build (Ordner, bin/, LICENSE, weitere Dateien).
func testArchive(t *testing.T, files map[string][]byte) []byte {
	t.Helper()
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	for name, data := range files {
		w, err := zw.Create(name)
		if err != nil {
			t.Fatal(err)
		}
		_, _ = w.Write(data)
	}
	if err := zw.Close(); err != nil {
		t.Fatal(err)
	}
	return buf.Bytes()
}

type fetchEnv struct {
	f     *Fetcher
	hits  *atomic.Int32
	ffm   []byte
	probe []byte
}

func newFetchEnv(t *testing.T, mutate func(b *Build, archive []byte) []byte) fetchEnv {
	t.Helper()
	ffm, probe := []byte("MZ ffmpeg-programm"), []byte("MZ ffprobe-programm")
	archive := testArchive(t, map[string][]byte{
		"ffmpeg-9.9-essentials_build/bin/ffmpeg.exe":  ffm,
		"ffmpeg-9.9-essentials_build/bin/ffprobe.exe": probe,
		"ffmpeg-9.9-essentials_build/bin/ffplay.exe":  []byte("nicht gebraucht"),
		"ffmpeg-9.9-essentials_build/LICENSE":         []byte("GNU GENERAL PUBLIC LICENSE Version 3"),
		"ffmpeg-9.9-essentials_build/README.txt":      []byte("Version: 9.9"),
		"ffmpeg-9.9-essentials_build/../boese.exe":    []byte("darf nicht ausgepackt werden"),
	})
	b := Build{Version: "9.9", SHA256: sha(archive), Size: int64(len(archive)), Dir: "ffmpeg-9.9-essentials_build",
		Exes: map[string]string{"bin/ffmpeg.exe": sha(ffm), "bin/ffprobe.exe": sha(probe)}, Docs: []string{"LICENSE", "README.txt"}}
	if mutate != nil {
		archive = mutate(&b, archive)
	}
	hits := &atomic.Int32{}
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hits.Add(1)
		_, _ = w.Write(archive)
	}))
	t.Cleanup(ts.Close)
	b.URL = ts.URL + "/ffmpeg.zip"
	return fetchEnv{f: &Fetcher{Build: b, Dir: filepath.Join(t.TempDir(), "tools")}, hits: hits, ffm: ffm, probe: probe}
}

func TestFetcherVerifiesAndExtracts(t *testing.T) {
	e := newFetchEnv(t, nil)
	if _, err := e.f.Installed(); err == nil {
		t.Fatal("vor dem Laden schon installiert")
	}
	tools, err := e.f.Ensure(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if tools.Source != "download" || tools.Version != "9.9" || filepath.Base(tools.FFmpeg) != "ffmpeg.exe" || filepath.Base(tools.FFprobe) != "ffprobe.exe" {
		t.Fatalf("%+v", tools)
	}
	if b, _ := os.ReadFile(tools.FFmpeg); !bytes.Equal(b, e.ffm) {
		t.Fatal("ffmpeg falsch ausgepackt")
	}
	dir := filepath.Dir(filepath.Dir(tools.FFmpeg))
	for _, f := range []string{"LICENSE", "README.txt", "HINWEIS-LIZENZ.txt"} {
		if _, err := os.Stat(filepath.Join(dir, f)); err != nil {
			t.Errorf("%s fehlt: %v", f, err)
		}
	}
	if _, err := os.Stat(filepath.Join(dir, "bin", "ffplay.exe")); err == nil {
		t.Error("unbekannte Datei ausgepackt")
	}
	if n, _ := filepath.Glob(filepath.Join(e.f.Dir, "*")); len(n) != 1 {
		t.Errorf("Reste im Werkzeugordner: %v", n)
	}
	if _, err := os.Stat(filepath.Join(filepath.Dir(e.f.Dir), "boese.exe")); err == nil {
		t.Fatal("Pfad außerhalb ausgepackt")
	}
	// zweiter Aufruf: geprüft vorhanden, kein neuer Download
	if _, err := e.f.Ensure(context.Background()); err != nil || e.hits.Load() != 1 {
		t.Fatalf("erneut geladen: %v, %d Abrufe", err, e.hits.Load())
	}
	// Programm verändert: wird nicht verwendet, sondern neu geladen
	if err := os.WriteFile(tools.FFmpeg, []byte("MZ manipuliert"), 0o755); err != nil {
		t.Fatal(err)
	}
	if _, err := e.f.Installed(); err == nil || !strings.Contains(err.Error(), "Prüfsumme") {
		t.Fatalf("Manipulation nicht erkannt: %v", err)
	}
	if _, err := e.f.Ensure(context.Background()); err != nil || e.hits.Load() != 2 {
		t.Fatalf("nicht neu geladen: %v, %d", err, e.hits.Load())
	}
	if b, _ := os.ReadFile(tools.FFmpeg); !bytes.Equal(b, e.ffm) {
		t.Fatal("nicht ersetzt")
	}
}

func TestFetcherRejectsWrongArchive(t *testing.T) {
	cases := map[string]func(b *Build, archive []byte) []byte{
		"Hash des Archivs": func(b *Build, a []byte) []byte {
			b.SHA256 = strings.Repeat("0", 64)
			return a
		},
		"Größe": func(b *Build, a []byte) []byte { return append(a, 0) },
		"Hash eines Programms": func(b *Build, a []byte) []byte {
			b.Exes["bin/ffmpeg.exe"] = strings.Repeat("1", 64)
			return a
		},
		"Programm fehlt": func(b *Build, a []byte) []byte {
			b.Exes["bin/ffmpeg2.exe"] = strings.Repeat("2", 64)
			return a
		},
		"kein Build": func(b *Build, a []byte) []byte {
			b.SHA256 = ""
			return a
		},
	}
	for name, mut := range cases {
		e := newFetchEnv(t, mut)
		if _, err := e.f.Ensure(context.Background()); err == nil {
			t.Errorf("%s: angenommen", name)
			continue
		}
		if _, err := os.Stat(e.f.target()); err == nil {
			t.Errorf("%s: Programmordner trotzdem angelegt", name)
		}
		if n, _ := filepath.Glob(filepath.Join(e.f.Dir, "*")); len(n) != 0 {
			t.Errorf("%s: Reste %v", name, n)
		}
	}
}

func TestWindowsBuildPinned(t *testing.T) {
	b := WindowsBuild
	if !strings.HasPrefix(b.URL, "https://github.com/GyanD/codexffmpeg/releases/download/"+b.Version+"/") || len(b.SHA256) != 64 || b.Size < 50<<20 {
		t.Fatalf("%+v", b)
	}
	if len(b.Exes) != 2 || len(b.Exes["bin/ffmpeg.exe"]) != 64 || len(b.Exes["bin/ffprobe.exe"]) != 64 {
		t.Fatalf("Programme: %v", b.Exes)
	}
}
