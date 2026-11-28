package serverops

import (
	"context"
	"math"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Datenbanken: Verbindungen, Abfragen/s und langsame Abfragen je Minute – höchstens einmal pro Minute, streng nur
// lesend über databases.Detector (dieselben Zugangswege wie die Erkennung der Dumps). Die Anmeldung wird gemerkt
// und nur alle 30 Minuten (ohne erreichbare Instanz alle 2 Stunden) bzw. nach einem Fehler neu ermittelt.
const (
	dbRedetect       = 30 * time.Minute
	dbRedetectFailed = 2 * time.Hour
	dbQueryTimeout   = 20 * time.Second
	// dbMinGap: Raten erst ab so viel Abstand zwischen zwei Abfragen
	dbMinGap = 10 * time.Second
)

type dbPrev struct {
	at            time.Time
	queries, slow int64
	slowOK        bool
}

type dbState struct {
	det        *databases.Detector
	instances  []*databases.Instance
	detectedAt time.Time
	retry      time.Duration
	prev       map[string]dbPrev
	lastPoll   time.Time
}

// pollDatabases liefert die Werte aller angemeldeten Instanzen (nil = keine Datenbanken bzw. nicht fällig).
func (c *Collector) pollDatabases(ctx context.Context, now time.Time) []api.DbStatusMetric {
	if c.Detector == nil {
		return nil
	}
	s := &c.db // nur aus TickMinute (eine Goroutine)
	if !s.lastPoll.IsZero() && now.Sub(s.lastPoll) < minuteEvery-5*time.Second {
		return nil
	}
	s.lastPoll = now
	if s.det == nil || now.Sub(s.detectedAt) >= s.retry {
		s.det = c.Detector()
		s.instances = nil
		s.detectedAt = now
		s.retry = dbRedetectFailed
		if s.det == nil {
			c.setDBTargets(nil, nil)
			return nil
		}
		dctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
		for _, in := range s.det.Connect(dctx) {
			if in.Error == "" {
				s.instances = append(s.instances, in)
			}
		}
		cancel()
		if len(s.instances) > 0 {
			s.retry = dbRedetect
		}
		c.setDBTargets(s.det, s.instances)
	}
	if s.prev == nil {
		s.prev = map[string]dbPrev{}
	}
	var out []api.DbStatusMetric
	failed := false
	for _, in := range s.instances {
		qctx, cancel := context.WithTimeout(ctx, dbQueryTimeout)
		st, err := s.det.Status(qctx, in)
		cancel()
		if err != nil {
			failed = true
			c.logger().Debug("Betriebsdaten: Datenbank nicht lesbar", "instanz", in.ID, "err", err)
			continue
		}
		c.setDBUptime(in.ID, st.Uptime)
		at := c.clock()
		m := api.DbStatusMetric{Instance: in.ID, Engine: in.Engine, Connections: st.Connections}
		if p, ok := s.prev[in.ID]; ok {
			if secs := at.Sub(p.at).Seconds(); secs >= dbMinGap.Seconds() && st.Queries >= p.queries {
				qps := math.Round(float64(st.Queries-p.queries)/secs*10) / 10
				m.QueriesPerSecond = &qps
				if st.SlowOK && p.slowOK && st.Slow >= p.slow {
					spm := math.Round(float64(st.Slow-p.slow)/secs*60*100) / 100
					m.SlowQueriesPerMinute = &spm
				}
			}
		}
		s.prev[in.ID] = dbPrev{at: at, queries: st.Queries, slow: st.Slow, slowOK: st.SlowOK}
		out = append(out, m)
	}
	if failed {
		// in 5 Minuten neu anmelden (Passwort geändert, Dienst neu gestartet …)
		s.detectedAt = now.Add(5*time.Minute - s.retry)
	}
	return out
}
