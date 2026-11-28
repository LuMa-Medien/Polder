package agent

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"io"
	"net"
	"sort"
	"sync"
	"syscall"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Erreichbarkeit der Cloud aus Sicht des Agents (Heartbeat-Feld „connectivity“, API „Dashboard: Verfügbarkeit der
// Server“): fehlgeschlagene Versuche (Heartbeat, Einstellungen laden) je Art mit Zeitpunkt, nur im Speicher und nur
// 24 Stunden. Gemeldet wird eine Zusammenfassung mit dem nächsten erfolgreichen Heartbeat – so sieht der
// Eigentümer auch eine wackelige Verbindung, die nie lange genug für einen Ausfall war. Fehlermeldungen selbst
// (sie können Adressen enthalten) verlassen den Rechner nicht, nur die Art.
const (
	connWindow    = 24 * time.Hour
	connMaxEvents = 6000
)

type connEvent struct {
	at   time.Time
	kind string
}

// connStats zählt die Fehlschläge (sicher für mehrere Goroutinen).
type connStats struct {
	mu     sync.Mutex
	events []connEvent // älteste zuerst
	// cur: laufende Folge von Fehlschlägen (seit dem letzten Erfolg), last: zuletzt abgeschlossene
	cur      *api.ConnStreak
	curKinds map[string]int
	last     *api.ConnStreak
}

// record merkt das Ergebnis eines Versuchs (err nil = erfolgreich).
func (s *connStats) record(err error, now time.Time) {
	now = now.UTC().Truncate(time.Second)
	s.mu.Lock()
	defer s.mu.Unlock()
	if err == nil {
		if s.cur != nil {
			s.cur.Kind = topKind(s.curKinds)
			s.last, s.cur, s.curKinds = s.cur, nil, nil
		}
		return
	}
	kind := connFailureKind(err)
	if kind == "" {
		return // Antwort der Cloud (z. B. 401/404/422) bzw. Abbruch des Agents: kein Verbindungsfehler
	}
	s.events = append(s.events, connEvent{now, kind})
	if len(s.events) > connMaxEvents {
		s.events = append([]connEvent(nil), s.events[len(s.events)-connMaxEvents:]...)
	}
	if s.cur == nil {
		s.cur, s.curKinds = &api.ConnStreak{From: now}, map[string]int{}
	}
	s.cur.To = now
	s.cur.Attempts++
	s.curKinds[kind]++
}

// summary: Fehlschläge der letzten 24 h (nil, wenn es keine gab und keine Folge in den 24 h endete).
func (s *connStats) summary(now time.Time) *api.ConnFailures {
	s.mu.Lock()
	defer s.mu.Unlock()
	from := now.Add(-connWindow)
	i := sort.Search(len(s.events), func(i int) bool { return !s.events[i].at.Before(from) })
	if i > 0 {
		s.events = append([]connEvent(nil), s.events[i:]...)
	}
	last := s.last
	if last != nil && last.To.Before(from) {
		last = nil
	}
	if len(s.events) == 0 && last == nil {
		return nil
	}
	out := &api.ConnFailures{WindowHours: int(connWindow / time.Hour), ByKind: map[string]int{}}
	for _, e := range s.events {
		out.Total++
		out.ByKind[e.kind]++
	}
	if n := len(s.events); n > 0 {
		at := s.events[n-1].at
		out.LastAt, out.LastKind = &at, s.events[n-1].kind
	}
	if last != nil {
		cp := *last
		out.LastStreak = &cp
	}
	return out
}

// topKind: häufigste Art (bei Gleichstand die erste in api.ConnFailureKinds).
func topKind(m map[string]int) string {
	best, n := "", 0
	for _, k := range api.ConnFailureKinds {
		if m[k] > n {
			best, n = k, m[k]
		}
	}
	return best
}

// connFailureKind ordnet einen Fehler einer Art zu ("" = kein Verbindungsfehler).
func connFailureKind(err error) string {
	if err == nil || errors.Is(err, context.Canceled) || errors.Is(err, api.ErrInsecureServer) {
		return ""
	}
	if e, ok := api.AsError(err); ok {
		if e.Status >= 500 {
			return "http5xx"
		}
		return ""
	}
	var dnsErr *net.DNSError
	if errors.As(err, &dnsErr) {
		return "dns"
	}
	if errors.Is(err, syscall.ECONNREFUSED) {
		return "refused"
	}
	if errors.Is(err, syscall.ECONNRESET) || errors.Is(err, syscall.EPIPE) || errors.Is(err, syscall.ECONNABORTED) ||
		errors.Is(err, io.ErrUnexpectedEOF) || errors.Is(err, io.EOF) {
		return "reset"
	}
	var unknownCA x509.UnknownAuthorityError
	var invalid x509.CertificateInvalidError
	var hostname x509.HostnameError
	var verify *tls.CertificateVerificationError
	var record tls.RecordHeaderError
	if errors.As(err, &unknownCA) || errors.As(err, &invalid) || errors.As(err, &hostname) || errors.As(err, &verify) || errors.As(err, &record) {
		return "tls"
	}
	if errors.Is(err, context.DeadlineExceeded) || errors.Is(err, syscall.ETIMEDOUT) {
		return "timeout"
	}
	var ne net.Error
	if errors.As(err, &ne) && ne.Timeout() {
		return "timeout"
	}
	return "other"
}

// connectivityReport: Startzeiten und Zusammenfassung der Fehlschläge für den Heartbeat.
func (a *Agent) connectivityReport(now time.Time) *api.ConnectivityReport {
	r := &api.ConnectivityReport{AgentStartedAt: a.startedAt, Failures: a.conn.summary(now)}
	if a.Metrics != nil {
		if bt, ok := a.Metrics.BootTime(); ok {
			r.BootTime = &bt
		}
	}
	return r
}
