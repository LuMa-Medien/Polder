package serverops

import (
	"bytes"
	"net"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Fehlerprotokolle von nginx, Apache und PHP-FPM: Pfade aus der aktiven Konfiguration (error_log, ErrorLog,
// php-fpm.conf error_log) und den Standardpfaden, keine Suche in Verzeichnisbäumen. Gelesen wird wie bei den
// Zugriffsprotokollen nur das neu Geschriebene (Position je Datei, beim ersten Mal nur merken). Gemeldet werden
// nur Einträge der Ebene error und schwerer, die Meldung bereinigt (Client-Adressen, Referer, Host-Header,
// Query-Strings, Zugangsdaten in URLs und alles, was nach Passwort/Token/Authorization aussieht) und auf 300
// Zeichen gekürzt; die neuesten 100 der letzten 24 h.
const (
	maxErrorEntries = 100
	errorWindow     = 24 * time.Hour
	maxErrMessage   = 300
	maxErrLineScan  = 16 << 10
	maxErrRead      = 1 << 20
	maxErrTotal     = 16 << 20
)

// errLogState: Positionen und gesammelte Einträge (geschützt durch Collector.mu).
type errLogState struct {
	pos     map[string]*logPos
	entries []api.ErrorLogEntry // älteste zuerst
}

var fpmErrorLogRe = regexp.MustCompile(`(?m)^\s*error_log\s*=\s*["']?([^"'\s;]+)`)

// errorLogFiles: Fehlerprotokolle aus der Konfiguration, die Standardpfade und die von PHP-FPM.
func errorLogFiles(root string, w *webConf) []logFile {
	out := &webConf{}
	if w != nil {
		for _, l := range w.errorLogs {
			out.addErrorLog(l.path, l.source)
		}
	}
	if dirExists(root + "/etc/nginx") {
		out.addErrorLog(root+"/var/log/nginx/error.log", "nginx")
	}
	if dirExists(root + "/etc/apache2") {
		out.addErrorLog(root+apacheLogDir(root)+"/error.log", "apache2")
	}
	var confs []string
	for _, g := range []string{"/etc/php/*/fpm/php-fpm.conf", "/opt/plesk/php/*/etc/php-fpm.conf"} {
		m, _ := filepath.Glob(root + g)
		confs = append(confs, m...)
	}
	sort.Strings(confs)
	for _, conf := range confs {
		b, err := readRegular(conf, maxConfSize)
		if err != nil {
			continue
		}
		for _, m := range fpmErrorLogRe.FindAllSubmatch(b, 4) {
			v := string(m[1])
			if v == "syslog" || strings.Contains(v, "$") || strings.HasPrefix(v, "/dev/") {
				continue
			}
			if !filepath.IsAbs(v) {
				v = filepath.Join("/var", v) // relativ zum Präfix von PHP-FPM (Debian: /var)
			}
			out.addErrorLog(root+filepath.Clean(v), "php-fpm")
		}
	}
	std, _ := filepath.Glob(root + "/var/log/php*-fpm.log")
	sort.Strings(std)
	for _, p := range std {
		out.addErrorLog(p, "php-fpm")
	}
	return append([]logFile{}, out.errorLogs...) // nie nil: „keine“ ≠ „noch nicht ermittelt“
}

// readErrorLogs liest das neu Geschriebene der Fehlerprotokolle und merkt die Einträge ab Ebene error.
func (c *Collector) readErrorLogs(now time.Time) {
	c.mu.Lock()
	files := c.errFiles
	c.mu.Unlock()
	if files == nil {
		files = errorLogFiles(c.Root, scanWebConf(c.Root))
		c.mu.Lock()
		c.errFiles = files
		c.mu.Unlock()
	}
	c.mu.Lock()
	if c.errs.pos == nil {
		c.errs.pos = map[string]*logPos{}
	}
	pos := map[string]*logPos{}
	keep := map[string]bool{}
	for _, f := range files {
		keep[f.path] = true
		pos[f.path] = c.errs.pos[f.path]
	}
	c.mu.Unlock()

	limit := min(int64(maxErrRead), max(int64(minLogRead), int64(maxErrTotal)/int64(max(1, len(files)))))
	var found []api.ErrorLogEntry
	for _, f := range files {
		p, complete, _, _, err := readNew(f.path, pos[f.path], limit)
		if err != nil {
			delete(pos, f.path)
			continue
		}
		pos[f.path] = p
		for len(complete) > 0 {
			i := bytes.IndexByte(complete, '\n')
			line := complete[:i]
			complete = complete[i+1:]
			if e, ok := parseErrorLine(f.source, line); ok {
				found = append(found, e)
				if len(found) > 4*maxErrorEntries {
					found = newestEntries(found, maxErrorEntries)
				}
			}
		}
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	c.errs.pos = map[string]*logPos{}
	for k, v := range pos {
		if keep[k] && v != nil {
			c.errs.pos[k] = v
		}
	}
	all := append(append([]api.ErrorLogEntry(nil), c.errs.entries...), found...)
	from := now.Add(-errorWindow)
	kept := all[:0]
	for _, e := range all {
		if !e.At.Before(from) {
			kept = append(kept, e)
		}
	}
	c.errs.entries = newestEntries(kept, maxErrorEntries)
}

// newestEntries: die n neuesten, älteste zuerst.
func newestEntries(list []api.ErrorLogEntry, n int) []api.ErrorLogEntry {
	sort.SliceStable(list, func(i, j int) bool { return list[i].At.Before(list[j].At) })
	if len(list) > n {
		list = list[len(list)-n:]
	}
	return append([]api.ErrorLogEntry(nil), list...)
}

var (
	// 2026/10/17 10:00:00 [error] 1234#1234: *5 Meldung
	nginxErrLineRe = regexp.MustCompile(`^(\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}) \[([a-z]+)\] \d+#\d+: (?:\*\d+ )?(.*)$`)
	// [Sat Oct 17 10:00:00.123456 2026] [proxy_fcgi:error] [pid 1:tid 2] [client 1.2.3.4:5] Meldung
	apacheErrLineRe = regexp.MustCompile(`^\[([A-Za-z]{3} [A-Za-z]{3} [ 0-9]\d \d{2}:\d{2}:\d{2}(?:\.\d+)? \d{4})\] \[(?:[A-Za-z0-9_-]*:)?([a-z0-9]+)\] (.*)$`)
	apachePidRe     = regexp.MustCompile(`^\[pid [^\]]*\]\s*`)
	// [17-Oct-2026 10:00:00] ERROR: Meldung
	fpmErrLineRe = regexp.MustCompile(`^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})(?:\.\d+)?\] ([A-Z]+): (.*)$`)
	severeLevels = map[string]bool{"error": true, "crit": true, "alert": true, "emerg": true}
)

// parseErrorLine erkennt einen Eintrag (Ebene error und schwerer; Folgezeilen und mildere Ebenen → false).
// Die Zeitangaben der Protokolle sind Ortszeit.
func parseErrorLine(source string, line []byte) (api.ErrorLogEntry, bool) {
	if len(line) > maxErrLineScan {
		line = line[:maxErrLineScan]
	}
	s := strings.TrimRight(string(line), "\r")
	var at, level, msg, layout string
	switch source {
	case "nginx":
		m := nginxErrLineRe.FindStringSubmatch(s)
		if m == nil {
			return api.ErrorLogEntry{}, false
		}
		at, level, msg, layout = m[1], m[2], m[3], "2006/01/02 15:04:05"
	case "apache2":
		m := apacheErrLineRe.FindStringSubmatch(s)
		if m == nil {
			return api.ErrorLogEntry{}, false
		}
		at, level, msg, layout = m[1], m[2], apachePidRe.ReplaceAllString(m[3], ""), "Mon Jan _2 15:04:05 2006"
	case "php-fpm":
		m := fpmErrLineRe.FindStringSubmatch(s)
		if m == nil {
			return api.ErrorLogEntry{}, false
		}
		at, level, msg, layout = m[1], strings.ToLower(m[2]), m[3], "02-Jan-2006 15:04:05"
	default:
		return api.ErrorLogEntry{}, false
	}
	if !severeLevels[level] {
		return api.ErrorLogEntry{}, false
	}
	t, err := time.ParseInLocation(layout, at, time.Local)
	if err != nil {
		return api.ErrorLogEntry{}, false
	}
	msg = sanitizeMessage(msg)
	if msg == "" {
		return api.ErrorLogEntry{}, false
	}
	return api.ErrorLogEntry{At: t.UTC(), Source: source, Level: level, Message: msg}, true
}

var (
	// nginx: „, client: 1.2.3.4“, „, host: "…"“, „, referrer: "…"“ (Header bzw. Client-Adresse)
	nginxClientRe  = regexp.MustCompile(`(?i),?\s*\bclient: [^,]*`)
	nginxHeaderRe  = regexp.MustCompile(`(?i),\s*(?:host|referrer|referer|user-agent): "(?:[^"\\]|\\.)*"`)
	apacheClientRe = regexp.MustCompile(`(?i)\[(?:client|remote) [^\]]*\]\s*`)
	// Apache hängt „, referer: https://…“ ans Ende
	apacheRefererRe = regexp.MustCompile(`(?i),\s*referer: \S*\s*$`)
	userinfoRe      = regexp.MustCompile(`([A-Za-z][A-Za-z0-9+.-]{0,20}://)[^/\s@"'<>]*@`)
	authHeaderRe    = regexp.MustCompile(`(?i)\b(proxy-)?(authorization)(\s*[=:]\s*)(?:(?:bearer|basic|digest|token|negotiate|ntlm)\s+)?("[^"]*"|'[^']*'|[^\s,;"']+)`)
	bearerRe        = regexp.MustCompile(`(?i)\b(bearer)\s+[A-Za-z0-9._~+/=-]{6,}`)
	cookieRe        = regexp.MustCompile(`(?i)\b((?:set-)?cookie)(\s*[=:]\s*)[^,"\n]*`)
	credRe          = regexp.MustCompile(`(?i)\b([A-Za-z0-9_.-]*(?:password|passwd|passphrase|pass|pwd|token|secret|api[_-]?key|sessid|session[_-]?id)[A-Za-z0-9_-]*)(\s*[=:]\s*)("[^"]*"|'[^']*'|[^\s&,;"')]+)`)
	queryRe         = regexp.MustCompile(`\?[^\s"'<>]*`)
	ipv4Re          = regexp.MustCompile(`\b\d{1,3}(?:\.\d{1,3}){3}\b`)
	ipv6Re          = regexp.MustCompile(`[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}`)
	spacesRe        = regexp.MustCompile(`\s{2,}`)
)

// sanitizeMessage bereinigt eine Meldung eines Fehlerprotokolls und kürzt sie auf 300 Zeichen.
func sanitizeMessage(s string) string {
	s = cleanText(s, maxErrLineScan)
	s = nginxClientRe.ReplaceAllString(s, "")
	s = nginxHeaderRe.ReplaceAllString(s, "")
	s = apacheClientRe.ReplaceAllString(s, "")
	s = apacheRefererRe.ReplaceAllString(s, "")
	s = userinfoRe.ReplaceAllString(s, "$1")
	s = authHeaderRe.ReplaceAllString(s, "$1$2$3***")
	s = bearerRe.ReplaceAllString(s, "$1 ***")
	s = cookieRe.ReplaceAllString(s, "$1$2***")
	s = credRe.ReplaceAllString(s, "$1$2***")
	s = queryRe.ReplaceAllString(s, "")
	s = ipv4Re.ReplaceAllStringFunc(s, maskPublicIP)
	s = ipv6Re.ReplaceAllStringFunc(s, maskPublicIP)
	s = strings.TrimSpace(spacesRe.ReplaceAllString(s, " "))
	return cleanText(s, maxErrMessage)
}

// maskPublicIP: öffentliche Adressen (mögliche Client-IPs) → •.•.•.• bzw. •:•; Loopback und private Netze
// (Upstreams, Datenbanken) bleiben lesbar.
func maskPublicIP(s string) string {
	ip := net.ParseIP(s)
	if ip == nil || ip.IsLoopback() || ip.IsPrivate() || ip.IsUnspecified() || ip.IsLinkLocalUnicast() {
		return s
	}
	if ip.To4() != nil {
		return "•.•.•.•"
	}
	return "•:•"
}
