package agent

import (
	"context"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
)

// Sicherheitsmodell: Sync-Paare vom Server werden nur angewendet, wenn sie lokal freigegeben sind; der
// Server kann sie entfernen und pausieren, aber weder anlegen noch Pfade ändern.
func TestServerCannotAddOrRedirectSyncFolders(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	ctx := context.Background()
	if err := a.Store.ResetSyncApprovals(srv.DeviceID); err != nil { // wie nach einer Kopplung
		t.Fatal(err)
	}
	// 1. Paar nur beim Server (übernommener Server / gestohlene Web-Sitzung) → nicht angewendet
	evil := t.TempDir()
	srv.SetSyncFolders([]map[string]any{{"id": "33333333-3333-4333-8333-333333333333", "localPath": evil, "remoteFolderId": "x", "paused": false}})
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if got := a.ApprovedSyncFolders(ac.Settings.SyncFolders); len(got) != 0 {
		t.Fatalf("Paar ohne lokale Freigabe angewendet: %+v", got)
	}
	srv.SetSyncFolders(nil)

	// 2. lokal angelegt → angewendet
	local := t.TempDir()
	f, err := a.AddSyncFolder(ctx, local, "", "/Sync/Laptop")
	if err != nil {
		t.Fatal(err)
	}
	ac, _ = a.FetchConfig(ctx)
	got := a.ApprovedSyncFolders(ac.Settings.SyncFolders)
	if len(got) != 1 || got[0].LocalPath != local {
		t.Fatalf("%+v", got)
	}
	// 3. Pausieren durch den Server wirkt
	srv.SetSyncFolders([]map[string]any{{"id": f.ID, "localPath": local, "remoteFolderId": f.RemoteFolderID, "paused": true}})
	ac, _ = a.FetchConfig(ctx)
	if got := a.ApprovedSyncFolders(ac.Settings.SyncFolders); len(got) != 1 || !got[0].Paused {
		t.Fatalf("%+v", got)
	}
	// 4. Server ändert den lokalen Pfad bzw. den Zielordner eines freigegebenen Paars → nicht angewendet;
	// die Freigabe gilt danach als entfernt (auch der ursprüngliche Stand wirkt nicht mehr)
	for _, change := range []map[string]any{
		{"id": f.ID, "localPath": evil, "remoteFolderId": f.RemoteFolderID, "paused": false},
		{"id": f.ID, "localPath": local, "remoteFolderId": "44444444-4444-4444-8444-444444444444", "paused": false},
		{"id": f.ID, "localPath": local, "remoteFolderId": f.RemoteFolderID, "paused": false},
	} {
		srv.SetSyncFolders([]map[string]any{change})
		ac, _ = a.FetchConfig(ctx)
		if got := a.ApprovedSyncFolders(ac.Settings.SyncFolders); len(got) != 0 {
			t.Fatalf("geändertes Paar angewendet: %+v", got)
		}
	}
	// 5. Entfernen durch den Server: die Freigabe verfällt (späteres Wiederanlegen durch den Server wirkt nicht)
	srv.SetSyncFolders(nil)
	local2 := t.TempDir()
	f2, err := a.AddSyncFolder(ctx, local2, "", "/Sync/Zwei")
	if err != nil {
		t.Fatal(err)
	}
	srv.SetSyncFolders(nil)
	ac, _ = a.FetchConfig(ctx)
	_ = a.ApprovedSyncFolders(ac.Settings.SyncFolders)
	srv.SetSyncFolders([]map[string]any{{"id": f2.ID, "localPath": local2, "remoteFolderId": f2.RemoteFolderID, "paused": false}})
	ac, _ = a.FetchConfig(ctx)
	if got := a.ApprovedSyncFolders(ac.Settings.SyncFolders); len(got) != 0 {
		t.Fatalf("vom Server wieder angelegtes Paar angewendet: %+v", got)
	}
}

// Die Geräteart gilt lokal: meldet der Server „desktop“, bleibt ein Server ohne Sync-Ordner.
func TestLocalKindWins(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindServer; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if _, err := a.AddSyncFolder(context.Background(), t.TempDir(), "", "/Sync/x"); err == nil {
		t.Fatal("Sync-Ordner auf einem (lokal) als Server festgelegten Gerät angenommen")
	}
	if a.Status().DeviceKind != config.KindServer {
		t.Fatal(a.Status().DeviceKind)
	}
	if got := a.ApprovedSyncFolders([]api.SyncFolder{{ID: "a", LocalPath: t.TempDir(), RemoteFolderID: "b"}}); got != nil {
		t.Fatal(got)
	}
}

// Bestandsinstallation ohne gespeicherte Geräteart: Linux ohne Oberfläche wird „server“, mit
// --gui-user „desktop“.
func TestKindMigration(t *testing.T) {
	if platformGOOS() != "linux" {
		t.Skip("Ableitung für Linux")
	}
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = ""; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if c, _ := a.Store.Load(); c.DeviceKind != config.KindServer {
		t.Fatalf("%q", c.DeviceKind)
	}
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = ""; c.LocalAPI.AllowUser = "nobody"; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if c, _ := a.Store.Load(); c.DeviceKind != config.KindDesktop {
		t.Fatalf("%q", c.DeviceKind)
	}
}

