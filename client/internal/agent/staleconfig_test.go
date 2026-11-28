package agent

import (
	"context"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

// Ein überholter Abruf (ältere settingsVersion) löscht keine bestätigte Freigabe; liefert der Server dieselbe
// ältere Version mehrmals nacheinander, gilt sie.
func TestStaleConfigIgnored(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if err := a.Store.ResetSyncApprovals(srv.DeviceID); err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	f, err := a.AddSyncFolder(ctx, t.TempDir(), "", "/Sync/Laptop")
	if err != nil {
		t.Fatal(err)
	}
	srv.Mu.Lock()
	cur := srv.SettingsVersion
	srv.Settings["syncFolders"] = []any{}
	srv.SettingsVersion = cur - 1
	srv.Mu.Unlock()
	for i := 1; i < staleAccept; i++ {
		ac, err := a.FetchConfig(ctx)
		if err != nil || ac.SettingsVersion != cur || len(ac.Settings.SyncFolders) != 1 {
			t.Fatalf("veraltete Antwort übernommen: %+v %v", ac, err)
		}
		if ap, _, _ := a.Store.LoadSyncApprovals(); ap.Find(f.ID) == nil {
			t.Fatal("bestätigte Freigabe durch veraltete Antwort entfernt")
		}
	}
	if ac, _ := a.FetchConfig(ctx); ac.SettingsVersion != cur-1 {
		t.Fatalf("zurückgesetzte Version nie übernommen: %d", ac.SettingsVersion)
	}
}
