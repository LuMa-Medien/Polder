// Package proxyjobs erzeugt auf einem PC (polder-agent, nur `kind: desktop`) Abspielversionen von 360°-Videos, die
// Browser und Apps nicht flüssig abspielen können (docs/API.md „Vom PC erzeugte Abspielversionen“): Auftrag vom
// Server holen (Lease mit Heartbeat), Original fortsetzbar laden, mit ffmpeg bei niedriger Priorität umrechnen,
// Ergebnis hochladen. Der Server rechnet nie selbst um.
//
// Es läuft nur, wenn es lokal nicht ausgeschaltet und im Web eingeschaltet ist, im Zeitfenster, bei Bedarf nur am
// Netzteil und wenn das System nicht ausgelastet ist – höchstens ein Auftrag gleichzeitig.
package proxyjobs

import (
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
)

// Effective sind die wirksamen Einstellungen (lokal + Web, siehe config.ProxyJobs).
type Effective struct {
	Enabled bool `json:"enabled"`
	// Reason: warum aus (deutsch, leer bei an).
	Reason   string      `json:"reason,omitempty"`
	Window   *api.Window `json:"window"`
	OnlyOnAC bool        `json:"onlyOnAC"`
	// WindowLocal/OnlyOnACLocal: Wert stammt aus den lokalen Einstellungen.
	WindowLocal   bool `json:"windowLocal"`
	OnlyOnACLocal bool `json:"onlyOnACLocal"`
}

// Combine bildet die wirksamen Einstellungen. kind ist die lokal festgelegte Geräteart, server die Einstellung aus
// dem Web (nil = Server kennt sie nicht bzw. Konfiguration noch nicht geladen).
func Combine(kind string, local config.ProxyJobs, server *api.ProxyJobSettings) Effective {
	e := Effective{OnlyOnAC: server.OnlyOnACOrDefault()}
	if server != nil && server.Window != nil {
		w := *server.Window
		e.Window = &w
	}
	if local.Window != nil {
		e.WindowLocal = true
		e.Window = nil
		if local.Window.From != "" || local.Window.To != "" {
			e.Window = &api.Window{From: local.Window.From, To: local.Window.To}
		}
	}
	if local.OnlyOnAC != nil {
		e.OnlyOnAC, e.OnlyOnACLocal = *local.OnlyOnAC, true
	}
	switch {
	case kind != config.KindDesktop:
		e.Reason = "Nur auf PCs (Geräteart „desktop“)"
	case local.LocallyDisabled():
		e.Reason = "Auf diesem PC ausgeschaltet"
	case server == nil:
		e.Reason = "Einstellungen vom Server noch nicht geladen bzw. vom Server nicht unterstützt"
	case !server.Enabled:
		e.Reason = "Im Web für dieses Gerät ausgeschaltet"
	default:
		e.Enabled = true
	}
	return e
}

// Gate ist das Ergebnis der Prüfung, ob jetzt gearbeitet werden darf.
type Gate struct {
	OK bool
	// Off: ausgeschaltet (sonst nur „wartet“).
	Off    bool
	Reason string
	// NextAt: frühestens dann wieder (leer = bei der nächsten Prüfung).
	NextAt time.Time
}

// Check prüft Einstellungen, Zeitfenster und Netzteil (onAC wird nur bei OnlyOnAC aufgerufen).
func Check(now time.Time, e Effective, onAC func() bool) Gate {
	if !e.Enabled {
		return Gate{Off: true, Reason: e.Reason}
	}
	w, err := scheduler.ParseWindow(e.Window)
	if err != nil {
		return Gate{Reason: "Zeitfenster ungültig: " + err.Error()}
	}
	if w != nil && !w.Contains(now) {
		next := w.NextStart(now)
		return Gate{Reason: "wartet auf das Zeitfenster (ab " + next.Local().Format("15:04") + " Uhr)", NextAt: next}
	}
	if e.OnlyOnAC && onAC != nil && !onAC() {
		return Gate{Reason: "wartet auf das Netzteil"}
	}
	return Gate{OK: true}
}
