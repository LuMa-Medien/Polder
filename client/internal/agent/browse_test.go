package agent

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/browse"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

func TestHeartbeatDelay(t *testing.T) {
	a := &Agent{HeartbeatIdle: 20 * time.Second, HeartbeatBusy: 10 * time.Second}
	for _, c := range []struct {
		server int
		busy   bool
		want   time.Duration
	}{
		{0, false, 20 * time.Second}, // Server ohne Vorgabe → Standard
		{0, true, 10 * time.Second},
		{1, false, time.Second}, // Ordnerauswahl offen
		{1, true, time.Second},
		{20, true, 10 * time.Second}, // Backup: mindestens so oft wie bisher
		{120, false, 120 * time.Second},
		{900, false, 300 * time.Second}, // Grenzen 1…300
		{-5, false, 20 * time.Second},
	} {
		a.nextHeartbeat = c.server
		if got := a.heartbeatDelay(c.busy); got != c.want {
			t.Errorf("%+v: %v", c, got)
		}
	}
	if New(config.NewStore(platform.Dirs{Data: t.TempDir()}), nil).HeartbeatIdle != 20*time.Second {
		t.Fatal("Standardtakt im Ruhezustand: 20 s")
	}
}

func TestBrowseRequestsAnsweredDuringBackup(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.SetSetting("paused", true)
	srv.Mu.Lock()
	srv.NextHeartbeatSeconds = 1
	srv.Mu.Unlock()
	root := t.TempDir()
	for _, d := range []string{"Dokumente/a", "Videos", "System"} {
		if err := os.MkdirAll(filepath.Join(root, d), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	a := newTestAgent(t, srv)
	a.BrowseOptions = func() browse.Options {
		return browse.Options{Platform: "linux", Excludes: []string{filepath.Join(root, "System")}, Roots: []string{"/"}}
	}
	// ein (scheinbar) laufendes Backup darf die Ordnerauswahl nicht aufhalten
	a.mu.Lock()
	a.backupRunning = true
	a.mu.Unlock()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- a.Run(ctx) }()
	defer func() { cancel(); <-done }()

	id := srv.AddBrowse(root)
	missing := srv.AddBrowse(filepath.Join(root, "fehlt"))
	eventually(t, "Antworten", func() bool {
		srv.Mu.Lock()
		defer srv.Mu.Unlock()
		return len(srv.BrowseAnswers) == 2
	})
	srv.Mu.Lock()
	ans, ansMissing := srv.BrowseAnswers[id], srv.BrowseAnswers[missing]
	srv.Mu.Unlock()
	entries, _ := ans["entries"].([]any)
	if len(entries) != 3 || ans["error"] != nil || ans["truncated"] != false {
		t.Fatalf("%+v", ans)
	}
	var names []string
	for _, e := range entries {
		m := e.(map[string]any)
		names = append(names, m["name"].(string))
		if m["name"] == "System" && (m["defaultExcluded"] != true || m["excludeReason"] != "system") {
			t.Fatalf("%+v", m)
		}
		if m["name"] == "Dokumente" && (m["hasChildren"] != true || m["excludeReason"] != nil || m["type"] != "dir") {
			t.Fatalf("%+v", m)
		}
	}
	if strings.Join(names, ",") != "Dokumente,System,Videos" {
		t.Fatal(names)
	}
	if ansMissing["error"] != "Ordner nicht gefunden" || len(ansMissing["entries"].([]any)) != 0 {
		t.Fatalf("%+v", ansMissing)
	}
	// Heartbeat meldet weiter „backing_up“; jede Anfrage wurde genau einmal beantwortet
	time.Sleep(150 * time.Millisecond)
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	n := 0
	for _, l := range srv.RequestLog {
		if l == "POST /api/v1/agent/browse/"+id {
			n++
		}
	}
	hb := srv.Heartbeats[len(srv.Heartbeats)-1]
	if n != 1 || hb["status"].(map[string]any)["state"] != "backing_up" {
		t.Fatalf("Antworten: %d, Zustand %v", n, hb["status"])
	}
}
