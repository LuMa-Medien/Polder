package browse

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/excludes"
)

func mkdirs(t *testing.T, root string, dirs ...string) {
	t.Helper()
	for _, d := range dirs {
		if err := os.MkdirAll(filepath.Join(root, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
}

func byName(res api.BrowseResult) map[string]api.BrowseEntry {
	out := map[string]api.BrowseEntry{}
	for _, e := range res.Entries {
		out[e.Name] = e
	}
	return out
}

func reason(e api.BrowseEntry) string {
	if e.ExcludeReason == nil {
		return ""
	}
	return *e.ExcludeReason
}

func TestListDirectories(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("Unix-Pfade")
	}
	root := t.TempDir()
	mkdirs(t, root, "Dokumente/Projekte", "leer", "cache/x", "System/a", "nas", "beta", "Alpha", "Volumes/Backup/a")
	if err := os.WriteFile(filepath.Join(root, "datei.txt"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "leer", "nur-datei"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	// symbolischer Link auf einen Ordner: wird nicht gelistet und nicht verfolgt
	if err := os.Symlink(filepath.Join(root, "Dokumente"), filepath.Join(root, "link")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(filepath.Join(root, "Dokumente"), filepath.Join(root, "leer", "link")); err != nil {
		t.Fatal(err)
	}
	// Name mit Steuerzeichen lässt sich nicht verlustfrei übertragen → entfällt
	mkdirs(t, root, "kaputt\nname")

	ex := excludes.Defaults("linux", []string{root + "/System", "cache"}, excludes.Options{})
	o := Options{
		Platform: "linux",
		Excludes: ex,
		Roots:    []string{"/"},
		Mounts:   map[string]string{root + "/nas": "cifs", root + "/beta": "ext4"},
	}
	res := List(context.Background(), root, o)
	if res.Error != nil {
		t.Fatal(*res.Error)
	}
	var names []string
	for _, e := range res.Entries {
		names = append(names, e.Name)
	}
	if got := strings.Join(names, ","); got != "Alpha,beta,cache,Dokumente,leer,nas,System,Volumes" {
		t.Fatalf("Reihenfolge/Auswahl: %s", got)
	}
	m := byName(res)
	if e := m["Dokumente"]; e.Path != root+"/Dokumente" || e.Type != "dir" || !e.HasChildren || e.DefaultExcluded || e.ExcludeReason != nil {
		t.Fatalf("%+v", e)
	}
	if e := m["leer"]; e.HasChildren {
		t.Fatal("nur Datei und Link: keine Unterordner")
	}
	if e := m["System"]; !e.DefaultExcluded || reason(e) != "system" {
		t.Fatalf("%+v", e)
	}
	if e := m["cache"]; !e.DefaultExcluded || reason(e) != "cache" {
		t.Fatalf("%+v", e)
	}
	// Netzlaufwerk: Mountpunkt, nicht Teil der Sicherung, Inhalt wird nicht angefasst
	if e := m["nas"]; e.Type != "mount" || !e.DefaultExcluded || reason(e) != "mount" || !e.HasChildren {
		t.Fatalf("%+v", e)
	}
	// anderes Dateisystem, aber nicht unter den Sicherungswurzeln → ausgeschlossen; als Wurzel → gesichert
	if e := m["beta"]; e.Type != "mount" || !e.DefaultExcluded || reason(e) != "mount" {
		t.Fatalf("%+v", e)
	}
	o.Roots = []string{"/", root + "/beta"}
	if e := byName(List(context.Background(), root, o))["beta"]; e.Type != "mount" || e.DefaultExcluded {
		t.Fatalf("%+v", e)
	}

	// JSON wie im Vertrag
	b, _ := json.Marshal(m["System"])
	if !strings.Contains(string(b), `"type":"dir","hasChildren":true,"defaultExcluded":true,"excludeReason":"system"`) {
		t.Fatal(string(b))
	}
	b, _ = json.Marshal(api.BrowseResult{Entries: res.Entries[:1]})
	if !strings.Contains(string(b), `"excludeReason":null`) || !strings.Contains(string(b), `"truncated":false,"error":null`) {
		t.Fatal(string(b))
	}
}

func TestRootsOutsideBackup(t *testing.T) {
	root := t.TempDir()
	mkdirs(t, root, "Users/max", "bin", "usr/local", "usr/share", "private/etc", "private/var")
	o := Options{Platform: "macos", Roots: []string{root + "/Users", root + "/usr/local", root + "/private/etc"}}
	m := byName(List(context.Background(), root, o))
	for name, excluded := range map[string]bool{"Users": false, "bin": true, "usr": false, "private": false} {
		if e := m[name]; e.DefaultExcluded != excluded {
			t.Errorf("%s: %+v", name, e)
		}
	}
	m = byName(List(context.Background(), root+"/usr", o))
	if m["local"].DefaultExcluded || !m["share"].DefaultExcluded || reason(m["share"]) != "system" {
		t.Fatalf("%+v", m)
	}
}

func TestErrorsAndRoots(t *testing.T) {
	root := t.TempDir()
	mkdirs(t, root, "a")
	if err := os.WriteFile(filepath.Join(root, "f"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	_ = os.Symlink(filepath.Join(root, "a"), filepath.Join(root, "l"))
	o := Options{Platform: "linux"}
	for p, want := range map[string]string{
		filepath.Join(root, "fehlt"): "Ordner nicht gefunden",
		filepath.Join(root, "f"):     "Kein Ordner",
		filepath.Join(root, "l"):     "Symbolische Links werden nicht verfolgt",
		"relativ":                    "Absoluter Pfad erwartet",
	} {
		res := List(context.Background(), p, o)
		if res.Error == nil || *res.Error != want || res.Entries == nil || len(res.Entries) != 0 {
			t.Errorf("%s: %+v", p, res)
		}
	}
	// Zugriff verweigert (root darf alles)
	if os.Geteuid() != 0 && runtime.GOOS != "windows" {
		mkdirs(t, root, "zu/innen")
		if err := os.Chmod(filepath.Join(root, "zu"), 0); err != nil {
			t.Fatal(err)
		}
		defer os.Chmod(filepath.Join(root, "zu"), 0o755)
		res := List(context.Background(), filepath.Join(root, "zu"), o)
		if res.Error == nil || *res.Error != "Zugriff verweigert" {
			t.Fatalf("%+v", res)
		}
		if e := byName(List(context.Background(), root, o))["zu"]; !e.HasChildren {
			t.Fatal("nicht lesbar → aufklappbar (Fehler beim Öffnen)")
		}
	}
	// Wurzeln: Windows = Laufwerke, sonst „/“
	o = Options{Platform: "windows", Drives: func() []string { return []string{`C:\`, `D:\`} }, Excludes: excludes.Windows(excludes.Options{})}
	res := List(context.Background(), "", o)
	if len(res.Entries) != 2 || res.Entries[0].Name != "C:" || res.Entries[0].Path != `C:\` || res.Entries[0].Type != "drive" || res.Entries[0].DefaultExcluded {
		t.Fatalf("%+v", res)
	}
	if runtime.GOOS != "windows" {
		res = List(context.Background(), "", Options{Platform: "linux"})
		if res.Error != nil || len(res.Entries) == 0 || !strings.HasPrefix(res.Entries[0].Path, "/") {
			t.Fatalf("%+v", res)
		}
	}
}

// Windows: UNC- und Gerätepfade vom Server werden nicht angefasst (der Dienst würde sich als Computerkonto
// bei einem fremden Rechner anmelden); Unix: nur absolute Pfade.
func TestRejectsNetworkAndRelativePaths(t *testing.T) {
	win := Options{Platform: "windows", Drives: func() []string { return []string{`C:\`} }}
	for _, p := range []string{`\\evil.example.org\share`, `//evil.example.org/share`, `\\?\C:\Windows`, `C:\x:ads`} {
		if res := List(context.Background(), p, win); res.Error == nil || *res.Error != errNotAbsPath.Error() {
			t.Errorf("%s: %+v", p, res)
		}
	}
	if res := List(context.Background(), "etc", Options{Platform: "linux"}); res.Error == nil {
		t.Errorf("relativer Pfad: %+v", res)
	}
}

func TestTruncated(t *testing.T) {
	root := t.TempDir()
	for i := 0; i < MaxEntries+3; i++ {
		if err := os.Mkdir(filepath.Join(root, fmt.Sprintf("d%05d", i)), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	res := List(context.Background(), root, Options{Platform: "linux"})
	if !res.Truncated || len(res.Entries) != MaxEntries || res.Error != nil {
		t.Fatalf("truncated=%v n=%d", res.Truncated, len(res.Entries))
	}
}

func TestParseMounts(t *testing.T) {
	m := ParseMounts("/dev/sda1 / ext4 rw 0 0\n//u1.example.de/backup /mnt/storage\\040box cifs rw 0 0\nproc /proc proc rw 0 0\n")
	if m["/mnt/storage box"] != "cifs" || m["/"] != "ext4" || m["/proc"] != "proc" {
		t.Fatal(m)
	}
}
