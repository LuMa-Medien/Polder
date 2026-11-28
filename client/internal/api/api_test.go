package api_test

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

func sha(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func TestUploadChunksAndDedup(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.ChunkSize = 1 << 20
	srv.Mu.Unlock()
	c := api.New(srv.URL(), fakeserver.Token)
	data := bytes.Repeat([]byte("x"), 2<<20+123)
	var seen []int64
	req := api.FileUploadRequest{SHA256: sha(data), Size: int64(len(data)), Name: "a.bin", ModifiedAt: time.Now(), OnConflict: "fail", Origin: "sync"}
	n, err := c.UploadFile(context.Background(), req, bytes.NewReader(data), nil, func(o int64) { seen = append(seen, o) })
	if err != nil {
		t.Fatal(err)
	}
	if n.Name != "a.bin" || n.SHA256 != req.SHA256 || n.VersionID == "" {
		t.Fatalf("Knoten: %+v", n)
	}
	if len(seen) != 3 || seen[2] != int64(len(data)) {
		t.Fatalf("Fortschritt %v", seen)
	}
	srv.Mu.Lock()
	patches := srv.PatchCount
	srv.Mu.Unlock()
	if patches != 3 {
		t.Fatalf("%d PATCH-Anfragen statt 3", patches)
	}
	// gleicher Inhalt unter anderem Namen: nichts übertragen
	req.Name = "b.bin"
	if _, err := c.UploadFile(context.Background(), req, bytes.NewReader(data), nil, nil); err != nil {
		t.Fatal(err)
	}
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if srv.PatchCount != 3 {
		t.Fatal("Deduplizierung greift nicht")
	}
}

func TestUploadRetriesAfterServerError(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.ChunkSize = 1 << 20
	failed := false
	srv.FailPatch = func(_ string, off int64) bool {
		if off == 1<<20 && !failed {
			failed = true
			return true
		}
		return false
	}
	srv.Mu.Unlock()
	c := api.New(srv.URL(), fakeserver.Token)
	data := bytes.Repeat([]byte("y"), 3<<20)
	req := api.FileUploadRequest{SHA256: sha(data), Size: int64(len(data)), Name: "c.bin", ModifiedAt: time.Now(), Origin: "sync"}
	if _, err := c.UploadFile(context.Background(), req, bytes.NewReader(data), nil, nil); err != nil {
		t.Fatal(err)
	}
	srv.Mu.Lock()
	defer srv.Mu.Unlock()
	if !failed || srv.BytesReceived != int64(len(data)) {
		t.Fatalf("fehlgeschlagen=%v, Bytes=%d", failed, srv.BytesReceived)
	}
}

// Ein Server, der zuerst einen falschen Offset meldet: der Client setzt beim gemeldeten fort.
func TestOffsetMismatchFollowsServer(t *testing.T) {
	var got []string
	data := []byte("0123456789")
	h := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got = append(got, r.Method+" "+r.URL.Path+" "+r.Header.Get("Upload-Offset"))
		switch {
		case r.Method == "POST" && r.URL.Path == "/api/v1/files/uploads":
			w.WriteHeader(201)
			_, _ = w.Write([]byte(`{"status":"upload","uploadId":"u1","offset":0,"chunkSize":4}`))
		case r.Method == "PATCH" && r.Header.Get("Upload-Offset") == "0":
			w.WriteHeader(409)
			_, _ = w.Write([]byte(`{"error":{"code":"offset_mismatch","message":"x"},"offset":6}`))
		case r.Method == "PATCH":
			w.Header().Set("Upload-Offset", "10")
			w.WriteHeader(204)
		case strings.HasSuffix(r.URL.Path, "/complete"):
			w.WriteHeader(201)
			_, _ = w.Write([]byte(`{"file":{"id":"n1","kind":"file","name":"d"}}`))
		}
	})
	ts := httptest.NewServer(h)
	defer ts.Close()
	c := api.New(ts.URL, "t")
	n, err := c.UploadFile(context.Background(), api.FileUploadRequest{SHA256: sha(data), Size: 10, Name: "d"}, bytes.NewReader(data), nil, nil)
	if err != nil || n.ID != "n1" {
		t.Fatalf("%v %+v", err, n)
	}
	want := "POST /api/v1/files/uploads |PATCH /api/v1/uploads/u1 0|PATCH /api/v1/uploads/u1 6|POST /api/v1/uploads/u1/complete "
	if strings.Join(got, "|") != want {
		t.Fatalf("Ablauf:\n%s\nerwartet:\n%s", strings.Join(got, "|"), want)
	}
}

