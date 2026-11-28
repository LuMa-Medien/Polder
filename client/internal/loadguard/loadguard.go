// Package loadguard schont den laufenden Betrieb (docs/BETRIEB.md 15.5): Backups laufen auf Servern neben
// Webserver, PHP-FPM und Datenbanken, die weiterhin alle Kundenanfragen zügig beantworten müssen.
//
//   - Last: Ist das System ausgelastet (Load je Kern im 1- und 5-Minuten-Mittel über der Schwelle oder wenig
//     verfügbarer Arbeitsspeicher), wartet ein geplantes Backup bzw. der nächste Schritt eines Laufs.
//   - Speicherplatz: Eine volle Platte legt Datenbank und Dienste lahm – lieber das Backup nicht starten bzw.
//     abbrechen, bevor der restic-Cache oder temporäre Dateien sie füllen.
//   - Priorität: LowerPriority senkt CPU- und I/O-Priorität des Agents; Kindprozesse (restic, Dumps) erben sie.
//
// Nur lesen (/proc, statfs bzw. Systemaufrufe), keine Programme, keine Shell.
package loadguard

import (
	"context"
	"errors"
	"fmt"
	"sync"
	"time"
)

// Standardwerte.
const (
	DefaultMaxLoadPerCPU     = 1.0
	DefaultMinFreeMemPercent = 10.0
	// Mindestens frei: 5 % des Dateisystems, aber mindestens 1 GiB und höchstens 5 GiB – bei kleinen
	// Dateisystemen (z. B. /tmp als tmpfs) höchstens 10 % davon.
	minFreePercent = 5
	minFreeFloor   = 1 << 30
	minFreeCeil    = 5 << 30
	// DefaultPoll: Prüfabstand beim Warten und Überwachen; DefaultMaxWait: so lange wartet ein Lauf insgesamt
	// höchstens auf geringere Last (danach geht es mit niedriger Priorität weiter).
	DefaultPoll    = 30 * time.Second
	DefaultMaxWait = 30 * time.Minute
)

// Limits sind die Schwellen. Nullwerte bedeuten Standard, negative Werte schalten die Prüfung ab.
type Limits struct {
	// MaxLoadPerCPU: ausgelastet, wenn Load (1 und 5 min) > Kerne × Wert (Standard 1,0).
	MaxLoadPerCPU float64
	// MinFreeMemPercent: ausgelastet, wenn weniger Arbeitsspeicher verfügbar ist (Standard 10 %).
	MinFreeMemPercent float64
	// MinFreeDiskMB: so viel muss frei bleiben (0 = 5 % des Dateisystems, 1–5 GiB, höchstens 10 %).
	MinFreeDiskMB int64
}

// Sample ist der aktuelle Zustand des Systems (fehlende Werte: …OK false).
type Sample struct {
	Load1, Load5           float64
	LoadOK                 bool
	CPUs                   int
	MemTotal, MemAvailable uint64
	MemOK                  bool
}

// Disk ist die Belegung eines Dateisystems; Free ist der für normale Benutzer (Datenbank, Dienste)
// verfügbare Platz – ohne die für root reservierten Blöcke.
type Disk struct {
	Total, Free uint64
}

func orDefault(v, def float64) float64 {
	if v == 0 {
		return def
	}
	return v
}

// Busy meldet, ob das System zu ausgelastet für Backup-Arbeit ist, samt Begründung (deutsch).
func (l Limits) Busy(s Sample) (bool, string) {
	if per := orDefault(l.MaxLoadPerCPU, DefaultMaxLoadPerCPU); per > 0 && s.LoadOK && s.CPUs > 0 {
		limit := per * float64(s.CPUs)
		// beide Mittel: kurze Spitzen und abgeklungene Last zählen nicht
		if s.Load1 > limit && s.Load5 > limit {
			return true, fmt.Sprintf("Systemlast hoch (Load %.1f bei %d Kernen)", s.Load1, s.CPUs)
		}
	}
	if pct := orDefault(l.MinFreeMemPercent, DefaultMinFreeMemPercent); pct > 0 && s.MemOK && s.MemTotal > 0 {
		free := float64(s.MemAvailable) / float64(s.MemTotal) * 100
		if free < pct {
			return true, fmt.Sprintf("wenig freier Arbeitsspeicher (%.0f %% verfügbar)", free)
		}
	}
	return false, ""
}

// MinFree liefert, wie viele Bytes eines Dateisystems mit total Bytes frei bleiben müssen (0 = keine Prüfung).
func (l Limits) MinFree(total uint64) uint64 {
	switch {
	case l.MinFreeDiskMB < 0:
		return 0
	case l.MinFreeDiskMB > 0:
		return uint64(l.MinFreeDiskMB) << 20
	}
	return min(max(total*minFreePercent/100, minFreeFloor), minFreeCeil, total/10)
}

// DiskLowError: zu wenig freier Speicherplatz.
type DiskLowError struct {
	Path       string
	Free, Need uint64
}

func (e *DiskLowError) Error() string {
	return fmt.Sprintf("zu wenig freier Speicherplatz unter %s (%s frei, mindestens %s nötig) – Backup nicht gestartet bzw. "+
		"abgebrochen, damit Datenbanken und Dienste nicht an einer vollen Platte scheitern", e.Path, human(e.Free), human(e.Need))
}

