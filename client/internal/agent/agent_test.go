package agent

import (
	"context"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/serverops"
)

// NewTestAgent erzeugt einen gekoppelten Agent gegen den Fake-Server.
func newTestAgent(t *testing.T, srv *fakeserver.Server) *Agent {
	t.Helper()
	d := t.TempDir()
	st := config.NewStore(platform.Dirs{Config: filepath.Join(d, "config"), Data: filepath.Join(d, "data"), Log: filepath.Join(d, "log")})
	if err := st.Dirs.Ensure(); err != nil {
		t.Fatal(err)
	}
	if _, err := st.Update(func(c *config.Config) error {
		c.ServerURL, c.DeviceID, c.DeviceName = srv.URL(), srv.DeviceID, "Test-PC"
		c.ResticPath = filepath.Join(d, "kein-restic")
		c.DeviceKind = config.KindDesktop // lokal festgelegt (wie nach der Kopplung)
		if srv.DeviceKind == config.KindServer {
			c.DeviceKind = config.KindServer
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if err := st.SaveToken(fakeserver.Token); err != nil {
		t.Fatal(err)
	}
	a := New(st, slog.New(slog.NewTextHandler(io.Discard, nil)))
	a.HeartbeatIdle, a.HeartbeatBusy, a.TokenPoll = 50*time.Millisecond, 50*time.Millisecond, 50*time.Millisecond
	// Betriebsdaten: nicht die des Testrechners (systemd, apt, Datenbanken)
	a.Ops = nil
	// Lastschutz: nicht von Last und Platte des Testrechners abhängen
	a.LoadGuard = func(config.Limits) *loadguard.Guard { return nil }
	// Datenbanken: nicht die des Testrechners einlesen
	a.DBScan = func(context.Context, *api.AgentConfig) (*api.DbInventory, error) {
		return &api.DbInventory{ScannedAt: time.Now().UTC(), Instances: []api.DbInstance{}}, nil
	}
	return a
}

func TestDatabaseInventoryOnStartAndScanCommand(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.DbCredentials = []map[string]string{{"instance": "mysql-default", "user": "leser", "password": "geheim"}}
	a := newTestAgent(t, srv)
	var mu sync.Mutex
	var seen []*api.AgentConfig
	a.DBScan = func(_ context.Context, ac *api.AgentConfig) (*api.DbInventory, error) {
		mu.Lock()
		seen = append(seen, ac)
		mu.Unlock()
		v := "10.11.6"
		return &api.DbInventory{ScannedAt: time.Now().UTC(), Instances: []api.DbInstance{{ID: "mysql-default", Engine: "mariadb", Version: &v, CredentialSource: "manual"}}}, nil
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()
	count := func() int { srv.Mu.Lock(); defer srv.Mu.Unlock(); return len(srv.DbInventories) }
	eventually(t, "Bestand beim Start gemeldet", func() bool { return count() == 1 })
	id := srv.AddCommand("db_scan")
	eventually(t, "Bestand nach db_scan gemeldet", func() bool { return count() == 2 })
	eventually(t, "db_scan quittiert", func() bool { srv.Mu.Lock(); defer srv.Mu.Unlock(); return contains(srv.DoneCommands, id) })
	srv.Mu.Lock()
	inv := srv.DbInventories[1]
	srv.Mu.Unlock()
	if inv["instances"].([]any)[0].(map[string]any)["credentialSource"] != "manual" {
		t.Fatalf("%v", inv)
	}
	mu.Lock()
	defer mu.Unlock()
	if len(seen) < 2 || len(seen[1].DbCredentials) != 1 || seen[1].DbCredentials[0].Password != "geheim" {
		t.Fatalf("Zugangsdaten nicht übergeben: %+v", seen)
	}
}

func contains(l []string, v string) bool {
	for _, x := range l {
		if x == v {
			return true
		}
	}
	return false
}

func eventually(t *testing.T, what string, cond func() bool) {
	t.Helper()
	deadline := time.Now().Add(10 * time.Second)
	for time.Now().Before(deadline) {
		if cond() {
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
	t.Fatalf("Zeitüberschreitung: %s", what)
}

func TestHeartbeatCommandsSettings(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.SetSetting("paused", true)
	a := newTestAgent(t, srv)
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()

	eventually(t, "Heartbeat", func() bool {
		srv.Mu.Lock()
		defer srv.Mu.Unlock()
		return len(srv.Heartbeats) > 0
	})
	ids := []string{srv.AddCommand("sync_now"), srv.AddCommand("backup_now"), srv.AddCommand("cancel")}
	eventually(t, "Befehle quittiert", func() bool {
		srv.Mu.Lock()
		defer srv.Mu.Unlock()
		n := 0
		for _, id := range ids {
			for _, d := range srv.DoneCommands {
				if d == id {
					n++
					break
				}
			}
		}
		return n == 3
	})
	// backup_now läuft trotz pausiert (ohne restic → Fehler, Zustand gespeichert)
	eventually(t, "Backup-Versuch", func() bool { return a.Status().Backup.LastRunStatus == "error" })
	if a.Status().Restic.Error == "" {
		t.Fatal("restic-Fehler nicht gemeldet")
	}
	// Befehle werden nicht doppelt ausgeführt
	srv.Mu.Lock()
	hb := srv.Heartbeats[len(srv.Heartbeats)-1]
	srv.Mu.Unlock()
	if hb["agentVersion"] == "" || hb["status"] == nil {
		t.Fatalf("Heartbeat %v", hb)
	}
	// Messwerte fürs Dashboard: im ersten Heartbeat, danach höchstens alle MetricsEvery (20 s)
	srv.Mu.Lock()
	first, n := srv.Heartbeats[0], len(srv.Heartbeats)
	srv.Mu.Unlock()
	if m, ok := first["metrics"].(map[string]any); !ok || m["filesystems"] == nil || m["intervalSeconds"] == nil {
		t.Fatalf("Messwerte fehlen im ersten Heartbeat: %v", first["metrics"])
	}
	if _, ok := hb["metrics"]; ok && n > 1 {
		t.Fatalf("Messwerte in jedem Heartbeat: %v", hb["metrics"])
	}

	srv.SetSetting("uploadLimitKBps", 2048)
	eventually(t, "neue Einstellungen", func() bool {
		ac := a.AgentConfig()
		return ac != nil && ac.Settings.UploadLimitKBps == 2048
	})
	st := a.Status()
	if !st.Paired || !st.Online || st.DeviceName != "Test-PC" || !st.Backup.Paused {
		t.Fatalf("%+v", st)
	}
}

func TestOfflineTolerantAndRevoked(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.SetSetting("paused", true)
	a := newTestAgent(t, srv)
	srv.Mu.Lock()
	srv.Offline = true
	srv.Mu.Unlock()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()
	time.Sleep(300 * time.Millisecond)
	if st := a.Status(); st.Online || st.Error == "" {
		t.Fatalf("offline nicht erkannt: %+v", st)
	}
	srv.Mu.Lock()
	srv.Offline = false
	srv.Mu.Unlock()
	eventually(t, "wieder online", func() bool { return a.Status().Online })

	srv.Mu.Lock()
	srv.UnauthorizedOn = map[string]bool{"/agent/heartbeat": true, "/agent/config": true}
	srv.Mu.Unlock()
	eventually(t, "widerrufen", func() bool { return a.Status().Revoked })
	if a.Paired() {
		t.Fatal("widerrufenes Gerät gilt als gekoppelt")
	}
}

func TestAddAndRemoveSyncFolder(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	local := t.TempDir()
	f, err := a.AddSyncFolder(context.Background(), local, "", "/Sync/Laptop")
	if err != nil {
		t.Fatal(err)
	}
	if fi, ok := srv.Lookup("", "Sync/Laptop"); !ok || fi.ID != f.RemoteFolderID {
		t.Fatal("Zielordner nicht angelegt")
	}
	srv.Mu.Lock()
	n := len(srv.PatchedSettings)
	srv.Mu.Unlock()
	if n != 1 {
		t.Fatalf("%d PATCH", n)
	}
	if ac := a.AgentConfig(); len(ac.Settings.SyncFolders) != 1 || ac.Settings.SyncFolders[0].LocalPath != local {
		t.Fatalf("%+v", ac.Settings.SyncFolders)
	}
	if _, err := a.AddSyncFolder(context.Background(), local, f.RemoteFolderID, ""); err == nil {
		t.Fatal("doppelt")
	}
	sub := filepath.Join(local, "unter")
	_ = os.Mkdir(sub, 0o755)
	if _, err := a.AddSyncFolder(context.Background(), sub, f.RemoteFolderID, ""); err == nil {
		t.Fatal("verschachtelt")
	}
	if _, err := a.AddSyncFolder(context.Background(), "relativ", f.RemoteFolderID, ""); err == nil {
		t.Fatal("relativer Pfad")
	}
	if err := a.RemoveSyncFolder(context.Background(), f.ID); err != nil {
		t.Fatal(err)
	}
	if ac := a.AgentConfig(); len(ac.Settings.SyncFolders) != 0 {
		t.Fatal("nicht entfernt")
	}
}

func TestVerifyBackupPassword(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	_ = a.LoadCredentials()
	ok, err := a.VerifyBackupPassword(context.Background(), "test-backup-passwort")
	if err != nil || !ok {
		t.Fatal(ok, err)
	}
	ok, _ = a.VerifyBackupPassword(context.Background(), "falsch")
	if ok {
		t.Fatal("falsches Passwort akzeptiert")
	}
}

func TestUnpairedWaitsForToken(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	_ = a.Store.DeleteToken()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()
	time.Sleep(200 * time.Millisecond)
	if a.Status().Paired {
		t.Fatal("gekoppelt ohne Token")
	}
	srv.Mu.Lock()
	n := len(srv.Heartbeats)
	srv.Mu.Unlock()
	if n != 0 {
		t.Fatal("Heartbeat ohne Token")
	}
	// Kopplung durch einen anderen Prozess (polder-agent pair): Token-Datei erscheint
	_ = a.Store.SaveToken(fakeserver.Token)
	eventually(t, "Heartbeat nach Kopplung", func() bool {
		srv.Mu.Lock()
		defer srv.Mu.Unlock()
		return len(srv.Heartbeats) > 0
	})
}

// Kopplung über die lokale Schnittstelle nur mit https (http nur auf diesem Rechner).
func TestStartPairingRequiresHTTPS(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.StartPairing(context.Background(), "http://cloud.example.org", ""); err == nil {
		t.Fatal("http-Server angenommen")
	}
	a.CancelPairing()
}

// opsExec: kein systemctl/apt auf dem „Server“ (nur Neustart-Hinweis aus den nachgebauten Dateien).
type opsExec struct{}

func (opsExec) LookPath(string) (string, error) { return "", os.ErrNotExist }
func (opsExec) Run(context.Context, io.Writer, []string, ...string) error {
	return os.ErrNotExist
}

func TestOpsInHeartbeatOnlyOnChange(t *testing.T) {
	if platformGOOS() != "linux" {
		t.Skip("Betriebsdaten nur unter Linux")
	}
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	root := t.TempDir()
	if err := os.MkdirAll(filepath.Join(root, "run"), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(root, "run", "reboot-required"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	a.Ops = serverops.New(a.Log, opsExec{})
	a.Ops.Root = root
	a.Ops.TickMinute(context.Background())
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()
	eventually(t, "drei Heartbeats", func() bool {
		srv.Mu.Lock()
		defer srv.Mu.Unlock()
		return len(srv.Heartbeats) >= 3
	})
	srv.Mu.Lock()
	first, later := srv.Heartbeats[0], srv.Heartbeats[2]
	srv.Mu.Unlock()
	ops, ok := first["ops"].(map[string]any)
	if !ok || ops["rebootRequired"] != true {
		t.Fatalf("ops fehlt im ersten Heartbeat: %v", first["ops"])
	}
	if _, ok := later["ops"]; ok {
		t.Fatalf("unveränderte ops erneut gemeldet: %v", later["ops"])
	}
}