// Storage Box mitten im Upload weg (503 mit Retry-After), danach meldet der Server einen kleineren Stand (Rückfall
// auf das letzte Segment): der Client wartet, holt den Stand und sendet ab dort erneut.
func TestStorageUnavailableWaitsAndResumesFromServerOffset(t *testing.T) {
	var got []string
	data := []byte("0123456789")
	h := http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got = append(got, r.Method+" "+r.Header.Get("Upload-Offset"))
		switch {
		case r.Method == "POST" && r.URL.Path == "/api/v1/files/uploads":
			w.WriteHeader(201)
			_, _ = w.Write([]byte(`{"status":"upload","uploadId":"u1","offset":0,"chunkSize":4}`))
		case r.Method == "PATCH" && r.Header.Get("Upload-Offset") == "0":
			w.Header().Set("Upload-Offset", "4")
			w.WriteHeader(204)
		case r.Method == "PATCH" && r.Header.Get("Upload-Offset") == "4":
			w.Header().Set("Retry-After", "2")
			w.WriteHeader(503)
			_, _ = w.Write([]byte(`{"error":{"code":"storage_unavailable","message":"Box weg","offset":4}}`))
		case r.Method == "HEAD":
			w.Header().Set("Upload-Offset", "2")
			w.WriteHeader(200)
		case r.Method == "PATCH":
			off, _ := strconv.Atoi(r.Header.Get("Upload-Offset"))
			b, _ := io.ReadAll(r.Body)
			w.Header().Set("Upload-Offset", strconv.Itoa(off+len(b)))
			w.WriteHeader(204)
		case strings.HasSuffix(r.URL.Path, "/complete"):
			w.WriteHeader(201)
			_, _ = w.Write([]byte(`{"file":{"id":"n1","kind":"file","name":"d"}}`))
		}
	})
	ts := httptest.NewServer(h)
	defer ts.Close()
	c := api.New(ts.URL, "t")
	t0 := time.Now()
	n, err := c.UploadFile(context.Background(), api.FileUploadRequest{SHA256: sha(data), Size: 10, Name: "d"}, bytes.NewReader(data), nil, nil)
	if err != nil || n.ID != "n1" {
		t.Fatalf("%v %+v", err, n)
	}
	if time.Since(t0) < 2*time.Second {
		t.Fatal("Retry-After nicht beachtet")
	}
	want := "POST |PATCH 0|PATCH 4|HEAD |PATCH 2|PATCH 6|POST "
	if strings.Join(got, "|") != want {
		t.Fatalf("Ablauf:\n%s\nerwartet:\n%s", strings.Join(got, "|"), want)
	}
}

func TestErrorParsing(t *testing.T) {
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Retry-After", "7")
		w.WriteHeader(409)
		_, _ = w.Write([]byte(`{"error":{"code":"version_conflict","message":"Version geändert","currentVersionId":"v9"}}`))
	}))
	defer ts.Close()
	_, err := api.New(ts.URL, "t").Node(context.Background(), "x")
	e, ok := api.AsError(err)
	if !ok || e.Code != "version_conflict" || e.CurrentVersionID != "v9" || e.RetryAfter != 7*time.Second {
		t.Fatalf("%#v", err)
	}
	if api.IsTemporary(err) {
		t.Fatal("409 ist nicht vorübergehend")
	}
	if !api.IsCode(err, "version_conflict") {
		t.Fatal("IsCode")
	}
}

func TestPairingPollStates(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	c := api.New(srv.URL(), "")
	st, err := c.Pair(context.Background(), api.PairRequest{Name: "PC", Platform: "linux", Kind: "server"})
	if err != nil || st.Code == "" || st.PollToken == "" {
		t.Fatalf("%v %+v", err, st)
	}
	p, err := c.PairPoll(context.Background(), st.PairingID, st.PollToken)
	if err != nil || p.State != "pending" {
		t.Fatalf("%v %+v", err, p)
	}
	srv.Approve()
	p, err = c.PairPoll(context.Background(), st.PairingID, st.PollToken)
	if err != nil || p.State != "approved" || p.Token != fakeserver.Token || p.User == nil {
		t.Fatalf("%v %+v", err, p)
	}
	p, err = c.PairPoll(context.Background(), st.PairingID, st.PollToken)
	if err != nil || p.State != "expired" {
		t.Fatalf("nach Abholung: %v %+v", err, p)
	}
}

func TestFindAgentDevice(t *testing.T) {
	devs := []api.Device{
		{ID: "1", Type: "agent", Name: "Alter PC"},
		{ID: "2", Type: "app", Name: "Handy"},
		{ID: "3", Type: "agent", Name: "server", Hostname: "srv1"},
		{ID: "4", Type: "agent", Name: "Doppelt"},
		{ID: "5", Type: "agent", Name: "doppelt"},
	}
	if d, err := api.FindAgentDevice(devs, "alter pc"); err != nil || d.ID != "1" {
		t.Fatal(d, err)
	}
	if d, err := api.FindAgentDevice(devs, "srv1"); err != nil || d.ID != "3" {
		t.Fatal(d, err)
	}
	if _, err := api.FindAgentDevice(devs, "Handy"); !api.IsNotFound(err) {
		t.Fatal("App-Geräte haben kein Backup", err)
	}
	if _, err := api.FindAgentDevice(devs, "Doppelt"); err == nil {
		t.Fatal("mehrdeutig erwartet")
	}
	if d, err := api.FindAgentDevice(devs, "5"); err != nil || d.ID != "5" {
		t.Fatal(d, err)
	}
}

