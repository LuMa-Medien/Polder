package api_test

import (
	"context"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Weiterleitungen nur innerhalb des Servers: das Token geht nie an einen anderen Host.
func TestRedirectToOtherHostRefused(t *testing.T) {
	var leaked atomic.Bool
	other := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "" {
			leaked.Store(true)
		}
		w.WriteHeader(200)
		_, _ = w.Write([]byte(`{}`))
	}))
	defer other.Close()
	// gleicher Rechner, anderer Port = anderer Ursprung
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, other.URL+r.URL.Path, http.StatusTemporaryRedirect)
	}))
	defer srv.Close()
	c := api.New(srv.URL, "lmc_geheim")
	if _, err := c.AgentConfig(context.Background()); err == nil || !strings.Contains(err.Error(), "Weiterleitung") {
		t.Fatalf("Weiterleitung angenommen: %v", err)
	}
	if leaked.Load() {
		t.Fatal("Token an fremden Host gesendet")
	}
}

// Token nur über https (http nur zu einem Server auf diesem Rechner).
func TestNoTokenOverPlainHTTP(t *testing.T) {
	c := api.New("http://cloud.example.org", "lmc_geheim")
	if _, err := c.AgentConfig(context.Background()); !errors.Is(err, api.ErrInsecureServer) {
		t.Fatalf("%v", err)
	}
}

// Die Repo-Adresse vom Server wird nicht übernommen, sondern aus Server-URL und Repo-ID gebaut.
func TestRepoURLPinnedToServer(t *testing.T) {
	var id string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"device":{"id":"d"},"settings":{},"repo":{"id":"` + id + `","url":"https://evil.example.org/restic/x/","initialized":true}}`))
	}))
	defer srv.Close()
	c := api.New(srv.URL, "lmc_geheim")
	id = "22222222-2222-4222-8222-222222222222"
	ac, err := c.AgentConfig(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if ac.Repo == nil || ac.Repo.URL != srv.URL+"/restic/"+id+"/" {
		t.Fatalf("%+v", ac.Repo)
	}
	for _, bad := range []string{"../../api/v1", "a/b", "x?y", "", "a b"} {
		id = bad
		if ac, err := c.AgentConfig(context.Background()); err != nil || ac.Repo != nil {
			t.Fatalf("%q: %+v %v", bad, ac.Repo, err)
		}
		if c.RepoURL(bad) != "" {
			t.Fatalf("RepoURL(%q)", bad)
		}
	}
}