// IsDiskLow meldet, ob err (bzw. die Ursache eines abgebrochenen Kontexts) DiskLowError ist.
func IsDiskLow(err error) bool {
	var d *DiskLowError
	return errors.As(err, &d)
}

func human(b uint64) string {
	switch {
	case b >= 1<<30:
		return fmt.Sprintf("%.1f GiB", float64(b)/(1<<30))
	default:
		return fmt.Sprintf("%d MiB", b>>20)
	}
}

// Guard wendet die Grenzen auf einen Backup-Lauf an.
type Guard struct {
	Limits Limits
	// Paths: Dateisysteme, auf die das Backup schreibt (restic-Cache, temporäre Dateien).
	Paths []string
	// Poll: Prüfabstand (Standard 30 s); MaxWait: Warten auf geringere Last je Lauf insgesamt (Standard 30 min,
	// negativ = nicht warten, z. B. bei einem von Hand gestarteten Backup).
	Poll, MaxWait time.Duration

	// Messfunktionen (Tests); nil = dieses System.
	SampleFn func() (Sample, error)
	DiskFn   func(path string) (Disk, error)

	mu     sync.Mutex
	waited time.Duration
}

// New liefert einen Guard für dieses System.
func New(l Limits, paths ...string) *Guard {
	return &Guard{Limits: l, Paths: paths}
}

func (g *Guard) poll() time.Duration {
	if g.Poll > 0 {
		return g.Poll
	}
	return DefaultPoll
}

func (g *Guard) maxWait() time.Duration {
	if g.MaxWait > 0 {
		return g.MaxWait
	}
	return DefaultMaxWait
}

// Busy misst und meldet, ob das System ausgelastet ist. Messfehler zählen als „nicht ausgelastet“.
func (g *Guard) Busy() (bool, string) {
	if g == nil {
		return false, ""
	}
	fn := g.SampleFn
	if fn == nil {
		fn = ReadSample
	}
	s, err := fn()
	if err != nil {
		return false, ""
	}
	return g.Limits.Busy(s)
}

// CheckDisk prüft den freien Platz aller Paths; factor 1 = Mindestwert (vor dem Start), 0,5 = harte Grenze
// während des Laufs. Nicht messbare Dateisysteme werden übergangen.
func (g *Guard) CheckDisk(factor float64) error {
	if g == nil {
		return nil
	}
	fn := g.DiskFn
	if fn == nil {
		fn = ReadDisk
	}
	for _, p := range g.Paths {
		d, err := fn(p)
		if err != nil || d.Total == 0 {
			continue
		}
		need := uint64(float64(g.Limits.MinFree(d.Total)) * factor)
		if need > 0 && d.Free < need {
			return &DiskLowError{Path: p, Free: d.Free, Need: need}
		}
	}
	return nil
}

// Reset beginnt einen neuen Lauf (Wartezeit-Budget zurücksetzen).
func (g *Guard) Reset() {
	if g == nil {
		return
	}
	g.mu.Lock()
	g.waited = 0
	g.mu.Unlock()
}

// Calm wartet, solange das System ausgelastet ist – höchstens bis das Budget des Laufs (MaxWait)
// aufgebraucht ist; danach geht es weiter (Kundendienste haben über Priorität und Gewichte trotzdem Vorrang).
// onWait bekommt die Begründung, sobald gewartet wird. Fehler nur bei Abbruch von ctx.
func (g *Guard) Calm(ctx context.Context, onWait func(reason string)) error {
	if g == nil || g.MaxWait < 0 {
		return nil
	}
	notified := ""
	for {
		if err := ctx.Err(); err != nil {
			return err
		}
		busy, reason := g.Busy()
		g.mu.Lock()
		left := g.maxWait() - g.waited
		g.mu.Unlock()
		if !busy || left <= 0 {
			return nil
		}
		if onWait != nil && reason != notified {
			onWait(reason)
			notified = reason
		}
		step := min(g.poll(), left)
		t := time.NewTimer(step)
		select {
		case <-ctx.Done():
			t.Stop()
			return ctx.Err()
		case <-t.C:
		}
		g.mu.Lock()
		g.waited += step
		g.mu.Unlock()
	}
}

// Watch überwacht den freien Platz bis ctx endet und bricht über cancel mit DiskLowError ab, sobald die harte
// Grenze (die Hälfte des Mindestwerts) unterschritten wird.
func (g *Guard) Watch(ctx context.Context, cancel context.CancelCauseFunc) {
	if g == nil {
		return
	}
	t := time.NewTicker(g.poll())
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			if err := g.CheckDisk(0.5); err != nil {
				cancel(err)
				return
			}
		}
	}
}

// Deferral merkt, seit wann ein fälliges, geplantes Backup wegen Last verschoben wird.
type Deferral struct {
	since time.Time
}

// Hold meldet, ob weiter verschoben wird: solange busy und höchstens maxDefer lang am Stück. Danach läuft
// das Backup trotzdem (sonst bliebe ein dauerhaft ausgelasteter Server ohne Sicherung).
func (d *Deferral) Hold(now time.Time, busy bool, maxDefer time.Duration) bool {
	if !busy {
		d.since = time.Time{}
		return false
	}
	if d.since.IsZero() {
		d.since = now
	}
	if now.Sub(d.since) >= maxDefer {
		d.since = time.Time{}
		return false
	}
	return true
}

// Since liefert den Beginn des Verschiebens (leer = keins).
func (d *Deferral) Since() time.Time { return d.since }
