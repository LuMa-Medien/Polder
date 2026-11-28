package restore

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

func TestBuildPlanTarget(t *testing.T) {
	p, err := BuildPlan("linux", "s1", Request{Paths: []string{"/etc/", "home/max"}, Target: "/root/restore", Overwrite: "if-newer"})
	if err != nil || len(p) != 1 {
		t.Fatal(p, err)
	}
	got := strings.Join(restic.RestoreArgs(p[0]), " ")
	if got != "restore --json --target /root/restore --overwrite if-newer --include /etc --include /home/max s1" {
		t.Fatal(got)
	}
	if _, err := BuildPlan("linux", "s1", Request{}); err == nil {
		t.Fatal("ohne Ziel")
	}
	if _, err := BuildPlan("linux", "s1", Request{Target: "/x", Overwrite: "rename"}); err == nil {
		t.Fatal("unbekannte Regel")
	}
	p, _ = BuildPlan("linux", "s1", Request{Target: "/x", Paths: []string{"/"}})
	if len(p[0].Includes) != 0 || p[0].Overwrite != "if-changed" {
		t.Fatalf("„/“ = alles: %+v", p[0])
	}
}

// fakeFS ersetzt statPath: vorhandene Ordner (true) und Dateien (false).
func fakeFS(t *testing.T, entries map[string]bool) {
	old := statPath
	statPath = func(p string) (bool, bool) {
		isDir, ok := entries[p]
		return ok, ok && isDir
	}
	t.Cleanup(func() { statPath = old })
}

func TestBuildPlanOriginal(t *testing.T) {
	fakeFS(t, map[string]bool{"/": true, "/etc": true, "/srv": true, "/srv/www": true, "/home": true, "/home/max": true,
		"/opt/app": false})
	p, err := BuildPlan("linux", "s1", Request{ToOriginal: true,
		Paths: []string{"/etc/nginx", "/srv/www/neu/a.html", "/etc/hosts", "/var/lib/x", "/home/max/[1].txt"}})
	if err != nil || len(p) != 4 {
		t.Fatal(p, err)
	}
	// vorhandene Elternordner sind Ziel und Unterpfad (restic lässt sie unverändert); fehlende Ordner (neu/) legt
	// restic mit den Rechten aus dem Snapshot an
	got := []string{}
	for _, s := range p {
		got = append(got, strings.Join(restic.RestoreArgs(s), " "))
	}
	want := []string{
		"restore --json --target /etc --overwrite if-changed --include /nginx --include /hosts s1:/etc",
		"restore --json --target /srv/www --overwrite if-changed --include /neu/a.html s1:/srv/www",
		"restore --json --target / --overwrite if-changed --include /var/lib/x s1",
		"restore --json --target /home/max --overwrite if-changed --include /[[]1].txt s1:/home/max",
	}
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Fatalf("\n%s", strings.Join(got, "\n"))
	}
	if _, err := BuildPlan("linux", "s1", Request{ToOriginal: true, Paths: []string{"/opt/app/conf"}}); err == nil {
		t.Fatal("Datei an Stelle eines Ordners: Abbruch erwartet")
	}
	if _, err := BuildPlan("linux", "s1", Request{ToOriginal: true}); err == nil {
		t.Fatal("Originalort ohne Pfade ist zu gefährlich")
	}
	p, err = BuildPlan("windows", "s1", Request{ToOriginal: true, Paths: []string{"/C/Users/Max/Dokumente", "/D/Fotos/2024"}, Overwrite: "never"})
	if err != nil || len(p) != 2 {
		t.Fatal(p, err)
	}
	if p[0].SubPath != "/C/Users/Max" || p[0].Target != `C:\Users\Max` || p[0].Includes[0] != "/Dokumente" {
		t.Fatalf("%+v", p[0])
	}
	if p[1].Target != `D:\Fotos` {
		t.Fatalf("%+v", p[1])
	}
}

