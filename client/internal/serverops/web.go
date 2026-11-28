package serverops

import (
	"bytes"
	"context"
	"errors"
	"io"
	"math"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Webserver: Anfragen/s aus einer schon vorhandenen Status-Seite auf 127.0.0.1 (nginx stub_status, Apache
// server-status?auto) und Anteil der 5xx-Antworten aus den Zugriffsprotokollen. Am Server wird nichts
// eingerichtet: Fehlt die Status-Seite, kommen die Anfragen/s aus den Protokollen; fehlen beide, fehlt der Wert.
const (
	// statusAgent: User-Agent der eigenen Abrufe (in den Protokollen nicht mitgezählt)
	statusAgent = "polder-agent-status"
	// statusRedetect: ohne Status-Seite erst nach dieser Zeit erneut suchen (jede Suche steht im Protokoll)
	statusRedetect = 6 * time.Hour
	maxStatusBody  = 64 << 10
	// maxLogFiles: höchstens so viele Protokolle (Plesk: je Domain eines); maxLogRead: je Protokoll und Messung
	maxLogFiles   = 500
	maxLogRead    = 8 << 20
	maxLogTotal   = 64 << 20
	minLogRead    = 128 << 10
	logListEvery  = 5 * time.Minute
	statusTimeout = 2 * time.Second
)

// StatusURL ist eine mögliche Status-Seite eines Webservers (kind: nginx | apache).
type StatusURL struct {
	Kind, URL string
}

// defaultStatusURLs: übliche Adressen, nur auf 127.0.0.1. Apache hinter nginx (Plesk) lauscht auf 7080.
var defaultStatusURLs = []StatusURL{
	{"nginx", "http://127.0.0.1/nginx_status"},
	{"nginx", "http://127.0.0.1/stub_status"},
	{"nginx", "http://127.0.0.1/basic_status"},
	{"apache", "http://127.0.0.1/server-status?auto"},
	{"apache", "http://127.0.0.1:7080/server-status?auto"},
	{"apache", "http://127.0.0.1:8080/server-status?auto"},
}

// webState hält Zähler, Protokoll-Positionen und die Summen bis zur nächsten Meldung.
type webState struct {
	status      *StatusURL
	statusFails int
	nextDetect  time.Time
	lastTotal   int64
	lastAt      time.Time
	haveTotal   bool
	active      *int

	logs      map[string]*logPos
	logList   []string
	logListAt time.Time
	logAt     time.Time

	// seit der letzten Meldung
	n, sum, max   float64
	lines, errors float64
	logsSeen      bool
	source        string
}

// logPos: zuletzt gelesene Position eines Protokolls (FileInfo erkennt Rotation).
type logPos struct {
	fi  os.FileInfo
	off int64
}

// take liefert Mittel und Maximum seit dem letzten Aufruf und beginnt neu.
func (w *webState) take() *api.WebMetrics {
	if w.n == 0 {
		return nil
	}
	m := &api.WebMetrics{Source: w.source, RequestsPerSecond: round1(w.sum / w.n), MaxRequestsPerSecond: round1(w.max)}
	if w.logsSeen {
		pct := 0.0
		if w.lines > 0 {
			pct = math.Min(100, w.errors/w.lines*100)
		}
		pct = math.Round(pct*100) / 100
		m.ErrorPercent5xx = &pct
	}
	if w.active != nil {
		a := *w.active
		m.ActiveConnections = &a
	}
	w.n, w.sum, w.max, w.lines, w.errors, w.logsSeen = 0, 0, 0, 0, 0, false
	return m
}

func (w *webState) add(rps float64, source string) {
	if w.n == 0 || rps > w.max {
		w.max = rps
	}
	w.sum += rps
	w.n++
	w.source = source
}

func round1(v float64) float64 { return math.Round(v*10) / 10 }

func (c *Collector) httpClient() *http.Client {
	if c.client == nil {
		c.client = &http.Client{
			Timeout:       statusTimeout,
			Transport:     &http.Transport{Proxy: nil, DisableKeepAlives: true, ResponseHeaderTimeout: statusTimeout},
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		}
	}
	return c.client
}

// sampleWeb misst einmal: Status-Seite (Zähler seit dem Start des Webservers) und neue Protokollzeilen.
func (c *Collector) sampleWeb(ctx context.Context, now time.Time) {
	c.mu.Lock()
	st := c.web.status
	detect := st == nil && !now.Before(c.web.nextDetect)
	c.mu.Unlock()

	var total int64
	var active *int
	var ok bool
	if detect {
		st, total, active, ok = c.detectStatus(ctx)
	} else if st != nil {
		total, active, ok = c.fetchStatus(ctx, *st)
	}
	lines, errs, logsSeen := c.readLogs(now)

	c.mu.Lock()
	defer c.mu.Unlock()
	w := &c.web
	switch {
	case detect && st == nil:
		w.nextDetect = now.Add(statusRedetect)
	case detect:
		w.status, w.statusFails, w.haveTotal = st, 0, false
	case st != nil && !ok:
		w.statusFails++
		if w.statusFails >= 3 {
			w.status, w.haveTotal, w.active = nil, false, nil
			w.nextDetect = now.Add(30 * time.Minute)
		}
	}
	rated := false
	if ok {
		w.statusFails = 0
		w.active = active
		if secs := now.Sub(w.lastAt).Seconds(); w.haveTotal && total >= w.lastTotal && secs > 0 {
			w.add(float64(total-w.lastTotal)/secs, st.Kind)
			rated = true
		}
		w.lastTotal, w.lastAt, w.haveTotal = total, now, true
	}
	if logsSeen {
		secs := now.Sub(w.logAt).Seconds()
		if !w.logAt.IsZero() && secs > 0 {
			w.lines += lines
			w.errors += errs
			w.logsSeen = true
			if !rated && w.status == nil {
				w.add(lines/secs, "logs")
			}
		}
		w.logAt = now
	} else {
		w.logAt = time.Time{}
	}
}

func (c *Collector) statusURLs() []StatusURL {
	if c.StatusURLs != nil {
		return c.StatusURLs
	}
	var out []StatusURL
	for _, u := range defaultStatusURLs {
		// nur Webserver fragen, die installiert sind (jede Anfrage steht in deren Protokoll)
		if dir := map[string]string{"nginx": "/etc/nginx", "apache": "/etc/apache2"}[u.Kind]; dirExists(c.Root + dir) {
			out = append(out, u)
		}
	}
	return out
}

func (c *Collector) detectStatus(ctx context.Context) (*StatusURL, int64, *int, bool) {
	for _, u := range c.statusURLs() {
		if total, active, ok := c.fetchStatus(ctx, u); ok {
			found := u
			return &found, total, active, true
		}
	}
	return nil, 0, nil, false
}

// fetchStatus ruft eine Status-Seite ab (nur 127.0.0.1, ohne Proxy und Weiterleitungen, Antwort begrenzt).
func (c *Collector) fetchStatus(ctx context.Context, u StatusURL) (total int64, active *int, ok bool) {
	rctx, cancel := context.WithTimeout(ctx, statusTimeout)
	defer cancel()
	req, err := http.NewRequestWithContext(rctx, http.MethodGet, u.URL, nil)
	if err != nil {
		return 0, nil, false
	}
	req.Header.Set("User-Agent", statusAgent)
	res, err := c.httpClient().Do(req)
	if err != nil {
		return 0, nil, false
	}
	defer res.Body.Close()
	body, err := io.ReadAll(io.LimitReader(res.Body, maxStatusBody))
	if err != nil || res.StatusCode != http.StatusOK {
		return 0, nil, false
	}
	if u.Kind == "nginx" {
		return parseStubStatus(body)
	}
	return parseApacheStatus(body)
}

var (
	stubActiveRe   = regexp.MustCompile(`(?m)^Active connections:\s*(\d+)`)
	stubCountersRe = regexp.MustCompile(`(?m)^\s*(\d+)\s+(\d+)\s+(\d+)\s*$`)
	apacheTotalRe  = regexp.MustCompile(`(?m)^Total Accesses:\s*(\d+)`)
	apacheBusyRe   = regexp.MustCompile(`(?m)^BusyWorkers:\s*(\d+)`)
)

// parseStubStatus liest nginx stub_status („Active connections: …“, „accepts handled requests“).
func parseStubStatus(b []byte) (int64, *int, bool) {
	am := stubActiveRe.FindSubmatch(b)
	cm := stubCountersRe.FindSubmatch(b)
	if am == nil || cm == nil {
		return 0, nil, false
	}
	total, err := strconv.ParseInt(string(cm[3]), 10, 64)
	active, err2 := strconv.Atoi(string(am[1]))
	if err != nil || err2 != nil {
		return 0, nil, false
	}
	return total, &active, true
}

// parseApacheStatus liest Apache server-status?auto („Total Accesses“, „BusyWorkers“).
func parseApacheStatus(b []byte) (int64, *int, bool) {
	tm := apacheTotalRe.FindSubmatch(b)
	if tm == nil {
		return 0, nil, false
	}
	total, err := strconv.ParseInt(string(tm[1]), 10, 64)
	if err != nil {
		return 0, nil, false
	}
	var active *int
	if bm := apacheBusyRe.FindSubmatch(b); bm != nil {
		if n, err := strconv.Atoi(string(bm[1])); err == nil {
			active = &n
		}
	}
	return total, active, true
}

// logFiles: Zugriffsprotokolle ohne Doppelzählung. Plesk: je Domain die des vorgeschalteten nginx
// (proxy_access*_log), sonst die von Apache; ohne Plesk die von nginx, sonst die von Apache.
func logFiles(root string) []string {
	var files []string
	dirs, _ := filepath.Glob(root + "/var/www/vhosts/system/*/logs")
	sort.Strings(dirs)
	for _, d := range dirs {
		set := globFiles(d, "proxy_access_log", "proxy_access_ssl_log")
		if len(set) == 0 {
			set = globFiles(d, "access_log", "access_ssl_log")
		}
		files = append(files, set...)
	}
	nginx, _ := filepath.Glob(root + "/var/log/nginx/*access*.log")
	apache, _ := filepath.Glob(root + "/var/log/apache2/*access*.log")
	switch {
	case len(dirs) > 0:
		files = append(files, nginx...) // Plesk: Standard-Server von nginx (Aufrufe per IP)
	case len(nginx) > 0:
		files = append(files, nginx...)
	default:
		files = append(files, apache...)
	}
	sort.Strings(files)
	if len(files) > maxLogFiles {
		files = files[:maxLogFiles]
	}
	return files
}

func globFiles(dir string, names ...string) []string {
	var out []string
	for _, n := range names {
		if fi, err := os.Stat(filepath.Join(dir, n)); err == nil && fi.Mode().IsRegular() {
			out = append(out, filepath.Join(dir, n))
		}
	}
	return out
}

// readLogs zählt die seit der letzten Messung angehängten Zeilen und 5xx-Antworten aller Protokolle und sammelt
// die 5xx-Antworten sowie die HTTP-Statistik (httpstats.go) für die Details. seen = es gibt lesbare Protokolle
// (sonst kein 5xx-Anteil).
func (c *Collector) readLogs(now time.Time) (lines, errs float64, seen bool) {
	c.mu.Lock()
	w := &c.web
	if w.logs == nil {
		w.logs = map[string]*logPos{}
	}
	if w.logList == nil || now.Sub(w.logListAt) >= logListEvery {
		w.logList, w.logListAt = logFiles(c.Root), now
		keep := map[string]bool{}
		for _, f := range w.logList {
			keep[f] = true
		}
		for f := range w.logs {
			if !keep[f] {
				delete(w.logs, f)
			}
		}
	}
	list := append([]string(nil), w.logList...)
	pos := map[string]*logPos{}
	for k, v := range w.logs {
		pos[k] = v
	}
	c.mu.Unlock()

	// je Datei höchstens maxLogRead, zusammen höchstens maxLogTotal (viele Domains: weniger je Datei)
	limit := min(int64(maxLogRead), max(int64(minLogRead), int64(maxLogTotal)/int64(max(1, len(list)))))
	var events []api.HTTP5xxEvent
	sample := newHTTPSample()
	source := ""
	for _, f := range list {
		lf := accessLogInfo(c.Root, f)
		p, l, e, err := readLog(f, pos[f], limit, func(line []byte, code int) {
			sample.line(line, code, lf.host, now)
			if code >= 500 && len(events) < maxEventsPerSample {
				events = append(events, parse5xx(line, code, lf.host, now))
			}
		})
		if err != nil {
			continue
		}
		seen = true
		if source != "nginx" {
			source = lf.source
		}
		pos[f] = p
		lines += l
		errs += e
	}
	c.mu.Lock()
	for _, f := range list {
		if p := pos[f]; p != nil {
			c.web.logs[f] = p
		}
	}
	c.h5.seen, c.h5.source = seen, source
	c.h5.add(events, now)
	c.http.seen, c.http.source = seen, source
	c.http.add(sample, now)
	c.mu.Unlock()
	return lines, errs, seen
}

// readNew liest die neuen vollständigen Zeilen eines Protokolls. Beim ersten Mal nur die Position merken;
// rotiert (andere Datei bzw. kürzer) → von vorn. Mehr als limit Bytes neu: nur das Ende (tail = true; delta =
// Länge des neu Geschriebenen).
func readNew(path string, prev *logPos, limit int64) (pos *logPos, complete []byte, tail bool, delta int64, err error) {
	f, err := openFile(path)
	if err != nil {
		return nil, nil, false, 0, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		return nil, nil, false, 0, errors.New("kein Protokoll")
	}
	size := fi.Size()
	if prev == nil {
		return &logPos{fi: fi, off: size}, nil, false, 0, nil
	}
	off := prev.off
	if !os.SameFile(prev.fi, fi) || size < off {
		off = 0
	}
	delta = size - off
	if delta <= 0 {
		return &logPos{fi: fi, off: off}, nil, false, 0, nil
	}
	start := off
	if delta > limit {
		start = size - limit
	}
	buf := make([]byte, size-start)
	n, err := f.ReadAt(buf, start)
	if err != nil && !errors.Is(err, io.EOF) {
		return nil, nil, false, 0, err
	}
	buf = buf[:n]
	if start > off {
		// mitten in einer Zeile begonnen: bis zum nächsten Zeilenende überspringen
		if i := bytes.IndexByte(buf, '\n'); i >= 0 {
			buf = buf[i+1:]
		} else {
			buf = nil
		}
	}
	last := bytes.LastIndexByte(buf, '\n')
	if last < 0 {
		// noch keine vollständige Zeile: später weiterlesen (außer bei übergroßem Rest)
		if start > off {
			return &logPos{fi: fi, off: size}, nil, false, 0, nil
		}
		return &logPos{fi: fi, off: off}, nil, false, 0, nil
	}
	complete = buf[:last+1]
	newOff := start + int64(n-len(buf)) + int64(last+1)
	return &logPos{fi: fi, off: newOff}, complete, start > off, delta, nil
}

// readLog zählt die neuen Zeilen und 5xx-Antworten eines Zugriffsprotokolls (onLine je gezählter Zeile, darf nil sein).
// Nur das Ende gelesen: Zähler auf die ganze neue Länge hochrechnen (die Details enthalten nur Gelesenes).
func readLog(path string, prev *logPos, limit int64, onLine func(line []byte, code int)) (*logPos, float64, float64, error) {
	pos, complete, tail, delta, err := readNew(path, prev, limit)
	if err != nil || len(complete) == 0 {
		return pos, 0, 0, err
	}
	lines, errs := countLog(complete, onLine)
	if tail {
		factor := float64(delta) / float64(len(complete))
		return pos, lines * factor, errs * factor, nil
	}
	return pos, lines, errs, nil
}

var agentMarker = []byte(statusAgent)

// countLog zählt Zeilen und 5xx-Antworten (Common/Combined Log Format: Status nach der Anfrage in Anführungszeichen)
// und ruft onLine (darf nil sein) für jede gezählte Zeile. Eigene Abrufe der Status-Seite zählen nicht.
func countLog(b []byte, onLine func(line []byte, code int)) (lines, errs float64) {
	for len(b) > 0 {
		i := bytes.IndexByte(b, '\n')
		line := b
		if i >= 0 {
			line, b = b[:i], b[i+1:]
		} else {
			b = nil
		}
		if len(line) == 0 || bytes.Contains(line, agentMarker) {
			continue
		}
		code := statusCode(line)
		if code == 0 {
			continue
		}
		lines++
		if code >= 500 && code <= 599 {
			errs++
		}
		if onLine != nil {
			onLine(line, code)
		}
	}
	return lines, errs
}

// statusCode: dreistellige Zahl nach dem ersten unmaskierten `" ` (Ende der Anfragezeile; nginx und Apache
// schreiben Anführungszeichen in der Anfrage als \"), sonst 0.
func statusCode(line []byte) int {
	for k := 0; k < 8; k++ {
		i := bytes.Index(line, []byte(`" `))
		if i < 0 || i+5 > len(line) {
			return 0
		}
		if i > 0 && line[i-1] == '\\' {
			line = line[i+2:]
			continue
		}
		d := line[i+2 : i+5]
		if d[0] >= '1' && d[0] <= '5' && d[1] >= '0' && d[1] <= '9' && d[2] >= '0' && d[2] <= '9' && (i+5 == len(line) || line[i+5] == ' ') {
			return int(d[0]-'0')*100 + int(d[1]-'0')*10 + int(d[2]-'0')
		}
		line = line[i+2:]
	}
	return 0
}

func dirExists(p string) bool {
	fi, err := os.Stat(p)
	return err == nil && fi.IsDir()
}
