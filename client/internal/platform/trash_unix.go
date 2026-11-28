//go:build !windows

package platform

import (
	"errors"
	"fmt"
	"net/url"
	"os"
	"os/user"
	"path/filepath"
	"runtime"
	"strconv"
	"strings"
	"time"

	"golang.org/x/sys/unix"
)

// Der Agent läuft als root, Papierkörbe liegen in Ordnern des Benutzers. Alle Ordner unterhalb des
// Home-Verzeichnisses bzw. der Laufwerkswurzel werden deshalb per openat mit O_NOFOLLOW geöffnet,
// müssen dem Benutzer (oder root) gehören, und Info-Datei und Umbenennung beziehen sich auf diese
// Deskriptoren: eine Verknüpfung, die der Benutzer an ihre Stelle legt, führt nicht nach /etc o. Ä.

// trashOwner ermittelt Benutzer und Home-Verzeichnis, in dessen Papierkorb gelöscht wird:
// läuft der Agent als root, der Besitzer des Sync-Ordners, sonst der aktuelle Benutzer.
func trashOwner(syncRoot string) (uid, gid int, home string, err error) {
	if os.Geteuid() != 0 {
		h, err := os.UserHomeDir()
		return os.Getuid(), os.Getgid(), h, err
	}
	o := OwnerOf(syncRoot)
	if !o.Valid {
		return 0, 0, "", errors.New("Besitzer des Sync-Ordners unbekannt")
	}
	u, err := user.LookupId(strconv.Itoa(o.UID))
	if err != nil {
		return 0, 0, "", err
	}
	return o.UID, o.GID, u.HomeDir, nil
}

func osTrash(path, syncRoot string) (string, error) {
	uid, gid, home, err := trashOwner(syncRoot)
	if err != nil || home == "" || !filepath.IsAbs(home) {
		return "", errors.New("kein Home-Verzeichnis")
	}
	if runtime.GOOS == "darwin" {
		return darwinTrash(path, uid, gid, home)
	}
	base, comps := home, []string{".local", "share", "Trash"}
	if os.Geteuid() != 0 {
		if x := os.Getenv("XDG_DATA_HOME"); x != "" && filepath.IsAbs(x) {
			base, comps = x, []string{"Trash"}
		}
	}
	return freedesktopTrash(path, uid, gid, base, comps)
}

// trashDir ist ein geöffneter Papierkorb-Ordner.
type trashDir struct {
	fd   int
	path string // nur für Meldungen und den Rückgabewert
}

func (d trashDir) close() { _ = unix.Close(d.fd) }

// openTrashDir öffnet base/comps…, legt fehlende Ordner an (0700, ab Index ownFrom dem Benutzer
// übergeben, davor root-eigen mit 01333 wie /Volumes/X/.Trashes) und folgt unterhalb von base keiner
// Verknüpfung. Vorhandene Ordner müssen dem Benutzer oder root gehören.
func openTrashDir(base string, comps []string, uid, gid, ownFrom int) (trashDir, error) {
	const dirFlags = unix.O_RDONLY | unix.O_DIRECTORY | unix.O_CLOEXEC
	fd, err := unix.Open(base, dirFlags, 0)
	if err != nil {
		return trashDir{}, fmt.Errorf("%s: %w", base, err)
	}
	p := base
	for i, c := range comps {
		if c == "" || c == "." || c == ".." || strings.Contains(c, "/") {
			_ = unix.Close(fd)
			return trashDir{}, errors.New("ungültiger Name im Papierkorb-Pfad")
		}
		p = filepath.Join(p, c)
		nfd, err := unix.Openat(fd, c, dirFlags|unix.O_NOFOLLOW, 0)
		if errors.Is(err, unix.ENOENT) {
			mode := uint32(0o700)
			if i < ownFrom {
				mode = 0o1333
			}
			if err := unix.Mkdirat(fd, c, mode); err != nil && !errors.Is(err, unix.EEXIST) {
				_ = unix.Close(fd)
				return trashDir{}, fmt.Errorf("%s: %w", p, err)
			}
			nfd, err = unix.Openat(fd, c, dirFlags|unix.O_NOFOLLOW, 0)
			if err == nil {
				_ = unix.Fchmod(nfd, mode)
				if i >= ownFrom && os.Geteuid() == 0 {
					_ = unix.Fchown(nfd, uid, gid)
				}
			}
		}
		_ = unix.Close(fd)
		if err != nil {
			return trashDir{}, fmt.Errorf("%s: %w (Verknüpfung?)", p, err)
		}
		var st unix.Stat_t
		if err := unix.Fstat(nfd, &st); err != nil || (int(st.Uid) != uid && st.Uid != 0) {
			_ = unix.Close(nfd)
			return trashDir{}, fmt.Errorf("%s gehört einem anderen Benutzer", p)
		}
		fd = nfd
	}
	return trashDir{fd: fd, path: p}, nil
}

