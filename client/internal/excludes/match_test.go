package excludes

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestMatcherResticSemantics(t *testing.T) {
	m := NewMatcher([]string{"/proc", "/usr/*", "!/usr/local", "*.tmp", "Backups.backupdb", "/home/*/.cache", "/srv/**/logs"}, false)
	for p, want := range map[string]bool{
		"/proc":                        true,
		"/proc/1/stat":                 true, // alles unterhalb
		"/processes":                   false,
		"/usr":                         false, // /usr/* trifft nur Inhalte
		"/usr/bin":                     true,
		"/usr/local":                   false, // „!“ nimmt zurück
		"/usr/local/bin":               false,
		"/home/max/a.tmp":              true, // relative Muster überall
		"/Volumes/TM/Backups.backupdb": true,
		"/home/max/.cache/x":           true,
		"/home/.cache":                 false,
		"/srv/logs":                    true, // ** = auch kein Ordner
		"/srv/a/b/logs/x":              true,
		"/srv/a/b/log":                 false,
	} {
		if got, _ := m.Match(p); got != want {
			t.Errorf("%s: %v, erwartet %v", p, got, want)
		}
	}
	if ok, by := m.Match("/usr/share/doc"); !ok || by != "/usr/*" {
		t.Fatal(ok, by)
	}
	if MatchOne("!/usr/local", "/usr/local", false) || !MatchOne("/usr", "/usr/x", false) {
		t.Fatal("MatchOne")
	}
}

func TestMatcherWindows(t *testing.T) {
	m := NewMatcher(Windows(Options{SystemDrive: "C:"}), true)
	for p, want := range map[string]bool{
		`C:\Windows`:                          true,
		`c:\windows\System32`:                 true, // ohne Groß-/Kleinschreibung
		`C:\Users\Max\AppData\Local\Temp`:     true,
		`C:\Users\Max\AppData\Local`:          false,
		`D:\$Recycle.Bin\S-1-5`:               true,
		`C:\Users\Max\Documents`:              false,
		`C:\Program Files (x86)\Steam`:        true,
		`D:\Spiele\System Volume Information`: true,
	} {
		if got, _ := m.Match(p); got != want {
			t.Errorf("%s: %v, erwartet %v", p, got, want)
		}
	}
}

func TestLiteralAndFileEscaping(t *testing.T) {
	if got := Literal(`/home/max/[alt] *?\x `, false); got != `/home/max/\[alt\] \*\?\\x?` {
		t.Fatal(got)
	}
	if got := Literal(`C:\Daten\[alt]`, true); got != `C:\Daten\?alt?` {
		t.Fatal(got)
	}
	// Literal trifft genau diesen Ordner (samt Inhalt), nicht Geschwister
	lit := Literal("/home/max/[alt] a*", false)
	if !MatchOne(lit, "/home/max/[alt] a*/x", false) || MatchOne(lit, "/home/max/a alt", false) || MatchOne(lit, "/home/max/[alt] ab", false) {
		t.Fatal("Literal trifft falsch")
	}
	for in, want := range map[string]string{
		"$Recycle.Bin": "[$]Recycle.Bin",
		"/a/$/b":       "/a/$/b",
		"/a/b$":        "/a/b$",
		"/a/[$x]":      "/a/[$x]",
		"/a/${HOME}":   "/a/[$]{HOME}",
		`/a/\$x`:       `/a/[$]x`, // „\$“ meint „$“, restic ersetzt aber vorher
		`/a/\$/b`:      `/a/\$/b`,
	} {
		if got := escapeForFile(in, false); got != want {
			t.Errorf("%q → %q, erwartet %q", in, got, want)
		}
	}
	if got := escapeForFile(`C:\$WinREAgent`, true); got != `C:\[$]WinREAgent` {
		t.Fatal(got)
	}
	p := filepath.Join(t.TempDir(), "ex.txt")
	if err := WriteFile(p, []string{"$Recycle.Bin"}); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(p); !strings.Contains(string(b), "\n[$]Recycle.Bin\n") {
		t.Fatalf("%q", b)
	}
}

