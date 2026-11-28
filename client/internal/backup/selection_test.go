package backup

import (
	"context"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

func TestPathsSelection(t *testing.T) {
	dir := t.TempDir()
	for _, d := range []string{"home/max/Videos/alt", "home/max/Docs", "srv/daten", "srv/daten/platte2", "mnt/nas"} {
		if err := os.MkdirAll(filepath.Join(dir, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	j := func(p string) string { return filepath.Join(dir, p) }
	r := &Runner{PlatformName: "linux", ComputerPaths: func() []string { return []string{dir, j("srv/daten/platte2")} }}
	// (1) excludePaths schlägt jeden Einschluss darunter: der Eintrag entfällt als Ziel
	p, missing := r.paths(api.Settings{Scope: "folders", IncludePaths: []string{j("home/max"), j("home/max/Videos/alt")},
		ExcludePaths: []string{j("home/max/Videos")}}, nil)
	if strings.Join(p, "|") != j("home/max") || len(missing) != 0 {
		t.Fatal(p, missing)
	}
	// lokale Dateisysteme unterhalb gewählter Ordner werden eigene Ziele (--one-file-system)
	p, _ = r.paths(api.Settings{Scope: "folders", IncludePaths: []string{j("srv")}}, nil)
	if strings.Join(p, "|") != j("srv")+"|"+j("srv/daten/platte2") {
		t.Fatal(p)
	}
	// Windows: ohne Groß-/Kleinschreibung
	if !underAny(`C:\Users\Max\Videos\x`, []string{`c:\users\max\videos`}, true) || underAny(`C:\Users\Max\Videos2`, []string{`C:\Users\Max\Videos`}, true) ||
		!underAny(`D:\x`, []string{`D:\`}, true) || underAny("/home/Max", []string{"/home/max"}, false) {
		t.Fatal("underAny")
	}
}

// Ordnerauswahl mit echtem restic: eingebaute Ausschlüsse, ausdrücklich gewählte Systemordner,
// excludePaths mit Sonderzeichen. Prüft, dass restic die Ausschlussdatei so auswertet wie
// excludes.Matcher (und damit wie die Ordnerauswahl im Web anzeigt).
func TestSelectionWithRealRestic(t *testing.T) {
	bin := fakeserver.FindTool("restic")
	if bin == "" || fakeserver.FindTool("rest-server") == "" {
		t.Skip("restic oder rest-server nicht installiert")
	}
	dir := t.TempDir()
	rsURL, stop, err := fakeserver.StartRestServer(filepath.Join(dir, "repos"))
	if err != nil {
		t.Skip(err)
	}
	defer stop()
	src := filepath.Join(dir, "daten")
	for _, f := range []string{
		"a.txt", "sys/x.txt", "sys/keep/y.txt", "sys/keep/Temp/t.txt", "var/cache/c.txt", "var/log/l.txt",
		"videos/v.txt", "videos/sub/w.txt", "videos/sub/inner/i.txt", "alt [2020] $HOME/z.txt", "alt x/q.txt", "$Recycle.Bin/r.txt",
	} {
		p := filepath.Join(src, f)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(f), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.ResticBackend = rsURL
	// „eingebaute“ Ausschlüsse der Plattform (vom Server)
	srv.DefaultExcludes = map[string][]string{"linux": {src + "/sys", "Temp", src + "/var/cache", "$Recycle.Bin"}}
	srv.Settings["scope"] = "folders"
	// (2) /var allein sichert var/cache nicht; sys/keep liegt im Ausnahme-Ordner sys → hebt sie dort auf
	srv.Settings["includePaths"] = []any{src, src + "/sys/keep", src + "/var", src + "/videos/sub/inner"}
	// (1) videos/sub schlägt den Einschluss videos/sub/inner
	srv.Settings["excludePaths"] = []any{src + "/videos/sub", src + "/alt [2020] $HOME"}
	srv.Mu.Unlock()

	c := api.New(srv.URL(), fakeserver.Token)
	ctx := context.Background()
	cfg, err := c.AgentConfig(ctx)
	if err != nil {
		t.Fatal(err)
	}
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	rr := &restic.Runner{Bin: bin, CacheDir: filepath.Join(dir, "cache"), Logger: log}
	r := &Runner{API: c, Restic: rr, Dirs: platform.Dirs{Data: filepath.Join(dir, "data")}, DeviceID: srv.DeviceID,
		Token: fakeserver.Token, DeviceName: "Test-PC", Logger: log, PlatformName: "linux",
		ComputerPaths: func() []string { return []string{"/"} }}
	out := r.Run(ctx, cfg, false, nil)
	if out.Status != StatusSuccess {
		t.Fatalf("%+v", out)
	}
	svc := &restore.Service{API: c, Restic: rr, DeviceID: srv.DeviceID, Token: fakeserver.Token}
	tgt, err := svc.ResolveDevice(ctx, "")
	if err != nil {
		t.Fatal(err)
	}
	ls := func(rel string) string {
		nodes, err := rr.Ls(ctx, tgt.Repo, out.SnapshotID, filepath.Join(src, rel))
		if err != nil {
			t.Fatalf("%s: %v", rel, err)
		}
		var names []string
		for _, n := range nodes {
			names = append(names, n.Name)
		}
		sort.Strings(names)
		return strings.Join(names, ",")
	}
	for rel, want := range map[string]string{
		"":         "a.txt,alt x,sys,var,videos", // „alt [2020] $HOME“ und $Recycle.Bin fehlen
		"sys":      "keep",                       // x.txt eingebaut ausgeschlossen, keep ausdrücklich gewählt
		"sys/keep": "y.txt",                      // Temp bleibt ausgeschlossen
		"var":      "log",                        // /var allein hebt var/cache nicht auf
		"videos":   "v.txt",                      // sub samt inner ausgeschlossen
		"alt x":    "q.txt",
	} {
		if got := ls(rel); got != want {
			t.Errorf("%q: %s, erwartet %s", rel, got, want)
		}
	}
}
