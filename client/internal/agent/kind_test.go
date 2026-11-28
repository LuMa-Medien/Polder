package agent

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

// Führt Polder das Gerät als Server, nennt AddSyncFolder den funktionierenden Weg (neu koppeln) statt
// „polder-agent kind desktop“ (die lokale Angabe ist schon desktop).
func TestAddSyncFolderOnServerKindHintsRepair(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = config.KindServer
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindDesktop; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	_, err := a.AddSyncFolder(context.Background(), t.TempDir(), "", "/Sync/x")
	if !errors.Is(err, ErrServerKind) {
		t.Fatalf("%v", err)
	}
	if ap, _, _ := a.Store.LoadSyncApprovals(); ap != nil && len(ap.Pairs) != 0 {
		t.Fatalf("Freigabe trotz Fehler angelegt: %+v", ap.Pairs)
	}
}

// Der Heartbeat meldet die lokal festgelegte Geräteart (der Server übernimmt nur „server“).
func TestHeartbeatReportsLocalKind(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = config.KindDesktop
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindServer; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	a.heartbeat(context.Background())
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if len(srv.Heartbeats) == 0 || srv.Heartbeats[len(srv.Heartbeats)-1]["deviceKind"] != config.KindServer {
		t.Fatalf("%+v", srv.Heartbeats)
	}
}

// Linux ohne Oberfläche, aber mit Zustandsdateien von Sync-Paaren (lief als PC): „desktop“.
func TestKindMigrationWithSyncState(t *testing.T) {
	if platformGOOS() != "linux" {
		t.Skip("Ableitung für Linux")
	}
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = ""; return nil }); err != nil {
		t.Fatal(err)
	}
	dir := filepath.Join(a.Dirs.Data, "sync")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "paar.db"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if c, _ := a.Store.Load(); c.DeviceKind != config.KindDesktop {
		t.Fatalf("%q", c.DeviceKind)
	}
}
