package agentapi

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
)

// fixedLocator zeigt auf einen Testserver.
type fixedLocator struct {
	addr, token string
	err         error
}

func (l fixedLocator) Addr() string           { return l.addr }
func (l fixedLocator) Token() (string, error) { return l.token, l.err }
func (l fixedLocator) TokenPath() string      { return "/x/localapi.token" }
func newTestClient(srv *httptest.Server, tok string) *Client {
	return New(fixedLocator{addr: strings.TrimPrefix(srv.URL, "http://"), token: tok})
}

func TestValidatePath(t *testing.T) {
	good := []string{
		"/v1/status",
		"/v1/devices/abc/snapshots/def/ls?path=%2FC%2FUsers%2FMax",
		"/v1/remote/folders/root",
		"/v1/logs?lines=200",
	}
	for _, p := range good {
		if err := ValidatePath("GET", p); err != nil {
			t.Errorf("%q sollte erlaubt sein: %v", p, err)
		}
	}
	bad := []string{
		"", "v1/status", "/status", "/v2/status", "//evil.example/v1/status", "http://evil.example/v1/status",
		"/v1/../etc", "/v1/a/../b", "/v1/a/%2e%2e/b", "/v1/a%2F..%2Fb", "/v1//x", "/v1/a b", "/v1/a\r\nHost: x", "/v1\\x", "/v1/x#y",
	}
	for _, p := range bad {
		if err := ValidatePath("GET", p); err == nil {
			t.Errorf("%q sollte abgelehnt werden", p)
		}
	}
	if err := ValidatePath("PUT", "/v1/status"); err == nil {
		t.Error("PUT sollte abgelehnt werden")
	}
	if err := ValidatePath("PATCH", "/v1/status"); err == nil {
		t.Error("PATCH sollte abgelehnt werden")
	}
}

func TestDoSendsTokenAndBody(t *testing.T) {
	var gotAuth, gotBody, gotMethod, gotPath string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth, gotMethod, gotPath = r.Header.Get("Authorization"), r.Method, r.URL.RequestURI()
		b, _ := io.ReadAll(r.Body)
		gotBody = string(b)
		if r.Header.Get("Origin") != "" {
			t.Errorf("Origin darf nicht gesetzt sein")
		}
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(202)
		_, _ = w.Write([]byte(`{"accepted":true}`))
	}))
	defer srv.Close()
	c := newTestClient(srv, "tok123")
	rep, err := c.Do(context.Background(), "POST", "/v1/restores?x=1", json.RawMessage(`{"deviceId":"d"}`))
	if err != nil {
		t.Fatal(err)
	}
	if !rep.OK() || rep.Status != 202 || string(rep.Data) != `{"accepted":true}` {
		t.Fatalf("Antwort: %+v", rep)
	}
	if gotAuth != "Bearer tok123" || gotMethod != "POST" || gotPath != "/v1/restores?x=1" || gotBody != `{"deviceId":"d"}` {
		t.Fatalf("Anfrage: %q %q %q %q", gotAuth, gotMethod, gotPath, gotBody)
	}
}

func TestDoNoContent(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(204) }))
	defer srv.Close()
	rep, err := newTestClient(srv, "t").Do(context.Background(), "POST", "/v1/backup/lock", nil)
	if err != nil || !rep.OK() || rep.Data != nil {
		t.Fatalf("rep=%+v err=%v", rep, err)
	}
}

func TestDoServiceErrors(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v1/backup/unlock":
			w.Header().Set("Retry-After", "42")
			w.WriteHeader(429)
			_, _ = w.Write([]byte(`{"error":{"code":"rate_limited","message":"Zu viele Versuche"}}`))
		case "/v1/devices":
			w.WriteHeader(403)
			_, _ = w.Write([]byte(`{"error":{"code":"backup_locked","message":"Backups sind gesperrt"}}`))
		default:
			w.WriteHeader(500)
			_, _ = w.Write([]byte("kaputt"))
		}
	}))
	defer srv.Close()
	c := newTestClient(srv, "t")

	rep, err := c.Do(context.Background(), "POST", "/v1/backup/unlock", json.RawMessage(`{"password":"x"}`))
	if err != nil {
		t.Fatal(err)
	}
	if rep.OK() || rep.Status != 429 || rep.Code != "rate_limited" || rep.RetryAfter != 42 || rep.Message != "Zu viele Versuche" {
		t.Fatalf("429: %+v", rep)
	}
	rep, _ = c.Do(context.Background(), "GET", "/v1/devices", nil)
	if rep.Status != 403 || rep.Code != "backup_locked" {
		t.Fatalf("403: %+v", rep)
	}
	rep, _ = c.Do(context.Background(), "GET", "/v1/other", nil)
	if rep.Status != 500 || rep.Message == "" || rep.Code != "" {
		t.Fatalf("500: %+v", rep)
	}
}

