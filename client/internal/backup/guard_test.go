package backup

import (
	"context"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// guardEnv: Lauf gegen den Fake-Server mit einem Skript als restic (protokolliert die Aufrufe).
func guardEnv(t *testing.T, sleep string) (*Runner, *api.AgentConfig, *fakeserver.Server, string) {
	t.Helper()
	dir := t.TempDir()
	bin := filepath.Join(dir, "restic")
	script := "#!/bin/sh\necho \"$*\" >> \"$FAKE_LOG\"\ncase \"$*\" in\n" +
		"*backup*) [ -n \"$FAKE_SLEEP\" ] && exec sleep \"$FAKE_SLEEP\"\n" +
		"  echo '{\"message_type\":\"summary\",\"snapshot_id\":\"abc123\",\"files_new\":1}' ;;\nesac\nexit 0\n"
	if err := os.WriteFile(bin, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	src := filepath.Join(dir, "daten")
	_ = os.MkdirAll(src, 0o755)
	srv := fakeserver.New()
	t.Cleanup(srv.Close)
	srv.Mu.Lock()
	srv.Settings["includePaths"] = []any{src}
	srv.Mu.Unlock()
	c := api.New(srv.URL(), fakeserver.Token)
	cfg, err := c.AgentConfig(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	log := filepath.Join(dir, "aufrufe")
	rr := &restic.Runner{Bin: bin, ExtraEnv: []string{"FAKE_LOG=" + log, "FAKE_SLEEP=" + sleep}}
	r := &Runner{API: c, Restic: rr, Dirs: platform.Dirs{Data: filepath.Join(dir, "data")}, DeviceID: srv.DeviceID,
		Token: fakeserver.Token, DeviceName: "Test-PC", PlatformName: "macos",
		Logger: slog.New(slog.NewTextHandler(io.Discard, nil))}
	return r, cfg, srv, log
}

func calls(log string) string {
	b, _ := os.ReadFile(log)
	return string(b)
}

// Knapper Speicherplatz: kein restic backup, Lauf als Fehler gemeldet (nicht die Platte vollschreiben).
func TestGuardDiskLowBeforeStart(t *testing.T) {
	r, cfg, srv, log := guardEnv(t, "")
	r.Guard = &loadguard.Guard{Paths: []string{"/daten"}, DiskFn: func(string) (loadguard.Disk, error) {
		return loadguard.Disk{Total: 40 << 30, Free: 1 << 30}, nil
	}}
	out := r.Run(context.Background(), cfg, false, nil)
	if out.Status != StatusError || !strings.Contains(out.Error, "Speicherplatz") {
		t.Fatalf("%+v", out)
	}
	if strings.Contains(calls(log), "backup") {
		t.Fatal("restic backup trotz knappem Speicherplatz gestartet")
	}
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if len(srv.Runs) != 1 || srv.Runs[0].Status != StatusError {
		t.Fatalf("%+v", srv.Runs)
	}
}

// Ausgelastetes System: vor restic warten (Fortschritt meldet das), danach normal sichern.
func TestGuardWaitsForCalm(t *testing.T) {
	r, cfg, _, log := guardEnv(t, "")
	var n atomic.Int32
	r.Guard = &loadguard.Guard{Poll: 5 * time.Millisecond, SampleFn: func() (loadguard.Sample, error) {
		l := 0.2
		if n.Add(1) <= 2 {
			l = 8
		}
		return loadguard.Sample{Load1: l, Load5: l, LoadOK: true, CPUs: 2}, nil
	}}
	var mu sync.Mutex
	var progress []string
	out := r.Run(context.Background(), cfg, false, func(p api.Progress) {
		mu.Lock()
		progress = append(progress, p.CurrentFile)
		mu.Unlock()
	})
	if out.Status != StatusSuccess || out.SnapshotID != "abc123" {
		t.Fatalf("%+v", out)
	}
	if n.Load() < 3 || len(progress) == 0 || !strings.Contains(progress[0], "Wartet auf geringere Last") {
		t.Fatalf("Messungen %d, Fortschritt %q", n.Load(), progress)
	}
	if !strings.Contains(calls(log), "backup") {
		t.Fatal("kein restic backup")
	}
}

// Speicherplatz wird während des Laufs knapp: restic wird abgebrochen, der Lauf ist ein Fehler (kein „vom
// Nutzer abgebrochen“).
func TestGuardAbortsWhenDiskFillsUp(t *testing.T) {
	r, cfg, _, _ := guardEnv(t, "20")
	var free atomic.Uint64
	free.Store(10 << 30)
	r.Guard = &loadguard.Guard{Poll: 20 * time.Millisecond, Paths: []string{"/daten"}, DiskFn: func(string) (loadguard.Disk, error) {
		return loadguard.Disk{Total: 40 << 30, Free: free.Load()}, nil
	}}
	go func() {
		time.Sleep(200 * time.Millisecond)
		free.Store(200 << 20)
	}()
	start := time.Now()
	out := r.Run(context.Background(), cfg, false, nil)
	if out.Status != StatusError || !strings.Contains(out.Error, "Speicherplatz") {
		t.Fatalf("%+v", out)
	}
	if d := time.Since(start); d > 15*time.Second {
		t.Fatalf("restic nicht rechtzeitig beendet (%v)", d)
	}
}
