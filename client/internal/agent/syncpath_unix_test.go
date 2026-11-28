//go:build !windows

package agent

import (
	"context"
	"os"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

// Über die lokale Schnittstelle (Benutzer der Oberfläche) kein Systemordner und kein Ordner eines
// anderen Benutzers.
func TestAddSyncFolderRestrictions(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.AddSyncFolder(context.Background(), "/etc", "", "/Sync/etc"); err == nil {
		t.Fatal("/etc angenommen")
	}
	if os.Geteuid() != 0 {
		return
	}
	if _, err := a.Store.Update(func(c *config.Config) error { c.LocalAPI.AllowUser = "nobody"; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	foreign := t.TempDir() // gehört root, nicht „nobody“
	if _, err := a.AddSyncFolder(context.Background(), foreign, "", "/Sync/fremd"); err == nil {
		t.Fatal("Ordner eines anderen Benutzers angenommen")
	}
	own := t.TempDir()
	if err := os.Chown(own, 65534, 65534); err != nil {
		t.Fatal(err)
	}
	if _, err := a.AddSyncFolder(context.Background(), own, "", "/Sync/eigen"); err != nil {
		t.Fatalf("eigener Ordner abgelehnt: %v", err)
	}
}