func TestUnauthorizedIsUnavailable(t *testing.T) {
	var calls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls.Add(1)
		w.WriteHeader(401)
		_, _ = w.Write([]byte(`{"error":{"code":"unauthorized","message":"Token falsch"}}`))
	}))
	defer srv.Close()
	_, err := newTestClient(srv, "alt").Do(context.Background(), "GET", "/v1/status", nil)
	var ue *UnavailableError
	if !errors.As(err, &ue) || ue.Kind != KindRejected {
		t.Fatalf("err=%v", err)
	}
	if calls.Load() != 2 {
		t.Fatalf("erwartet eine Wiederholung, Aufrufe: %d", calls.Load())
	}
}

func TestUnreachable(t *testing.T) {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	addr := l.Addr().String()
	_ = l.Close() // Port ist jetzt zu
	c := New(fixedLocator{addr: addr, token: "t"})
	_, err = c.Do(context.Background(), "GET", "/v1/status", nil)
	var ue *UnavailableError
	if !errors.As(err, &ue) || ue.Kind != KindUnreachable {
		t.Fatalf("err=%v", err)
	}
	if ue.Detail != "Verbindung abgelehnt" {
		t.Errorf("Detail: %q", ue.Detail)
	}
}

func TestTokenErrorsPassThrough(t *testing.T) {
	c := New(fixedLocator{addr: "127.0.0.1:1", err: &UnavailableError{Kind: KindNoToken}})
	_, err := c.Do(context.Background(), "GET", "/v1/status", nil)
	var ue *UnavailableError
	if !errors.As(err, &ue) || ue.Kind != KindNoToken {
		t.Fatalf("err=%v", err)
	}
}

func TestInvalidPathNeverSent(t *testing.T) {
	var hit atomic.Bool
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { hit.Store(true) }))
	defer srv.Close()
	if _, err := newTestClient(srv, "t").Do(context.Background(), "GET", "/etc/passwd", nil); err == nil {
		t.Fatal("Fehler erwartet")
	}
	if hit.Load() {
		t.Fatal("Anfrage darf nicht gesendet werden")
	}
}

func TestFileLocator(t *testing.T) {
	dir := t.TempDir()
	l := FileLocator{ConfigDir: dir}

	// nichts vorhanden
	if l.Addr() != DefaultAddr {
		t.Errorf("Addr ohne config.json: %q", l.Addr())
	}
	_, err := l.Token()
	var ue *UnavailableError
	if !errors.As(err, &ue) || ue.Kind != KindNoToken || !strings.Contains(ue.Detail, "localapi.token") {
		t.Fatalf("Token ohne Datei: %v", err)
	}

	// leere Datei
	if err := os.WriteFile(filepath.Join(dir, "localapi.token"), []byte("\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := l.Token(); !errors.As(err, &ue) || ue.Kind != KindNoToken {
		t.Fatalf("leeres Token: %v", err)
	}

	// Token + Adresse
	if err := os.WriteFile(filepath.Join(dir, "localapi.token"), []byte("abc123\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if tok, err := l.Token(); err != nil || tok != "abc123" {
		t.Fatalf("Token: %q %v", tok, err)
	}
	if err := os.WriteFile(filepath.Join(dir, "config.json"), []byte(`{"localApi":{"addr":" 127.0.0.1:50000 "}}`), 0o644); err != nil {
		t.Fatal(err)
	}
	if l.Addr() != "127.0.0.1:50000" {
		t.Errorf("Addr: %q", l.Addr())
	}
	// kaputte config.json → Standard
	if err := os.WriteFile(filepath.Join(dir, "config.json"), []byte(`{kaputt`), 0o644); err != nil {
		t.Fatal(err)
	}
	if l.Addr() != DefaultAddr {
		t.Errorf("Addr bei kaputter Datei: %q", l.Addr())
	}
}

func TestFetchStatus(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"agentVersion":"v1","paired":true,"online":true,"state":"backing_up",
			"backup":{"running":true,"progress":{"percent":42.5,"etaSeconds":300,"filesDone":1,"totalFiles":2},"nextDueAt":null},
			"sync":[{"id":"a","state":"error","lastError":"fehlt"}],
			"restores":[{"state":"running","progress":{"percent":10}}],"unbekannt":1}`))
	}))
	defer srv.Close()
	st, raw, err := newTestClient(srv, "t").FetchStatus(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if !st.Paired || st.State != "backing_up" || st.Backup.Progress == nil || st.Backup.Progress.Percent != 42.5 || len(st.Sync) != 1 || !st.RestoreRunning() {
		t.Fatalf("Status: %+v", st)
	}
	if !strings.Contains(string(raw), "unbekannt") {
		t.Error("Rohantwort muss unverändert bleiben")
	}
}