// Gewählte Pfade sind wörtlich gemeint: Platzhalter (* ? [) dürfen keine anderen Dateien treffen.
func TestBuildPlanIncludesAreLiteral(t *testing.T) {
	p, err := BuildPlan("linux", "s1", Request{Target: "/x", Paths: []string{"/srv/Foto [1].jpg", "/srv/b?.txt", `/srv/a\b*`}})
	if err != nil {
		t.Fatal(err)
	}
	want := []string{"/srv/Foto [[]1].jpg", "/srv/b[?].txt", `/srv/a[\\]b[*]`}
	if strings.Join(p[0].Includes, "|") != strings.Join(want, "|") {
		t.Fatalf("%q", p[0].Includes)
	}
	fakeFS(t, map[string]bool{"/": true})
	p, _ = BuildPlan("linux", "s1", Request{ToOriginal: true, Paths: []string{"/srv/[alt]"}})
	if p[0].Includes[0] != "/srv/[[]alt]" {
		t.Fatalf("%q", p[0].Includes)
	}
	// Windows: „\“ ist Trennzeichen, Unterpfad bleibt wörtlich (restic löst <snapshot>:<pfad> ohne Muster auf)
	p, _ = BuildPlan("windows", "s1", Request{ToOriginal: true, Paths: []string{`\C\Users\Max\Rechnung [2].pdf`}})
	if p[0].SubPath != "/C/Users/Max" || p[0].Includes[0] != "/Rechnung [[]2].pdf" {
		t.Fatalf("%+v", p[0])
	}
}

// resticFixture sichert die Dateien files (relativ zu src) mit echtem restic in ein lokales Repository.
func resticFixture(t *testing.T, files []string) (svc *Service, tgt *Target, snap restic.Snapshot, src string) {
	t.Helper()
	bin := fakeserver.FindTool("restic")
	if bin == "" || runtime.GOOS == "windows" {
		t.Skip("restic nicht installiert")
	}
	dir := t.TempDir()
	src = filepath.Join(dir, "quelle")
	for _, n := range files {
		p := filepath.Join(src, n)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(n), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	repoEnv := []string{"RESTIC_REPOSITORY=" + filepath.Join(dir, "repo"), "RESTIC_PASSWORD=test", "RESTIC_CACHE_DIR=" + filepath.Join(dir, "cache")}
	for _, args := range [][]string{{"init"}, {"backup", "--host", "test", src}} {
		cmd := exec.Command(bin, args...)
		cmd.Env = append(os.Environ(), repoEnv...)
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("restic %v: %v\n%s", args, err, out)
		}
	}
	// ExtraEnv kommt nach den Repo-Angaben und gewinnt: lokales Repository statt REST
	r := &restic.Runner{Bin: bin, ExtraEnv: repoEnv}
	svc = &Service{Restic: r, GOOS: runtime.GOOS}
	tgt = &Target{Repo: restic.Repo{URL: "http://127.0.0.1:1/unbenutzt/", Password: "test"}}
	snaps, err := r.Snapshots(context.Background(), tgt.Repo)
	if err != nil || len(snaps) != 1 {
		t.Fatal(snaps, err)
	}
	return svc, tgt, snaps[0], src
}

// Mit echtem restic: Die Auswahl „a[1].txt“ und „b?.txt“ stellt genau diese beiden Dateien her – nicht „a1.txt“
// oder „bx.txt“ (die restic als Muster getroffen hätte).
func TestRestoreSelectionWithGlobCharsRealRestic(t *testing.T) {
	svc, tgt, snap, src := resticFixture(t, []string{"a[1].txt", "a1.txt", "b?.txt", "bx.txt"})
	target := filepath.Join(filepath.Dir(src), "ziel")
	_, err := svc.RunSnapshot(context.Background(), tgt, snap, Request{Target: target, Overwrite: "never",
		Paths: []string{filepath.ToSlash(filepath.Join(src, "a[1].txt")), filepath.ToSlash(filepath.Join(src, "b?.txt"))}}, nil)
	if err != nil {
		t.Fatal(err)
	}
	entries, _ := os.ReadDir(filepath.Join(target, src))
	var got []string
	for _, e := range entries {
		got = append(got, e.Name())
	}
	sort.Strings(got)
	if strings.Join(got, "|") != "a[1].txt|b?.txt" {
		t.Fatalf("wiederhergestellt: %v", got)
	}
}

