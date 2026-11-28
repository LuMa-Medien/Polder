package agent

import (
	"context"
	"errors"
	"slices"
	"sync"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/backup"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
)

func setModules(srv *fakeserver.Server, m []string) {
	srv.Mu.Lock()
	srv.Modules = m
	srv.Mu.Unlock()
}

func runAgent(t *testing.T, a *Agent) func() {
	t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	return func() { cancel(); <-done }
}

func heartbeats(srv *fakeserver.Server) []map[string]any {
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	return append([]map[string]any(nil), srv.Heartbeats...)
}

// Ältere Server nennen keine Module: alles bleibt wie bisher aktiv.
func TestOlderServerWithoutModulesKeepsEverythingOn(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	for _, m := range api.AllModules {
		if !a.ModuleEnabled(m) {
			t.Fatalf("Modul %s ohne Angabe des Servers abgeschaltet", m)
		}
	}
	if got := a.Status().Modules; !slices.Equal(got, api.AllModules) {
		t.Fatalf("Status.Modules = %v", got)
	}
}

// Backups aus: keine geplanten und keine manuellen Sicherungen, kein Datenbank-Bestand, Hinweis im Zustand.
func TestBackupModuleOffPlansNothing(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	setModules(srv, []string{"dashboard", "drive"})
	a := newTestAgent(t, srv)
	var mu sync.Mutex
	scans := 0
	a.DBScan = func(context.Context, *api.AgentConfig) (*api.DbInventory, error) {
		mu.Lock()
		scans++
		mu.Unlock()
		return &api.DbInventory{ScannedAt: time.Now().UTC(), Instances: []api.DbInstance{}}, nil
	}
	stop := runAgent(t, a)
	defer stop()
	eventually(t, "Konfiguration geladen", func() bool { ac := a.AgentConfig(); return ac != nil && len(ac.Modules) == 2 })
	id := srv.AddCommand("backup_now")
	srv.AddCommand("db_scan")
	eventually(t, "Befehl quittiert", func() bool { srv.Mu.Lock(); defer srv.Mu.Unlock(); return contains(srv.DoneCommands, id) })
	time.Sleep(300 * time.Millisecond) // mehrere Takte: nichts darf starten

	srv.Mu.Lock()
	runs := len(srv.Runs)
	srv.Mu.Unlock()
	mu.Lock()
	s := scans
	mu.Unlock()
	if runs != 0 {
		t.Fatalf("%d Backup-Läufe angemeldet", runs)
	}
	if s != 0 {
		t.Fatalf("%d Datenbank-Einlesungen trotz abgeschaltetem Backup-Modul", s)
	}
	st := a.Status()
	if st.Backup.NextDueReason != scheduler.ModuleDisabled || st.Backup.NextDueAt != nil {
		t.Fatalf("Zeitplan: %+v", st.Backup)
	}
	if st.Backup.Running || st.State == "backing_up" {
		t.Fatalf("Zustand %s", st.State)
	}
	if !slices.Equal(st.Modules, []string{"dashboard", "drive"}) {
		t.Fatalf("Module %v", st.Modules)
	}
	if err := a.BackupNow(); !errors.Is(err, ErrBackupModuleOff) {
		t.Fatalf("BackupNow: %v", err)
	}
	out := a.RunBackup(context.Background(), true)
	if out.Status != backup.StatusError || out.Error != ErrBackupModuleOff.Error() {
		t.Fatalf("RunBackup: %+v", out)
	}
	if stt, _ := a.sched.Load(); stt.LastAttemptAt != nil || stt.Failures != 0 {
		t.Fatalf("Zeitplan-Zustand verändert: %+v", stt)
	}
}

// Dashboard aus: keine Messwerte (und keine Betriebsdaten) im Heartbeat; wieder an: sie kommen zurück.
func TestDashboardModuleOffSendsNoMetrics(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	setModules(srv, []string{"backup"})
	a := newTestAgent(t, srv)
	a.MetricsEvery = 10 * time.Millisecond
	stop := runAgent(t, a)
	defer stop()
	eventually(t, "mehrere Heartbeats", func() bool { return len(heartbeats(srv)) >= 4 })
	for i, hb := range heartbeats(srv) {
		if _, ok := hb["metrics"]; ok {
			t.Fatalf("Heartbeat %d enthält Messwerte: %v", i, hb["metrics"])
		}
		if _, ok := hb["ops"]; ok {
			t.Fatalf("Heartbeat %d enthält Betriebsdaten", i)
		}
	}
	n := len(heartbeats(srv))
	setModules(srv, []string{"backup", "dashboard"})
	eventually(t, "Messwerte nach dem Einschalten", func() bool {
		for _, hb := range heartbeats(srv)[n:] {
			if _, ok := hb["metrics"]; ok {
				return true
			}
		}
		return false
	})
}

// Die Modulauswahl ändert sich im Betrieb: Der Heartbeat nennt sie, der Agent lädt neu.
func TestModuleChangeIsPickedUpFromHeartbeat(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	setModules(srv, []string{"backup", "dashboard", "photos", "drive"})
	a := newTestAgent(t, srv)
	stop := runAgent(t, a)
	defer stop()
	eventually(t, "alle Module", func() bool { return len(a.Modules()) == 4 })
	setModules(srv, []string{"photos"})
	eventually(t, "nur noch Fotos", func() bool { return slices.Equal(a.Modules(), []string{"photos"}) && !a.ModuleEnabled(api.ModBackup) })
	setModules(srv, []string{"backup"})
	eventually(t, "wieder Backups", func() bool { return a.ModuleEnabled(api.ModBackup) && !a.ModuleEnabled(api.ModPhotos) })
}

