package proxyjobs

import (
	"archive/zip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

// Build ist ein fest hinterlegtes, geprüftes ffmpeg-Archiv (ZIP). Nichts daraus wird ausgeführt, bevor die
// SHA-256 des Archivs und die der ausgepackten Programme stimmen.
type Build struct {
	Version string
	URL     string
	SHA256  string
	Size    int64
	// Dir: Ordner im Archiv; Exes: Pfad im Ordner → SHA-256 (ffmpeg, ffprobe); Docs: nur auspacken (Lizenz).
	Dir  string
	Exes map[string]string
	Docs []string
}

// WindowsBuild: ffmpeg 8.1.2 „essentials“ von gyan.dev (64-Bit, statisch, GPLv3: enthält libx264 sowie NVENC,
// QSV und AMF), über die versionierten Releases des GitHub-Spiegels GyanD/codexffmpeg. Die Werte wurden beim
// Einbau aus dem Download ermittelt (Archiv vom 27.06.2026). Neue Version: URL, Größe und alle Hashes zusammen
// ändern (docs/BETRIEB.md).
var WindowsBuild = Build{
	Version: "8.1.2",
	URL:     "https://github.com/GyanD/codexffmpeg/releases/download/8.1.2/ffmpeg-8.1.2-essentials_build.zip",
	SHA256:  "db580001caa24ac104c8cb856cd113a87b0a443f7bdf47d8c12b1d740584a2ec",
	Size:    109728040,
	Dir:     "ffmpeg-8.1.2-essentials_build",
	Exes: map[string]string{
		"bin/ffmpeg.exe":  "1326dde4c84ff1f96fe6b8916c5bed29e163e9b5dccf995f6f3db069d143ec5e",
		"bin/ffprobe.exe": "b49ccc7c6547b141ad5a2f6ec69cc04323d7133d7704d70b331b904c63eecb07",
	},
	Docs: []string{"LICENSE", "README.txt"},
}

// maxEntry begrenzt eine ausgepackte Datei (Schutz vor Zip-Bomben; ffmpeg.exe hat rund 100 MB).
const maxEntry = 512 << 20

// Fetcher lädt ein Build in Dir (Programmdatenverzeichnis des Agents, nur Administratoren beschreibbar) und prüft
// es vor jeder Verwendung.
type Fetcher struct {
	Build   Build
	Dir     string
	HTTP    *http.Client
	Limiter *ratelimit.Limiter

	mu       sync.Mutex
	verified map[string]string // Pfad → „Größe/Änderungszeit“ der zuletzt geprüften Fassung
}

// target ist der Ordner des ausgepackten Builds.
func (f *Fetcher) target() string { return filepath.Join(f.Dir, "ffmpeg-"+f.Build.Version) }

func (f *Fetcher) exePath(name string) string {
	return filepath.Join(f.target(), filepath.FromSlash(name))
}

func (f *Fetcher) tools() Tools {
	t := Tools{Source: "download", Version: f.Build.Version}
	for name := range f.Build.Exes {
		switch strings.TrimSuffix(path.Base(name), ".exe") {
		case "ffmpeg":
			t.FFmpeg = f.exePath(name)
		case "ffprobe":
			t.FFprobe = f.exePath(name)
		}
	}
	return t
}

// Installed prüft das ausgepackte Build (SHA-256 der Programme; unverändert gebliebene Dateien nur einmal).
func (f *Fetcher) Installed() (Tools, error) {
	for name, want := range f.Build.Exes {
		p := f.exePath(name)
		fi, err := os.Stat(p)
		if err != nil {
			return Tools{}, err
		}
		key := fmt.Sprintf("%d/%d", fi.Size(), fi.ModTime().UnixNano())
		f.mu.Lock()
		ok := f.verified[p] == key
		f.mu.Unlock()
		if ok {
			continue
		}
		got, err := fileSHA256(p)
		if err != nil {
			return Tools{}, err
		}
		if got != want {
			return Tools{}, fmt.Errorf("%s: Prüfsumme stimmt nicht (%s statt %s) – wird nicht ausgeführt", p, got, want)
		}
		f.mu.Lock()
		if f.verified == nil {
			f.verified = map[string]string{}
		}
		f.verified[p] = key
		f.mu.Unlock()
	}
	return f.tools(), nil
}

// Ensure liefert das geprüfte Build und lädt es, falls es fehlt oder verändert wurde.
func (f *Fetcher) Ensure(ctx context.Context) (Tools, error) {
	if t, err := f.Installed(); err == nil {
		return t, nil
	}
	if err := f.fetch(ctx); err != nil {
		return Tools{}, err
	}
	return f.Installed()
}

func (f *Fetcher) client() *http.Client {
	if f.HTTP != nil {
		return f.HTTP
	}
	return &http.Client{Timeout: 30 * time.Minute}
}

// fetch lädt das Archiv, prüft Größe und SHA-256 und packt nur die bekannten Dateien aus.
func (f *Fetcher) fetch(ctx context.Context) error {
	b := f.Build
	if b.URL == "" || len(b.SHA256) != 64 || b.Size <= 0 {
		return errors.New("kein geprüftes ffmpeg-Build für diese Plattform hinterlegt")
	}
	if err := os.MkdirAll(f.Dir, 0o700); err != nil {
		return err
	}
	zipFile, err := os.CreateTemp(f.Dir, "ffmpeg-*.zip.part")
	if err != nil {
		return err
	}
	zipPath := zipFile.Name()
	defer os.Remove(zipPath)
	err = f.download(ctx, zipFile)
	if cerr := zipFile.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return fmt.Errorf("ffmpeg laden (%s): %w", b.URL, err)
	}
	tmpDir, err := os.MkdirTemp(f.Dir, "ffmpeg-*.tmp")
	if err != nil {
		return err
	}
	defer os.RemoveAll(tmpDir)
	if err := f.extract(zipPath, tmpDir); err != nil {
		return err
	}
	_ = os.RemoveAll(f.target())
	return os.Rename(tmpDir, f.target())
}

