package localapi

import (
	"bytes"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

const tok = "0123456789abcdef0123456789abcdef"

type env struct {
	t   *testing.T
	srv *fakeserver.Server
	api *Server
	ts  *httptest.Server
	now time.Time
}

func newEnv(t *testing.T) *env {
	t.Helper()
	srv := fakeserver.New()
	t.Cleanup(srv.Close)
	d := t.TempDir()
	st := config.NewStore(platform.Dirs{Config: filepath.Join(d, "c"), Data: filepath.Join(d, "d"), Log: filepath.Join(d, "l")})
	_ = st.Dirs.Ensure()
	_, _ = st.Update(func(c *config.Config) error { c.ServerURL, c.DeviceID = srv.URL(), srv.DeviceID; return nil })
	_ = st.SaveToken(fakeserver.Token)
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	a := agent.New(st, log)
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	e := &env{t: t, srv: srv, now: time.Now()}
	e.api = New(a, tok, log)
	e.api.Now = func() time.Time { return e.now }
	e.ts = httptest.NewServer(e.api.Handler())
	t.Cleanup(e.ts.Close)
	return e
}

func (e *env) do(method, path string, body any, hdr map[string]string) (int, map[string]any) {
	e.t.Helper()
	var rd io.Reader
	if body != nil {
		b, _ := json.Marshal(body)
		rd = bytes.NewReader(b)
	}
	req, _ := http.NewRequest(method, e.ts.URL+path, rd)
	req.Header.Set("Authorization", "Bearer "+tok)
	for k, v := range hdr {
		if k == "Host" {
			req.Host = v
			continue
		}
		req.Header.Set(k, v)
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		e.t.Fatal(err)
	}
	defer resp.Body.Close()
	var out map[string]any
	_ = json.NewDecoder(resp.Body).Decode(&out)
	return resp.StatusCode, out
}

func code(m map[string]any) string {
	if e, ok := m["error"].(map[string]any); ok {
		return e["code"].(string)
	}
	return ""
}

func TestGuard(t *testing.T) {
	e := newEnv(t)
	if s, m := e.do("GET", "/v1/status", nil, map[string]string{"Authorization": "Bearer falsch"}); s != 401 || code(m) != "unauthorized" {
		t.Fatal(s, m)
	}
	if s, _ := e.do("GET", "/v1/status", nil, map[string]string{"Host": "evil.example:47613"}); s != 403 {
		t.Fatal("DNS-Rebinding", s)
	}
	if s, _ := e.do("GET", "/v1/status", nil, map[string]string{"Origin": "https://evil.example"}); s != 403 {
		t.Fatal("fremde Webseite", s)
	}
	for _, h := range []map[string]string{{"Origin": "null"}, {"Origin": "wails://wails"}, {"Sec-Fetch-Site": "cross-site"}, {"Sec-Fetch-Mode": "no-cors"}} {
		if s, _ := e.do("GET", "/v1/status", nil, h); s != 403 {
			t.Fatal(h, s)
		}
	}
	s, m := e.do("GET", "/v1/status", nil, nil)
	if s != 200 || m["paired"] != true || m["backupUnlocked"] != false {
		t.Fatal(s, m)
	}
}

func TestBackupLockAndUnlock(t *testing.T) {
	e := newEnv(t)
	for _, p := range []string{"/v1/devices", "/v1/devices/x/snapshots", "/v1/devices/x/snapshots/y/ls", "/v1/devices/x/versions?path=/a", "/v1/restores"} {
		if s, m := e.do("GET", p, nil, nil); s != 403 || code(m) != "backup_locked" {
			t.Fatalf("%s: %d %v", p, s, m)
		}
	}
	if s, m := e.do("POST", "/v1/restores", map[string]any{"snapshotId": "x", "target": "/tmp"}, nil); s != 403 || code(m) != "backup_locked" {
		t.Fatal(s, m)
	}
	for i := 0; i < MaxFails; i++ {
		if s, m := e.do("POST", "/v1/backup/unlock", map[string]string{"password": "falsch"}, nil); s != 403 || code(m) != "wrong_password" {
			t.Fatal(i, s, m)
		}
	}
	// gesperrt nach zu vielen Fehlversuchen – auch mit richtigem Passwort
	if s, m := e.do("POST", "/v1/backup/unlock", map[string]string{"password": "test-backup-passwort"}, nil); s != 429 || code(m) != "rate_limited" {
		t.Fatal(s, m)
	}
	e.now = e.now.Add(FailWindow + time.Second)
	s, m := e.do("POST", "/v1/backup/unlock", map[string]string{"password": "test-backup-passwort"}, nil)
	if s != 200 || m["unlocked"] != true {
		t.Fatal(s, m)
	}
	s, m = e.do("GET", "/v1/devices", nil, nil)
	if s != 200 || len(m["devices"].([]any)) != 1 || m["currentDeviceId"] != e.srv.DeviceID {
		t.Fatal(s, m)
	}
	// Versionen: Pfad wird vor dem Gerät geprüft
	for _, p := range []string{"", "/", "relativ", "/a/../b", "/a%0Ab"} {
		if s, m := e.do("GET", "/v1/devices/x/versions?path="+p, nil, nil); s != 400 || code(m) != "bad_request" {
			t.Fatal(p, s, m)
		}
	}
	// Nutzung verlängert
	e.now = e.now.Add(UnlockDuration - time.Minute)
	if s, _ := e.do("GET", "/v1/devices", nil, nil); s != 200 {
		t.Fatal("verlängert erwartet")
	}
	e.now = e.now.Add(UnlockDuration - time.Minute)
	if s, _ := e.do("GET", "/v1/devices", nil, nil); s != 200 {
		t.Fatal("nach Verlängerung noch offen")
	}
	e.now = e.now.Add(UnlockDuration + time.Second)
	if s, m := e.do("GET", "/v1/devices", nil, nil); s != 403 || code(m) != "backup_locked" {
		t.Fatal("abgelaufen", s)
	}
	// Sperren auf Wunsch
	_, _ = e.do("POST", "/v1/backup/unlock", map[string]string{"password": "test-backup-passwort"}, nil)
	if s, _ := e.do("POST", "/v1/backup/lock", nil, nil); s != 204 {
		t.Fatal(s)
	}
	if s, _ := e.do("GET", "/v1/devices", nil, nil); s != 403 {
		t.Fatal("nach lock")
	}
}

func TestSyncFoldersAndSettings(t *testing.T) {
	e := newEnv(t)
	local := t.TempDir()
	// Server haben keine Sync-Ordner – maßgeblich ist die lokale Geräteart (Bestandsinstallation unter
	// Linux ohne Oberfläche: „server“), nicht die Angabe des Servers
	e.srv.Mu.Lock()
	e.srv.DeviceKind = "desktop"
	e.srv.Mu.Unlock()
	if _, err := e.api.Agent.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindServer; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := e.api.Agent.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	if s, _ := e.do("POST", "/v1/sync/folders", map[string]string{"localPath": local, "remotePath": "Laptop/Dokumente"}, nil); s < 400 {
		t.Fatalf("Sync-Ordner auf einem Server angenommen: %d", s)
	}
	if _, err := e.api.Agent.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindDesktop; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := e.api.Agent.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	s, m := e.do("POST", "/v1/sync/folders", map[string]string{"localPath": local, "remotePath": "Laptop/Dokumente"}, nil)
	if s != 201 || m["localPath"] != local || m["remoteFolderId"] == "" {
		t.Fatal(s, m)
	}
	id := m["id"].(string)
	s, m = e.do("GET", "/v1/sync/folders", nil, nil)
	if s != 200 || len(m["folders"].([]any)) != 1 {
		t.Fatal(s, m)
	}
	s, m = e.do("GET", "/v1/settings", nil, nil)
	if s != 200 || m["passwordSet"] != true || !strings.Contains(m["webUrl"].(string), e.srv.DeviceID) {
		t.Fatal(s, m)
	}
	s, m = e.do("GET", "/v1/remote/folders/root", nil, nil)
	if s != 200 || len(m["items"].([]any)) != 1 {
		t.Fatal(s, m)
	}
	if s, _ := e.do("DELETE", "/v1/sync/folders/"+id, nil, nil); s != 204 {
		t.Fatal(s)
	}
	if s, m := e.do("DELETE", "/v1/sync/folders/"+id, nil, nil); s != 404 {
		t.Fatal(s, m)
	}
	if s, m := e.do("POST", "/v1/sync/folders", map[string]string{"localPath": "relativ", "remotePath": "x"}, nil); s != 422 {
		t.Fatal(s, m)
	}
}

func TestActions(t *testing.T) {
	e := newEnv(t)
	if s, m := e.do("POST", "/v1/backup/cancel", nil, nil); s != 409 || code(m) != "not_running" {
		t.Fatal(s, m)
	}
	if s, _ := e.do("POST", "/v1/sync/now", nil, nil); s != 202 {
		t.Fatal(s)
	}
	if s, m := e.do("POST", "/v1/pair", map[string]string{}, nil); s != 409 || code(m) != "already_paired" {
		t.Fatal(s, m)
	}
	s, m := e.do("POST", "/v1/pair", map[string]any{"force": true, "serverUrl": e.srv.URL()}, nil)
	if s != 201 || m["state"] != "pending" || m["code"] == "" {
		t.Fatal(s, m)
	}
	if s, m := e.do("GET", "/v1/pair", nil, nil); s != 200 || m["state"] != "pending" {
		t.Fatal(s, m)
	}
	if s, _ := e.do("DELETE", "/v1/pair", nil, nil); s != 204 {
		t.Fatal(s)
	}
	if s, m := e.do("GET", "/v1/logs?lines=5", nil, nil); s != 200 || m["lines"] == nil {
		t.Fatal(s, m)
	}
}

// Module des Servers: Backups aus → „Jetzt sichern“ antwortet 409 module_disabled, der Zustand nennt die Module.
func TestBackupModuleOff(t *testing.T) {
	e := newEnv(t)
	e.srv.Mu.Lock()
	e.srv.Modules = []string{"dashboard", "drive"}
	e.srv.Mu.Unlock()
	if _, err := e.api.Agent.FetchConfig(t.Context()); err != nil {
		t.Fatal(err)
	}
	if s, m := e.do("POST", "/v1/backup/now", nil, nil); s != 409 || code(m) != "module_disabled" {
		t.Fatal(s, m)
	}
	s, m := e.do("GET", "/v1/status", nil, nil)
	mods, _ := m["modules"].([]any)
	if s != 200 || len(mods) != 2 || mods[0] != "dashboard" || mods[1] != "drive" {
		t.Fatal(s, m["modules"])
	}
}
