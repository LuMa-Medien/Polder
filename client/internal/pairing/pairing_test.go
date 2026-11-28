package pairing

import (
	"context"
	"errors"
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

func TestPairFlowSavesToken(t *testing.T) {
	PollInterval = 20 * time.Millisecond
	srv := fakeserver.New()
	defer srv.Close()
	d := t.TempDir()
	st := config.NewStore(platform.Dirs{Config: filepath.Join(d, "c"), Data: filepath.Join(d, "d"), Log: filepath.Join(d, "l")})
	c, _ := st.EnsureSaved()
	client := api.New(srv.URL(), "")
	req := Request(c, "Server 1", "server")
	if req.Platform == "" || req.InstallationID != c.InstallationID || req.Kind != "server" {
		t.Fatalf("%+v", req)
	}
	start, err := client.Pair(context.Background(), req)
	if err != nil {
		t.Fatal(err)
	}
	go func() { time.Sleep(100 * time.Millisecond); srv.Approve() }()
	res, err := Wait(context.Background(), client, start)
	if err != nil {
		t.Fatal(err)
	}
	if err := Save(st, srv.URL(), req.Name, req.Kind, res); err != nil {
		t.Fatal(err)
	}
	tok, _ := st.Token()
	c2, _ := st.Load()
	if tok != fakeserver.Token || c2.DeviceID != srv.DeviceID || c2.UserEmail != "max@example.org" || c2.DeviceName != "Server 1" ||
		c2.ServerURL != srv.URL() || c2.DeviceKind != "server" {
		t.Fatalf("%q %+v", tok, c2)
	}
	// Neues Gerät: Freigaben der Sync-Ordner beginnen leer, keine Übernahme von Bestandspaaren
	ap, exists, err := st.LoadSyncApprovals()
	if err != nil || !exists || !ap.Migrated || ap.DeviceID != srv.DeviceID || len(ap.Pairs) != 0 {
		t.Fatalf("%+v %v %v", ap, exists, err)
	}
	if err := Save(st, srv.URL(), req.Name, "", res); err == nil {
		t.Fatal("Geräteart fehlt – angenommen")
	}
}

func TestWaitExpired(t *testing.T) {
	PollInterval = 10 * time.Millisecond
	srv := fakeserver.New()
	defer srv.Close()
	client := api.New(srv.URL(), "")
	start, _ := client.Pair(context.Background(), api.PairRequest{Name: "x"})
	srv.Mu.Lock()
	srv.Pairings[0].Expired = true
	srv.Mu.Unlock()
	if _, err := Wait(context.Background(), client, start); !errors.Is(err, ErrExpired) {
		t.Fatal(err)
	}
}

func TestSessionInBackground(t *testing.T) {
	PollInterval = 10 * time.Millisecond
	srv := fakeserver.New()
	defer srv.Close()
	var s Session
	if s.View().State != "none" {
		t.Fatal("Anfangszustand")
	}
	got := make(chan string, 1)
	v, err := s.Start(context.Background(), api.New(srv.URL(), ""), api.PairRequest{Name: "PC"}, func(p *api.PairPoll) error {
		got <- p.Token
		return nil
	})
	if err != nil || v.State != "pending" || v.Code == "" {
		t.Fatal(v, err)
	}
	srv.Approve()
	select {
	case tok := <-got:
		if tok != fakeserver.Token {
			t.Fatal(tok)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("keine Bestätigung")
	}
	deadline := time.Now().Add(2 * time.Second)
	for s.View().State != "approved" && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	if s.View().State != "approved" {
		t.Fatal(s.View())
	}
}

func TestSafeLink(t *testing.T) {
	ok := map[string]string{
		"https://cloud.example.org/#/geraet-koppeln?code=AB": "https://cloud.example.org",
		"http://127.0.0.1:8080/#/x":                          "http://127.0.0.1:8080",
	}
	for link, srv := range ok {
		if got, good := SafeLink(srv, link); !good || got != link {
			t.Errorf("%s abgelehnt (%q)", link, got)
		}
	}
	bad := []string{"file:///etc/passwd", "https://evil.example.org/", "http://cloud.example.org/", "smb://host/share",
		"https://u@cloud.example.org/", "ms-msdt:/id", "https://cloud.example.org:444/", "javascript:alert(1)"}
	for _, link := range bad {
		if _, good := SafeLink("https://cloud.example.org", link); good {
			t.Errorf("%s angenommen", link)
		}
	}
	if Printable("AB\x1b]0;x\x07CD") != "AB]0;xCD" {
		t.Error(Printable("AB\x1b]0;x\x07CD"))
	}
}
