//go:build !windows

package platform

import (
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"runtime"
	"strconv"
	"syscall"
)

// restrictFile: Besitzer root (bzw. der aufrufende Benutzer), Modus 0600.
// Mit Gruppe: Gruppe = readers.Group, 0640. Mit Benutzer: Besitzer = readers.User, 0400
// (bzw. 0440 zusammen mit einer Gruppe) – so kann nur dieser Benutzer (und root) lesen.
func restrictFile(path string, readers Readers) error {
	uid, gid := os.Getuid(), os.Getgid()
	mode := os.FileMode(0o600)
	if readers.AllUsers {
		readers = Readers{}
		mode = 0o644
	}
	if readers.Group != "" {
		g, err := user.LookupGroup(readers.Group)
		if err != nil {
			return fmt.Errorf("Gruppe %q unbekannt: %w", readers.Group, err)
		}
		gid, _ = strconv.Atoi(g.Gid)
		mode = 0o640
	}
	if readers.User != "" {
		u, err := user.Lookup(readers.User)
		if err != nil {
			return fmt.Errorf("Benutzer %q unbekannt: %w", readers.User, err)
		}
		uid, _ = strconv.Atoi(u.Uid)
		mode = 0o400
		if readers.Group != "" {
			mode = 0o440
		}
	}
	if uid != os.Getuid() || gid != os.Getgid() {
		if err := os.Chown(path, uid, gid); err != nil {
			return err
		}
	}
	return os.Chmod(path, mode)
}

// checkProtected: reguläre Datei (keine Verknüpfung), Besitzer root oder readers.User, für Gruppe
// und andere nicht schreibbar.
func checkProtected(path string, readers Readers) error {
	fi, err := os.Lstat(path)
	if err != nil {
		return err
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !fi.Mode().IsRegular() || !ok {
		return fmt.Errorf("%s ist keine reguläre Datei", path)
	}
	if fi.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s ist für andere Benutzer schreibbar", path)
	}
	if st.Uid == 0 {
		return nil
	}
	if readers.User != "" {
		if u, err := user.Lookup(readers.User); err == nil && u.Uid == strconv.FormatUint(uint64(st.Uid), 10) {
			return nil
		}
	}
	return fmt.Errorf("%s gehört nicht root", path)
}

func replaceFile(from, to string) error { return os.Rename(from, to) }

// RestrictDir: unter Unix genügen die Modusbits (siehe Dirs.Ensure).
func RestrictDir(string) error { return nil }

// RestrictConfigDir: unter Unix genügen die Modusbits (siehe Dirs.Ensure).
func RestrictConfigDir(string) error { return nil }

// CheckFolderOwner prüft (nur als root), dass ein Ordner dem Benutzer readers.User bzw. einem Mitglied
// der Gruppe readers.Group gehört. Ohne Angabe gibt es keine Einschränkung (dann kann nur root die
// lokale Schnittstelle nutzen).
func CheckFolderOwner(path string, readers Readers) error {
	if !IsElevated() || (readers.User == "" && readers.Group == "") {
		return nil
	}
	fi, err := os.Stat(path)
	if err != nil {
		return err
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return fmt.Errorf("Besitzer von %s unbekannt", path)
	}
	uid := strconv.FormatUint(uint64(st.Uid), 10)
	if readers.User != "" {
		if u, err := user.Lookup(readers.User); err == nil && u.Uid == uid {
			return nil
		}
	}
	if readers.Group != "" && st.Uid != 0 {
		g, gerr := user.LookupGroup(readers.Group)
		u, uerr := user.LookupId(uid)
		if gerr == nil && uerr == nil {
			if ids, err := u.GroupIds(); err == nil {
				for _, id := range ids {
					if id == g.Gid {
						return nil
					}
				}
			}
		}
	}
	return fmt.Errorf("%s gehört nicht dem Benutzer der Oberfläche", path)
}

// LookupUserIDs liefert uid, gid und weitere Gruppen eines Benutzers (für Programme, die mit dessen
// Rechten statt als root laufen sollen).
func LookupUserIDs(name string) (uid, gid uint32, groups []uint32, err error) {
	u, err := user.Lookup(name)
	if err != nil {
		return 0, 0, nil, fmt.Errorf("Benutzer %q unbekannt: %w", name, err)
	}
	u64, err1 := strconv.ParseUint(u.Uid, 10, 32)
	g64, err2 := strconv.ParseUint(u.Gid, 10, 32)
	if err1 != nil || err2 != nil {
		return 0, 0, nil, fmt.Errorf("Benutzer %q: ungültige Kennung", name)
	}
	if ids, err := u.GroupIds(); err == nil {
		for _, id := range ids {
			if n, err := strconv.ParseUint(id, 10, 32); err == nil {
				groups = append(groups, uint32(n))
			}
		}
	}
	return uint32(u64), uint32(g64), groups, nil
}

// OwnerName liefert den Namen des Besitzers eines Pfads ("" bei Fehler).
func OwnerName(path string) string {
	fi, err := os.Stat(path)
	if err != nil {
		return ""
	}
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return ""
	}
	u, err := user.LookupId(strconv.FormatUint(uint64(st.Uid), 10))
	if err != nil {
		return ""
	}
	return u.Username
}

// CheckProtectedExecutable prüft, dass eine Programmdatei, die als root-Dienst laufen soll, und alle
// Ordner darüber nur root (bzw. unter macOS der Gruppe admin) gehören bzw. für andere nicht schreibbar
// sind – sonst könnte ein Benutzer das Programm des Dienstes austauschen.
func CheckProtectedExecutable(exe string) error {
	if err := checkProtected(exe, Readers{}); err != nil {
		return err
	}
	for dir := filepath.Dir(exe); ; dir = filepath.Dir(dir) {
		fi, err := os.Lstat(dir)
		if err != nil {
			return err
		}
		st, ok := fi.Sys().(*syscall.Stat_t)
		if !fi.IsDir() || !ok || st.Uid != 0 {
			return fmt.Errorf("%s gehört nicht root", dir)
		}
		m := fi.Mode()
		trustedGroup := st.Gid == 0 || (runtime.GOOS == "darwin" && st.Gid == 80)
		if m.Perm()&0o002 != 0 && m&os.ModeSticky == 0 || m.Perm()&0o020 != 0 && !trustedGroup {
			return fmt.Errorf("%s ist für andere Benutzer schreibbar", dir)
		}
		if filepath.Dir(dir) == dir {
			return nil
		}
	}
}
