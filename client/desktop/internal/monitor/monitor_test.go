package monitor

import (
	"context"
	"encoding/json"
	"errors"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/desktop/internal/agentapi"
)

var now = time.Date(2026, 10, 16, 12, 0, 0, 0, time.UTC)

func status(mod func(*agentapi.Status)) *agentapi.Status {
	s := &agentapi.Status{Paired: true, Online: true, State: "idle"}
	mod(s)
	return s
}

func TestSummarize(t *testing.T) {
	ago := func(d time.Duration) *time.Time { v := now.Add(-d); return &v }
	cases := []struct {
		name          string
		st            *agentapi.Status
		err           error
		level, title  string
		detailContain string
	}{
		{"Dienst aus", nil, &agentapi.UnavailableError{Kind: agentapi.KindUnreachable}, LevelError, "Dienst nicht erreichbar", "läuft nicht"},
		{"anderer Fehler", nil, errors.New("kaputt"), LevelError, "Dienst nicht erreichbar", "kaputt"},
		{"nicht gekoppelt", &agentapi.Status{}, nil, LevelWarn, "Nicht gekoppelt", "koppeln"},
		{"entfernt", &agentapi.Status{Revoked: true}, nil, LevelWarn, "Gerät wurde entfernt", "neu koppeln"},
		{"Backup läuft ohne Fortschritt", status(func(s *agentapi.Status) { s.State = "backing_up" }), nil, LevelBusy, "Sicherung läuft", ""},
		{"Backup mit Fortschritt", status(func(s *agentapi.Status) {
			s.State = "backing_up"
			s.Backup.Progress = &agentapi.Progress{Percent: 42.9, ETASeconds: 125}
		}), nil, LevelBusy, "Sicherung läuft – 42 %", "noch ca. 2 Min."},
		{"Prozent begrenzt", status(func(s *agentapi.Status) {
			s.State = "backing_up"
			s.Backup.Progress = &agentapi.Progress{Percent: 180}
		}), nil, LevelBusy, "Sicherung läuft – 100 %", ""},
		{"Wiederherstellung", status(func(s *agentapi.Status) {
			s.State = "restoring"
			r := agentapi.RestoreStatus{State: "running"}
			r.Progress = &struct {
				Percent float64 `json:"percent"`
			}{Percent: 7}
			s.Restores = append(s.Restores, r)
		}), nil, LevelBusy, "Wiederherstellung läuft – 7 %", ""},
		{"Sync", status(func(s *agentapi.Status) { s.State = "syncing" }), nil, LevelBusy, "Synchronisierung läuft", ""},
		{"Fehlerzustand", status(func(s *agentapi.Status) { s.State = "error"; s.Message = "Repository gesperrt" }), nil, LevelError, "Fehler", "Repository gesperrt"},
		{"Server offline", status(func(s *agentapi.Status) { s.Online = false; s.Error = "keine Verbindung" }), nil, LevelOffline, "Server nicht erreichbar", "keine Verbindung"},
		{"restic fehlt", status(func(s *agentapi.Status) { s.Restic.Error = "restic nicht gefunden" }), nil, LevelWarn, "restic fehlt oder ist zu alt", "nicht gefunden"},
		{"Passwort fehlt", status(func(s *agentapi.Status) { s.Backup.PasswordMissing = true }), nil, LevelWarn, "Kein Backup-Passwort festgelegt", "Web"},
		{"letzte Sicherung fehlgeschlagen", status(func(s *agentapi.Status) { s.Backup.LastRunStatus = "error" }), nil, LevelError, "Letzte Sicherung fehlgeschlagen", ""},
		{"Sync-Fehler", status(func(s *agentapi.Status) {
			s.Sync = []agentapi.SyncStatus{{ID: "a", State: "error", LastError: "Lokaler Ordner fehlt"}}
		}), nil, LevelWarn, "Synchronisierung gestört", "Lokaler Ordner fehlt"},
		{"pausiert", status(func(s *agentapi.Status) { s.Backup.Paused = true }), nil, LevelWarn, "Sicherung pausiert", ""},
		{"Warnungen", status(func(s *agentapi.Status) { s.Backup.LastRunStatus = "warning"; s.Backup.LastSuccessAt = ago(time.Hour) }), nil, LevelWarn, "Letzte Sicherung mit Warnungen", "vor 1 Std."},
		{"alles gut", status(func(s *agentapi.Status) { s.Backup.LastSuccessAt = ago(3 * 24 * time.Hour) }), nil, LevelOK, "Alles gesichert", "vor 3 Tagen"},
		{"noch nie", status(func(s *agentapi.Status) {}), nil, LevelOK, "Bereit", "Noch keine Sicherung"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			got := Summarize(c.st, c.err, now)
			if got.Level != c.level || got.Title != c.title || !strings.Contains(got.Detail, c.detailContain) {
				t.Fatalf("got %+v", got)
			}
		})
	}
}