// sameDeviceFD meldet, ob path (ohne der letzten Verknüpfung zu folgen) auf dem Dateisystem von d liegt.
func sameDeviceFD(path string, d trashDir) bool {
	var a, b unix.Stat_t
	if unix.Lstat(path, &a) != nil || unix.Fstat(d.fd, &b) != nil {
		return false
	}
	return a.Dev == b.Dev
}

// freedesktopTrash folgt der FreeDesktop-Trash-Spezifikation 1.0: Home-Papierkorb (base/comps), wenn
// die Datei auf demselben Dateisystem liegt, sonst $topdir/.Trash-$uid.
func freedesktopTrash(path string, uid, gid int, base string, comps []string) (string, error) {
	if !SameDevice(path, existingAncestor(filepath.Join(append([]string{base}, comps...)...))) {
		top, err := mountTop(path)
		if err != nil {
			return "", err
		}
		base, comps = top, []string{".Trash-" + strconv.Itoa(uid)}
	}
	trash, err := openTrashDir(base, comps, uid, gid, 0)
	if err != nil {
		return "", err
	}
	defer trash.close()
	filesDir, err := openSub(trash, "files", uid, gid)
	if err != nil {
		return "", err
	}
	defer filesDir.close()
	infoDir, err := openSub(trash, "info", uid, gid)
	if err != nil {
		return "", err
	}
	defer infoDir.close()
	if !sameDeviceFD(path, filesDir) {
		return "", errors.New("Papierkorb auf anderem Dateisystem")
	}
	abs, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	name0 := filepath.Base(abs)
	ext := filepath.Ext(name0)
	stem := strings.TrimSuffix(name0, ext)
	for i := 1; i < 10000; i++ {
		name := name0
		if i > 1 {
			name = fmt.Sprintf("%s.%d%s", stem, i, ext)
		}
		infoName := name + ".trashinfo"
		fd, err := unix.Openat(infoDir.fd, infoName, unix.O_WRONLY|unix.O_CREAT|unix.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0o600)
		if errors.Is(err, unix.EEXIST) {
			continue
		}
		if err != nil {
			return "", err
		}
		f := os.NewFile(uintptr(fd), infoName)
		info := "[Trash Info]\nPath=" + trashPathEscape(abs) + "\nDeletionDate=" +
			time.Now().Format("2006-01-02T15:04:05") + "\n"
		_, werr := f.WriteString(info)
		_ = Owner{UID: uid, GID: gid, Valid: true}.ApplyFile(f)
		cerr := f.Close()
		if werr != nil || cerr != nil {
			_ = unix.Unlinkat(infoDir.fd, infoName, 0)
			return "", errors.Join(werr, cerr)
		}
		if err := unix.Renameat(unix.AT_FDCWD, abs, filesDir.fd, name); err != nil {
			_ = unix.Unlinkat(infoDir.fd, infoName, 0)
			return "", err
		}
		return filepath.Join(filesDir.path, name), nil
	}
	return "", errors.New("kein freier Name im Papierkorb")
}