func TestBuildIncludeAndExcludePaths(t *testing.T) {
	o := Options{
		AgentDirs:    []string{"/var/lib/polder-agent/restic-cache"},
		IncludePaths: []string{"/mnt/storagebox/daten", "/home/max"},
		ExcludePaths: []string{"/home/max/Videos", "/srv/[alt]"},
	}
	l := Build("linux", nil, []string{"*.iso"}, nil, o)
	m := NewMatcher(l, false)
	for p, want := range map[string]bool{
		"/mnt/storagebox/daten":              false, // ausdrücklich gewählt, trotz /mnt
		"/mnt/storagebox/daten/a/b":          false,
		"/mnt/storagebox/daten/x.tmp":        true, // tiefere eingebaute Ausschlüsse bleiben
		"/mnt/storagebox/daten/film.iso":     true, // Nutzer-Muster bleiben
		"/mnt/storagebox/anderes":            true, // /mnt gilt weiter
		"/mnt":                               true,
		"/proc":                              true,
		"/home/max/Dokumente":                false,
		"/home/max/Videos":                   true, // excludePaths gewinnt
		"/home/max/Videos/Urlaub":            true,
		"/home/max/Videos2":                  false,
		"/srv/[alt]/x":                       true,
		"/srv/a":                             false,
		"/var/lib/polder-agent/restic-cache": true,
	} {
		if got, _ := m.Match(p); got != want {
			t.Errorf("%s: %v, erwartet %v\n%s", p, got, want, strings.Join(l, "\n"))
		}
	}
	j := strings.Join(l, "\n")
	if !strings.Contains(j, "!/mnt/storagebox/daten") || strings.Contains(j, "!/home/max") {
		t.Fatalf("Rücknahme nur für betroffene Pfade:\n%s", j)
	}
	// /mnt wird nach der Rücknahme nicht erneut angewendet, /proc schon
	tail := j[strings.Index(j, "!/mnt/storagebox/daten"):]
	if strings.Contains(tail, "\n/mnt\n") || !strings.Contains(tail, "\n/proc\n") {
		t.Fatalf("Reihenfolge:\n%s", tail)
	}

	// Windows: Systemordner ausdrücklich gewählt
	w := Build("windows", nil, nil, nil, Options{SystemDrive: "C:", IncludePaths: []string{`C:\Windows\Fonts`}, ExcludePaths: []string{`C:\Users\Max\Downloads`}})
	wm := NewMatcher(w, true)
	for p, want := range map[string]bool{
		`C:\Windows\Fonts\arial.ttf`: false,
		`C:\Windows\System32`:        true,
		`C:\Windows\Fonts\x.tmp`:     true,
		`c:\users\max\downloads\a`:   true,
	} {
		if got, _ := wm.Match(p); got != want {
			t.Errorf("%s: %v, erwartet %v", p, got, want)
		}
	}
	// ohne betroffene IncludePaths: unverändert (keine Wiederholung)
	if a, b := Build("linux", nil, nil, nil, Options{IncludePaths: []string{"/home"}}), Build("linux", nil, nil, nil, Options{}); strings.Join(a, "|") != strings.Join(b, "|") {
		t.Fatal("unnötige Rücknahme")
	}
}

func TestReason(t *testing.T) {
	for p, want := range map[string]string{
		"/proc": "system", `C:\Windows`: "system", "/var/lib/postgresql": "database", "/var/cache": "cache",
		`C:\Users\*\AppData\Local\Temp`: "temp", "*.tmp": "temp", "/tmp": "temp", "/mnt": "mount", "/media": "mount",
		"/Volumes": "mount", "$Recycle.Bin": "other", "/Users/*/.Trash": "other", "/var/lib/polder-agent/restic-cache": "cache",
		"/usr/*": "system", "Thumbs.db": "other",
	} {
		if got := Reason(p); got != want {
			t.Errorf("%s: %s, erwartet %s", p, got, want)
		}
	}
}
