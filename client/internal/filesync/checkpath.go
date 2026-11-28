package filesync

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
)

// ErrLocalForbidden: der lokale Ordner ist für den Sync gesperrt (Systemordner, Agent-Verzeichnis …).
var ErrLocalForbidden = errors.New("Lokaler Ordner ist für den Sync gesperrt")

// Systemordner: weder sie noch etwas darunter wird synchronisiert. Der Agent schreibt als root/SYSTEM;
// ein Sync-Paar auf /etc oder C:\Windows (gesetzt im Web oder mit einem gestohlenen Agent-Token)
// wäre sonst Codeausführung als root/SYSTEM.
var unixForbiddenTrees = []string{
	"/etc", "/bin", "/sbin", "/usr", "/lib", "/lib32", "/lib64", "/libx32", "/boot", "/dev", "/proc", "/sys",
	"/run", "/root", "/snap", "/opt", "/var/lib", "/var/spool", "/var/run", "/var/db", "/var/cache", "/var/log",
	"/var/root", "/System", "/Library", "/Applications", "/private/etc", "/private/var/root", "/private/var/db",
	"/private/var/run", "/private/var/log", "/cores",
}

// Nur der Ordner selbst ist gesperrt (zu groß bzw. gemeinsam genutzt), Unterordner sind erlaubt.
var unixForbiddenExact = []string{"/", "/home", "/Users", "/Volumes", "/mnt", "/media", "/var", "/srv", "/tmp",
	"/var/tmp", "/private", "/private/var", "/private/tmp"}