// openSub öffnet (bzw. legt an) einen Unterordner eines geöffneten Papierkorbs.
func openSub(d trashDir, name string, uid, gid int) (trashDir, error) {
	const dirFlags = unix.O_RDONLY | unix.O_DIRECTORY | unix.O_CLOEXEC | unix.O_NOFOLLOW
	p := filepath.Join(d.path, name)
	fd, err := unix.Openat(d.fd, name, dirFlags, 0)
	if errors.Is(err, unix.ENOENT) {
		if err := unix.Mkdirat(d.fd, name, 0o700); err != nil && !errors.Is(err, unix.EEXIST) {
			return trashDir{}, fmt.Errorf("%s: %w", p, err)
		}
		fd, err = unix.Openat(d.fd, name, dirFlags, 0)
		if err == nil && os.Geteuid() == 0 {
			_ = unix.Fchown(fd, uid, gid)
		}
	}
	if err != nil {
		return trashDir{}, fmt.Errorf("%s: %w (Verknüpfung?)", p, err)
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil || (int(st.Uid) != uid && st.Uid != 0) {
		_ = unix.Close(fd)
		return trashDir{}, fmt.Errorf("%s gehört einem anderen Benutzer", p)
	}
	return trashDir{fd: fd, path: p}, nil
}

// existingAncestor liefert p oder den nächsten vorhandenen Elternordner.
func existingAncestor(p string) string {
	for {
		if _, err := os.Stat(p); err == nil {
			return p
		}
		parent := filepath.Dir(p)
		if parent == p {
			return p
		}
		p = parent
	}
}

// trashPathEscape kodiert einen Pfad wie eine URL (Schrägstriche bleiben).
func trashPathEscape(p string) string {
	parts := strings.Split(p, "/")
	for i, s := range parts {
		parts[i] = url.PathEscape(s)
	}
	return strings.Join(parts, "/")
}

// mountTop sucht das oberste Verzeichnis des Dateisystems, auf dem path liegt.
func mountTop(path string) (string, error) {
	abs, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	dev, ok := deviceOf(abs)
	if !ok {
		return "", errors.New("stat fehlgeschlagen")
	}
	dir := filepath.Dir(abs)
	for {
		parent := filepath.Dir(dir)
		if parent == dir {
			return dir, nil
		}
		if d, ok := deviceOf(parent); !ok || d != dev {
			return dir, nil
		}
		dir = parent
	}
}

// darwinTrash: ~/.Trash (gleiches Volume) bzw. /Volumes/<X>/.Trashes/<uid>.
func darwinTrash(path string, uid, gid int, home string) (string, error) {
	base, comps, ownFrom := home, []string{".Trash"}, 0
	if !SameDevice(path, home) {
		top, err := mountTop(path)
		if err != nil {
			return "", err
		}
		base, comps, ownFrom = top, []string{".Trashes", strconv.Itoa(uid)}, 1
	}
	trash, err := openTrashDir(base, comps, uid, gid, ownFrom)
	if err != nil {
		return "", err
	}
	defer trash.close()
	return renameIntoDir(path, trash, func(i int, base, stem, ext string) string {
		if i == 1 {
			return base
		}
		ts := time.Now().Format("15.04.05")
		if i > 2 {
			return fmt.Sprintf("%s %s %d%s", stem, ts, i, ext)
		}
		return fmt.Sprintf("%s %s%s", stem, ts, ext)
	})
}

// renameIntoDir verschiebt path unter einem freien Namen (Versuch i = 1, 2, …) in den geöffneten Ordner d.
func renameIntoDir(path string, d trashDir, nameFor func(i int, base, stem, ext string) string) (string, error) {
	abs, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	base := filepath.Base(abs)
	ext := filepath.Ext(base)
	stem := strings.TrimSuffix(base, ext)
	for i := 1; i < 10000; i++ {
		name := nameFor(i, base, stem, ext)
		var st unix.Stat_t
		if err := unix.Fstatat(d.fd, name, &st, unix.AT_SYMLINK_NOFOLLOW); !errors.Is(err, unix.ENOENT) {
			continue
		}
		if err := unix.Renameat(unix.AT_FDCWD, abs, d.fd, name); err != nil {
			return "", err
		}
		return filepath.Join(d.path, name), nil
	}
	return "", errors.New("kein freier Name im Papierkorb")
}

// fallbackTrash: <syncRoot>/.polder-papierkorb (ohne Verknüpfungen zu folgen).
func fallbackTrash(path, syncRoot string) (string, error) {
	o := OwnerOf(syncRoot)
	uid, gid := os.Getuid(), os.Getgid()
	if o.Valid {
		uid, gid = o.UID, o.GID
	}
	d, err := openTrashDir(syncRoot, []string{FallbackTrashDir}, uid, gid, 0)
	if err != nil {
		return "", err
	}
	defer d.close()
	prefix := time.Now().Format("2006-01-02 15-04-05") + " "
	return renameIntoDir(path, d, func(i int, base, _, _ string) string {
		if i == 1 {
			return prefix + base
		}
		return fmt.Sprintf("%s%s (%d)", prefix, base, i)
	})
}