// Weder Backups noch Dashboard: Der Server sperrt die Geräte-Basis (404 module_disabled). Der Agent pausiert alles,
// bleibt aber verbunden und nimmt den Betrieb wieder auf, sobald der Server die Module einschaltet.
func TestServerDevicesOffPausesAndRecovers(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.DevicesOff = true
	srv.Mu.Unlock()
	a := newTestAgent(t, srv)
	stop := runAgent(t, a)
	defer stop()
	eventually(t, "Module leer", func() bool { return a.Modules() != nil && len(a.Modules()) == 0 })
	if a.ModuleEnabled(api.ModBackup) || a.ModuleEnabled(api.ModDashboard) {
		t.Fatal("Module trotz 404 module_disabled aktiv")
	}
	if err := a.BackupNow(); !errors.Is(err, ErrBackupModuleOff) {
		t.Fatalf("BackupNow: %v", err)
	}
	if st := a.Status(); !st.Paired || st.Revoked {
		t.Fatalf("Gerät gilt als entfernt: %+v", st)
	}
	srv.Mu.Lock()
	srv.DevicesOff = false
	srv.Modules = []string{"backup", "dashboard"}
	srv.Mu.Unlock()
	eventually(t, "Betrieb wieder aufgenommen", func() bool {
		return a.ModuleEnabled(api.ModBackup) && a.ModuleEnabled(api.ModDashboard) && a.AgentConfig() != nil
	})
}

// Drive aus: keine Sync-Ordner anlegen, „Jetzt synchronisieren“ ohne Wirkung.
func TestDriveModuleOffBlocksSyncFolders(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	setModules(srv, []string{"backup", "dashboard", "photos"})
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	if _, err := a.AddSyncFolder(context.Background(), t.TempDir(), "", "/Sync/Laptop"); !errors.Is(err, ErrDriveModuleOff) {
		t.Fatalf("AddSyncFolder: %v", err)
	}
	srv.Mu.Lock()
	n := len(srv.PatchedSettings)
	srv.Mu.Unlock()
	if n != 0 {
		t.Fatalf("%d PATCH trotz abgeschaltetem Drive", n)
	}
	a.execCommand(api.Command{ID: "c1", Type: "sync_now"}) // darf nicht abstürzen
}

// Fotos und Drive aus: keine 360°-Aufträge.
func TestProxyJobsBlockedWithoutPhotosAndDrive(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	setModules(srv, []string{"backup", "dashboard"})
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	if why := a.proxyBlocked(); why == "" {
		t.Fatal("Aufträge nicht gesperrt")
	}
	setModules(srv, []string{"backup", "drive"})
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	if why := a.proxyBlocked(); why != "" {
		t.Fatalf("gesperrt trotz Drive: %s", why)
	}
}

// Rechte des Kontos: ohne Recht auf Messwerte kein Metrics im Heartbeat, ohne Betriebsdetails keine Betriebsdaten; die
// Rechte kommen mit /agent/config und werden beim Wechsel übernommen.
func TestAccountPermissionsStopMetricsAndOps(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.Allowed = map[string]any{"backup": true, "metrics": false, "ops": false, "sync": true, "proxyJobs": true, "opsParts": []string{}}
	srv.Limits = map[string]any{"uploadKbps": 500, "retentionDays": nil}
	srv.Mu.Unlock()
	a := newTestAgent(t, srv)
	a.MetricsEvery = 10 * time.Millisecond
	stop := runAgent(t, a)
	defer stop()
	eventually(t, "mehrere Heartbeats", func() bool { return len(heartbeats(srv)) >= 4 })
	for i, hb := range heartbeats(srv) {
		if _, ok := hb["metrics"]; ok {
			t.Fatalf("Heartbeat %d enthält Messwerte trotz fehlendem Recht", i)
		}
		if _, ok := hb["ops"]; ok {
			t.Fatalf("Heartbeat %d enthält Betriebsdaten trotz fehlendem Recht", i)
		}
	}
	cfg := a.AgentConfig()
	if cfg == nil || cfg.Limits == nil || cfg.Limits.UploadKbps == nil || *cfg.Limits.UploadKbps != 500 || cfg.Limits.RetentionDays != nil {
		t.Fatalf("Limits: %+v", cfg)
	}
	if cfg.MetricsAllowed() || cfg.OpsAllowed() || !cfg.SyncAllowed() {
		t.Fatalf("Rechte falsch gelesen: %+v", cfg.Allowed)
	}
	n := len(heartbeats(srv))
	srv.Mu.Lock()
	srv.Allowed = map[string]any{"backup": true, "metrics": true, "ops": true, "sync": true, "proxyJobs": true, "opsParts": []string{"tls"}}
	srv.SettingsVersion++
	srv.Mu.Unlock()
	eventually(t, "Messwerte nach der Rechteänderung", func() bool {
		for _, hb := range heartbeats(srv)[n:] {
			if _, ok := hb["metrics"]; ok {
				return true
			}
		}
		return false
	})
}
