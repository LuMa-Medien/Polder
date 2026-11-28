// Package ratelimit begrenzt die Bandbreite (Datei-Sync) mit einem einfachen Token-Bucket.
package ratelimit

import (
	"context"
	"io"
	"sync"
	"time"
)

// Limiter begrenzt auf eine Rate in Bytes pro Sekunde; 0 = unbegrenzt. Die Rate lässt sich
// zur Laufzeit ändern (neue Einstellungen vom Server).
type Limiter struct {
	mu     sync.Mutex
	rate   float64 // Bytes/s
	tokens float64
	last   time.Time
}

// New erzeugt einen Limiter mit kbps KiB/s (0 = unbegrenzt).
func New(kbps int) *Limiter {
	l := &Limiter{}
	l.SetKBps(kbps)
	return l
}

// SetKBps ändert die Rate (KiB/s, 0 = unbegrenzt).
func (l *Limiter) SetKBps(kbps int) {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.rate = float64(kbps) * 1024
	l.tokens = 0
	l.last = time.Now()
}

// Wait blockiert, bis n Bytes übertragen werden dürfen.
func (l *Limiter) Wait(ctx context.Context, n int) error {
	if l == nil {
		return nil
	}
	l.mu.Lock()
	rate := l.rate
	if rate <= 0 {
		l.mu.Unlock()
		return nil
	}
	now := time.Now()
	l.tokens += now.Sub(l.last).Seconds() * rate
	if l.tokens > rate { // höchstens 1 s Vorrat
		l.tokens = rate
	}
	l.last = now
	l.tokens -= float64(n)
	var wait time.Duration
	if l.tokens < 0 {
		wait = time.Duration(-l.tokens / rate * float64(time.Second))
	}
	l.mu.Unlock()
	if wait <= 0 {
		return nil
	}
	t := time.NewTimer(wait)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-t.C:
		return nil
	}
}

// Reader begrenzt das Lesen aus r.
func (l *Limiter) Reader(ctx context.Context, r io.Reader) io.Reader {
	if l == nil {
		return r
	}
	return &reader{ctx: ctx, r: r, l: l}
}

type reader struct {
	ctx context.Context
	r   io.Reader
	l   *Limiter
}

func (r *reader) Read(p []byte) (int, error) {
	if len(p) > 32*1024 {
		p = p[:32*1024]
	}
	n, err := r.r.Read(p)
	if n > 0 {
		if werr := r.l.Wait(r.ctx, n); werr != nil {
			return n, werr
		}
	}
	return n, err
}
