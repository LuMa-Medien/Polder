package agent

import (
	"context"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
)

// Neuer Server: bis zur Bestätigung der Einstellungen im Web keine geplanten Backups, Status mit Hinweis.
func TestScheduleWaitsForConfirmation(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	no := false
	srv.DeviceKind = config.KindServer
	srv.BackupConfirmed = &no
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	a.checkSchedule()
	select {
	case <-a.backupTrigger:
		t.Fatal("geplantes Backup vor der Bestätigung gestartet")
	default:
	}
	st := a.Status()
	if !st.Backup.AwaitingConfirmation || st.Backup.Paused || st.Backup.NextDueReason != scheduler.AwaitingConfirmation {
		t.Fatalf("%+v", st.Backup)
	}
	if st.State != "idle" || st.Message == nil || *st.Message != AwaitingConfirmationMessage {
		t.Fatalf("Zustand %q %v", st.State, st.Message)
	}

	// im Web bestätigt: settingsVersion steigt, der Agent lädt neu und sichert (noch nie gesichert → sofort)
	srv.Mu.Lock()
	yes := true
	srv.BackupConfirmed = &yes
	srv.SettingsVersion++
	srv.Mu.Unlock()
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	a.checkSchedule()
	select {
	case manual := <-a.backupTrigger:
		if manual {
			t.Fatal("geplantes Backup als manuell gestartet")
		}
	default:
		t.Fatal("nach der Bestätigung kein Backup fällig")
	}
	if st := a.Status(); st.Backup.AwaitingConfirmation || st.Message != nil {
		t.Fatalf("%+v %v", st.Backup, st.Message)
	}
}

// Manuell (polder-agent backup, „Jetzt sichern“) meldet der Agent den Lauf mit trigger=manual an – das nimmt der
// Server auch vor der Bestätigung an; geplante (trigger=schedule) und ältere Agents (ohne trigger) nicht.
func TestStartRunTriggerBeforeConfirmation(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	no := false
	srv.BackupConfirmed = &no
	c := api.New(srv.URL(), fakeserver.Token)
	ctx := context.Background()
	if _, err := c.StartRun(ctx, "backup", "schedule"); err == nil {
		t.Fatal("geplanter Lauf vor der Bestätigung angenommen")
	}
	if _, err := c.StartRun(ctx, "backup", ""); err == nil {
		t.Fatal("Lauf ohne trigger (älterer Agent) vor der Bestätigung angenommen")
	}
	if _, err := c.StartRun(ctx, "backup", "manual"); err != nil {
		t.Fatal(err)
	}
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if len(srv.Runs) != 1 || srv.Runs[0].Trigger != "manual" {
		t.Fatalf("%+v", srv.Runs)
	}
}