func TestRunning(t *testing.T) {
	if !Summarize(status(func(s *agentapi.Status) { s.State = "syncing" }), nil, now).Running {
		t.Error("syncing muss Running sein")
	}
	if Summarize(status(func(s *agentapi.Status) {}), nil, now).Running {
		t.Error("idle darf nicht Running sein")
	}
}

func TestTooltipLimit(t *testing.T) {
	s := Summary{Title: strings.Repeat("ä", 200)}
	if n := len([]rune(s.Tooltip())); n > 120 {
		t.Errorf("Tooltip zu lang: %d", n)
	}
	if got := (Summary{Title: "Bereit", Detail: "Noch keine Sicherung"}).Tooltip(); got != "Polder – Bereit\nNoch keine Sicherung" {
		t.Errorf("Tooltip: %q", got)
	}
}

func TestDurationAndRelative(t *testing.T) {
	for in, want := range map[float64]string{0: "0 s", 44.6: "45 s", 60: "1 Min.", 125: "2 Min.", 3600: "1 Std.", 7500: "2 Std. 5 Min.", -1: "–"} {
		if got := Duration(in); got != want {
			t.Errorf("Duration(%v)=%q, erwartet %q", in, got, want)
		}
	}
	for d, want := range map[time.Duration]string{
		10 * time.Second: "gerade eben", 5 * time.Minute: "vor 5 Min.", 3 * time.Hour: "vor 3 Std.",
		24 * time.Hour: "vor 1 Tag", 49 * time.Hour: "vor 2 Tagen",
	} {
		if got := Relative(now.Add(-d), now); got != want {
			t.Errorf("Relative(%v)=%q, erwartet %q", d, got, want)
		}
	}
}

func TestPollerRunAndKick(t *testing.T) {
	var calls atomic.Int32
	updates := make(chan Update, 20)
	p := &Poller{
		Fetch: func(ctx context.Context) (*agentapi.Status, json.RawMessage, error) {
			n := calls.Add(1)
			if n == 2 {
				return nil, nil, &agentapi.UnavailableError{Kind: agentapi.KindUnreachable}
			}
			return &agentapi.Status{Paired: true, Online: true, State: "idle"}, json.RawMessage(`{}`), nil
		},
		OnUpdate: func(u Update) { updates <- u },
		Idle:     time.Hour, Busy: time.Hour, Failed: 20 * time.Millisecond, // nur Kick/Fehlerabstand treiben den Lauf
	}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { p.Run(ctx); close(done) }()

	wait := func() Update {
		select {
		case u := <-updates:
			return u
		case <-time.After(3 * time.Second):
			t.Fatal("keine Aktualisierung")
			return Update{}
		}
	}
	u := wait() // erster Aufruf
	if u.Err != nil || u.Summary.Level != LevelOK {
		t.Fatalf("1: %+v", u)
	}
	p.Kick()
	u = wait() // zweiter Aufruf → Fehler
	if u.Err == nil || u.Summary.Level != LevelError {
		t.Fatalf("2: %+v", u)
	}
	u = wait() // nach Fehlerabstand erneut
	if u.Err != nil {
		t.Fatalf("3: %+v", u)
	}
	if last, ok := p.Last(); !ok || last.Err != nil {
		t.Fatalf("Last: %+v %v", last, ok)
	}
	cancel()
	select {
	case <-done:
	case <-time.After(3 * time.Second):
		t.Fatal("Run endet nicht")
	}
}
