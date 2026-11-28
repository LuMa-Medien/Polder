package backup

import (
	"context"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

func TestLinuxMounts(t *testing.T) {
	mounts := `/dev/sda1 / ext4 rw,relatime 0 0
proc /proc proc rw 0 0
/dev/sda2 /home ext4 rw 0 0
/dev/sdb1 /srv/daten\040neu xfs rw 0 0
//u1.your-storagebox.de/backup /mnt/storagebox cifs rw 0 0
tmpfs /run tmpfs rw 0 0
/dev/sda3 /boot ext4 rw 0 0
/dev/sdc1 /var/lib/docker btrfs rw 0 0
/dev/sda2 /home ext4 rw 0 0
`
	got := strings.Join(LinuxMounts(mounts), "|")
	if got != "/|/home|/srv/daten neu" {
		t.Fatal(got)
	}
}

func TestPathsScope(t *testing.T) {
	dir := t.TempDir()
	r := &Runner{ComputerPaths: func() []string { return []string{dir} }}
	p, missing := r.paths(api.Settings{Scope: "computer", IncludePaths: []string{"/gibt/es/nicht", dir}}, nil)
	if len(p) != 1 || p[0] != dir || len(missing) != 1 {
		t.Fatal(p, missing)
	}
	p, _ = r.paths(api.Settings{Scope: "folders", IncludePaths: []string{dir}}, []string{filepath.Join(dir, "x.sql.gz")})
	if len(p) != 1 {
		t.Fatal("Dump-Verzeichnis = gleicher Ordner, keine Doppelung", p)
	}
	p, _ = r.paths(api.Settings{Scope: "folders"}, nil)
	if len(p) != 0 {
		t.Fatal(p)
	}
}

func TestProgressFrom(t *testing.T) {
	p := ProgressFrom(restic.BackupStatus{PercentDone: 0.25, FilesDone: 1, TotalFiles: 4, SecondsRemaining: 30, CurrentFiles: []string{"/x"}})
	if p.Percent != 25 || *p.EtaSeconds != 30 || p.CurrentFile != "/x" {
		t.Fatalf("%+v", p)
	}
}

func TestNoPassword(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.ResticPassword = nil
	c := api.New(srv.URL(), fakeserver.Token)
	cfg, err := c.AgentConfig(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	r := &Runner{API: c, Restic: &restic.Runner{Bin: "restic"}, Logger: slog.New(slog.NewTextHandler(io.Discard, nil))}
	out := r.Run(context.Background(), cfg, false, nil)
	if out.Status != StatusError || !strings.Contains(out.Error, "Backup-Passwort") || out.RunID != "" {
		t.Fatalf("%+v", out)
	}
}

// Geplanter Lauf, solange die Einstellungen im Web nicht bestätigt sind: nichts anlegen, nichts anmelden.
func TestScheduledRunRefusedBeforeConfirmation(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	no := false
	srv.BackupConfirmed = &no
	c := api.New(srv.URL(), fakeserver.Token)
	cfg, err := c.AgentConfig(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if !cfg.AwaitingConfirmation() || !cfg.Settings.Paused {
		t.Fatalf("Konfiguration: %+v", cfg)
	}
	r := &Runner{API: c, Restic: &restic.Runner{Bin: "restic"}, Logger: slog.New(slog.NewTextHandler(io.Discard, nil))}
	out := r.Run(context.Background(), cfg, false, nil)
	if out.Status != StatusError || out.Error != ErrNotConfirmed.Error() || out.RunID != "" {
		t.Fatalf("%+v", out)
	}
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if len(srv.Runs) != 0 || srv.RepoURL != "" {
		t.Fatalf("Lauf/Repository trotz fehlender Bestätigung: %+v %q", srv.Runs, srv.RepoURL)
	}
}

// Integrationstest gegen echtes restic + rest-server (über den Fake-Server wie hinter nginx).
func TestBackupAndRestoreWithRealRestic(t *testing.T) {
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
	srv := fakeserver.New()
	defer srv.Close()
	src := filepath.Join(dir, "daten")
	write := func(rel, content string) {
		p := filepath.Join(src, rel)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(content), 0o640); err != nil {
			t.Fatal(err)
		}
	}
	write("a.txt", "Inhalt A")
	write("sub/b.txt", "Inhalt B")
	write("muell.tmp", "temporär")
	write("cache/CACHEDIR.TAG", "Signature: 8a477f597d28d172789f06886806bc55\n")
	write("cache/daten.bin", "cache")
	write("privat/.nobackup", "")
	write("privat/x.txt", "nicht sichern")
	srv.Mu.Lock()
	srv.ResticBackend = rsURL
	srv.Settings["includePaths"] = []any{src}
	srv.Settings["excludePatterns"] = []any{"*.log"}
	srv.Mu.Unlock()
	write("protokoll.log", "aus")

	c := api.New(srv.URL(), fakeserver.Token)
	ctx := context.Background()
	cfg, err := c.AgentConfig(ctx)
	if err != nil {
		t.Fatal(err)
	}
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	rr := &restic.Runner{Bin: bin, CacheDir: filepath.Join(dir, "cache"), Logger: log}
	r := &Runner{API: c, Restic: rr, Dirs: platform.Dirs{Data: filepath.Join(dir, "data")}, DeviceID: srv.DeviceID,
		Token: fakeserver.Token, DeviceName: "Test-PC", Logger: log, PlatformName: "linux", Reload: c.AgentConfig}
	var progress int
	out := r.Run(ctx, cfg, false, func(api.Progress) { progress++ })
	if out.Status != StatusSuccess || out.SnapshotID == "" {
		t.Fatalf("erstes Backup: %+v", out)
	}
	srv.Mu.Lock()
	if !srv.RepoInitialized || len(srv.Runs) != 1 || srv.Runs[0].Status != "success" || srv.Runs[0].Update["snapshotId"] != out.SnapshotID {
		srv.Mu.Unlock()
		t.Fatalf("Server-Stand: init=%v runs=%+v", srv.RepoInitialized, srv.Runs)
	}
	srv.Mu.Unlock()

	// zweites Backup: inkrementell, Repo bereits initialisiert
	cfg, _ = c.AgentConfig(ctx)
	if !cfg.Repo.Initialized {
		t.Fatal("Repo nicht als initialisiert gemeldet")
	}
	out2 := r.Run(ctx, cfg, true, nil)
	if out2.Status != StatusSuccess || out2.Summary["filesNew"] != int64(0) {
		t.Fatalf("zweites Backup: %+v", out2)
	}

	// Inhalt prüfen
	svc := &restore.Service{API: c, Restic: rr, DeviceID: srv.DeviceID, Token: fakeserver.Token}
	tgt, err := svc.ResolveDevice(ctx, "")
	if err != nil {
		t.Fatal(err)
	}
	nodes, err := rr.Ls(ctx, tgt.Repo, out.SnapshotID, src)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, n := range nodes {
		names = append(names, n.Name)
	}
	// *.tmp, Nutzer-Muster *.log fehlen; von Cache-/.nobackup-Ordnern bleibt nur die Markierung
	if got := strings.Join(names, ","); got != "cache,privat,sub,a.txt" {
		t.Fatalf("Snapshot enthält %s (Ausschlüsse wirken nicht)", got)
	}
	for dirName, marker := range map[string]string{"cache": "CACHEDIR.TAG", "privat": ".nobackup"} {
		inner, err := rr.Ls(ctx, tgt.Repo, out.SnapshotID, filepath.Join(src, dirName))
		if err != nil || len(inner) != 1 || inner[0].Name != marker {
			t.Fatalf("%s enthält %+v (%v)", dirName, inner, err)
		}
	}

	// Wiederherstellung über den Zeitpunkt
	now := time.Now().Add(time.Minute)
	target := filepath.Join(dir, "zurueck")
	res, err := svc.Run(ctx, restore.Request{Time: &now, Paths: []string{filepath.Join(src, "sub")}, Target: target, Overwrite: "always"}, nil)
	if err != nil {
		t.Fatal(err)
	}
	if res.Snapshot.ID != out2.SnapshotID {
		t.Fatal("nicht der neueste Snapshot")
	}
	b, err := os.ReadFile(filepath.Join(target, src, "sub", "b.txt"))
	if err != nil || string(b) != "Inhalt B" {
		t.Fatalf("wiederhergestellt: %q %v", b, err)
	}
	if _, err := os.Stat(filepath.Join(target, src, "a.txt")); !os.IsNotExist(err) {
		t.Fatal("a.txt sollte nicht wiederhergestellt sein")
	}

	// Falsches Passwort: Reload liefert das richtige → Lauf gelingt trotzdem
	cfg, _ = c.AgentConfig(ctx)
	bad := "falsch-falsch-falsch"
	cfg.ResticPassword = &bad
	if out3 := r.Run(ctx, cfg, false, nil); out3.Status != StatusSuccess {
		t.Fatalf("nach Passwortwechsel: %+v", out3)
	}
}
