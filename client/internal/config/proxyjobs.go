package config

// ProxyJobs sind die lokalen Einstellungen für vom PC erzeugte 360°-Abspielversionen (docs/API.md „Vom PC
// erzeugte Abspielversionen“). Sie stehen in config.json und werden über die Desktop-App (lokale Schnittstelle)
// geändert; der Polder-Server kann sie nicht ändern.
//
// Vorrang: Enabled=false schaltet immer aus, auch wenn es im Web eingeschaltet ist („lokal ausgeschaltet gewinnt
// immer“); fehlt Enabled bzw. ist es true, entscheidet settings.proxyJobs.enabled des Servers (Standard aus) – es
// läuft also nur, wenn beide Seiten an sind. Window und OnlyOnAC überschreiben, wenn gesetzt, die Werte aus dem Web.
type ProxyJobs struct {
	Enabled *bool `json:"enabled,omitempty"`
	// Window: eigenes Zeitfenster; From und To leer = jederzeit; nil = wie im Web.
	Window *TimeWindow `json:"window,omitempty"`
	// OnlyOnAC: nur am Netzteil; nil = wie im Web (dort Standard true).
	OnlyOnAC *bool `json:"onlyOnAC,omitempty"`
	// FFmpegPath: ffmpeg fest vorgeben (ffprobe wird daneben erwartet); leer = suchen bzw. (Windows) laden.
	FFmpegPath string `json:"ffmpegPath,omitempty"`
	// HardwareEncoder: Grafikkarte zum Umrechnen nutzen, wenn ein kurzer Probelauf gelingt (Standard an).
	HardwareEncoder *bool `json:"hardwareEncoder,omitempty"`
}

// TimeWindow ist ein Zeitfenster in lokaler Zeit („22:00“ bis „07:00“).
type TimeWindow struct {
	From string `json:"from"`
	To   string `json:"to"`
}

// ProxyJobsOf liefert die lokalen Einstellungen (ohne Angabe: leer).
func ProxyJobsOf(c *Config) ProxyJobs {
	if c == nil || c.ProxyJobs == nil {
		return ProxyJobs{}
	}
	p := *c.ProxyJobs
	if p.Window != nil {
		w := *p.Window
		p.Window = &w
	}
	return p
}

// LocallyDisabled meldet, ob die Funktion lokal ausgeschaltet ist.
func (p ProxyJobs) LocallyDisabled() bool { return p.Enabled != nil && !*p.Enabled }

// HardwareEncoderAllowed meldet, ob Hardware-Encoder probiert werden dürfen (Standard ja).
func (p ProxyJobs) HardwareEncoderAllowed() bool {
	return p.HardwareEncoder == nil || *p.HardwareEncoder
}
