//go:build !windows

package agent

import (
	"os"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

func TestRestoreGuardRunsAsGUIUser(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root")
	}
	srv := fakeserver.New()
	defer srv.Close()
	a := newTestAgent(t, srv)
	must := func(err error) {
		t.Helper()
		if err != nil {
			t.Fatal(err)
		}
	}
	must(a.LoadCredentials())
	// ohne Freigabe (nur root liest das Token): keine Grenze
	if as, err := a.restoreGuard(restore.Request{Target: "/tmp/x"}); err != nil || as != nil {
		t.Fatalf("ohne Freigabe: %+v %v", as, err)
	}
	_, err := a.Store.Update(func(c *config.Config) error { c.LocalAPI.AllowUser = "nobody"; return nil })
	must(err)
	must(a.LoadCredentials())
	as, err := a.restoreGuard(restore.Request{ToOriginal: true, Paths: []string{"/etc"}})
	if err != nil || as == nil || as.UID != 65534 {
		t.Fatalf("Originalort muss als „nobody“ laufen: %+v %v", as, err)
	}
	// nur Gruppe freigegeben: Originalort nicht, Zielordner nur eines Gruppenmitglieds
	_, err = a.Store.Update(func(c *config.Config) error { c.LocalAPI.AllowUser, c.LocalAPI.AllowGroup = "", "nogroup"; return nil })
	must(err)
	must(a.LoadCredentials())
	if _, err := a.restoreGuard(restore.Request{ToOriginal: true, Paths: []string{"/etc"}}); err == nil {
		t.Fatal("Originalort nur mit Gruppe angenommen")
	}
	if _, err := a.restoreGuard(restore.Request{Target: t.TempDir()}); err == nil {
		t.Fatal("Zielordner von root angenommen")
	}
}
