package filesync

import (
	"context"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"runtime"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

func TestCheckLocalPath(t *testing.T) {
	agentDir := filepath.Join(t.TempDir(), "agent")
	must(t, os.MkdirAll(filepath.Join(agentDir, "config"), 0o755))
	ok := t.TempDir()
	if err := CheckLocalPath(ok, filepath.Join(agentDir, "config")); err != nil {
		t.Fatalf("normaler Ordner abgelehnt: %v", err)
	}
	bad := []string{"relativ", filepath.Join(agentDir, "config"), filepath.Join(agentDir, "config", "x"), agentDir}
	if runtime.GOOS == "windows" {
		bad = append(bad, `C:\`, `C:\Windows`, `C:\Windows\System32`, `c:\program files\Polder`, `C:\ProgramData\Microsoft`, `C:\Users`)
	} else {
		bad = append(bad, "/", "/etc", "/etc/cron.d", "/usr/local/bin", "/root", "/root/.ssh", "/var/lib", "/home", "/boot", "/var/spool/cron")
		if runtime.GOOS == "darwin" {
			bad = append(bad, "/Library/LaunchDaemons", "/System", "/private/etc")
		}
	}
	for _, p := range bad {
		if err := CheckLocalPath(p, filepath.Join(agentDir, "config")); err == nil {
			t.Errorf("%s nicht abgelehnt", p)
		}
	}
}

// Sync-Paare kommen vom Server (Web-Oberfläche, Agent-Token): ein Systemordner wird nicht abgeglichen.
func TestManagerRejectsSystemFolder(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("Unix-Pfade")
	}
	srv := fakeserver.New()
	defer srv.Close()
	rootID := srv.MkdirAll("", "Sync")
	srv.PutFile(rootID, "polder-test-sollte-nicht-entstehen", []byte("x"), time.Now())
	dir := t.TempDir()
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	m := NewManager(ctx, Options{API: api.New(srv.URL(), fakeserver.Token), DataDir: dir, DeviceName: "PC",
		Logger: slog.New(slog.NewTextHandler(io.Discard, nil))})
	defer m.Stop()
	m.Apply([]api.SyncFolder{{ID: "p1", LocalPath: "/etc", RemoteFolderID: rootID}}, 0, 0)
	st := m.Status()
	if len(st) != 1 || st[0].State != "error" || st[0].LastError == "" {
		t.Fatalf("Status: %+v", st)
	}
	time.Sleep(200 * time.Millisecond)
	if _, err := os.Stat("/etc/polder-test-sollte-nicht-entstehen"); err == nil {
		_ = os.Remove("/etc/polder-test-sollte-nicht-entstehen")
		t.Fatal("in /etc geschrieben")
	}
}
