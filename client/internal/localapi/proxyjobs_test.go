package localapi

import (
	"context"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/config"
)

func TestProxyJobsSettings(t *testing.T) {
	e := newEnv(t)
	// Server-Gerät: keine Abspielversionen
	if s, m := e.do("POST", "/v1/proxy-jobs/settings", map[string]any{"enabled": true}, nil); s != 409 || code(m) != "not_desktop" {
		t.Fatal(s, m)
	}
	a := e.api.Agent
	if _, err := a.Store.Update(func(c *config.Config) error { c.DeviceKind = config.KindDesktop; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := a.LoadCredentials(); err != nil {
		t.Fatal(err)
	}
	// im Web aus (Fake ohne proxyJobs): lokal an reicht nicht
	if s, m := e.do("POST", "/v1/proxy-jobs/settings", map[string]any{"enabled": true, "window": map[string]string{"from": "22:00", "to": "07:00"}, "onlyOnAC": false}, nil); s != 200 {
		t.Fatal(s, m)
	}
	e.srv.SetSetting("proxyJobs", map[string]any{"enabled": false, "window": nil})
	if _, err := a.FetchConfig(context.Background()); err != nil {
		t.Fatal(err)
	}
	s, m := e.do("GET", "/v1/proxy-jobs", nil, nil)
	st := m["status"].(map[string]any)["settings"].(map[string]any)
	if s != 200 || m["available"] != true || st["enabled"] != false || st["reason"] != "Im Web für dieses Gerät ausgeschaltet" ||
		st["windowLocal"] != true || st["onlyOnAC"] != false || m["server"].(map[string]any)["enabled"] != false {
		t.Fatal(s, m)
	}
	local := m["local"].(map[string]any)
	if local["enabled"] != true || local["window"].(map[string]any)["from"] != "22:00" {
		t.Fatal(local)
	}
	// im Web an → wirksam; lokal aus gewinnt
	e.srv.SetSetting("proxyJobs", map[string]any{"enabled": true, "window": nil})
	_, _ = a.FetchConfig(context.Background())
	if _, m := e.do("GET", "/v1/proxy-jobs", nil, nil); m["status"].(map[string]any)["settings"].(map[string]any)["enabled"] != true {
		t.Fatal(m)
	}
	_, m = e.do("POST", "/v1/proxy-jobs/settings", map[string]any{"enabled": false}, nil)
	if eff := m["status"].(map[string]any)["settings"].(map[string]any); eff["enabled"] != false || eff["reason"] != "Auf diesem PC ausgeschaltet" {
		t.Fatal(m)
	}
	// null = wieder wie im Web; ffmpegPath ist über die Schnittstelle nicht änderbar
	_, m = e.do("POST", "/v1/proxy-jobs/settings", map[string]any{"window": nil, "onlyOnAC": nil}, nil)
	if l := m["local"].(map[string]any); l["window"] != nil || l["onlyOnAC"] != nil || l["enabled"] != false {
		t.Fatal(l)
	}
	for _, bad := range []map[string]any{{"ffmpegPath": "/tmp/x"}, {"window": map[string]string{"from": "25:00", "to": "01:00"}},
		{"window": map[string]string{"from": "22:00"}}, {"enabled": "ja"}} {
		if s, m := e.do("POST", "/v1/proxy-jobs/settings", bad, nil); s != 422 {
			t.Fatal(bad, s, m)
		}
	}
	c, _ := a.Store.Load()
	if c.ProxyJobs == nil || c.ProxyJobs.FFmpegPath != "" || c.ProxyJobs.Enabled == nil || *c.ProxyJobs.Enabled {
		t.Fatalf("config.json: %+v", c.ProxyJobs)
	}
	// Zustand auch in /v1/status
	if _, m := e.do("GET", "/v1/status", nil, nil); m["proxyJobs"] == nil {
		t.Fatal(m)
	}
}
