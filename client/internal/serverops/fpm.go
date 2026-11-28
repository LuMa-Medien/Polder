package serverops

import (
	"bytes"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// PHP-FPM aus /proc: Arbeitsprozesse heißen „php-fpm: pool <Name>“, der Hauptprozess „php-fpm: master process (…)“.
// Ein Pool ist eindeutig je Hauptprozess (gleich benannte Pools verschiedener PHP-Versionen zählen getrennt).
// In den Messwerten stehen nur Anzahlen; Pool-Namen (bei Plesk die Domains) erscheinen nur in den Betriebsdetails des
// Eigentümers (Verursacher der Auslastung, procs.go).
var (
	fpmPoolRe   = regexp.MustCompile(`^php-fpm[0-9.]*: pool (\S.*)$`)
	fpmMasterRe = regexp.MustCompile(`^php-fpm[0-9.]*: master process`)
)

// countFPM zählt Pools, Arbeitsprozesse und Hauptprozesse; ohne PHP-FPM nil.
func countFPM(proc string) (*api.PhpFpmMetrics, error) {
	entries, err := os.ReadDir(proc)
	if err != nil {
		return nil, err
	}
	pools := map[string]bool{}
	m := &api.PhpFpmMetrics{}
	for _, e := range entries {
		pid := e.Name()
		if pid == "" || strings.Trim(pid, "0123456789") != "" {
			continue
		}
		cmd := readSmall(filepath.Join(proc, pid, "cmdline"), 512)
		if !strings.HasPrefix(cmd, "php-fpm") {
			continue
		}
		cmd = strings.TrimSpace(strings.ReplaceAll(cmd, "\x00", " "))
		switch {
		case fpmMasterRe.MatchString(cmd):
			m.Masters++
		case fpmPoolRe.MatchString(cmd):
			m.Processes++
			name := fpmPoolRe.FindStringSubmatch(cmd)[1]
			pools[parentPID(filepath.Join(proc, pid, "stat"))+"/"+name] = true
		}
	}
	if m.Masters == 0 && m.Processes == 0 {
		return nil, nil
	}
	m.Pools = len(pools)
	return m, nil
}

// parentPID liest das vierte Feld aus /proc/<pid>/stat (nach dem Programmnamen in Klammern).
func parentPID(statFile string) string {
	s := readSmall(statFile, 1024)
	i := strings.LastIndexByte(s, ')')
	if i < 0 {
		return ""
	}
	f := strings.Fields(s[i+1:])
	if len(f) < 2 {
		return ""
	}
	return f[1]
}

// readSmall liest höchstens max Bytes (Dateien in /proc melden keine Größe).
func readSmall(path string, max int64) string {
	f, err := os.Open(path)
	if err != nil {
		return ""
	}
	defer f.Close()
	var b bytes.Buffer
	_, _ = io.Copy(&b, io.LimitReader(f, max))
	return b.String()
}
