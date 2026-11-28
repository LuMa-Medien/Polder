package filesync

import (
	"regexp"
	"strings"

	"golang.org/x/text/unicode/norm"
)

// Geschützte Orte im Sync-Ordner (Konzept 5.10): Dateien, die Programme ohne weiteres Zutun ausführen oder
// auswerten – beim Öffnen des Ordners in Git, einem Editor oder einer Shell, bei der Anmeldung oder schon beim
// Anzeigen im Explorer. Ein übernommener Server könnte sie sonst über den Sync anlegen (z. B. ein
// PowerShell-Profil in „Dokumente“ oder einen Git-Hook in einem Projektordner).
//
// Aus der Cloud wird dort nichts angelegt und nichts überschrieben: Der Eintrag wird übersprungen und als
// Hinweis gemeldet. Vorhandene lokale Dateien werden weiter hochgeladen (ändern sich beide Seiten, gewinnt
// die lokale Fassung; die aus der Cloud bleibt dort als frühere Version erhalten). Löschungen aus der Cloud
// (Papierkorb) bleiben möglich. Groß-/Kleinschreibung zählt nicht (auch nicht unter Linux: Sync-Ordner können
// auf Dateisystemen ohne Unterscheidung liegen).

// Ordner, unter denen nichts angelegt wird – an jeder Stelle des Pfads (auch oberhalb des Sync-Ordners).
var protectedDirs = map[string]string{
	".git":    "Git-Einstellungen und -Hooks",
	".hg":     "Mercurial-Einstellungen und -Hooks",
	".vscode": "Aufgaben und Einstellungen von VS Code",
	".idea":   "Ausführungskonfigurationen von JetBrains-IDEs",
	".direnv": "direnv",
}

// Dateinamen an jeder Stelle.
var protectedFiles = map[string]string{
	".envrc": "direnv",
}

// Nur unter Windows: Dateien, die der Explorer beim Anzeigen eines Ordners auswertet (Symbole und Ziele von
// Verknüpfungen, Ordnereinstellungen – u. a. Anmeldung bei fremden Rechnern).
var windowsProtectedFiles = map[string]string{
	"desktop.ini": "Ordnereinstellungen des Explorers",
	"autorun.inf": "Autostart von Laufwerken",
}

var windowsProtectedExts = []string{".lnk", ".url", ".scf", ".library-ms", ".searchconnector-ms"}

// Direkt im Sync-Ordner (falls er doch einem Benutzerordner entspricht – den sperrt CheckLocalPath ohnehin):
// Anmelde-Skripte der Shells, SSH-Schlüssel, Autostart.
var protectedTopFiles = map[string]bool{
	".bashrc": true, ".bash_profile": true, ".bash_login": true, ".bash_logout": true, ".profile": true,
	".zshrc": true, ".zshenv": true, ".zprofile": true, ".zlogin": true, ".cshrc": true, ".tcshrc": true,
	".login": true, ".xprofile": true, ".xinitrc": true, ".xsession": true, ".pam_environment": true, ".ssh": true,
}

var protectedTopDirs = [][]string{{".config", "autostart"}, {".config", "systemd"}, {"library", "launchagents"}}

// shortName: Kurzname im 8.3-Format (GIT~1, DESKTO~1.INI) – unter Windows ein zweiter Name für einen
// vorhandenen Eintrag, über den sich die Regeln umgehen ließen.
var shortName = regexp.MustCompile(`~[0-9]+(\.[^.]*)?$`)

// Zeichen, die HFS+ (macOS) in Namen übergeht (".g" + U+200C + "it" wäre dort ".git").
var ignorableRunes = strings.NewReplacer(
	"\u200c", "", "\u200d", "", "\u200e", "", "\u200f", "",
	"\u202a", "", "\u202b", "", "\u202c", "", "\u202d", "", "\u202e", "",
	"\u206a", "", "\u206b", "", "\u206c", "", "\u206d", "", "\u206e", "", "\u206f", "", "\ufeff", "",
)

func foldName(s string) string {
	return strings.ToLower(ignorableRunes.Replace(norm.NFC.String(s)))
}

func splitComps(p, goos string) []string {
	if goos == "windows" {
		p = strings.ReplaceAll(p, `\`, "/")
	}
	var out []string
	for _, c := range strings.Split(p, "/") {
		if c != "" && c != "." {
			out = append(out, foldName(c))
		}
	}
	return out
}

// blockedReason liefert, warum der Eintrag key (relativ zum Sync-Ordner root, „/“-getrennt) nicht aus der
// Cloud angelegt oder überschrieben werden darf; "" = erlaubt. Gilt für den Eintrag selbst und alles darunter.
func blockedReason(goos, root, key string) string {
	rootComps := splitComps(root, goos)
	if goos == "windows" && len(rootComps) > 0 && strings.HasSuffix(rootComps[0], ":") {
		rootComps = rootComps[1:] // Laufwerk
	}
	keyComps := splitComps(key, goos)
	if len(keyComps) == 0 {
		return ""
	}
	all := append(append([]string{}, rootComps...), keyComps...)
	last := all[len(all)-1]
	for j, c := range all {
		if r, ok := protectedDirs[c]; ok {
			return r
		}
		if (c == "windowspowershell" || c == "powershell") && j < len(all)-1 {
			rest := all[j+1:]
			if rest[0] == "modules" {
				return "PowerShell-Module"
			}
			if len(rest) == 1 && strings.HasSuffix(rest[0], "profile.ps1") {
				return "PowerShell-Profil"
			}
		}
	}
	if r, ok := protectedFiles[last]; ok {
		return r
	}
	if protectedTopFiles[keyComps[0]] {
		return "Anmelde- und Autostart-Dateien"
	}
	for _, d := range protectedTopDirs {
		if len(keyComps) >= len(d) && keyComps[0] == d[0] && keyComps[1] == d[1] {
			return "Anmelde- und Autostart-Dateien"
		}
	}
	if goos == "windows" {
		if r, ok := windowsProtectedFiles[last]; ok {
			return r
		}
		for _, ext := range windowsProtectedExts {
			if strings.HasSuffix(last, ext) {
				return "Verknüpfungen (wertet der Explorer beim Anzeigen aus)"
			}
		}
		for _, c := range keyComps {
			if shortName.MatchString(c) {
				return "Kurzname im 8.3-Format"
			}
		}
	}
	return ""
}

// writesLocal: legt die Entscheidung lokal etwas an oder überschreibt es?
func writesLocal(a action) bool {
	return a == actDownload || a == actMkdirLocal || a == actConflict
}
