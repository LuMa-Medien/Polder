// Package scheduler entscheidet, wann ein Backup fällig ist (Konzept 5.6): `intervalHours`
// seit dem letzten Erfolg, Zeitfenster, nur am Netzteil, pausiert, Wiederholung nach
// Fehlern (15 min, 1 h, 4 h, danach alle 4 h). Reine Logik plus Zustandsdatei.
package scheduler

import (
	"encoding/json"
	"errors"
	"fmt"
	"hash/fnv"
	"io/fs"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Backoff liefert die Wartezeit nach n aufeinanderfolgenden Fehlschlägen.
func Backoff(failures int) time.Duration {
	switch {
	case failures <= 0:
		return 0
	case failures == 1:
		return 15 * time.Minute
	case failures == 2:
		return time.Hour
	default:
		return 4 * time.Hour
	}
}

// State ist der dauerhafte Zustand der Backups (state.json im Datenverzeichnis).
type State struct {
	LastSuccessAt  *time.Time `json:"lastSuccessAt,omitempty"`
	LastAttemptAt  *time.Time `json:"lastAttemptAt,omitempty"`
	LastFinishedAt *time.Time `json:"lastFinishedAt,omitempty"`
	LastRunStatus  string     `json:"lastRunStatus,omitempty"` // success | warning | error | cancelled
	LastError      string     `json:"lastError,omitempty"`
	LastSnapshotID string     `json:"lastSnapshotId,omitempty"`
	Failures       int        `json:"failures"`
	// NeedsUnlock: letzter Lauf wurde abgebrochen → vor dem nächsten „restic unlock“.
	NeedsUnlock bool `json:"needsUnlock,omitempty"`
}

// Decision ist das Ergebnis der Prüfung.
type Decision struct {
	Due    bool
	NextAt time.Time // geplanter Zeitpunkt (leer = keiner, z. B. pausiert)
	Reason string    // Begründung, wenn nicht fällig (englisch, für Protokoll und Anzeige ohne Übersetzung)
	// Code ist die maschinenlesbare Begründung (paused | next | power | awaiting | module | load); die
	// Oberflächen übersetzen sie.
	Code string
}

// AwaitingConfirmation ist die Begründung, solange die Backup-Einstellungen im Web nicht bestätigt sind (neuer
// Server): keine geplanten Backups, auch nicht „erstes Backup sofort“.
const AwaitingConfirmation = "waiting for the settings to be confirmed in the web app"

// ModuleDisabled ist die Begründung, solange der Server das Modul Backups abgeschaltet hat: Es werden keine
// Sicherungen geplant (Daten und Einstellungen bleiben unverändert).
const ModuleDisabled = "the \"Backups\" module is not enabled on the server"

// DecideConfig wie DecideSpread für eine geladene Konfiguration: solange die Einstellungen nicht bestätigt sind, ist
// nichts fällig (der Server liefert dann ohnehin paused, das gilt hier aber nicht als „pausiert“).
func DecideConfig(now time.Time, ac *api.AgentConfig, st State, onAC bool, spread time.Duration) Decision {
	if !ac.ModuleEnabled(api.ModBackup) {
		return Decision{Reason: ModuleDisabled, Code: "module"}
	}
	if ac.AwaitingConfirmation() {
		return Decision{Reason: AwaitingConfirmation, Code: "awaiting"}
	}
	return DecideSpread(now, ac.Settings, st, onAC, spread)
}

// Decide prüft, ob jetzt gesichert werden soll.
func Decide(now time.Time, s api.Settings, st State, onAC bool) Decision {
	return DecideSpread(now, s, st, onAC, 0)
}

// Spread liefert einen festen Versatz je Gerät (0 ≤ Versatz < limit, volle Sekunden) aus seiner ID.
func Spread(id string, limit time.Duration) time.Duration {
	secs := uint64(limit / time.Second)
	if id == "" || secs == 0 {
		return 0
	}
	h := fnv.New64a()
	_, _ = h.Write([]byte(id))
	return time.Duration(h.Sum64()%secs) * time.Second
}

// DecideSpread wie Decide; spread (siehe Spread) verschiebt Wiederholungen nach Fehlern und den Beginn eines
// Zeitfensters, damit nicht alle Geräte im selben Augenblick starten (z. B. alle um 01:00 oder alle 15 min
// nach einem Ausfall des Polder-Servers) – höchstens um ein Viertel des Fensters.
func DecideSpread(now time.Time, s api.Settings, st State, onAC bool, spread time.Duration) Decision {
	s = s.Normalized()
	if s.Paused {
		return Decision{Reason: "backups are paused", Code: "paused"}
	}
	var next time.Time // zero = sofort
	if st.LastSuccessAt != nil {
		next = st.LastSuccessAt.Add(time.Duration(s.IntervalHours) * time.Hour)
	}
	if st.Failures > 0 && st.LastAttemptAt != nil {
		retry := st.LastAttemptAt.Add(Backoff(st.Failures) + spread)
		if retry.After(next) {
			next = retry
		}
	}
	if next.IsZero() || next.Before(now) {
		next = now
	}
	w, err := ParseWindow(s.Window)
	if err == nil && w != nil && !w.Contains(next) {
		next = w.NextStart(next).Add(min(spread, w.Length()/4))
	}
	d := Decision{NextAt: next}
	if next.After(now) {
		d.Reason, d.Code = "next backup "+next.Local().Format("2006-01-02 15:04"), "next"
		return d
	}
	if s.OnlyOnAC && !onAC {
		d.Reason, d.Code = "waiting for AC power", "power"
		return d
	}
	d.Due = true
	return d
}

// Window ist ein Zeitfenster in lokaler Zeit; To < From bedeutet über Mitternacht.
type Window struct {
	From, To int // Minuten seit Mitternacht
}

// ParseWindow liest {"from":"01:00","to":"06:00"}; nil/leer → kein Fenster.
func ParseWindow(w *api.Window) (*Window, error) {
	if w == nil || (w.From == "" && w.To == "") {
		return nil, nil
	}
	from, err := parseHM(w.From)
	if err != nil {
		return nil, err
	}
	to, err := parseHM(w.To)
	if err != nil {
		return nil, err
	}
	if from == to {
		return nil, nil // ganzer Tag
	}
	return &Window{From: from, To: to}, nil
}

func parseHM(s string) (int, error) {
	h, m, ok := strings.Cut(strings.TrimSpace(s), ":")
	if !ok {
		return 0, fmt.Errorf("invalid time of day %q", s)
	}
	hh, err1 := strconv.Atoi(h)
	mm, err2 := strconv.Atoi(m)
	if err1 != nil || err2 != nil || hh < 0 || hh > 24 || mm < 0 || mm > 59 || (hh == 24 && mm != 0) {
		return 0, fmt.Errorf("invalid time of day %q", s)
	}
	return hh*60 + mm, nil
}

func minuteOfDay(t time.Time) int {
	t = t.Local()
	return t.Hour()*60 + t.Minute()
}

// Contains meldet, ob t im Fenster liegt.
func (w *Window) Contains(t time.Time) bool {
	m := minuteOfDay(t)
	if w.From < w.To {
		return m >= w.From && m < w.To
	}
	return m >= w.From || m < w.To
}

// Length liefert die Dauer des Fensters.
func (w *Window) Length() time.Duration {
	d := w.To - w.From
	if d <= 0 {
		d += 24 * 60
	}
	return time.Duration(d) * time.Minute
}

// NextStart liefert den nächsten Fensterbeginn ab t (t selbst, wenn t im Fenster liegt).
func (w *Window) NextStart(t time.Time) time.Time {
	if w.Contains(t) {
		return t
	}
	lt := t.Local()
	day := time.Date(lt.Year(), lt.Month(), lt.Day(), 0, 0, 0, 0, time.Local)
	start := day.Add(time.Duration(w.From) * time.Minute)
	if !start.After(lt) {
		start = time.Date(lt.Year(), lt.Month(), lt.Day()+1, 0, 0, 0, 0, time.Local).Add(time.Duration(w.From) * time.Minute)
	}
	return start
}

// Store speichert den Zustand in einer JSON-Datei.
type Store struct {
	Path string
	mu   sync.Mutex
}

// NewStore für dataDir/state.json.
func NewStore(dataDir string) *Store { return &Store{Path: filepath.Join(dataDir, "state.json")} }

// Load liest den Zustand (leer, wenn es noch keinen gibt).
func (s *Store) Load() (State, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.load()
}

func (s *Store) load() (State, error) {
	var st State
	b, err := os.ReadFile(s.Path)
	if errors.Is(err, fs.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return st, err
	}
	if err := json.Unmarshal(b, &st); err != nil {
		return State{}, nil // kaputte Datei: neu anfangen statt hängen bleiben
	}
	return st, nil
}

// Save schreibt den Zustand atomar.
func (s *Store) Save(st State) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.save(st)
}

func (s *Store) save(st State) error {
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(s.Path), 0o700); err != nil {
		return err
	}
	tmp := s.Path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, s.Path)
}

// Update lädt, ändert und speichert.
func (s *Store) Update(fn func(*State)) (State, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	st, err := s.load()
	if err != nil {
		return st, err
	}
	fn(&st)
	return st, s.save(st)
}
