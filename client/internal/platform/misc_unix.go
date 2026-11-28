//go:build !windows

package platform

import (
	"errors"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

// IsElevated: läuft der Prozess als root?
func IsElevated() bool { return os.Geteuid() == 0 }

// IsLocalSystem gibt es nur auf Windows.
func IsLocalSystem() bool { return false }

// OpenURL öffnet einen Link im Browser des Benutzers (Fehler werden ignoriert).
func OpenURL(url string) error {
	name := "xdg-open"
	if runtime.GOOS == "darwin" {
		name = "open"
	}
	cmd := exec.Command(name, url)
	if err := cmd.Start(); err != nil {
		return err
	}
	go func() { _ = cmd.Wait() }()
	return nil
}

// FixedDrives gibt es nur auf Windows.
func FixedDrives() []string { return nil }

// Owner ist Besitzer (uid/gid) einer Datei.
type Owner struct {
	UID, GID int
	Valid    bool
}

// OwnerOf liefert den Besitzer eines Pfads.
func OwnerOf(path string) Owner {
	fi, err := os.Stat(path)
	if err != nil {
		return Owner{}
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return Owner{}
	}
	return Owner{UID: int(st.Uid), GID: int(st.Gid), Valid: true}
}

// Apply übergibt eine vom Agent (als root) angelegte Datei an den Besitzer. Ohne root
// oder wenn der Besitzer root ist, passiert nichts.
func (o Owner) Apply(path string) error {
	if !o.Valid || os.Geteuid() != 0 || (o.UID == 0 && o.GID == 0) {
		return nil
	}
	return os.Lchown(path, o.UID, o.GID)
}

// ApplyFile übergibt eine geöffnete Datei an den Besitzer (über den Dateideskriptor, folgt also
// keiner Verknüpfung, die inzwischen an ihrer Stelle liegt).
func (o Owner) ApplyFile(f *os.File) error {
	if !o.Valid || os.Geteuid() != 0 || (o.UID == 0 && o.GID == 0) {
		return nil
	}
	return f.Chown(o.UID, o.GID)
}

// MayRead meldet, ob der Agent eine Datei für den Besitzer o lesen darf. Als root lehnt er Dateien ab,
// die ein anderer Benutzer besitzt, die der Besitzer nicht lesen könnte und die mehrfach verlinkt
// sind: ein harter Link auf eine fremde Datei (z. B. /etc/shadow) im Sync-Ordner würde sonst mit
// root-Rechten gelesen und hochgeladen.
func (o Owner) MayRead(fi os.FileInfo) bool {
	if !o.Valid || os.Geteuid() != 0 {
		return true
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return false
	}
	if int(st.Uid) == o.UID || st.Nlink <= 1 {
		return true
	}
	m := fi.Mode().Perm()
	return m&0o004 != 0 || (int(st.Gid) == o.GID && m&0o040 != 0)
}

// OwnsDir meldet, ob der Agent (als root) in einem Ordner für den Besitzer o schreiben darf: nur in Ordnern,
// die o gehören. Der Agent schreibt als root und übergibt neue Dateien an o; in einem Ordner, der root oder
// einem anderen Benutzer gehört, dürfte o selbst nichts anlegen oder ersetzen – dann der Agent auch nicht.
func (o Owner) OwnsDir(fi os.FileInfo) bool {
	if !o.Valid || os.Geteuid() != 0 {
		return true
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	return ok && int(st.Uid) == o.UID
}

// SetFileTimes setzt Zugriffs- und Änderungszeit einer geöffneten Datei.
func SetFileTimes(f *os.File, t time.Time) error {
	tv := unix.NsecToTimeval(t.UnixNano())
	return unix.Futimes(int(f.Fd()), []unix.Timeval{tv, tv})
}

// symlinkTrusted: Verknüpfungen von root kann kein normaler Benutzer anlegen oder ändern.
func symlinkTrusted(fi os.FileInfo) bool {
	st, ok := fi.Sys().(*syscall.Stat_t)
	return ok && st.Uid == 0
}

// linkNoReplace: Umbenennen ohne Ersetzen über einen harten Link (link scheitert an einem vorhandenen Ziel).
// Kennt das Dateisystem keine harten Links (FAT/exFAT, manche Netzlaufwerke), bleibt nur Prüfen + rename.
func linkNoReplace(from, to string) error {
	err := os.Link(from, to)
	if err == nil {
		return os.Remove(from)
	}
	if errors.Is(err, fs.ErrExist) {
		return err
	}
	if _, lerr := os.Lstat(to); lerr == nil {
		return &os.LinkError{Op: "rename", Old: from, New: to, Err: fs.ErrExist}
	}
	return os.Rename(from, to)
}

// IsMountPoint meldet, ob path die Wurzel eines eingehängten Dateisystems ist (anderes Gerät als der
// Elternordner).
func IsMountPoint(path string) (bool, error) {
	a, ok1 := deviceOf(path)
	b, ok2 := deviceOf(filepath.Dir(filepath.Clean(path)))
	if !ok1 || !ok2 {
		return false, errors.New("Laufwerk von " + path + " nicht feststellbar")
	}
	return a != b, nil
}

// SameDevice meldet, ob zwei Pfade auf demselben Dateisystem liegen.
func SameDevice(a, b string) bool {
	da, ok1 := deviceOf(a)
	db, ok2 := deviceOf(b)
	return ok1 && ok2 && da == db
}

func deviceOf(path string) (uint64, bool) {
	fi, err := os.Stat(path)
	if err != nil {
		return 0, false
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, false
	}
	return uint64(st.Dev), true //nolint:unconvert // Dev ist je nach Plattform int32/uint64
}
