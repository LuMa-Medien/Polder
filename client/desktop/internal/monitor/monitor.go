// Package monitor fragt den Dienst regelmäßig nach seinem Zustand und leitet daraus die Anzeige
// im Infobereich ab (Symbol, Tooltip). Es kennt keine GUI und ist deshalb ohne Wails testbar.
package monitor

import (
	"context"
	"encoding/json"
	"errors"
	"math"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/desktop/internal/agentapi"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

// Stufen der Statusanzeige (entsprechen den Symbolen assets/tray/<stufe>.ico).
const (
	LevelOK      = "ok"      // alles in Ordnung
	LevelBusy    = "busy"    // Sicherung, Abgleich oder Wiederherstellung läuft
	LevelWarn    = "warn"    // Handlungsbedarf (nicht gekoppelt, Passwort fehlt, Warnungen)
	LevelError   = "error"   // Fehler (Dienst läuft nicht, Sicherung fehlgeschlagen)
	LevelOffline = "offline" // Polder-Server nicht erreichbar
)

// Summary ist die Kurzfassung des Zustands für Symbol und Tooltip.
type Summary struct {
	Level   string `json:"level"`
	Title   string `json:"title"`  // eine Zeile, z. B. „Sicherung läuft – 42 %“
	Detail  string `json:"detail"` // optionale zweite Zeile
	Running bool   `json:"running"`
	Paired  bool   `json:"paired"`
}

// Tooltip ist der Text am Symbol (Windows begrenzt ihn auf 127 Zeichen).
func (s Summary) Tooltip() string {
	t := "Polder – " + s.Title
	if s.Detail != "" {
		t += "\n" + s.Detail
	}
	r := []rune(t)
	if len(r) > 120 {
		t = string(r[:119]) + "…"
	}
	return t
}

// Summarize leitet die Anzeige aus Status bzw. Fehler ab. now dient nur den relativen Zeitangaben.
func Summarize(st *agentapi.Status, err error, now time.Time) Summary {
	if err != nil {
		var ue *agentapi.UnavailableError
		if errors.As(err, &ue) {
			return Summary{Level: LevelError, Title: i18n.T("mon.unavailable"), Detail: ue.Error()}
		}
		return Summary{Level: LevelError, Title: i18n.T("mon.unavailable"), Detail: err.Error()}
	}
	if st == nil {
		return Summary{Level: LevelError, Title: i18n.T("mon.noState")}
	}
	base := Summary{Paired: st.Paired}
	switch {
	case !st.Paired && st.Revoked:
		base.Level, base.Title, base.Detail = LevelWarn, i18n.T("mon.revoked"), i18n.T("mon.revoked.detail")
		return base
	case !st.Paired:
		base.Level, base.Title, base.Detail = LevelWarn, i18n.T("mon.unpaired"), i18n.T("mon.unpaired.detail")
		return base
	}
	switch st.State {
	case "backing_up":
		base.Level, base.Running = LevelBusy, true
		base.Title = i18n.T("mon.backingUp")
		if p := st.Backup.Progress; p != nil {
			base.Title = i18n.T("mon.backingUpPct", "n", clampPercent(p.Percent))
			if p.ETASeconds > 0 {
				base.Detail = i18n.T("mon.eta", "time", Duration(p.ETASeconds))
			}
		}
		return base
	case "restoring":
		base.Level, base.Running = LevelBusy, true
		base.Title = i18n.T("mon.restoring")
		for _, r := range st.Restores {
			if r.State == "running" && r.Progress != nil {
				base.Title = i18n.T("mon.restoringPct", "n", clampPercent(r.Progress.Percent))
			}
		}
		return base
	case "syncing":
		base.Level, base.Running = LevelBusy, true
		base.Title = i18n.T("mon.syncing")
		return base
	case "error":
		base.Level = LevelError
		base.Title = i18n.T("mon.error")
		base.Detail = firstNonEmpty(statusMessage(st), st.Error)
		return base
	}
	switch {
	case !st.Online:
		base.Level, base.Title = LevelOffline, i18n.T("mon.offline")
		base.Detail = firstNonEmpty(st.Error, statusMessage(st))
		return base
	case st.Restic.Error != "":
		base.Level, base.Title, base.Detail = LevelWarn, i18n.T("mon.resticMissing"), st.Restic.Error
		return base
	case st.Backup.PasswordMissing:
		base.Level, base.Title, base.Detail = LevelWarn, i18n.T("mon.noPassword"), i18n.T("mon.noPassword.detail")
		return base
	case st.Backup.LastRunStatus == "error":
		base.Level, base.Title = LevelError, i18n.T("mon.lastFailed")
		base.Detail = statusMessage(st)
		return base
	}
	for _, sp := range st.Sync {
		if sp.State == "error" {
			base.Level, base.Title, base.Detail = LevelWarn, i18n.T("mon.syncBroken"), sp.LastError
			return base
		}
	}
	base.Level = LevelOK
	switch {
	case st.Backup.Paused:
		base.Level, base.Title = LevelWarn, i18n.T("mon.paused")
	case st.Backup.LastRunStatus == "warning":
		base.Level, base.Title = LevelWarn, i18n.T("mon.lastWarn")
		base.Detail = lastBackupText(st, now)
	case st.Backup.LastSuccessAt != nil:
		base.Title = i18n.T("mon.allBacked")
		base.Detail = lastBackupText(st, now)
	default:
		base.Title = i18n.T("mon.ready")
		base.Detail = i18n.T("mon.noBackupYet")
	}
	return base
}

func lastBackupText(st *agentapi.Status, now time.Time) string {
	if st.Backup.LastSuccessAt == nil {
		return ""
	}
	return i18n.T("mon.lastBackup", "when", Relative(*st.Backup.LastSuccessAt, now))
}

func clampPercent(p float64) int {
	if math.IsNaN(p) || p < 0 {
		return 0
	}
	if p > 100 {
		return 100
	}
	return int(math.Floor(p))
}

// statusMessage liefert die Meldung des Dienstes in der Sprache der Oberfläche (Code + Parameter), sonst den Text.
func statusMessage(st *agentapi.Status) string {
	if m := st.MessageCode; m != nil && m.Code != "" {
		switch m.Code {
		case "passwordMissing", "awaitingConfirmation", "syncError":
			args := []any{}
			for k, v := range m.Args {
				args = append(args, k, v)
			}
			return i18n.T("mon.statusMsg."+m.Code, args...)
		case "resticError", "backupError":
			if t := m.Args["text"]; t != "" {
				return t
			}
		}
	}
	return st.Message
}

func firstNonEmpty(ss ...string) string {
	for _, s := range ss {
		if s != "" {
			return s
		}
	}
	return ""
}

// Duration formatiert Sekunden: „45 s“, „12 min“, „2 h 5 min“ (deutsch: „12 Min.“, „2 Std. 5 Min.“).
func Duration(seconds float64) string {
	if math.IsNaN(seconds) || seconds < 0 {
		return "–"
	}
	s := int(math.Round(seconds))
	switch {
	case s < 60:
		return i18n.T("mon.sec", "n", s)
	case s < 3600:
		return i18n.T("mon.min", "n", (s+30)/60)
	default:
		h, m := s/3600, (s%3600)/60
		if m == 0 {
			return i18n.T("mon.hr", "n", h)
		}
		return i18n.T("mon.hrMin", "h", h, "m", m)
	}
}

// Relative formatiert einen vergangenen Zeitpunkt: „gerade eben“, „vor 5 Min.“, „vor 3 Std.“, „vor 2 Tagen“.
func Relative(t, now time.Time) string {
	d := now.Sub(t)
	switch {
	case d < 45*time.Second:
		return i18n.T("mon.justNow")
	case d < time.Hour:
		return i18n.T("mon.minAgo", "n", int(math.Round(d.Minutes())))
	case d < 24*time.Hour:
		return i18n.T("mon.hrAgo", "n", int(math.Round(d.Hours())))
	default:
		days := int(math.Round(d.Hours() / 24))
		return i18n.Tn("mon.dayAgo", days)
	}
}

// Update ist ein Messwert des Pollers.
type Update struct {
	Summary Summary
	Status  *agentapi.Status
	Raw     json.RawMessage // unveränderte Antwort von /v1/status (nil bei Fehler)
	Err     error
	At      time.Time
}

// Fetcher holt den Zustand (agentapi.Client.FetchStatus).
type Fetcher func(ctx context.Context) (*agentapi.Status, json.RawMessage, error)

// Poller fragt den Zustand ab: alle 2 s, solange etwas läuft, sonst alle 10 s
// (docs/AGENT-LOCAL-API.md „Empfohlene Abfrage“); bei Fehlern alle 5 s.
type Poller struct {
	Fetch    Fetcher
	OnUpdate func(Update)
	Now      func() time.Time

	Busy, Idle, Failed time.Duration // Abstände; 0 = Standard

	mu    sync.Mutex
	last  Update
	have  bool
	kick  chan struct{}
	ready sync.Once
}

func (p *Poller) init() {
	p.ready.Do(func() {
		p.kick = make(chan struct{}, 1)
		if p.Now == nil {
			p.Now = time.Now
		}
		if p.Busy == 0 {
			p.Busy = 2 * time.Second
		}
		if p.Idle == 0 {
			p.Idle = 10 * time.Second
		}
		if p.Failed == 0 {
			p.Failed = 5 * time.Second
		}
	})
}

// Kick löst sofort eine neue Abfrage aus (z. B. nach „Jetzt sichern“).
func (p *Poller) Kick() {
	p.init()
	select {
	case p.kick <- struct{}{}:
	default:
	}
}

// Last liefert den letzten Messwert (ok=false vor der ersten Abfrage).
func (p *Poller) Last() (Update, bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.last, p.have
}

// Poll fragt einmal ab, speichert und meldet das Ergebnis.
func (p *Poller) Poll(ctx context.Context) Update {
	p.init()
	st, raw, err := p.Fetch(ctx)
	now := p.Now()
	u := Update{Summary: Summarize(st, err, now), Status: st, Raw: raw, Err: err, At: now}
	p.mu.Lock()
	p.last, p.have = u, true
	p.mu.Unlock()
	if p.OnUpdate != nil {
		p.OnUpdate(u)
	}
	return u
}

// Run fragt ab, bis ctx endet.
func (p *Poller) Run(ctx context.Context) {
	p.init()
	for {
		if ctx.Err() != nil {
			return
		}
		u := p.Poll(ctx)
		wait := p.Idle
		switch {
		case u.Err != nil:
			wait = p.Failed
		case u.Summary.Running:
			wait = p.Busy
		}
		t := time.NewTimer(wait)
		select {
		case <-ctx.Done():
			t.Stop()
			return
		case <-p.kick:
			t.Stop()
		case <-t.C:
		}
	}
}
