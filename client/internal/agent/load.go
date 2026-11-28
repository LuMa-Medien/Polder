package agent

import (
	"os"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

// spreadMax: geplante Backups starten je Gerät um bis zu so viel versetzt (Fensterbeginn, Wiederholungen).
const spreadMax = 15 * time.Minute

// limits liefert die lokalen Grenzen aus config.json (docs/BETRIEB.md 15.5).
func (a *Agent) limits() config.Limits {
	a.mu.Lock()
	defer a.mu.Unlock()
	return config.LimitsOf(a.cfg)
}

// guard baut den Lastschutz: Last, Arbeitsspeicher und freier Platz dort, wohin das Backup schreibt
// (restic-Cache im Datenverzeichnis, temporäre Dateien von restic).
func (a *Agent) guard(l config.Limits) *loadguard.Guard {
	if a.LoadGuard != nil {
		return a.LoadGuard(l)
	}
	return loadguard.New(loadguard.Limits{MaxLoadPerCPU: l.MaxLoadPerCPU, MinFreeMemPercent: l.MinFreeMemPercent,
		MinFreeDiskMB: l.MinFreeDiskMB}, a.Dirs.Data, os.TempDir())
}

// runGuard: Lastschutz eines Laufs. Von Hand gestartet (Web „Jetzt sichern“, polder-agent backup) wartet er
// nicht auf geringere Last – Speicherplatz wird immer geprüft.
func (a *Agent) runGuard(manual bool) *loadguard.Guard {
	g := a.guard(a.limits())
	if g != nil && manual {
		g.MaxWait = -1
	}
	return g
}

// deferForLoad: Ein fälliges, geplantes Backup wartet, solange das System ausgelastet ist – höchstens
// MaxDefer am Stück, danach läuft es trotzdem (mit niedriger Priorität). Liefert die Begründung.
func (a *Agent) deferForLoad(now time.Time) (string, bool) {
	l := a.limits()
	maxDefer := l.MaxDefer()
	busy, reason := false, ""
	if maxDefer > 0 {
		busy, reason = a.guard(l).Busy()
	}
	a.mu.Lock()
	was := !a.deferral.Since().IsZero()
	hold := a.deferral.Hold(now, busy, maxDefer)
	a.mu.Unlock()
	switch {
	case hold && !was:
		a.Log.Info("scheduled backup postponed - system busy", "reason", reason)
	case !hold && was && busy:
		a.Log.Warn("backup starts despite high load (maximum postponement reached)", "reason", reason)
	}
	if !hold {
		return "", false
	}
	return "system busy - backup postponed (" + reason + ")", true
}
