package agent

import (
	"context"
	"runtime"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

// Ein fälliges, geplantes Backup wartet, solange das System ausgelastet ist – höchstens 4 h am Stück.
func TestScheduledBackupDeferredWhileBusy(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	busy := true
	a.LoadGuard = func(config.Limits) *loadguard.Guard {
		return &loadguard.Guard{SampleFn: func() (loadguard.Sample, error) {
			l := 0.1
			if busy {
				l = 9
			}
			return loadguard.Sample{Load1: l, Load5: l, LoadOK: true, CPUs: 2}, nil
		}}
	}
	triggered := func() bool {
		select {
		case <-a.backupTrigger:
			return true
		default:
			return false
		}
	}
	a.checkSchedule() // noch nie gesichert → fällig, aber ausgelastet
	if triggered() || !strings.Contains(a.decision.Reason, "busy") {
		t.Fatalf("nicht verschoben: %+v", a.decision)
	}
	busy = false
	a.checkSchedule()
	if !triggered() {
		t.Fatal("ruhig: Backup startet")
	}
	// dauerhaft ausgelastet: nach der Höchstdauer trotzdem
	busy = true
	a.deferral.Hold(time.Now().Add(-5*time.Hour), true, 24*time.Hour)
	a.checkSchedule()
	if !triggered() {
		t.Fatal("nach 4 h Verschieben trotzdem sichern")
	}
}

// restic: höchstens die Hälfte der Kerne; Server ohne Upload-Limit im Web: lokale Grenze.
func TestResticRunnerLimits(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.DeviceKind = config.KindServer
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	r := a.ResticRunner("restic")
	if r.MaxProcs != max(1, runtime.NumCPU()/2) || r.LimitUploadKBps != config.DefaultServerUploadKBps {
		t.Fatalf("MaxProcs %d, Upload %d", r.MaxProcs, r.LimitUploadKBps)
	}
	if _, err := a.Store.Update(func(c *config.Config) error {
		c.Limits = &config.Limits{ResticCPUs: -1, ServerUploadKBps: -1}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	_ = a.LoadCredentials()
	if r := a.ResticRunner("restic"); r.MaxProcs != 0 || r.LimitUploadKBps != 0 {
		t.Fatalf("abgeschaltet: MaxProcs %d, Upload %d", r.MaxProcs, r.LimitUploadKBps)
	}
}
