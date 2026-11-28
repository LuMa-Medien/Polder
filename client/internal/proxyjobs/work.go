package proxyjobs

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

// Arbeitsdateien im Cache-Verzeichnis (<Daten>/proxy-cache, nur root/Administratoren):
//
//	<jobId>.orig       Original (fortsetzbar geladen)
//	<jobId>.orig.json  ETag/Größe des Originals (Fortsetzen nach Neustart)
//	<jobId>.out.mp4    erzeugte Abspielversion (wird nach dem Upload bzw. beim Start gelöscht)
const (
	origSuffix = ".orig"
	metaSuffix = ".orig.json"
	outSuffix  = ".out.mp4"
	// KeepPartial: so lange bleibt ein angefangener Download über einen Neustart hinweg liegen (= Lease).
	KeepPartial = 6 * time.Hour
)

var jobIDRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$`)

// ValidJobID: nur harmlose Zeichen (die ID wird Teil eines Dateinamens).
func ValidJobID(id string) bool { return jobIDRe.MatchString(id) }

// Work sind die Dateien eines Auftrags.
type Work struct {
	Dir, JobID string
}

func (w Work) Orig() string { return filepath.Join(w.Dir, w.JobID+origSuffix) }
func (w Work) Meta() string { return filepath.Join(w.Dir, w.JobID+metaSuffix) }
func (w Work) Out() string  { return filepath.Join(w.Dir, w.JobID+outSuffix) }

// origMeta beschreibt den angefangenen Download.
type origMeta struct {
	JobID string `json:"jobId"`
	Path  string `json:"path"`
	Size  int64  `json:"size"`
	ETag  string `json:"etag"`
}

func (w Work) loadMeta() (origMeta, bool) {
	b, err := os.ReadFile(w.Meta())
	if err != nil {
		return origMeta{}, false
	}
	var m origMeta
	if json.Unmarshal(b, &m) != nil || m.JobID != w.JobID {
		return origMeta{}, false
	}
	return m, true
}

func (w Work) saveMeta(m origMeta) error {
	b, _ := json.Marshal(m)
	tmp := w.Meta() + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, w.Meta())
}

// Remove löscht alle Dateien des Auftrags.
func (w Work) Remove() error {
	var errs []error
	for _, p := range []string{w.Orig(), w.Meta(), w.Meta() + ".tmp", w.Out()} {
		if err := os.Remove(p); err != nil && !errors.Is(err, os.ErrNotExist) {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// RemoveOutput löscht nur die erzeugte Abspielversion.
func (w Work) RemoveOutput() {
	_ = os.Remove(w.Out())
}

// Cleanup räumt das Arbeitsverzeichnis auf (Start nach Absturz, neuer Auftrag): Alles wird gelöscht außer dem
// angefangenen Download von keepJob bzw. – bei keepJob "" – angefangenen Downloads, die jünger als KeepPartial sind
// (der Server vergibt denselben Auftrag nach einem Neustart erneut an dieses Gerät). Erzeugte Abspielversionen
// und unbekannte Dateien werden immer gelöscht.
func Cleanup(dir, keepJob string, now time.Time) error {
	ents, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	keep := map[string]bool{}
	for _, e := range ents {
		name := e.Name()
		id, ok := strings.CutSuffix(name, metaSuffix)
		if !ok || !ValidJobID(id) {
			continue
		}
		info, err := e.Info()
		if err != nil {
			continue
		}
		if (keepJob != "" && id == keepJob) || (keepJob == "" && now.Sub(info.ModTime()) < KeepPartial) {
			keep[id+origSuffix], keep[id+metaSuffix] = true, true
		}
	}
	var errs []error
	for _, e := range ents {
		if keep[e.Name()] {
			continue
		}
		if err := os.RemoveAll(filepath.Join(dir, e.Name())); err != nil {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// SpaceError: zu wenig Platz für Original und Abspielversion.
type SpaceError struct {
	Dir        string
	Free, Need uint64
}

func (e *SpaceError) Error() string {
	return fmt.Sprintf("zu wenig freier Speicherplatz unter %s (%.1f GiB frei, %.1f GiB nötig für Original und Abspielversion)",
		e.Dir, float64(e.Free)/(1<<30), float64(e.Need)/(1<<30))
}

// NeedBytes ist der nötige freie Platz: der Rest des Originals plus 10 % seiner Größe (Puffer, nimmt auch die
// Abspielversion auf), mindestens aber die geschätzte Größe der Abspielversion.
func NeedBytes(size, have, durationMs int64) uint64 {
	rest := max(0, size-have)
	buf := size / 10
	// ~12 Mbit/s Video + 128 kbit/s Ton, 25 % Spielraum
	if est := durationMs * (12_000_000 + 128_000) / 8 / 1000 * 5 / 4; est > buf {
		buf = est
	}
	return uint64(rest + buf)
}

// CheckSpace prüft den freien Platz unter dir: need plus der Mindestwert des Lastschutzes (frei für Dienste).
func CheckSpace(dir string, need uint64, lim loadguard.Limits, diskFn func(string) (loadguard.Disk, error)) error {
	if diskFn == nil {
		diskFn = loadguard.ReadDisk
	}
	d, err := diskFn(dir)
	if err != nil || d.Total == 0 {
		return nil // nicht messbar: versuchen (ein voller Datenträger bricht den Download ab)
	}
	total := need + lim.MinFree(d.Total)
	if d.Free < total {
		return &SpaceError{Dir: dir, Free: d.Free, Need: total}
	}
	return nil
}

// hashFile liefert die SHA-256 einer Datei.
func hashFile(p string) (string, int64, error) {
	f, err := os.Open(p)
	if err != nil {
		return "", 0, err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, f)
	if err != nil {
		return "", 0, err
	}
	return hex.EncodeToString(h.Sum(nil)), n, nil
}
