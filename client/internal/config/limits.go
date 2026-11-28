package config

import "time"

// Standardwerte der Schonung (docs/BETRIEB.md 15.5).
const (
	// DefaultServerUploadKBps: Upload-Grenze eines Servers, solange im Web „unbegrenzt“ eingestellt ist
	// (20 MiB/s ≈ 170 Mbit/s – die Netzanbindung bleibt für Kundenverkehr frei).
	DefaultServerUploadKBps = 20480
	// DefaultMaxDefer: so lange wird ein geplantes Backup höchstens wegen hoher Last verschoben.
	DefaultMaxDefer = 4 * time.Hour
)

// Limits schonen den laufenden Betrieb (Webserver, Datenbanken, Kundenanfragen). Sie stehen nur in
// config.json – der Polder-Server kann sie nicht ändern. Nullwerte bedeuten Standard, negative Werte
// „aus“ bzw. „unbegrenzt“.
type Limits struct {
	// ResticCPUs: höchstens so viele Kerne für restic (GOMAXPROCS); Standard: die Hälfte (mindestens 1).
	ResticCPUs int `json:"resticCpus,omitempty"`
	// ServerUploadKBps: Upload-Grenze eines Servers, solange im Web „unbegrenzt“ (0) gilt; Standard 20480.
	// Ein im Web eingetragenes Limit gilt immer.
	ServerUploadKBps int `json:"serverUploadKBps,omitempty"`
	// MaxLoadPerCPU: geplante Backups warten, solange die Load (1 und 5 min) über Kerne × Wert liegt (1,0).
	MaxLoadPerCPU float64 `json:"maxLoadPerCpu,omitempty"`
	// MinFreeMemPercent: … oder weniger Arbeitsspeicher verfügbar ist (10 %).
	MinFreeMemPercent float64 `json:"minFreeMemPercent,omitempty"`
	// MinFreeDiskMB: so viel muss auf dem Datenträger des Agents frei bleiben (Standard 5 %, 1–5 GiB, höchstens 10 %).
	MinFreeDiskMB int64 `json:"minFreeDiskMB,omitempty"`
	// MaxDeferHours: höchstens so lange verschieben, dann trotzdem sichern (4).
	MaxDeferHours int `json:"maxDeferHours,omitempty"`
}

// LimitsOf liefert die Grenzen einer Konfiguration (ohne Angabe: Standard).
func LimitsOf(c *Config) Limits {
	if c == nil || c.Limits == nil {
		return Limits{}
	}
	return *c.Limits
}

// ResticProcs liefert GOMAXPROCS für restic bei cpus Kernen (0 = nicht begrenzen).
func (l Limits) ResticProcs(cpus int) int {
	switch {
	case l.ResticCPUs < 0:
		return 0
	case l.ResticCPUs > 0:
		return l.ResticCPUs
	}
	return max(1, cpus/2)
}

// UploadKBps liefert die wirksame Upload-Grenze (0 = unbegrenzt): das Limit aus dem Web, sonst auf
// Servern die lokale Grenze.
func (l Limits) UploadKBps(web int, server bool) int {
	switch {
	case web > 0:
		return web
	case !server || l.ServerUploadKBps < 0:
		return 0
	case l.ServerUploadKBps > 0:
		return l.ServerUploadKBps
	}
	return DefaultServerUploadKBps
}

// MaxDefer liefert die längste Verschiebung eines geplanten Backups wegen Last (0 = nie verschieben).
func (l Limits) MaxDefer() time.Duration {
	switch {
	case l.MaxDeferHours < 0:
		return 0
	case l.MaxDeferHours > 0:
		return time.Duration(l.MaxDeferHours) * time.Hour
	}
	return DefaultMaxDefer
}
