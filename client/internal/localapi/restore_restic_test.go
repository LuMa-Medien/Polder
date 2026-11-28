package localapi

import (
	"context"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

// Wiederherstellung über die lokale Schnittstelle mit echtem restic (übersprungen ohne restic/rest-server).
func TestRestoreFlowWithRealRestic(t *testing.T) {
	bin := fakeserver.FindTool("restic")
	if bin == "" || fakeserver.FindTool("rest-server") == "" {
		t.Skip("restic oder rest-server nicht installiert")
	}
	e := newEnv(t)
	dir := t.TempDir()
	rs, stop, err := fakeserver.StartRestServer(filepath.Join(dir, "repos"))
	if err != nil {
		t.Skip(err)
	}
	defer stop()
	src := filepath.Join(dir, "quelle")
	_ = os.MkdirAll(filepath.Join(src, "ordner"), 0o755)
	_ = os.WriteFile(filepath.Join(src, "ordner", "datei.txt"), []byte("wichtig"), 0o644)
	e.srv.Mu.Lock()
	e.srv.ResticBackend = rs
	e.srv.Settings["includePaths"] = []any{src}
	e.srv.Mu.Unlock()
	_, _ = e.api.Agent.Store.Update(func(c *config.Config) error { c.ResticPath = bin; return nil })
	_ = e.api.Agent.LoadCredentials()
	out := e.api.Agent.RunBackup(context.Background(), true)
	if out.Status != "success" {
		t.Fatalf("%+v", out)
	}
	if s, _ := e.do("POST", "/v1/backup/unlock", map[string]string{"password": "test-backup-passwort"}, nil); s != 200 {
		t.Fatal(s)
	}
	s, m := e.do("GET", "/v1/devices/"+e.srv.DeviceID+"/snapshots", nil, nil)
	snaps, _ := m["snapshots"].([]any)
	if s != 200 || len(snaps) != 1 {
		t.Fatal(s, m)
	}
	sid := snaps[0].(map[string]any)["id"].(string)
	s, m = e.do("GET", "/v1/devices/"+e.srv.DeviceID+"/snapshots/"+sid+"/ls?path="+filepath.ToSlash(src), nil, nil)
	if s != 200 || len(m["entries"].([]any)) != 1 {
		t.Fatal(s, m)
	}
	target := filepath.Join(dir, "ziel")
	s, m = e.do("POST", "/v1/restores", map[string]any{"deviceId": e.srv.DeviceID, "snapshotId": sid,
		"paths": []string{filepath.ToSlash(filepath.Join(src, "ordner"))}, "target": target, "overwrite": "never"}, nil)
	if s != 202 || m["state"] != "running" {
		t.Fatal(s, m)
	}
	id := m["id"].(string)
	deadline := time.Now().Add(30 * time.Second)
	for time.Now().Before(deadline) {
		_, m = e.do("GET", "/v1/restores/"+id, nil, nil)
		if m["state"] != "running" {
			break
		}
		time.Sleep(100 * time.Millisecond)
	}
	if m["state"] != "success" {
		t.Fatal(m)
	}
	b, err := os.ReadFile(filepath.Join(target, src, "ordner", "datei.txt"))
	if err != nil || string(b) != "wichtig" {
		t.Fatal(string(b), err)
	}
}