func TestSettingsNormalized(t *testing.T) {
	s := api.Settings{IntervalHours: 0, Scope: "", UploadLimitKBps: -1}.Normalized()
	if s.IntervalHours != 24 || s.Scope != "computer" || s.UploadLimitKBps != 0 {
		t.Fatalf("%+v", s)
	}
	if s := (api.Settings{IntervalHours: 1000}).Normalized(); s.IntervalHours != 168 {
		t.Fatal(s.IntervalHours)
	}
}

func TestModuleHelpers(t *testing.T) {
	if !api.ModuleEnabled(nil, api.ModBackup) {
		t.Fatal("ohne Angabe sind alle Module aktiv")
	}
	if api.ModuleEnabled([]string{}, api.ModBackup) || api.ModuleEnabled([]string{"drive"}, api.ModBackup) {
		t.Fatal("Modul nicht in der Liste")
	}
	if !api.ModuleEnabled([]string{"photos", "backup"}, api.ModBackup) {
		t.Fatal("Modul in der Liste")
	}
	var nilCfg *api.AgentConfig
	if !nilCfg.ModuleEnabled(api.ModDrive) {
		t.Fatal("ohne Konfiguration gilt alles als aktiv")
	}
	if !api.SameModules(nil, nil) || !api.SameModules([]string{"a", "b"}, []string{"b", "a"}) {
		t.Fatal("gleiche Listen")
	}
	if api.SameModules(nil, []string{}) || api.SameModules([]string{"a"}, []string{"b"}) || api.SameModules([]string{"a"}, []string{"a", "b"}) {
		t.Fatal("verschiedene Listen")
	}
}

func TestIsModuleDisabled(t *testing.T) {
	srv := fakeserver.New()
	defer srv.Close()
	srv.Mu.Lock()
	srv.DevicesOff = true
	srv.Mu.Unlock()
	c := api.New(srv.URL(), fakeserver.Token)
	_, err := c.AgentConfig(context.Background())
	if !api.IsModuleDisabled(err) {
		t.Fatalf("404 module_disabled nicht erkannt: %v", err)
	}
	if api.IsModuleDisabled(&api.Error{Status: 404, Code: "not_found"}) || api.IsModuleDisabled(nil) {
		t.Fatal("falsch erkannt")
	}
	if !api.IsNotFound(err) {
		t.Fatal("bleibt ein 404")
	}
}

// Rechte und Limits aus /agent/config: ohne Angabe (älterer Server) ist alles erlaubt, mit Angabe gilt sie.
func TestAgentConfigAllowedAndLimits(t *testing.T) {
	var nilCfg *api.AgentConfig
	if !nilCfg.MetricsAllowed() || !nilCfg.OpsAllowed() || !nilCfg.SyncAllowed() || !nilCfg.OpsPartAllowed("tls") {
		t.Fatal("ohne Konfiguration ist alles erlaubt")
	}
	var old api.AgentConfig
	if err := json.Unmarshal([]byte(`{"modules":["backup"]}`), &old); err != nil {
		t.Fatal(err)
	}
	if old.Allowed != nil || old.Limits != nil || !old.MetricsAllowed() || !old.OpsPartAllowed("processes") {
		t.Fatalf("älterer Server: %+v", old)
	}
	var cfg api.AgentConfig
	body := `{"allowed":{"backup":true,"metrics":true,"ops":true,"sync":false,"proxyJobs":true,"opsParts":["tls","updates"]},"limits":{"uploadKbps":250,"retentionDays":null}}`
	if err := json.Unmarshal([]byte(body), &cfg); err != nil {
		t.Fatal(err)
	}
	if cfg.SyncAllowed() || !cfg.MetricsAllowed() || !cfg.OpsAllowed() {
		t.Fatalf("Rechte: %+v", cfg.Allowed)
	}
	if !cfg.OpsPartAllowed("tls") || !cfg.OpsPartAllowed("updates") || cfg.OpsPartAllowed("processes") {
		t.Fatal("Bereiche der Betriebsdaten")
	}
	if cfg.Limits == nil || cfg.Limits.UploadKbps == nil || *cfg.Limits.UploadKbps != 250 || cfg.Limits.RetentionDays != nil {
		t.Fatalf("Limits: %+v", cfg.Limits)
	}
	cfg.Allowed.Ops = false
	if cfg.OpsPartAllowed("tls") {
		t.Fatal("ohne Recht auf Betriebsdetails ist kein Bereich erlaubt")
	}
}