// Einmalige Übernahme bestehender Paare nach dem Update: nur solche, die auf diesem Gerät schon liefen
// (Zustandsdatei mit gleichem Zielordner und gleichem lokalen Ordner) und die lokalen Regeln erfüllen.
func TestSyncApprovalMigration(t *testing.T) {
	srv := fakeserver.New()
	srv.DeviceKind = "desktop"
	defer srv.Close()
	a := newTestAgent(t, srv)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	ran, never, moved := t.TempDir(), t.TempDir(), t.TempDir()
	mkState := func(id, remote string) {
		e, err := filesync.Open(filesync.Config{ID: id, LocalPath: ran, RemoteFolderID: remote, DBPath: filesync.DBPath(a.Dirs.Data, id)},
			filesync.Deps{})
		if err != nil {
			t.Fatal(err)
		}
		_ = e.Close()
	}
	mkState("p-ran", "r1")
	mkState("p-moved", "r-alt") // Zielordner inzwischen vom Server geändert
	mkState("p-etc", "r4")
	mkState("p-umgelenkt", "r6") // lief mit „ran“, der Server nennt einen anderen lokalen Ordner
	server := []api.SyncFolder{
		{ID: "p-umgelenkt", LocalPath: t.TempDir(), RemoteFolderID: "r6"},
		{ID: "p-ran", LocalPath: ran, RemoteFolderID: "r1"},
		{ID: "p-never", LocalPath: never, RemoteFolderID: "r2"},
		{ID: "p-moved", LocalPath: moved, RemoteFolderID: "r3"},
		{ID: "p-etc", LocalPath: "/etc", RemoteFolderID: "r4"},
	}
	got := a.ApprovedSyncFolders(server)
	if len(got) != 1 || got[0].ID != "p-ran" {
		t.Fatalf("%+v", got)
	}
	// nur einmal: ein später vom Server geliefertes Paar mit Zustandsdatei wird nicht mehr übernommen
	mkState("p-later", "r5")
	got = a.ApprovedSyncFolders(append(server, api.SyncFolder{ID: "p-later", LocalPath: t.TempDir(), RemoteFolderID: "r5"}))
	if len(got) != 1 {
		t.Fatalf("%+v", got)
	}
	ap, exists, err := a.Store.LoadSyncApprovals()
	if err != nil || !exists || !ap.Migrated || ap.DeviceID != srv.DeviceID || len(ap.Pairs) != 1 || ap.Pairs[0].Source != "migrated" {
		t.Fatalf("%+v %v", ap, err)
	}
	// Freigabedatei nur für root/Administratoren
	if fi, err := os.Stat(filepath.Join(a.Dirs.Config, "sync-approved.json")); err != nil || fi.Mode().Perm()&0o077 != 0 {
		t.Fatalf("%v %v", fi.Mode(), err)
	}
}

// Eine neue Freigabe, die der Server (noch) nicht liefert, verfällt erst nach approvalPending.
func TestPendingApprovalSurvivesStaleList(t *testing.T) {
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
	f := api.SyncFolder{ID: "neu", LocalPath: t.TempDir(), RemoteFolderID: "r"}
	if err := a.approveSyncFolder(f); err != nil {
		t.Fatal(err)
	}
	a.ApprovedSyncFolders(nil) // veraltete Liste ohne das neue Paar
	if got := a.ApprovedSyncFolders([]api.SyncFolder{f}); len(got) != 1 {
		t.Fatalf("frische Freigabe verloren: %+v", got)
	}
	// alte, nie bestätigte Freigabe verfällt
	if _, err := a.Store.UpdateSyncApprovals(func(ap *config.SyncApprovals, _ bool) error {
		ap.Pairs = []config.SyncApproval{{ID: "alt", LocalPath: f.LocalPath, RemoteFolderID: "r", ApprovedAt: time.Now().Add(-time.Hour)}}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	a.ApprovedSyncFolders(nil)
	if ap, _, _ := a.Store.LoadSyncApprovals(); len(ap.Pairs) != 0 {
		t.Fatalf("%+v", ap.Pairs)
	}
}

// Ordnerauswahl: höchstens browsePerMinute Anfragen je Minute.
func TestBrowseRateLimit(t *testing.T) {
	a := &Agent{}
	now := time.Now()
	for i := 0; i < browsePerMinute; i++ {
		if !a.browseAllowed(now) {
			t.Fatal(i)
		}
		a.browseStarts = append(a.browseStarts, now)
	}
	if a.browseAllowed(now) {
		t.Fatal("Grenze überschritten")
	}
	if !a.browseAllowed(now.Add(61 * time.Second)) {
		t.Fatal("Fenster läuft nicht ab")
	}
}
