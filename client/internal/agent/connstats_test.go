package agent

import (
	"context"
	"crypto/x509"
	"errors"
	"fmt"
	"io"
	"net"
	"net/url"
	"os"
	"syscall"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

func TestConnFailureKind(t *testing.T) {
	urlErr := func(err error) error {
		return &url.Error{Op: "Post", URL: "https://cloud.example/api/v1/agent/heartbeat", Err: err}
	}
	cases := []struct {
		err  error
		want string
	}{
		{nil, ""},
		{context.Canceled, ""},
		{api.ErrInsecureServer, ""},
		{&api.Error{Status: 401, Code: "unauthorized"}, ""},
		{&api.Error{Status: 422, Code: "validation_failed"}, ""},
		{&api.Error{Status: 502, Code: "http_502"}, "http5xx"},
		{&api.Error{Status: 503, Code: "http_503"}, "http5xx"},
		{urlErr(&net.DNSError{Err: "no such host", Name: "cloud.example", IsNotFound: true}), "dns"},
		{urlErr(&net.OpError{Op: "dial", Net: "tcp", Err: os.NewSyscallError("connect", syscall.ECONNREFUSED)}), "refused"},
		{urlErr(&net.OpError{Op: "read", Net: "tcp", Err: os.NewSyscallError("read", syscall.ECONNRESET)}), "reset"},
		{urlErr(io.ErrUnexpectedEOF), "reset"},
		{urlErr(x509.UnknownAuthorityError{}), "tls"},
		{urlErr(context.DeadlineExceeded), "timeout"},
		{fmt.Errorf("Heartbeat: %w", context.DeadlineExceeded), "timeout"},
		{errors.New("irgendwas"), "other"},
	}
	for _, c := range cases {
		if got := connFailureKind(c.err); got != c.want {
			t.Errorf("%v → %q, erwartet %q", c.err, got, c.want)
		}
	}
}

func TestConnStatsSummary(t *testing.T) {
	var s connStats
	t0 := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	if s.summary(t0) != nil {
		t.Fatal("ohne Fehlschläge gemeldet")
	}
	timeout := fmt.Errorf("x: %w", context.DeadlineExceeded)
	dns := &net.DNSError{Err: "no such host", Name: "cloud.example"}
	s.record(nil, t0)
	s.record(timeout, t0.Add(20*time.Second))
	s.record(timeout, t0.Add(40*time.Second))
	s.record(dns, t0.Add(60*time.Second))
	s.record(&api.Error{Status: 404}, t0.Add(70*time.Second)) // Antwort der Cloud: zählt nicht
	// laufende Folge: noch keine lastStreak
	sum := s.summary(t0.Add(70 * time.Second))
	if sum == nil || sum.Total != 3 || sum.ByKind["timeout"] != 2 || sum.ByKind["dns"] != 1 || sum.LastKind != "dns" ||
		sum.LastAt == nil || !sum.LastAt.Equal(t0.Add(60*time.Second)) || sum.LastStreak != nil || sum.WindowHours != 24 {
		t.Fatalf("Zusammenfassung: %+v", sum)
	}
	s.record(nil, t0.Add(80*time.Second))
	sum = s.summary(t0.Add(80 * time.Second))
	if st := sum.LastStreak; st == nil || st.Attempts != 3 || st.Kind != "timeout" || !st.From.Equal(t0.Add(20*time.Second)) || !st.To.Equal(t0.Add(60*time.Second)) {
		t.Fatalf("Folge: %+v", sum.LastStreak)
	}
	// nach 24 h vergessen
	if got := s.summary(t0.Add(25 * time.Hour)); got != nil {
		t.Fatalf("nach 24 h: %+v", got)
	}
	// begrenzt
	for i := range connMaxEvents + 100 {
		s.record(timeout, t0.Add(time.Duration(i)*time.Second))
	}
	if len(s.events) != connMaxEvents {
		t.Fatal(len(s.events))
	}
}

func TestConnectivityReport(t *testing.T) {
	a := &Agent{startedAt: time.Date(2026, 11, 8, 9, 0, 0, 0, time.UTC)}
	r := a.connectivityReport(time.Now())
	if !r.AgentStartedAt.Equal(a.startedAt) || r.Failures != nil || r.BootTime != nil {
		t.Fatalf("%+v", r)
	}
}
