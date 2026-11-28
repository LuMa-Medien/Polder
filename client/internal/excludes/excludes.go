// Package excludes stellt die Ausschlussliste für restic zusammen (Konzept 5.4):
// eingebaute Ausschlüsse je Betriebssystem (Rückfall, wenn der Server keine `defaults`
// liefert), Server-Standard, Nutzer-Muster und dynamische Einträge (OneDrive-Platzhalter).
package excludes

import (
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
)

// Common gilt auf allen Systemen (Dateinamen, überall).
var Common = []string{
	"*.tmp",
	"~$*",
	".DS_Store",
	"Thumbs.db",
}

// Options beeinflussen die eingebauten Ausschlüsse.
type Options struct {
	// DatabaseDumps: Datenbank-Verzeichnisse auslassen, sie werden stattdessen gedumpt.
	DatabaseDumps bool
	// SystemDrive (Windows), Standard „C:“.
	SystemDrive string
	// AgentDirs werden immer ausgeschlossen (restic-Cache, Sync-Datenbanken, Logs des Agents).
	AgentDirs []string
	// IncludePaths: ausdrücklich gewählte Ordner (settings.includePaths). Eingebaute Ausschlüsse, die
	// einen davon (oder einen übergeordneten Ordner) treffen, gelten für ihn und seinen Inhalt nicht.
	IncludePaths []string
	// ExcludePaths: Ordner aus der Ordnerauswahl (settings.excludePaths), die samt Inhalt nie
	// gesichert werden – auch nicht innerhalb von IncludePaths.
	ExcludePaths []string
}

// Linux liefert die eingebauten Ausschlüsse für Linux.
func Linux(o Options) []string {
	l := []string{
		"/proc", "/sys", "/dev", "/run", "/tmp", "/var/tmp", "/var/cache",
		"/var/lib/apt/lists", "/var/lib/docker/overlay2", "/lost+found", "/swapfile",
		"/mnt", "/media",
		// /usr nur ohne /usr/local (Systemdateien kommen aus Paketen)
		"/usr/*", "!/usr/local",
		"/bin", "/sbin", "/lib", "/lib32", "/lib64", "/libx32", "/boot", "/snap",
	}
	if o.DatabaseDumps {
		l = append(l, "/var/lib/postgresql", "/var/lib/mysql")
	}
	return l
}

// MacOS liefert die eingebauten Ausschlüsse für macOS.
func MacOS(Options) []string {
	return []string{
		"/System", "/Library/Caches", "/Users/*/Library/Caches", "/Users/*/.Trash",
		"/Users/*/Library/Containers/*/Data/Library/Caches",
		"/private/var/vm", "/private/tmp", "/private/var/folders",
		".Spotlight-V100", ".fseventsd", ".DocumentRevisions-V100", ".TemporaryItems", ".Trashes",
		"/Volumes", "Backups.backupdb",
	}
}

// Windows liefert die eingebauten Ausschlüsse für Windows (für --iexclude-file).
func Windows(o Options) []string {
	sd := o.SystemDrive
	if sd == "" {
		sd = "C:"
	}
	sd = strings.TrimRight(sd, `\/`)
	users := sd + `\Users\*`
	return []string{
		sd + `\Windows`, sd + `\Program Files`, sd + `\Program Files (x86)`, sd + `\ProgramData\Microsoft`,
		sd + `\Recovery`, sd + `\$WinREAgent`, sd + `\Windows.old`,
		"$Recycle.Bin", "System Volume Information", "pagefile.sys", "hiberfil.sys", "swapfile.sys", "DumpStack.log.tmp",
		users + `\AppData\Local\Temp`,
		users + `\AppData\Local\Microsoft\Windows\INetCache`,
		users + `\AppData\Local\CrashDumps`,
		users + `\AppData\Local\Google\Chrome\User Data\*\Cache`,
		users + `\AppData\Local\Google\Chrome\User Data\*\Code Cache`,
		users + `\AppData\Local\Google\Chrome\User Data\*\GPUCache`,
		users + `\AppData\Local\Microsoft\Edge\User Data\*\Cache`,
		users + `\AppData\Local\Microsoft\Edge\User Data\*\Code Cache`,
		users + `\AppData\Local\Microsoft\Edge\User Data\*\GPUCache`,
		users + `\AppData\Local\BraveSoftware\Brave-Browser\User Data\*\Cache`,
		users + `\AppData\Local\Mozilla\Firefox\Profiles\*\cache2`,
	}
}

// Builtin liefert die eingebauten Ausschlüsse für ein Betriebssystem (linux | macos | windows).
func Builtin(platform string, o Options) []string {
	switch platform {
	case "windows":
		return Windows(o)
	case "macos":
		return MacOS(o)
	default:
		return Linux(o)
	}
}

// Defaults liefert die eingebauten Ausschlüsse, wie sie das Backup verwendet: Server-Standard für
// die Plattform (oder, wenn der Server keinen liefert, die eingebauten Muster) + überall gültige
// Muster. Die Ordnerauswahl kennzeichnet damit „standardmäßig ausgeschlossene“ Ordner.
func Defaults(platform string, serverDefaults []string, o Options) []string {
	base := serverDefaults
	if len(cleanList(base)) == 0 {
		base = Builtin(platform, o)
	}
	return cleanList(append(append([]string{}, base...), Common...))
}

