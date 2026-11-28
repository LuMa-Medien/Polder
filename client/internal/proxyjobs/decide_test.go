package proxyjobs

import (
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
)

func bp(b bool) *bool { return &b }

func TestCombinePrecedence(t *testing.T) {
	on := &api.ProxyJobSettings{Enabled: true, Window: &api.Window{From: "22:00", To: "07:00"}}
	cases := []struct {
		name    string
		kind    string
		local   config.ProxyJobs
		server  *api.ProxyJobSettings
		enabled bool
		reason  string
	}{
		{"Web an, lokal nichts", config.KindDesktop, config.ProxyJobs{}, on, true, ""},
		{"Web an, lokal an", config.KindDesktop, config.ProxyJobs{Enabled: bp(true)}, on, true, ""},
		{"lokal aus gewinnt", config.KindDesktop, config.ProxyJobs{Enabled: bp(false)}, on, false, "Auf diesem PC ausgeschaltet"},
		{"Web aus", config.KindDesktop, config.ProxyJobs{Enabled: bp(true)}, &api.ProxyJobSettings{}, false, "Im Web für dieses Gerät ausgeschaltet"},
		{"Server ohne Einstellung", config.KindDesktop, config.ProxyJobs{Enabled: bp(true)}, nil, false, "Einstellungen vom Server noch nicht geladen bzw. vom Server nicht unterstützt"},
		{"Server-Gerät", config.KindServer, config.ProxyJobs{Enabled: bp(true)}, on, false, "Nur auf PCs (Geräteart „desktop“)"},
	}
	for _, c := range cases {
		e := Combine(c.kind, c.local, c.server)
		if e.Enabled != c.enabled || e.Reason != c.reason {
			t.Errorf("%s: %+v", c.name, e)
		}
	}
	// Zeitfenster und Netzteil: Web-Werte, lokal überschreibbar (leeres Fenster = jederzeit)
	e := Combine(config.KindDesktop, config.ProxyJobs{}, on)
	if e.Window == nil || e.Window.From != "22:00" || !e.OnlyOnAC || e.WindowLocal || e.OnlyOnACLocal {
		t.Fatalf("Standard: %+v", e)
	}
	e = Combine(config.KindDesktop, config.ProxyJobs{Window: &config.TimeWindow{}, OnlyOnAC: bp(false)}, on)
	if e.Window != nil || e.OnlyOnAC || !e.WindowLocal || !e.OnlyOnACLocal {
		t.Fatalf("lokal: %+v", e)
	}
	e = Combine(config.KindDesktop, config.ProxyJobs{Window: &config.TimeWindow{From: "01:00", To: "05:00"}},
		&api.ProxyJobSettings{Enabled: true, OnlyOnAC: bp(false)})
	if e.Window == nil || e.Window.From != "01:00" || e.OnlyOnAC {
		t.Fatalf("lokales Fenster, Web ohne Netzteil: %+v", e)
	}
}

func TestCheckWindowAndPower(t *testing.T) {
	loc := time.Local
	at := func(h, m int) time.Time { return time.Date(2026, 11, 3, h, m, 0, 0, loc) }
	e := Effective{Enabled: true, Window: &api.Window{From: "22:00", To: "07:00"}, OnlyOnAC: true}
	acCalls := 0
	ac := func(v bool) func() bool { return func() bool { acCalls++; return v } }

	if g := Check(at(23, 0), e, ac(true)); !g.OK {
		t.Fatalf("im Fenster am Netzteil: %+v", g)
	}
	if g := Check(at(3, 0), e, ac(true)); !g.OK {
		t.Fatalf("nach Mitternacht: %+v", g)
	}
	g := Check(at(12, 0), e, ac(true))
	if g.OK || g.Off || g.NextAt.IsZero() || g.NextAt.Hour() != 22 {
		t.Fatalf("außerhalb des Fensters: %+v", g)
	}
	if g := Check(at(23, 0), e, ac(false)); g.OK || g.Reason != "wartet auf das Netzteil" {
		t.Fatalf("Akku: %+v", g)
	}
	e.OnlyOnAC = false
	acCalls = 0
	if g := Check(at(23, 0), e, ac(false)); !g.OK || acCalls != 0 {
		t.Fatalf("ohne Netzteil-Bedingung: %+v (Aufrufe %d)", g, acCalls)
	}
	e.Window = nil
	if g := Check(at(12, 0), e, nil); !g.OK {
		t.Fatalf("ohne Fenster: %+v", g)
	}
	if g := Check(at(12, 0), Effective{Reason: "aus"}, nil); g.OK || !g.Off || g.Reason != "aus" {
		t.Fatalf("aus: %+v", g)
	}
	if g := Check(at(12, 0), Effective{Enabled: true, Window: &api.Window{From: "25:00", To: "07:00"}}, nil); g.OK || g.Off {
		t.Fatalf("ungültiges Fenster: %+v", g)
	}
}
