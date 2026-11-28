//go:build linux

package serverops

import (
	"os"
	"path/filepath"
	"syscall"
	"testing"
	"time"
)

// Eine untergeschobene FIFO (als Protokoll, Konfiguration oder Zertifikat) darf die Messung nicht anhalten.
func TestFIFODoesNotBlock(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/nginx/nginx.conf", "http {\n include /etc/nginx/conf.d/*.conf;\n include /etc/nginx/sites-enabled/*;\n}\n")
	write(t, root+"/etc/nginx/sites-enabled/app", "ssl_certificate /srv/fifo.pem;\n")
	for _, p := range []string{root + "/srv/fifo.pem", root + "/etc/nginx/conf.d/fifo.conf", root + "/var/log/nginx/access.log"} {
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := syscall.Mkfifo(p, 0o644); err != nil {
			t.Skip("mkfifo nicht möglich:", err)
		}
	}
	done := make(chan struct{})
	go func() {
		defer close(done)
		if rep, _, _ := collectTLS(root, nil); rep != nil {
			t.Error("FIFO als Zertifikat gezählt")
		}
		if _, _, _, err := readLog(root+"/var/log/nginx/access.log", nil, maxLogRead, nil); err == nil {
			t.Error("FIFO als Protokoll gelesen")
		}
	}()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("FIFO blockiert die Messung")
	}
}
