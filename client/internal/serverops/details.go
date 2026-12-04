package serverops

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"slices"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Details („ops.details“, API „Dashboard: Betriebsdetails eines Servers“): Zertifikate, Updates, fehlgeschlagene
// Units, 5xx-Antworten, HTTP-Statistik, Fehlerprotokolle, Datenbank-Last und Verursacher der Auslastung (Prozesse) –
// nur für die Geräteansicht des Eigentümers. Gemeldet bei Änderung
// (höchstens alle 5 Minuten), unverändert alle 30 Minuten; dazwischen fehlt das Feld (= Stand unverändert).
// Höchstens 256 KB: sonst werden die größten Listen gekürzt und truncated gesetzt.
const (
	maxDetailsBytes = 256 << 10
	maxUpdateItems  = 2000
	detailsMinGap   = 5 * time.Minute
	detailsResend   = 30 * time.Minute
)

// buildDetails stellt die Details aus dem gesammelten Stand zusammen (Aufrufer hält c.mu nicht).
func (c *Collector) buildDetails(now time.Time) {
	c.mu.Lock()
	d := &api.OpsDetails{
		TLS:         orEmpty(c.tlsCerts),
		Updates:     orEmpty(c.updateItems),
		FailedUnits: orEmpty(c.failedDetails),
		HTTP5xx:     c.h5.snapshot(now),
		HTTP:        c.http.snapshot(now),
		System:      copySystem(c.system),
		ErrorLog:    []api.ErrorLogEntry{},
		Processes:   c.procDetails,
		Truncated:   c.tlsCut,
	}
	for i := len(c.errs.entries) - 1; i >= 0; i-- {
		d.ErrorLog = append(d.ErrorLog, c.errs.entries[i])
	}
	c.mu.Unlock()
	d.DbLoad = c.dbl.snapshot(now)
	if p := d.Processes; p != nil {
		// Kopie: fitDetails kürzt Listen
		cp := *p
		d.Processes = &cp
	}
	if len(d.Updates) > maxUpdateItems {
		d.Updates, d.Truncated = d.Updates[:maxUpdateItems], true
	}
	if len(d.FailedUnits) > maxFailedDetails {
		d.FailedUnits, d.Truncated = d.FailedUnits[:maxFailedDetails], true
	}
	b := fitDetails(d, maxDetailsBytes)
	sum := sha256.Sum256(b)
	var failed []string
	for _, f := range d.FailedUnits {
		failed = append(failed, f.Unit)
	}
	slices.Sort(failed)
	fsum := sha256.Sum256([]byte(strings.Join(failed, ",")))
	c.mu.Lock()
	c.details, c.detailsKey = d, hex.EncodeToString(sum[:])
	c.detFailed = hex.EncodeToString(fsum[:8])
	c.mu.Unlock()
}

// copySystem: flache Kopie (fitDetails kürzt Listen, der gesammelte Stand bleibt unverändert).
func copySystem(s *api.SystemHealth) *api.SystemHealth {
	if s == nil {
		return nil
	}
	cp := *s
	if s.Kernel != nil {
		k := *s.Kernel
		cp.Kernel = &k
	}
	return &cp
}

func orEmpty[T any](list []T) []T {
	if list == nil {
		return []T{}
	}
	return list
}

// fitDetails kürzt, bis die Meldung höchstens limit Bytes groß ist: jeweils die größte Liste auf die Hälfte
// (die Listen sind nach Wichtigkeit sortiert, gekürzt wird hinten). Liefert das JSON.
func fitDetails(d *api.OpsDetails, limit int) []byte {
	for range 64 {
		b, err := json.Marshal(d)
		if err != nil || len(b) <= limit {
			return b
		}
		d.Truncated = true
		type list struct {
			size int
			cut  func()
		}
		lists := []list{
			{jsonSize(d.TLS), func() { d.TLS = d.TLS[:len(d.TLS)/2] }},
			{jsonSize(d.Updates), func() { d.Updates = d.Updates[:len(d.Updates)/2] }},
			{jsonSize(d.FailedUnits), func() { d.FailedUnits = d.FailedUnits[:len(d.FailedUnits)/2] }},
			{jsonSize(d.ErrorLog), func() { d.ErrorLog = d.ErrorLog[:len(d.ErrorLog)/2] }},
		}
		if h := d.HTTP5xx; h != nil {
			lists = append(lists,
				list{jsonSize(h.Top), func() { h.Top = h.Top[:len(h.Top)/2] }},
				list{jsonSize(h.Recent), func() { h.Recent = h.Recent[:len(h.Recent)/2] }})
		}
		if h := d.HTTP; h != nil {
			lists = append(lists,
				list{jsonSize(h.Top), func() { h.Top = h.Top[:len(h.Top)/2] }},
				list{jsonSize(h.Recent), func() { h.Recent = h.Recent[:len(h.Recent)/2] }},
				list{jsonSize(h.Hosts), func() { h.Hosts = h.Hosts[:len(h.Hosts)/2] }})
		}
		if s := d.System; s != nil {
			lists = append(lists, list{jsonSize(s.Cron), func() { s.Cron = s.Cron[:len(s.Cron)/2] }})
			if k := s.Kernel; k != nil {
				lists = append(lists, list{jsonSize(k.Recent), func() { k.Recent = k.Recent[:len(k.Recent)/2] }})
			}
		}
		if p := d.Processes; p != nil {
			lists = append(lists,
				list{jsonSize(p.Top), func() { p.Top = p.Top[:len(p.Top)/2] }},
				list{jsonSize(p.Groups), func() { p.Groups = p.Groups[:len(p.Groups)/2] }},
				list{jsonSize(p.Peaks), func() { p.Peaks = p.Peaks[:len(p.Peaks)/2] }},
				list{jsonSize(p.Hourly), func() { p.Hourly = p.Hourly[:len(p.Hourly)/2] }})
		}
		for i := range d.DbLoad {
			l := &d.DbLoad[i]
			if st := l.Statements; st != nil {
				lists = append(lists, list{jsonSize(st.Top), func() { st.Top = st.Top[:len(st.Top)/2] }})
			}
			if r := l.Running; r != nil {
				lists = append(lists, list{jsonSize(r.Top), func() { r.Top = r.Top[:len(r.Top)/2] }})
			}
		}
		best := -1
		for i, l := range lists {
			if l.size > 2 && (best < 0 || l.size > lists[best].size) {
				best = i
			}
		}
		if best < 0 {
			return b
		}
		lists[best].cut()
	}
	b, _ := json.Marshal(d)
	return b
}

func jsonSize(v any) int {
	b, err := json.Marshal(v)
	if err != nil {
		return 0
	}
	return len(b)
}

// detailsDue: Details in diese Meldung? Haben sich die fehlgeschlagenen Units geändert, sofort (die Kachel nennt
// sie schon); sonst bei Änderung frühestens detailsMinGap nach der letzten, ohne Änderung nach detailsResend
// (Aufrufer hält c.mu).
func (c *Collector) detailsDue(now time.Time) bool {
	if c.details == nil {
		return false
	}
	if c.detSentAt.IsZero() {
		return true
	}
	if c.detFailed != c.detSentFailed {
		return true
	}
	since := now.Sub(c.detSentAt)
	return since >= detailsResend || (c.detailsKey != c.detSentKey && since >= detailsMinGap)
}
