package serverops

import (
	"bytes"
	"sort"
	"strconv"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// HTTP-Statistik (details.http) aus denselben Zugriffsprotokollen wie Anfragen/s und 5xx (nur das neu
// Geschriebene, siehe readLogs): je Stunde und Host die Zahl der Antworten je Statusgruppe (api.HTTPStatusKeys),
// dazu die häufigsten 4xx (Host, Methode, Pfad, Status) und die letzten 4xx außer 404 (404 kommen massenhaft von
// Scannern und stehen nur gezählt in der Liste der häufigsten). 5xx stehen wie bisher in http5xx. Wie dort verlassen
// nur Zeit, Host, Methode, Pfad ohne Query-String und Status den Server – nie Client-IP, Benutzer, Referer oder
// User-Agent. Gezählt werden die gelesenen Zeilen (bei sehr viel neuem Text nur das Ende, siehe readNew).
const (
	httpWindow    = 24 * time.Hour
	httpTopMax    = 100
	httpRecentMax = 100
	httpHostsMax  = 50
	// httpMaxHosts: so viele Hosts je Stunde einzeln, weitere zählen unter "" (nicht ermittelbar)
	httpMaxHosts = 1000
	httpMaxKeys  = 5000
	// httpMaxParse: höchstens so viele 4xx-Zeilen je Messung vollständig zerlegen (Rest nur gezählt)
	httpMaxParse = 20000
)

// statusIdx: Position einer Statusgruppe in api.HTTPStatusKeys.
var statusIdx = func() map[string]int {
	m := map[string]int{}
	for i, k := range api.HTTPStatusKeys {
		m[k] = i
	}
	return m
}()

type statusCounts [12]int

// statusKey ordnet einen HTTP-Status seiner Gruppe zu (1xx zählen zu 2xx).
func statusKey(code int) string {
	switch {
	case code < 300:
		return "2xx"
	case code < 400:
		return "3xx"
	case code == 404:
		return "404"
	case code == 401 || code == 403:
		return "401_403"
	case code == 429:
		return "429"
	case code == 499:
		return "499"
	case code < 500:
		return "4xx"
	case code == 500, code == 502, code == 503, code == 504:
		return strconv.Itoa(code)
	default:
		return "5xx"
	}
}

// httpState hält die Zähler der letzten 24 h (Stunde → Host → Zähler) und die 4xx-Listen (geschützt durch
// Collector.mu).
type httpState struct {
	seen   bool
	source string
	hours  map[int64]map[string]*statusCounts
	top    map[h5Key]*h5Agg
	recent []api.HTTP5xxEvent // älteste zuerst
}

// httpSample sammelt die Zeilen einer Messung (ohne Sperre), add übernimmt sie.
type httpSample struct {
	counts map[string]*statusCounts
	events []api.HTTP5xxEvent
	parsed int
	hosts  map[string]string // Zwischenspeicher erstes Feld → Host (vhost-Format)
}

func newHTTPSample() *httpSample {
	return &httpSample{counts: map[string]*statusCounts{}, hosts: map[string]string{}}
}

// line zählt eine Zeile; 4xx werden (bis httpMaxParse) für die Listen zerlegt.
func (s *httpSample) line(line []byte, code int, fileHost string, now time.Time) {
	host := fileHost
	if host == "" {
		host = s.lineHost(line)
	}
	c := s.counts[host]
	if c == nil {
		if len(s.counts) >= httpMaxHosts {
			host = ""
			if c = s.counts[""]; c == nil {
				c = &statusCounts{}
				s.counts[""] = c
			}
		} else {
			c = &statusCounts{}
			s.counts[host] = c
		}
	}
	c[statusIdx[statusKey(code)]]++
	if code >= 400 && code < 500 && s.parsed < httpMaxParse {
		s.parsed++
		s.events = append(s.events, parse5xx(line, code, fileHost, now))
	}
}

// lineHost: Host am Zeilenanfang im vhost-Format („host:443 1.2.3.4 - - [Zeit] …“), sonst "".
func (s *httpSample) lineHost(line []byte) string {
	i := bytes.IndexByte(line, ' ')
	if i <= 2 || i > 260 {
		return ""
	}
	tok := line[:i]
	j := bytes.LastIndexByte(tok, ':')
	if j <= 0 || j == len(tok)-1 {
		return ""
	}
	for _, ch := range tok[j+1:] {
		if ch < '0' || ch > '9' {
			return ""
		}
	}
	if h, ok := s.hosts[string(tok)]; ok {
		return h
	}
	h := validHost(string(tok))
	if len(s.hosts) < 2000 {
		s.hosts[string(tok)] = h
	}
	return h
}

// add übernimmt eine Messung (Aufrufer hält Collector.mu).
func (h *httpState) add(s *httpSample, now time.Time) {
	if h.hours == nil {
		h.hours = map[int64]map[string]*statusCounts{}
		h.top = map[h5Key]*h5Agg{}
	}
	if len(s.counts) > 0 {
		hr := now.Unix() / 3600 * 3600
		m := h.hours[hr]
		if m == nil {
			m = map[string]*statusCounts{}
			h.hours[hr] = m
		}
		for host, c := range s.counts {
			dst := m[host]
			if dst == nil {
				if len(m) >= httpMaxHosts {
					host = ""
				}
				if dst = m[host]; dst == nil {
					dst = &statusCounts{}
					m[host] = dst
				}
			}
			for i, v := range c {
				dst[i] += v
			}
		}
	}
	from := now.Add(-httpWindow)
	for _, e := range s.events {
		if e.At.Before(from) || e.Path == "" {
			continue
		}
		k := h5Key{e.Host, e.Method, e.Path, e.Status}
		a := h.top[k]
		if a == nil {
			if len(h.top) >= httpMaxKeys {
				h.shrink()
			}
			a = &h5Agg{hours: map[int64]int{}}
			h.top[k] = a
		}
		a.hours[e.At.Unix()/3600]++
		if e.At.After(a.lastAt) {
			a.lastAt = e.At
		}
		if e.Status != 404 {
			h.recent = append(h.recent, e)
		}
	}
	if len(h.recent) > httpRecentMax {
		sort.SliceStable(h.recent, func(i, j int) bool { return h.recent[i].At.Before(h.recent[j].At) })
		h.recent = append([]api.HTTP5xxEvent(nil), h.recent[len(h.recent)-httpRecentMax:]...)
	}
	h.prune(now)
}

// shrink entfernt die seltenere Hälfte der 4xx-Gruppen.
func (h *httpState) shrink() {
	tmp := h5State{top: h.top}
	tmp.shrink()
}

// prune verwirft, was älter als das Fenster ist.
func (h *httpState) prune(now time.Time) {
	fromHour := now.Add(-httpWindow).Unix() / 3600
	for hr := range h.hours {
		if hr/3600 < fromHour {
			delete(h.hours, hr)
		}
	}
	tmp := h5State{top: h.top, recent: h.recent}
	tmp.prune(now)
	h.recent = tmp.recent
}

// snapshot liefert die Statistik (nil ohne lesbare Zugriffsprotokolle).
func (h *httpState) snapshot(now time.Time) *api.HTTPStats {
	if !h.seen {
		return nil
	}
	h.prune(now)
	src := h.source
	if src != "nginx" {
		src = "apache"
	}
	d := &api.HTTPStats{Source: src, WindowHours: int(httpWindow / time.Hour), Counts: countsMap(statusCounts{}),
		Hosts: []api.HTTPHostStats{}, Hourly: []api.HTTPHour{}, Top: []api.HTTP5xxTop{}, Recent: []api.HTTP5xxEvent{}}
	var total statusCounts
	perHost := map[string]*statusCounts{}
	hours := make([]int64, 0, len(h.hours))
	for hr := range h.hours {
		hours = append(hours, hr)
	}
	sort.Slice(hours, func(i, j int) bool { return hours[i] < hours[j] })
	for _, hr := range hours {
		var hour statusCounts
		for host, c := range h.hours[hr] {
			p := perHost[host]
			if p == nil {
				p = &statusCounts{}
				perHost[host] = p
			}
			for i, v := range c {
				p[i] += v
				hour[i] += v
				total[i] += v
			}
		}
		e := api.HTTPHour{Hour: time.Unix(hr, 0).UTC()}
		for i, k := range api.HTTPStatusKeys {
			e.Total += hour[i]
			if k[0] == '5' {
				e.Err5xx += hour[i]
			} else if k[0] == '4' {
				e.Err4xx += hour[i]
			}
		}
		d.Hourly = append(d.Hourly, e)
	}
	d.Counts = countsMap(total)
	for _, v := range total {
		d.Total += v
	}
	for host, c := range perHost {
		n := 0
		for _, v := range c {
			n += v
		}
		d.Hosts = append(d.Hosts, api.HTTPHostStats{Host: host, Total: n, Counts: countsMap(*c)})
	}
	sort.Slice(d.Hosts, func(i, j int) bool {
		if d.Hosts[i].Total != d.Hosts[j].Total {
			return d.Hosts[i].Total > d.Hosts[j].Total
		}
		return d.Hosts[i].Host < d.Hosts[j].Host
	})
	if len(d.Hosts) > httpHostsMax {
		d.Hosts = d.Hosts[:httpHostsMax]
	}
	tmp := h5State{seen: true, source: h.source, top: h.top, recent: h.recent}
	if s := tmp.snapshot(now); s != nil {
		d.Top = s.Top
		if len(d.Top) > httpTopMax {
			d.Top = d.Top[:httpTopMax]
		}
		d.Recent = s.Recent
		if len(d.Recent) > httpRecentMax {
			d.Recent = d.Recent[:httpRecentMax]
		}
	}
	return d
}

// countsMap: Zähler als Objekt mit allen Statusgruppen.
func countsMap(c statusCounts) map[string]int {
	m := make(map[string]int, len(c))
	for i, k := range api.HTTPStatusKeys {
		m[k] = c[i]
	}
	return m
}
