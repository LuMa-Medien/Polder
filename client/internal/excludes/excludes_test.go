package excludes

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestBuildUsesServerDefaultsOrBuiltin(t *testing.T) {
	o := Options{DatabaseDumps: true, AgentDirs: []string{"/var/lib/polder-agent/restic-cache"}}
	l := Build("linux", nil, []string{"*.iso", "*.iso"}, nil, o)
	j := strings.Join(l, "\n")
	for _, want := range []string{"/proc", "/usr/*", "!/usr/local", "/var/lib/postgresql", "*.tmp", "~$*", "Thumbs.db", "/var/lib/polder-agent/restic-cache", "*.iso"} {
		if !strings.Contains(j, want) {
			t.Fatalf("fehlt %q", want)
		}
	}
	if strings.Count(j, "*.iso") != 1 {
		t.Fatal("Doppelte nicht entfernt")
	}
	// „!/usr/local“ muss nach „/usr/*“ stehen
	if strings.Index(j, "/usr/*") > strings.Index(j, "!/usr/local") {
		t.Fatal("Reihenfolge")
	}
	l = Build("linux", []string{"/srv/cache"}, nil, nil, Options{})
	if strings.Contains(strings.Join(l, "\n"), "/proc") || l[0] != "/srv/cache" {
		t.Fatalf("Server-Standard nicht vorrangig: %v", l)
	}
	if !strings.Contains(strings.Join(Build("linux", nil, nil, nil, Options{}), "\n"), "/mnt") {
		t.Fatal("eingebaut")
	}
	if strings.Contains(strings.Join(Linux(Options{}), "\n"), "postgresql") {
		t.Fatal("ohne Dumps keine DB-Ausschlüsse")
	}
}

func TestWindowsAndMacOS(t *testing.T) {
	w := strings.Join(Windows(Options{SystemDrive: "D:"}), "\n")
	for _, want := range []string{`D:\Windows`, `D:\Program Files (x86)`, "$Recycle.Bin", "pagefile.sys", `D:\Users\*\AppData\Local\Temp`} {
		if !strings.Contains(w, want) {
			t.Fatalf("Windows: fehlt %q", want)
		}
	}
	m := strings.Join(MacOS(Options{}), "\n")
	for _, want := range []string{"/System", "/Users/*/Library/Caches", ".Spotlight-V100", "/private/var/vm"} {
		if !strings.Contains(m, want) {
			t.Fatalf("macOS: fehlt %q", want)
		}
	}
}

func TestCleanListDropsNewlines(t *testing.T) {
	l := cleanList([]string{"a\nb", " ", "# Kommentar", "ok"})
	if len(l) != 1 || l[0] != "ok" {
		t.Fatal(l)
	}
}

func TestWriteFile(t *testing.T) {
	p := filepath.Join(t.TempDir(), "x", "ex.txt")
	if err := WriteFile(p, []string{"/a", "/b"}); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(p)
	if !strings.HasSuffix(string(b), "/a\n/b\n") {
		t.Fatalf("%q", b)
	}
}

func TestSyncExcluded(t *testing.T) {
	for _, n := range []string{"~$Bericht.docx", "a.TMP", ".~lock.x.ods#", ".DS_Store", "thumbs.db", "Desktop.ini", ".polder-sync-1.tmp", ".polder-papierkorb", ".Trash-1000"} {
		if !SyncExcluded(n) {
			t.Errorf("%s sollte ausgeschlossen sein", n)
		}
	}
	for _, n := range []string{"Bericht.docx", "tmp", "lock.txt"} {
		if SyncExcluded(n) {
			t.Errorf("%s sollte synchronisiert werden", n)
		}
	}
}
