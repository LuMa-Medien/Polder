package ratelimit

import (
	"bytes"
	"context"
	"io"
	"testing"
	"time"
)

func TestLimiterRate(t *testing.T) {
	l := New(64) // 64 KiB/s
	start := time.Now()
	n, err := io.Copy(io.Discard, l.Reader(context.Background(), bytes.NewReader(make([]byte, 160*1024))))
	if err != nil || n != 160*1024 {
		t.Fatal(n, err)
	}
	// 160 KiB bei 64 KiB/s (1 s Vorrat startet leer) ≈ 2,5 s
	if d := time.Since(start); d < 2*time.Second || d > 5*time.Second {
		t.Fatalf("Dauer %v", d)
	}
}

func TestUnlimitedAndNil(t *testing.T) {
	var nilL *Limiter
	if err := nilL.Wait(context.Background(), 1<<30); err != nil {
		t.Fatal(err)
	}
	l := New(0)
	start := time.Now()
	_, _ = io.Copy(io.Discard, l.Reader(context.Background(), bytes.NewReader(make([]byte, 10<<20))))
	if time.Since(start) > time.Second {
		t.Fatal("unbegrenzt zu langsam")
	}
}

func TestCancel(t *testing.T) {
	l := New(1)
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if err := l.Wait(ctx, 10*1024); err == nil {
		t.Fatal("Abbruch erwartet")
	}
}