func (f *Fetcher) download(ctx context.Context, w io.Writer) error {
	b := f.Build
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, b.URL, nil)
	if err != nil {
		return err
	}
	req.Header.Set("User-Agent", version.UserAgent())
	resp, err := f.client().Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(w, h), io.LimitReader(f.Limiter.Reader(ctx, resp.Body), b.Size+1))
	if err != nil {
		return err
	}
	if n != b.Size {
		return fmt.Errorf("Größe %d statt %d Bytes", n, b.Size)
	}
	if got := hex.EncodeToString(h.Sum(nil)); got != b.SHA256 {
		return fmt.Errorf("Prüfsumme stimmt nicht (%s statt %s) – Download verworfen", got, b.SHA256)
	}
	return nil
}

// extract packt die Programme (mit Prüfsumme) und die Lizenztexte nach dir aus; andere Einträge bleiben im Archiv.
func (f *Fetcher) extract(zipPath, dir string) error {
	zr, err := zip.OpenReader(zipPath)
	if err != nil {
		return fmt.Errorf("ffmpeg-Archiv: %w", err)
	}
	defer zr.Close()
	want := map[string]string{}
	for name, sum := range f.Build.Exes {
		want[path.Join(f.Build.Dir, name)] = sum
	}
	for _, d := range f.Build.Docs {
		want[path.Join(f.Build.Dir, d)] = ""
	}
	found := map[string]bool{}
	for _, e := range zr.File {
		sum, ok := want[e.Name]
		if !ok || found[e.Name] || e.FileInfo().IsDir() {
			continue
		}
		found[e.Name] = true
		rel := strings.TrimPrefix(e.Name, f.Build.Dir+"/")
		dst := filepath.Join(dir, filepath.FromSlash(rel))
		if err := writeEntry(e, dst, sum); err != nil {
			return fmt.Errorf("%s: %w", e.Name, err)
		}
	}
	for name, sum := range want {
		if sum != "" && !found[name] {
			return fmt.Errorf("ffmpeg-Archiv: %s fehlt", name)
		}
	}
	notice := "ffmpeg " + f.Build.Version + " (" + f.Build.URL + ")\n" +
		"Von Polder Agent automatisch geladen und per SHA-256 geprüft. ffmpeg ist freie Software unter der GNU General\n" +
		"Public License Version 3 (siehe LICENSE); Quelltext: https://ffmpeg.org/ bzw. die in README.txt genannte Version.\n"
	return os.WriteFile(filepath.Join(dir, "HINWEIS-LIZENZ.txt"), []byte(notice), 0o644)
}

func writeEntry(e *zip.File, dst, sum string) error {
	if e.UncompressedSize64 > maxEntry {
		return errors.New("zu groß")
	}
	if err := os.MkdirAll(filepath.Dir(dst), 0o755); err != nil {
		return err
	}
	rc, err := e.Open()
	if err != nil {
		return err
	}
	defer rc.Close()
	out, err := os.OpenFile(dst, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o755)
	if err != nil {
		return err
	}
	h := sha256.New()
	_, err = io.Copy(io.MultiWriter(out, h), io.LimitReader(rc, maxEntry))
	if cerr := out.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		return err
	}
	if got := hex.EncodeToString(h.Sum(nil)); sum != "" && got != sum {
		return fmt.Errorf("Prüfsumme stimmt nicht (%s statt %s)", got, sum)
	}
	return nil
}

func fileSHA256(p string) (string, error) {
	f, err := os.Open(p)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return "", err
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// DefaultBuild liefert das hinterlegte Build dieser Plattform (nur Windows x64; sonst leer).
func DefaultBuild() (Build, bool) {
	if runtime.GOOS == "windows" && runtime.GOARCH == "amd64" {
		return WindowsBuild, true
	}
	return Build{}, false
}
