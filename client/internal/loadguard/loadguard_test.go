package loadguard

import (
	"context"
	"errors"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

func TestBusyLoad(t *testing.T) {
	var l Limits
	cases := []struct {
		s    Sample
		busy bool
	}{
		{Sample{Load1: 1.5, Load5: 1.8, LoadOK: true, CPUs: 2}, false},
		{Sample{Load1: 2.5, Load5: 2.2, LoadOK: true, CPUs: 2}, true},
		// kurze Spitze bzw. abklingende Last: nur eines der Mittel hoch
		{Sample{Load1: 5, Load5: 1, LoadOK: true, CPUs: 2}, false},
		{Sample{Load1: 1, Load5: 5, LoadOK: true, CPUs: 2}, false},
		// ohne Messwert nie ausgelastet
		{Sample{Load1: 9, Load5: 9, CPUs: 2}, false},
	}
	for i, c := range cases {
		if got, reason := l.Busy(c.s); got != c.busy || (got && !strings.Contains(reason, "Systemlast")) {
			t.Errorf("%d: %v %q", i, got, reason)
		}
	}
	// eigene Schwelle bzw. abgeschaltet
	s := Sample{Load1: 3, Load5: 3, LoadOK: true, CPUs: 2}
	if busy, _ := (Limits{MaxLoadPerCPU: 2}).Busy(s); busy {
		t.Error("Schwelle 2 je Kern")
	}
	if busy, _ := (Limits{MaxLoadPerCPU: -1}).Busy(s); busy {
		t.Error("abgeschaltet")
	}
}

func TestBusyMemory(t *testing.T) {
	s := Sample{MemTotal: 4 << 30, MemAvailable: 300 << 20, MemOK: true}
	busy, reason := Limits{}.Busy(s)
	if !busy || !strings.Contains(reason, "Arbeitsspeicher") {
		t.Fatal(busy, reason)
	}
	s.MemAvailable = 1 << 30
	if busy, _ := (Limits{}).Busy(s); busy {
		t.Fatal("25 % frei")
	}
	s.MemAvailable = 300 << 20
	if busy, _ := (Limits{MinFreeMemPercent: -1}).Busy(s); busy {
		t.Fatal("abgeschaltet")
	}
}

func TestMinFree(t *testing.T) {
	var l Limits
	for total, want := range map[uint64]uint64{
		10 << 30:   1 << 30,        // 5 % = 0,5 GiB → mindestens 1 GiB
		40 << 30:   2 << 30,        // kleiner Server: 5 % von 40 GiB
		1000 << 30: 5 << 30,        // höchstens 5 GiB
		512 << 20:  512 << 20 / 10, // kleines tmpfs: höchstens 10 %
		0:          0,              // unbekannte Größe: keine Prüfung
	} {
		if got := l.MinFree(total); got != want {
			t.Errorf("%d: %d, erwartet %d", total, got, want)
		}
	}
	if got := (Limits{MinFreeDiskMB: 300}).MinFree(40 << 30); got != 300<<20 {
		t.Error(got)
	}
	if got := (Limits{MinFreeDiskMB: -1}).MinFree(40 << 30); got != 0 {
		t.Error(got)
	}
}

func TestCheckDisk(t *testing.T) {
	free := uint64(3 << 30)
	g := &Guard{Paths: []string{"/var/lib/polder-agent", "/tmp"}, DiskFn: func(p string) (Disk, error) {
		if p == "/tmp" {
			return Disk{}, errors.New("nicht messbar")
		}
		return Disk{Total: 40 << 30, Free: free}, nil
	}}
	if err := g.CheckDisk(1); err != nil {
		t.Fatal(err)
	}
	free = 1500 << 20
	err := g.CheckDisk(1)
	if !IsDiskLow(err) || !strings.Contains(err.Error(), "/var/lib/polder-agent") {
		t.Fatal(err)
	}
	// harte Grenze im Lauf: die Hälfte (1 GiB)
	if err := g.CheckDisk(0.5); err != nil {
		t.Fatal(err)
	}
	free = 900 << 20
	if err := g.CheckDisk(0.5); !IsDiskLow(err) {
		t.Fatal(err)
	}
}

func TestCalmWaitsWithinBudget(t *testing.T) {
	var calls atomic.Int32
	g := &Guard{Poll: 5 * time.Millisecond, MaxWait: time.Hour, SampleFn: func() (Sample, error) {
		n := calls.Add(1)
		l := 4.0
		if n > 3 {
			l = 0.5
		}
		return Sample{Load1: l, Load5: l, LoadOK: true, CPUs: 2}, nil
	}}
	var reasons []string
	if err := g.Calm(context.Background(), func(r string) { reasons = append(reasons, r) }); err != nil {
		t.Fatal(err)
	}
	if calls.Load() != 4 || len(reasons) != 1 {
		t.Fatalf("Messungen %d, Meldungen %v", calls.Load(), reasons)
	}

	// Budget aufgebraucht: weiter, obwohl ausgelastet
	busy := &Guard{Poll: 5 * time.Millisecond, MaxWait: 20 * time.Millisecond, SampleFn: func() (Sample, error) {
		return Sample{Load1: 9, Load5: 9, LoadOK: true, CPUs: 1}, nil
	}}
	start := time.Now()
	if err := busy.Calm(context.Background(), nil); err != nil {
		t.Fatal(err)
	}
	if err := busy.Calm(context.Background(), nil); err != nil { // Budget gilt je Lauf, nicht je Aufruf
		t.Fatal(err)
	}
	if d := time.Since(start); d > time.Second {
		t.Fatalf("zu lange gewartet: %v", d)
	}
	busy.Reset()
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if err := busy.Calm(ctx, nil); !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
}

func TestWatchCancelsOnLowDisk(t *testing.T) {
	var free atomic.Uint64
	free.Store(10 << 30)
	g := &Guard{Poll: 5 * time.Millisecond, Paths: []string{"/"}, DiskFn: func(string) (Disk, error) {
		return Disk{Total: 40 << 30, Free: free.Load()}, nil
	}}
	ctx, cancel := context.WithCancelCause(context.Background())
	defer cancel(nil)
	done := make(chan struct{})
	go func() { g.Watch(ctx, cancel); close(done) }()
	time.Sleep(20 * time.Millisecond)
	if ctx.Err() != nil {
		t.Fatal("zu früh abgebrochen")
	}
	free.Store(500 << 20)
	select {
	case <-done:
	case <-time.After(2 * time.Second):
		t.Fatal("nicht abgebrochen")
	}
	if !IsDiskLow(context.Cause(ctx)) {
		t.Fatal(context.Cause(ctx))
	}
}

func TestDeferral(t *testing.T) {
	var d Deferral
	t0 := time.Date(2026, 10, 24, 12, 0, 0, 0, time.UTC)
	if d.Hold(t0, false, time.Hour) {
		t.Fatal("ruhig: nicht verschieben")
	}
	if !d.Hold(t0, true, time.Hour) || !d.Hold(t0.Add(59*time.Minute), true, time.Hour) {
		t.Fatal("ausgelastet: verschieben")
	}
	if d.Hold(t0.Add(time.Hour), true, time.Hour) {
		t.Fatal("nach der Höchstdauer trotzdem sichern")
	}
	// zwischendurch ruhig: Zählung beginnt neu
	d.Hold(t0, true, time.Hour)
	d.Hold(t0.Add(30*time.Minute), false, time.Hour)
	if !d.Hold(t0.Add(70*time.Minute), true, time.Hour) {
		t.Fatal("neu begonnen")
	}
}
