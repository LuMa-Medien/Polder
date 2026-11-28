package scheduler

import (
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

func at(h, m int) time.Time { return time.Date(2026, 10, 16, h, m, 0, 0, time.Local) }

func ptr(t time.Time) *time.Time { return &t }

func TestNeverBackedUpIsDue(t *testing.T) {
	d := Decide(at(12, 0), api.Settings{}, State{}, true)
	if !d.Due {
		t.Fatalf("%+v", d)
	}
}

func TestIntervalSinceLastSuccess(t *testing.T) {
	st := State{LastSuccessAt: ptr(at(12, 0).Add(-23 * time.Hour))}
	d := Decide(at(12, 0), api.Settings{IntervalHours: 24}, st, true)
	if d.Due || !d.NextAt.Equal(at(13, 0)) {
		t.Fatalf("%+v", d)
	}
	d = Decide(at(13, 0), api.Settings{IntervalHours: 24}, st, true)
	if !d.Due {
		t.Fatalf("%+v", d)
	}
}

func TestBackoffAfterFailures(t *testing.T) {
	for n, want := range map[int]time.Duration{1: 15 * time.Minute, 2: time.Hour, 3: 4 * time.Hour, 7: 4 * time.Hour} {
		st := State{Failures: n, LastAttemptAt: ptr(at(12, 0))}
		d := Decide(at(12, 0).Add(want-time.Minute), api.Settings{}, st, true)
		if d.Due {
			t.Fatalf("%d Fehler: zu früh fällig", n)
		}
		d = Decide(at(12, 0).Add(want), api.Settings{}, st, true)
		if !d.Due {
			t.Fatalf("%d Fehler: nach %v nicht fällig (%+v)", n, want, d)
		}
	}
}

func TestPausedAndOnlyOnAC(t *testing.T) {
	if d := Decide(at(12, 0), api.Settings{Paused: true}, State{}, true); d.Due || d.Reason == "" {
		t.Fatalf("%+v", d)
	}
	d := Decide(at(12, 0), api.Settings{OnlyOnAC: true}, State{}, false)
	if d.Due || d.Reason != "waiting for AC power" {
		t.Fatalf("%+v", d)
	}
	if d := Decide(at(12, 0), api.Settings{OnlyOnAC: false}, State{}, false); !d.Due {
		t.Fatal("ohne onlyOnAC egal")
	}
}

func TestWindow(t *testing.T) {
	s := api.Settings{Window: &api.Window{From: "01:00", To: "06:00"}}
	d := Decide(at(12, 0), s, State{}, true)
	if d.Due || !d.NextAt.Equal(at(25, 0)) {
		t.Fatalf("außerhalb: %+v", d)
	}
	if d := Decide(at(3, 0), s, State{}, true); !d.Due {
		t.Fatalf("innerhalb: %+v", d)
	}
	// über Mitternacht
	w := api.Settings{Window: &api.Window{From: "22:00", To: "02:00"}}
	if d := Decide(at(23, 30), w, State{}, true); !d.Due {
		t.Fatal("23:30 liegt im Fenster")
	}
	if d := Decide(at(1, 59), w, State{}, true); !d.Due {
		t.Fatal("01:59 liegt im Fenster")
	}
	if d := Decide(at(2, 0), w, State{}, true); d.Due || !d.NextAt.Equal(at(22, 0)) {
		t.Fatalf("02:00: %+v", d)
	}
	if _, err := ParseWindow(&api.Window{From: "25:00", To: "01:00"}); err == nil {
		t.Fatal("ungültige Uhrzeit")
	}
}

func TestStore(t *testing.T) {
	s := NewStore(t.TempDir())
	st, err := s.Load()
	if err != nil || st.Failures != 0 {
		t.Fatal(st, err)
	}
	if _, err := s.Update(func(st *State) { st.Failures = 2; st.LastRunStatus = "error" }); err != nil {
		t.Fatal(err)
	}
	st, _ = s.Load()
	if st.Failures != 2 || st.LastRunStatus != "error" {
		t.Fatalf("%+v", st)
	}
}

// Viele Geräte sollen nicht im selben Augenblick starten: fester Versatz je Gerät beim Fensterbeginn und bei
// Wiederholungen nach Fehlern, nicht beim normalen Intervall und nicht beim ersten Backup.
func TestSpread(t *testing.T) {
	a, b := Spread("geraet-a", 15*time.Minute), Spread("geraet-b", 15*time.Minute)
	if a == b || a < 0 || a >= 15*time.Minute || b >= 15*time.Minute || a != Spread("geraet-a", 15*time.Minute) {
		t.Fatalf("%v %v", a, b)
	}
	if Spread("", time.Hour) != 0 || Spread("x", 0) != 0 || Spread("x", time.Millisecond) != 0 {
		t.Fatal("ohne ID bzw. Grenze kein Versatz")
	}
	sp := 10 * time.Minute
	w := api.Settings{Window: &api.Window{From: "01:00", To: "06:00"}}
	if d := DecideSpread(at(12, 0), w, State{}, true, sp); d.Due || !d.NextAt.Equal(at(25, 10)) {
		t.Fatalf("Fensterbeginn: %+v", d)
	}
	// kurzes Fenster: höchstens ein Viertel davon
	short := api.Settings{Window: &api.Window{From: "01:00", To: "01:20"}}
	if d := DecideSpread(at(12, 0), short, State{}, true, sp); !d.NextAt.Equal(at(25, 5)) {
		t.Fatalf("kurzes Fenster: %+v", d)
	}
	st := State{Failures: 1, LastAttemptAt: ptr(at(12, 0))}
	if d := DecideSpread(at(12, 20), api.Settings{}, st, true, sp); d.Due || !d.NextAt.Equal(at(12, 25)) {
		t.Fatalf("Wiederholung: %+v", d)
	}
	if d := DecideSpread(at(12, 0), api.Settings{}, State{}, true, sp); !d.Due {
		t.Fatal("erstes Backup sofort")
	}
	ok := State{LastSuccessAt: ptr(at(12, 0).Add(-24 * time.Hour))}
	if d := DecideSpread(at(12, 0), api.Settings{}, ok, true, sp); !d.Due {
		t.Fatal("Intervall ohne Versatz")
	}
}

func TestAwaitingConfirmationNeverDue(t *testing.T) {
	no, yes := false, true
	// Einrichtung offen: auch ohne je gesichert zu haben nichts fällig (nicht „erstes Backup sofort“), keine Pause
	ac := &api.AgentConfig{BackupConfirmed: &no, Settings: api.Settings{Paused: true}}
	d := DecideConfig(at(12, 0), ac, State{}, true, 0)
	if d.Due || !d.NextAt.IsZero() || d.Reason != AwaitingConfirmation {
		t.Fatalf("%+v", d)
	}
	// bestätigt bzw. älterer Server ohne das Feld: wie bisher sofort
	for _, c := range []*bool{&yes, nil} {
		ac := &api.AgentConfig{BackupConfirmed: c}
		if d := DecideConfig(at(12, 0), ac, State{}, true, 0); !d.Due {
			t.Fatalf("%v: %+v", c, d)
		}
	}
}

func TestBackupModuleOffNeverDue(t *testing.T) {
	// Modul Backups abgeschaltet: nichts fällig, auch nicht „erstes Backup sofort“; die Begründung nennt das Modul
	for _, mods := range [][]string{{}, {"dashboard", "drive"}} {
		ac := &api.AgentConfig{Modules: mods}
		d := DecideConfig(at(12, 0), ac, State{}, true, 0)
		if d.Due || !d.NextAt.IsZero() || d.Reason != ModuleDisabled {
			t.Fatalf("%v: %+v", mods, d)
		}
	}
	// mit Modul oder ohne Angabe (älterer Server): wie bisher
	for _, mods := range [][]string{nil, {"backup"}, {"photos", "backup"}} {
		ac := &api.AgentConfig{Modules: mods}
		if d := DecideConfig(at(12, 0), ac, State{}, true, 0); !d.Due {
			t.Fatalf("%v: %+v", mods, d)
		}
	}
}
