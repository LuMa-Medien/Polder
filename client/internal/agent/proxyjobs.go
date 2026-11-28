package agent

import (
	"errors"
	"path/filepath"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/proxyjobs"
)

// newProxyRunner baut die Erzeugung der 360°-Abspielversionen (docs/API.md „Vom PC erzeugte Abspielversionen“):
// Arbeitsdateien im Cache-Verzeichnis des Agents, ffmpeg (Windows: geprüfter Download) unter <Daten>/tools.
func (a *Agent) newProxyRunner() *proxyjobs.Runner {
	r := &proxyjobs.Runner{
		API: func() *api.Client {
			if !a.Paired() {
				return nil
			}
			return a.Client()
		},
		Settings: a.proxySettings,
		Dir:      filepath.Join(a.Dirs.Data, "proxy-cache"),
		Log:      a.Log,
		OnAC: func() bool {
			if a.OnAC == nil {
				return true
			}
			return a.OnAC()
		},
		Guard:   func() *loadguard.Guard { return a.guard(a.limits()) },
		Blocked: a.proxyBlocked,
		Up:      a.up,
		Down:    a.down,
	}
	if b, ok := proxyjobs.DefaultBuild(); ok {
		r.Fetcher = &proxyjobs.Fetcher{Build: b, Dir: filepath.Join(a.Dirs.Data, "tools"), Limiter: a.down}
	}
	return r
}

// proxySettings: lokal festgelegte Geräteart, lokale Einstellungen (config.json) und settings.proxyJobs des Servers.
func (a *Agent) proxySettings() (proxyjobs.Effective, config.ProxyJobs) {
	kind := a.DeviceKind()
	a.mu.Lock()
	local := config.ProxyJobsOf(a.cfg)
	var server *api.ProxyJobSettings
	if a.agentCfg != nil && a.agentCfg.Settings.ProxyJobs != nil {
		s := *a.agentCfg.Settings.ProxyJobs
		server = &s
	}
	a.mu.Unlock()
	return proxyjobs.Combine(kind, local, server), local
}

// proxyBlocked: Während eines Backups oder einer Wiederherstellung beginnt kein neuer Auftrag.
func (a *Agent) proxyBlocked() string {
	if !a.ModuleEnabled(api.ModPhotos) && !a.ModuleEnabled(api.ModDrive) {
		return "The Photos and Drive modules are not enabled on the server"
	}
	a.mu.Lock()
	running := a.backupRunning
	a.mu.Unlock()
	if running {
		return "Backup running - continues afterwards"
	}
	if r, _ := a.restores.Running(); r {
		return "Restore running - continues afterwards"
	}
	return ""
}

// ProxyJobs liefert den Zustand der Erzeugung der 360°-Abspielversionen.
func (a *Agent) ProxyJobs() proxyjobs.Status { return a.proxy.Status() }

// ProxyJobsView ist die Sicht der Desktop-App: lokale Einstellungen, Einstellung im Web, wirksamer Zustand.
type ProxyJobsView struct {
	Available bool                  `json:"available"` // nur PCs (Geräteart desktop)
	Local     config.ProxyJobs      `json:"local"`
	Server    *api.ProxyJobSettings `json:"server"`
	Status    proxyjobs.Status      `json:"status"`
}

// ProxyJobsView liefert die Sicht für die lokale Schnittstelle.
func (a *Agent) ProxyJobsView() ProxyJobsView {
	eff, local := a.proxySettings()
	st := a.proxy.Status()
	st.Settings = eff
	v := ProxyJobsView{Available: a.DeviceKind() == config.KindDesktop, Local: local, Status: st}
	if ac := a.AgentConfig(); ac != nil && ac.Settings.ProxyJobs != nil {
		s := *ac.Settings.ProxyJobs
		v.Server = &s
	}
	return v
}

// ErrNotDesktop: Die Funktion gibt es nur auf PCs.
var ErrNotDesktop = errors.New("360° playback versions are only created on PCs (device type \"desktop\")")

// UpdateProxyJobs ändert die lokalen Einstellungen (config.json) und wirkt sofort: Ausschalten bricht einen
// laufenden Auftrag ab und gibt ihn frei.
func (a *Agent) UpdateProxyJobs(fn func(p *config.ProxyJobs) error) (ProxyJobsView, error) {
	if a.DeviceKind() != config.KindDesktop {
		return ProxyJobsView{}, ErrNotDesktop
	}
	c, err := a.Store.Update(func(c *config.Config) error {
		p := config.ProxyJobsOf(c)
		if err := fn(&p); err != nil {
			return err
		}
		if p == (config.ProxyJobs{}) {
			c.ProxyJobs = nil
		} else {
			c.ProxyJobs = &p
		}
		return nil
	})
	if err != nil {
		return ProxyJobsView{}, err
	}
	a.mu.Lock()
	if a.cfg != nil {
		a.cfg.ProxyJobs = c.ProxyJobs
	}
	a.mu.Unlock()
	a.Log.Info("360°-Abspielversionen: lokale Einstellungen geändert")
	a.proxy.Wake()
	return a.ProxyJobsView(), nil
}
