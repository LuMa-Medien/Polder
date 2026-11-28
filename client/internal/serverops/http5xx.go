package serverops

import (
	"bytes"
	"net"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// HTTP-5xx-Details aus den Zugriffsprotokollen, die für Anfragen/s und 5xx-Anteil ohnehin gelesen werden (nur das
// neu Geschriebene). Gemeldet werden je Antwort nur Zeit, Host, Methode, Pfad (ohne Query-String und
// ;Parameter), Status und – falls das Format sie enthält – die Antwortzeit des Upstreams. Client-IP, Benutzer,
// Referer, User-Agent und andere Header verlassen den Server nicht.
const (
	h5Window           = 24 * time.Hour
	maxH5Top           = 100
	maxH5Recent        = 200
	maxH5Keys          = 5000
	maxEventsPerSample = 20000
	maxH5Path          = 300
)

// h5Key: Gruppierung der Top-Liste.
type h5Key struct {
	host, method, path string
	status             int
}

// h5Agg: Anzahl je Stunde (Unix-Stunde) und letzte Antwort.
type h5Agg struct {
	hours  map[int64]int
	lastAt time.Time
}

// h5State hält die 5xx-Antworten der letzten 24 h (geschützt durch Collector.mu).
type h5State struct {
	seen   bool
	source string
	top    map[h5Key]*h5Agg
	recent []api.HTTP5xxEvent // älteste zuerst
}

func (h *h5State) add(events []api.HTTP5xxEvent, now time.Time) {
	if h.top == nil {
		h.top = map[h5Key]*h5Agg{}
	}
	from := now.Add(-h5Window)
	for _, e := range events {
		if e.At.Before(from) {
			continue
		}
		k := h5Key{e.Host, e.Method, e.Path, e.Status}
		a := h.top[k]
		if a == nil {
			if len(h.top) >= maxH5Keys {
				h.shrink()
			}
			a = &h5Agg{hours: map[int64]int{}}
			h.top[k] = a
		}
		a.hours[e.At.Unix()/3600]++
		if e.At.After(a.lastAt) {
			a.lastAt = e.At
		}
		h.recent = append(h.recent, e)
	}
	if len(h.recent) > maxH5Recent {
		sort.SliceStable(h.recent, func(i, j int) bool { return h.recent[i].At.Before(h.recent[j].At) })
		h.recent = append([]api.HTTP5xxEvent(nil), h.recent[len(h.recent)-maxH5Recent:]...)
	}
	h.prune(now)
}

// shrink entfernt die seltenere Hälfte der Gruppen (viele verschiedene Pfade, z. B. durch Scanner).
func (h *h5State) shrink() {
	type kc struct {
		k h5Key
		n int
	}
	list := make([]kc, 0, len(h.top))
	for k, a := range h.top {
		list = append(list, kc{k, a.count()})
	}
	sort.Slice(list, func(i, j int) bool { return list[i].n < list[j].n })
	for _, x := range list[:len(list)/2] {
		delete(h.top, x.k)
	}
}

func (a *h5Agg) count() int {
	n := 0
	for _, v := range a.hours {
		n += v
	}
	return n
}

// prune verwirft, was älter als das Fenster ist.
func (h *h5State) prune(now time.Time) {
	fromHour := now.Add(-h5Window).Unix() / 3600
	for k, a := range h.top {
		for hr := range a.hours {
			if hr < fromHour {
				delete(a.hours, hr)
			}
		}
		if len(a.hours) == 0 {
			delete(h.top, k)
		}
	}
	from := now.Add(-h5Window)
	i := 0
	for i < len(h.recent) && h.recent[i].At.Before(from) {
		i++
	}
	if i > 0 {
		h.recent = append([]api.HTTP5xxEvent(nil), h.recent[i:]...)
	}
}

// snapshot liefert die Details (nil ohne lesbare Zugriffsprotokolle).
func (h *h5State) snapshot(now time.Time) *api.HTTP5xxDetails {
	if !h.seen {
		return nil
	}
	h.prune(now)
	src := h.source
	if src != "nginx" {
		src = "apache"
	}
	d := &api.HTTP5xxDetails{Source: src, WindowHours: int(h5Window / time.Hour), Top: []api.HTTP5xxTop{}, Recent: []api.HTTP5xxEvent{}}
	for k, a := range h.top {
		d.Top = append(d.Top, api.HTTP5xxTop{Host: k.host, Method: k.method, Path: k.path, Status: k.status, Count: a.count(), LastAt: a.lastAt})
	}
	sort.Slice(d.Top, func(i, j int) bool {
		x, y := d.Top[i], d.Top[j]
		switch {
		case x.Count != y.Count:
			return x.Count > y.Count
		case !x.LastAt.Equal(y.LastAt):
			return x.LastAt.After(y.LastAt)
		}
		return x.Host+" "+x.Path+" "+x.Method+strconv.Itoa(x.Status) < y.Host+" "+y.Path+" "+y.Method+strconv.Itoa(y.Status)
	})
	if len(d.Top) > maxH5Top {
		d.Top = d.Top[:maxH5Top]
	}
	for i := len(h.recent) - 1; i >= 0 && len(d.Recent) < maxH5Recent; i-- {
		d.Recent = append(d.Recent, h.recent[i])
	}
	sort.SliceStable(d.Recent, func(i, j int) bool { return d.Recent[i].At.After(d.Recent[j].At) })
	return d
}

// accessLog: Quelle und – falls aus dem Pfad ablesbar – Host eines Zugriffsprotokolls.
type accessLog struct {
	source, host string
}

var logNameJunkRe = regexp.MustCompile(`(?i)(^|[._-])(access|ssl|log)(?:[._-]|$)`)

// accessLogInfo: Plesk /var/www/vhosts/system/<Domain>/logs/(proxy_)access(_ssl)_log → Domain (proxy_ = nginx,
// sonst Apache); /var/log/nginx/<Domain>(-|_|.)access.log → Domain, falls es ein Hostname mit Punkt ist.
func accessLogInfo(root, path string) accessLog {
	p := strings.TrimPrefix(path, root)
	base := filepath.Base(p)
	if rest, ok := strings.CutPrefix(p, "/var/www/vhosts/system/"); ok {
		src := "apache"
		if strings.HasPrefix(base, "proxy_") {
			src = "nginx"
		}
		domain, _, _ := strings.Cut(rest, "/")
		return accessLog{src, validHost(domain)}
	}
	src := "apache"
	if strings.HasPrefix(p, "/var/log/nginx/") {
		src = "nginx"
	}
	name := strings.TrimSuffix(base, ".log")
	for {
		n := logNameJunkRe.ReplaceAllString(name, "$1")
		n = strings.Trim(n, "._-")
		if n == name {
			break
		}
		name = n
	}
	h := ""
	if strings.Contains(name, ".") {
		h = validHost(name)
	}
	return accessLog{src, h}
}

// validHost: Hostname in Kleinbuchstaben (ohne Port); IP-Adressen und Ungültiges → "".
func validHost(h string) string {
	if i := strings.LastIndexByte(h, ':'); i > 0 && !strings.Contains(h[:i], ":") {
		h = h[:i]
	}
	h = strings.ToLower(strings.TrimSuffix(h, "."))
	if h == "" || len(h) > 253 || !domainRe.MatchString(h) || net.ParseIP(h) != nil || strings.Trim(h, "0123456789.") == "" {
		return ""
	}
	return h
}

var (
	logTimeRe    = regexp.MustCompile(`\[(\d{2}/[A-Za-z]{3}/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4})\]`)
	upstreamRe   = regexp.MustCompile(`(?:\burt|upstream_response_time|upstream_time|ups_rt)[=:]\s*"?([0-9.]+(?:\s*[,:]\s*[0-9.]+)*)`)
	httpMethodRe = regexp.MustCompile(`^[A-Z][A-Z_-]{0,15}$`)
)

// parse5xx zerlegt eine Zeile im Common/Combined-Format (auch mit vorangestelltem Host wie vhost_combined:
// „host:443 1.2.3.4 - - [Zeit] "GET /p HTTP/1.1" 502 …“). fileHost gilt, wenn die Zeile keinen Host nennt.
func parse5xx(line []byte, code int, fileHost string, now time.Time) api.HTTP5xxEvent {
	e := api.HTTP5xxEvent{At: truncSecond(now), Host: fileHost, Status: code}
	tm := logTimeRe.FindSubmatchIndex(line)
	if tm != nil {
		if t, err := time.Parse("02/Jan/2006:15:04:05 -0700", string(line[tm[2]:tm[3]])); err == nil {
			e.At = t.UTC()
		}
		// vhost-Format: vor dem Zeitstempel vier Felder (Host[:Port], Client, Ident, Benutzer)
		if f := strings.Fields(string(line[:tm[0]])); len(f) >= 4 {
			if h := validHost(f[0]); h != "" {
				e.Host = h
			}
		}
		line = line[tm[1]:]
	}
	if req, rest, ok := quoted(line); ok {
		parts := strings.Fields(req)
		if len(parts) >= 2 && httpMethodRe.MatchString(parts[0]) {
			e.Method = parts[0]
			e.Path = cleanPath(parts[1])
		}
		if m := upstreamRe.FindSubmatch(rest); m != nil {
			sum, n := 0.0, 0
			for _, v := range strings.FieldsFunc(string(m[1]), func(r rune) bool { return r == ',' || r == ':' || r == ' ' }) {
				if f, err := strconv.ParseFloat(v, 64); err == nil && f >= 0 && f < 1e6 {
					sum += f
					n++
				}
			}
			if n > 0 {
				sum = float64(int64(sum*1000+0.5)) / 1000
				e.UpstreamSeconds = &sum
			}
		}
	}
	return e
}

// quoted: Inhalt der ersten Zeichenkette in Anführungszeichen (\" maskiert) und der Rest dahinter.
func quoted(b []byte) (string, []byte, bool) {
	i := bytes.IndexByte(b, '"')
	if i < 0 {
		return "", nil, false
	}
	for j := i + 1; j < len(b); j++ {
		switch b[j] {
		case '\\':
			j++
		case '"':
			return string(b[i+1 : j]), b[j+1:], true
		}
	}
	return "", nil, false
}

// cleanPath: Pfad ohne Query-String, Fragment und ;Parameter (z. B. jsessionid), höchstens 300 Zeichen;
// absolute Form („http://host/p“) → /p; Ungültiges → "".
func cleanPath(p string) string {
	if i := strings.Index(p, "://"); i > 0 && i < 10 {
		rest := p[i+3:]
		j := strings.IndexByte(rest, '/')
		if j < 0 {
			return "/"
		}
		p = rest[j:]
	}
	if i := strings.IndexAny(p, "?#;"); i >= 0 {
		p = p[:i]
	}
	if p == "*" {
		return p
	}
	if !strings.HasPrefix(p, "/") {
		return ""
	}
	return cleanText(p, maxH5Path)
}

// truncSecond: UTC ohne Bruchteile.
func truncSecond(t time.Time) time.Time { return t.UTC().Truncate(time.Second) }