func windowsForbidden() (trees, exact []string) {
	env := func(k, def string) string {
		if v := os.Getenv(k); v != "" {
			return v
		}
		return def
	}
	trees = []string{
		env("SystemRoot", `C:\Windows`), `C:\Windows`,
		env("ProgramFiles", `C:\Program Files`), env("ProgramFiles(x86)", `C:\Program Files (x86)`),
		env("ProgramW6432", `C:\Program Files`), env("ProgramData", `C:\ProgramData`),
	}
	drive := filepath.VolumeName(env("SystemDrive", "C:")) + `\`
	for _, d := range []string{"$Recycle.Bin", "System Volume Information", "Recovery", "Boot", "PerfLogs"} {
		trees = append(trees, filepath.Join(drive, d))
	}
	exact = []string{filepath.Join(drive, "Users"), filepath.Dir(env("PUBLIC", `C:\Users\Public`))}
	return trees, exact
}

// CheckLocalPath prüft einen lokalen Sync-Ordner: absoluter Pfad, kein Laufwerk/keine Wurzel, kein
// Systemordner, weder in noch über einem Verzeichnis des Agents (protected). Geprüft wird der Pfad wie
// angegeben und – falls vorhanden – mit aufgelösten Verknüpfungen.
func CheckLocalPath(p string, protected ...string) error {
	if p == "" || !filepath.IsAbs(p) {
		return fmt.Errorf("%w: kein absoluter Pfad", ErrLocalForbidden)
	}
	paths := []string{filepath.Clean(p)}
	if r, err := filepath.EvalSymlinks(p); err == nil && r != paths[0] {
		paths = append(paths, r)
	}
	var trees, exact []string
	if runtime.GOOS == "windows" {
		trees, exact = windowsForbidden()
	} else {
		trees, exact = unixForbiddenTrees, unixForbiddenExact
	}
	for _, c := range paths {
		if filepath.Dir(c) == c {
			return fmt.Errorf("%w: ein ganzes Laufwerk kann nicht synchronisiert werden", ErrLocalForbidden)
		}
		if reason := homeReason(runtime.GOOS, c); reason != "" {
			return fmt.Errorf("%w: %s", ErrLocalForbidden, reason)
		}
		for _, t := range trees {
			if pathEqual(c, t) || pathUnder(c, t) {
				return fmt.Errorf("%w: %s ist ein Systemordner", ErrLocalForbidden, t)
			}
		}
		for _, x := range exact {
			if pathEqual(c, x) {
				return fmt.Errorf("%w: %s kann nicht als Ganzes synchronisiert werden", ErrLocalForbidden, x)
			}
		}
		for _, d := range protected {
			if d == "" {
				continue
			}
			d = filepath.Clean(d)
			if pathEqual(c, d) || pathUnder(c, d) || pathUnder(d, c) {
				return fmt.Errorf("%w: enthält Daten des Polder Agents (%s)", ErrLocalForbidden, d)
			}
		}
	}
	return nil
}

func normCase(p string) string {
	p = filepath.Clean(p)
	if runtime.GOOS == "windows" || runtime.GOOS == "darwin" {
		p = strings.ToLower(p)
	}
	return p
}

func pathEqual(a, b string) bool { return normCase(a) == normCase(b) }

// pathUnder: liegt a unterhalb von b?
func pathUnder(a, b string) bool {
	na, nb := normCase(a), normCase(b)
	return strings.HasPrefix(na, strings.TrimRight(nb, `/\`)+string(filepath.Separator))
}

// homeReason prüft Pfade in Benutzerordnern (/home/<name>, /Users/<name>, /var/home/<name>,
// <Laufwerk>:\Users\<name>): gesperrt sind der Benutzerordner selbst (enthält .profile, .bashrc,
// NTUSER.DAT …) und darin Einstellungs- und Autostart-Ordner – alles, was mit „.“ beginnt (~/.config/autostart,
// ~/.ssh, ~/.local), unter macOS ~/Library (LaunchAgents), unter Windows AppData (Startmenü\Autostart).
// Dateien dort führen Anmeldung bzw. Programme aus. "" = erlaubt.
func homeReason(goos, p string) string {
	sep := "/"
	if goos == "windows" {
		sep = `\`
		p = strings.ReplaceAll(p, "/", sep)
	}
	if goos == "windows" || goos == "darwin" {
		p = strings.ToLower(p)
	}
	if goos == "windows" {
		if len(p) < 2 || p[1] != ':' {
			return ""
		}
		p = p[2:]
	}
	var comps []string
	for _, c := range strings.Split(p, sep) {
		if c != "" && c != "." {
			comps = append(comps, c)
		}
	}
	base := 0
	switch {
	case goos == "windows" && len(comps) >= 1 && comps[0] == "users":
		base = 1
	case goos != "windows" && len(comps) >= 1 && (comps[0] == "home" || comps[0] == "users"):
		base = 1
	case goos != "windows" && len(comps) >= 2 && comps[0] == "var" && comps[1] == "home":
		base = 2
	default:
		return ""
	}
	switch {
	case len(comps) <= base:
		return ""
	case len(comps) == base+1:
		return "ein ganzer Benutzerordner kann nicht synchronisiert werden (bitte einen Unterordner wählen)"
	}
	x := comps[base+1]
	if strings.HasPrefix(x, ".") || (goos == "darwin" && x == "library") || (goos == "windows" && x == "appdata") {
		return "Einstellungs- und Autostart-Ordner (" + comps[base+1] + ") werden nicht synchronisiert"
	}
	return ""
}

// CheckHomePath wendet die Regeln von homeReason auf einen weiteren Benutzerordner an (z. B. den des
// Benutzers der Oberfläche, wenn er nicht unter /home liegt).
func CheckHomePath(p, home string) error {
	if home == "" || !filepath.IsAbs(home) {
		return nil
	}
	home = filepath.Clean(home)
	if filepath.Dir(home) == home {
		return nil
	}
	paths := []string{filepath.Clean(p)}
	if r, err := filepath.EvalSymlinks(p); err == nil && r != paths[0] {
		paths = append(paths, r)
	}
	for _, c := range paths {
		if pathEqual(c, home) || pathUnder(home, c) {
			return fmt.Errorf("%w: ein ganzer Benutzerordner kann nicht synchronisiert werden", ErrLocalForbidden)
		}
		if !pathUnder(c, home) {
			continue
		}
		rel, err := filepath.Rel(home, c)
		if err != nil {
			continue
		}
		first := strings.Split(rel, string(filepath.Separator))[0]
		lower := strings.ToLower(first)
		if strings.HasPrefix(first, ".") || lower == "library" || lower == "appdata" {
			return fmt.Errorf("%w: Einstellungs- und Autostart-Ordner (%s) werden nicht synchronisiert", ErrLocalForbidden, first)
		}
	}
	return nil
}
