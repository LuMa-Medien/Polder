//go:build !windows

package restic

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// Mit RunAs läuft restic unter dem angegebenen Benutzer und ohne den Cache von root.
func TestRunAsDropsRoot(t *testing.T) {
	if os.Geteuid() != 0 {
		t.Skip("nur als root")
	}
	dir, err := os.MkdirTemp("", "polder-runas-")
	if err != nil {
		t.Fatal(err)
	}
	defer os.RemoveAll(dir)
	if err := os.Chmod(dir, 0o777); err != nil {
		t.Fatal(err)
	}
	out := filepath.Join(dir, "out")
	script := filepath.Join(dir, "restic")
	body := "#!/bin/sh\necho \"$(id -u) $* cache=$RESTIC_CACHE_DIR\" > " + out + "\necho '[]'\n"
	if err := os.WriteFile(script, []byte(body), 0o755); err != nil {
		t.Fatal(err)
	}
	r := &Runner{Bin: script, CacheDir: "/var/lib/polder-agent/restic-cache", RunAs: &RunAs{UID: 65534, GID: 65534}}
	if _, err := r.Snapshots(context.Background(), repo); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(out)
	got := strings.TrimSpace(string(b))
	if !strings.HasPrefix(got, "65534 ") || !strings.Contains(got, "--no-cache") || !strings.HasSuffix(got, "cache=") {
		t.Fatalf("restic lief nicht als Benutzer bzw. mit Cache: %q", got)
	}
}