// Build stellt die Liste zusammen (Reihenfolge zählt, „!“ nimmt Vorheriges zurück):
//  1. eingebaute Ausschlüsse (Defaults),
//  2. für jeden IncludePath, den ein eingebauter Ausschluss trifft: „!<Pfad>“ und danach die
//     übrigen eingebauten Muster erneut – so gilt nur der Ausschluss, der den gewählten Ordner selbst
//     (bzw. einen übergeordneten) trifft, nicht; tiefere (z. B. Temp-Ordner darin) bleiben,
//  3. Agent-Verzeichnisse, Nutzer-Muster, ExcludePaths (exakt, samt Inhalt), dynamische Einträge.
//
// Doppelte werden entfernt (außer den bewusst wiederholten eingebauten Mustern aus Schritt 2).
func Build(platform string, serverDefaults []string, user []string, dynamic []string, o Options) []string {
	windows := platform == "windows"
	builtin := Defaults(platform, serverDefaults, o)
	lift := liftForIncludes(builtin, o.IncludePaths, windows)
	var rest []string
	rest = append(rest, o.AgentDirs...)
	rest = append(rest, user...)
	for _, p := range o.ExcludePaths {
		if strings.TrimSpace(p) != "" {
			rest = append(rest, Literal(p, windows))
		}
	}
	rest = append(rest, dynamic...)
	out := append(append([]string{}, builtin...), lift...)
	if len(lift) == 0 {
		return cleanList(append(out, rest...))
	}
	return append(out, cleanList(rest)...)
}

// liftForIncludes liefert die Muster aus Schritt 2 von Build (leer, wenn kein IncludePath unter
// einen eingebauten Ausschluss fällt).
func liftForIncludes(builtin, includes []string, windows bool) []string {
	m := NewMatcher(builtin, windows)
	lifted := map[string]bool{}
	var negs []string
	for _, inc := range includes {
		inc = strings.TrimSpace(inc)
		if inc == "" {
			continue
		}
		if ok, _ := m.Match(inc); !ok {
			continue
		}
		for _, p := range builtin {
			if MatchOne(p, inc, windows) {
				lifted[p] = true
			}
		}
		negs = append(negs, "!"+Literal(inc, windows))
	}
	if len(negs) == 0 {
		return nil
	}
	out := cleanList(negs)
	for _, p := range builtin {
		if !lifted[p] {
			out = append(out, p)
		}
	}
	return out
}

// Reason ordnet einen Ausschluss einer Kategorie der Ordnerauswahl zu
// (system | cache | temp | database | mount | other).
func Reason(pattern string) string {
	p := strings.ToLower(strings.TrimPrefix(pattern, "!"))
	p = strings.ReplaceAll(p, `\`, "/")
	last := p
	if i := strings.LastIndex(p, "/"); i >= 0 {
		last = p[i+1:]
	}
	// nach dem letzten Bestandteil (der Ordner, um den es geht), nicht nach dem Weg dorthin
	switch {
	case strings.Contains(last, "postgresql") || strings.Contains(last, "mysql") || strings.Contains(last, "mariadb"):
		return "database"
	case strings.Contains(last, "cache"):
		return "cache"
	case strings.Contains(last, "temp") || strings.Contains(last, "tmp") || last == "crashdumps":
		return "temp"
	case p == "/mnt" || p == "/media" || p == "/volumes" || strings.HasPrefix(p, "/mnt/") || strings.HasPrefix(p, "/media/"):
		return "mount"
	case strings.Contains(last, "recycle") || strings.Contains(last, "trash") || strings.Contains(last, "backupdb") ||
		strings.Contains(last, "timemachine") || last == ".ds_store" || last == "thumbs.db" || strings.HasPrefix(last, "~$"):
		return "other"
	}
	return "system"
}

func cleanList(in []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, p := range in {
		p = strings.TrimSpace(p)
		// Zeilenumbrüche würden die Datei zerlegen; Kommentare sind erlaubt, aber unnötig
		if p == "" || strings.ContainsAny(p, "\r\n") || strings.HasPrefix(p, "#") {
			continue
		}
		if seen[p] {
			continue
		}
		seen[p] = true
		out = append(out, p)
	}
	return out
}

// windowsFile: Ausschlussdatei im Windows-Format (kein „\“ als Escape-Zeichen).
var windowsFile = runtime.GOOS == "windows"

// WriteFile schreibt die Muster in eine Datei (eine Zeile je Muster). „$“ wird so maskiert, dass
// restic es nicht als Umgebungsvariable liest.
func WriteFile(path string, patterns []string) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	var b strings.Builder
	b.WriteString("# Von polder-agent erzeugt – Änderungen gehen verloren. Eigene Muster im Web unter Geräte → Einstellungen.\n")
	for _, p := range patterns {
		b.WriteString(escapeForFile(p, windowsFile))
		b.WriteByte('\n')
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(b.String()), 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// SyncExcluded meldet Dateinamen, die der Datei-Sync nie überträgt (Konzept 5.9) –
// zusätzlich zu den eigenen Hilfsdateien des Agents.
func SyncExcluded(name string) bool {
	low := strings.ToLower(name)
	switch {
	case strings.HasPrefix(name, "~$"),
		strings.HasSuffix(low, ".tmp"),
		strings.HasPrefix(name, ".~lock."),
		low == ".ds_store", low == "thumbs.db", low == "desktop.ini",
		strings.HasPrefix(name, ".polder-sync"), name == ".polder-papierkorb",
		low == ".trash", low == ".trashes", strings.HasPrefix(low, ".trash-"),
		low == "$recycle.bin", low == "system volume information":
		return true
	}
	return false
}

// SortedCopy liefert eine sortierte Kopie (Tests/Anzeige).
func SortedCopy(in []string) []string {
	out := append([]string(nil), in...)
	sort.Strings(out)
	return out
}