// Mit echtem restic am Originalort: Die gewählte Datei kommt zurück, Rechte und Zeiten der vorhandenen
// Elternordner bleiben, wie sie sind (mit Ziel „/“ setzte restic sie auf den Stand des Snapshots).
func TestRestoreOriginalKeepsParentsRealRestic(t *testing.T) {
	svc, tgt, snap, src := resticFixture(t, []string{"d/a.txt", "d/b.txt"})
	d := filepath.Join(src, "d")
	old := time.Date(2001, 1, 1, 0, 0, 0, 0, time.UTC)
	if err := os.Remove(filepath.Join(d, "a.txt")); err != nil {
		t.Fatal(err)
	}
	for p, mode := range map[string]os.FileMode{src: 0o750, d: 0o700} {
		_ = os.Chmod(p, mode)
		_ = os.Chtimes(p, old, old)
	}
	_, err := svc.RunSnapshot(context.Background(), tgt, snap, Request{ToOriginal: true, Overwrite: "never",
		Paths: []string{filepath.ToSlash(filepath.Join(d, "a.txt"))}}, nil)
	if err != nil {
		t.Fatal(err)
	}
	if b, err := os.ReadFile(filepath.Join(d, "a.txt")); err != nil || string(b) != "d/a.txt" {
		t.Fatalf("nicht wiederhergestellt: %q %v", b, err)
	}
	for p, mode := range map[string]os.FileMode{src: 0o750, d: 0o700} {
		fi, _ := os.Stat(p)
		if fi.Mode().Perm() != mode {
			t.Errorf("%s: Rechte %v statt %v", p, fi.Mode().Perm(), mode)
		}
		if p == src && !fi.ModTime().Equal(old) {
			t.Errorf("%s: Zeit verändert (%v)", p, fi.ModTime())
		}
	}
}

func TestWindowsPath(t *testing.T) {
	for in, want := range map[string]string{"/C/Users/Max": `C:\Users\Max`, "/d": `D:\`, "/etc": "", "": ""} {
		if got := WindowsPath(in); got != want {
			t.Errorf("%q → %q, erwartet %q", in, got, want)
		}
	}
}

func TestPickSnapshot(t *testing.T) {
	d := func(day int) time.Time { return time.Date(2026, 10, day, 12, 0, 0, 0, time.UTC) }
	snaps := []restic.Snapshot{{ID: "c3", Time: d(3)}, {ID: "a1", Time: d(1)}, {ID: "b2", Time: d(2)}}
	s, err := PickSnapshot(snaps, "", nil)
	if err != nil || s.ID != "c3" {
		t.Fatal(s, err)
	}
	at := d(2).Add(time.Hour)
	if s, _ := PickSnapshot(snaps, "", &at); s.ID != "b2" {
		t.Fatal(s.ID)
	}
	early := d(1).Add(-time.Hour)
	if _, err := PickSnapshot(snaps, "", &early); err == nil {
		t.Fatal("vor dem ersten Snapshot")
	}
	if s, _ := PickSnapshot(snaps, "a", nil); s.ID != "a1" {
		t.Fatal(s.ID)
	}
	if _, err := PickSnapshot(nil, "", nil); err == nil {
		t.Fatal("leer")
	}
}

func TestParseTime(t *testing.T) {
	tt, err := ParseTime("2026-10-01 12:00")
	if err != nil || tt.Hour() != 12 || tt.Location() != time.Local {
		t.Fatal(tt, err)
	}
	tt, err = ParseTime("2026-10-01")
	if err != nil || tt.Hour() != 23 {
		t.Fatal("Datum allein = Tagesende", tt, err)
	}
	if _, err := ParseTime("2026-10-01T10:00:00Z"); err != nil {
		t.Fatal(err)
	}
	if _, err := ParseTime("gestern"); err == nil {
		t.Fatal("Fehler erwartet")
	}
}

func TestSourceAllowed(t *testing.T) {
	cases := []struct {
		own, other string
		want       bool
	}{{"desktop", "desktop", true}, {"desktop", "server", false}, {"server", "server", false}, {"server", "desktop", false}, {"", "server", false}}
	for _, c := range cases {
		if got := SourceAllowed(c.own, c.other); got != c.want {
			t.Errorf("%s → %s: %v", c.own, c.other, got)
		}
	}
}
