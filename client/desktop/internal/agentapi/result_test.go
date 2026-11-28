package agentapi

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
)

func TestCallMapsReplies(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v1/devices":
			w.WriteHeader(403)
			_, _ = w.Write([]byte(`{"error":{"code":"backup_locked","message":"gesperrt"}}`))
		case "/v1/backup/unlock":
			w.Header().Set("Retry-After", "30")
			w.WriteHeader(429)
			_, _ = w.Write([]byte(`{"error":{"code":"rate_limited","message":"zu viele"}}`))
		default:
			_, _ = w.Write([]byte(`{"ok":true}`))
		}
	}))
	defer srv.Close()
	c := newTestClient(srv, "t")
	ctx := context.Background()

	ok := c.Call(ctx, "get", "/v1/status", "") // Methode wird groß geschrieben
	if ok.Status != 200 || string(ok.Data) != `{"ok":true}` || ok.Unavailable != nil || ok.Code != "" {
		t.Fatalf("OK: %+v", ok)
	}
	locked := c.Call(ctx, "GET", "/v1/devices", "")
	if locked.Status != 403 || locked.Code != "backup_locked" || locked.Unavailable != nil {
		t.Fatalf("gesperrt: %+v", locked)
	}
	rl := c.Call(ctx, "POST", "/v1/backup/unlock", `{"password":"x"}`)
	if rl.Status != 429 || rl.RetryAfter != 30 {
		t.Fatalf("429: %+v", rl)
	}
	// JSON-Form für die Webansicht
	b, _ := json.Marshal(locked)
	for _, key := range []string{`"status":403`, `"code":"backup_locked"`, `"unavailable":null`, `"data":null`} {
		if !strings.Contains(string(b), key) {
			t.Errorf("JSON ohne %s: %s", key, b)
		}
	}
}

func TestCallInvalidAndUnavailable(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { t.Error("darf nichts senden") }))
	defer srv.Close()
	c := newTestClient(srv, "t")
	bad := c.Call(context.Background(), "GET", "/etc/passwd", "")
	if bad.Status != 400 || bad.Code != "bad_request" || bad.Unavailable != nil {
		t.Fatalf("ungültig: %+v", bad)
	}
	bad = c.Call(context.Background(), "PUT", "/v1/status", "")
	if bad.Status != 400 {
		t.Fatalf("PUT: %+v", bad)
	}

	// Token fehlt → Fehlerseite mit Pfad und Adresse
	c2 := New(fixedLocator{addr: "127.0.0.1:47613", err: &UnavailableError{Kind: KindNoToken, Detail: "/x/localapi.token"}})
	res := c2.Call(context.Background(), "GET", "/v1/status", "")
	u := res.Unavailable
	if u == nil || u.Kind != KindNoToken || u.TokenPath != "/x/localapi.token" || u.Addr != "127.0.0.1:47613" || u.Detail != "/x/localapi.token" || res.Status != 0 {
		t.Fatalf("Token fehlt: %+v / %+v", res, u)
	}
	if !strings.Contains(u.Message, "nicht eingerichtet") {
		t.Errorf("Meldung: %q", u.Message)
	}
}

func TestSlowCallTimeoutIsNotUnavailable(t *testing.T) {
	block := make(chan struct{})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		select {
		case <-block:
		case <-r.Context().Done():
		}
	}))
	defer srv.Close()
	defer close(block)

	c := newTestClient(srv, "t")
	c.slowTimeout = 100 * time.Millisecond
	c.statusTimeout = 100 * time.Millisecond

	// langer Aufruf: Zeitüberschreitung, aber der Dienst gilt nicht als „aus“
	res := c.Call(context.Background(), "GET", "/v1/devices/x/snapshots", "")
	if res.Unavailable != nil || res.Status != 504 || res.Code != "timeout" {
		t.Fatalf("slow: %+v", res)
	}
	// Zustandsabfrage: keine Antwort = Dienst nicht erreichbar
	res = c.Call(context.Background(), "GET", "/v1/status", "")
	if res.Unavailable == nil || res.Unavailable.Kind != KindUnreachable {
		t.Fatalf("status: %+v", res)
	}
}

func TestDescribeOtherError(t *testing.T) {
	c := New(fixedLocator{addr: "127.0.0.1:1", token: "t"})
	u := c.Describe(context.DeadlineExceeded)
	if u.Kind != "other" || u.Addr != "127.0.0.1:1" {
		t.Fatalf("%+v", u)
	}
}
