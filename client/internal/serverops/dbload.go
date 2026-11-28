package serverops

import (
	"context"
	"crypto/sha256"
	"math"
	"sort"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Datenbank-Last (details.dbLoad): Welche Abfragen belasten die Datenbank?
//   - Stichprobe alle 30 s: Abfragen, die gerade seit ≥ 1 s laufen (MySQL information_schema.PROCESSLIST,
//     PostgreSQL pg_stat_activity), zusammengefasst je Abfrageform, Datenbank und Benutzer über 24 h (Stundeneimer).
//   - Alle 5 min, wenn die Instanz sie schon führt: performance_schema bzw. pg_stat_statements (teuerste
//     Abfrageformen seit Start/Reset). Ist die Quelle aus, steht in status, was fehlt – eingeschaltet wird nichts.
//
// Nur lesend über dieselben Anmeldungen wie die Zähler (pollDatabases); kurze Zeitlimits, begrenzter Speicher
// (dbLoadMaxForms je Instanz). Jeder Text wird vor dem Speichern normalisiert (normalizeSQL) – Werte, Client-
// Adressen und Zugangsdaten verlassen den Server nie.
const (
	dbSampleEvery    = 30 * time.Second
	dbSampleTimeout  = 8 * time.Second
	dbDigestEvery    = 5 * time.Minute
	dbDigestTimeout  = 15 * time.Second
	dbLoadWindow     = 24 * time.Hour
	dbLoadMaxForms   = 200
	dbLoadTop        = 20
	dbLabelMax       = 64
	dbSameExecSlack  = 2500 * time.Millisecond
	dbLoadMaxSamples = int(dbLoadWindow / dbSampleEvery)
)

// dbTarget: angemeldete Instanz für die Stichproben (von pollDatabases übernommen).
type dbTarget struct {
	det *databases.Detector
	ins []*databases.Instance
	// uptime je Instanz (MySQL) aus der letzten Zählerabfrage
	uptime map[string]int64
}

type dbHour struct {
	hour  int64 // Unix-Sekunden des Stundenbeginns
	count int
	sumMs int64
	maxMs int64
}

type dbForm struct {
	text, db, user, state string
	hours                 []dbHour
	lastAt                time.Time
}

// dbExec: eine laufende Ausführung (für „dieselbe Ausführung wie in der letzten Stichprobe“).
type dbExec struct {
	key     [32]byte
	startMs int64
	durMs   int64
}

type dbInstLoad struct {
	engine     string
	forms      map[[32]byte]*dbForm
	running    map[string]dbExec
	samples    []time.Time
	sampledAt  time.Time
	stmts      *api.DbStatementStats
	digestAt   time.Time
	digestFail bool
}

type dbLoadState struct {
	mu    sync.Mutex
	insts map[string]*dbInstLoad
	order []string // gemeldete Instanzen in Reihenfolge der Erkennung
}

// setDBTargets übernimmt die angemeldeten Instanzen (Aufrufer hält c.mu nicht).
func (c *Collector) setDBTargets(det *databases.Detector, ins []*databases.Instance) {
	c.mu.Lock()
	defer c.mu.Unlock()
	t := &dbTarget{det: det, ins: append([]*databases.Instance(nil), ins...), uptime: map[string]int64{}}
	if c.dbTarget != nil {
		for k, v := range c.dbTarget.uptime {
			t.uptime[k] = v
		}
	}
	c.dbTarget = t
}

func (c *Collector) setDBUptime(id string, v int64) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.dbTarget != nil && v > 0 {
		c.dbTarget.uptime[id] = v
	}
}

// TickDBLoad nimmt eine Stichprobe der laufenden Abfragen und liest ggf. die Statistik je Abfrageform.
func (c *Collector) TickDBLoad(ctx context.Context) {
	c.mu.Lock()
	t := c.dbTarget
	c.mu.Unlock()
	if t == nil || t.det == nil {
		// keine Datenbank (mehr) angemeldet: alten Stand nicht weiter melden
		c.dbl.keep(nil)
		return
	}
	ids := make([]string, 0, len(t.ins))
	for _, in := range t.ins {
		ids = append(ids, in.ID)
		qctx, cancel := context.WithTimeout(ctx, dbSampleTimeout)
		run, err := t.det.RunningQueries(qctx, in)
		cancel()
		now := c.clock()
		if err != nil {
			c.logger().Debug("Betriebsdaten: laufende Abfragen nicht lesbar", "instanz", in.ID, "err", err)
		} else {
			c.dbl.record(in, run, now)
		}
		if c.dbl.digestDue(in.ID, now) {
			c.mu.Lock()
			up := t.uptime[in.ID]
			c.mu.Unlock()
			dctx, cancel := context.WithTimeout(ctx, dbDigestTimeout)
			res, err := t.det.Digests(dctx, in, now, up)
			cancel()
			c.dbl.recordDigests(in, res, err, c.clock())
		}
	}
	c.dbl.keep(ids)
}

func (s *dbLoadState) inst(in *databases.Instance) *dbInstLoad {
	if s.insts == nil {
		s.insts = map[string]*dbInstLoad{}
	}
	l := s.insts[in.ID]
	if l == nil {
		l = &dbInstLoad{forms: map[[32]byte]*dbForm{}, running: map[string]dbExec{}}
		s.insts[in.ID] = l
		s.order = append(s.order, in.ID)
	}
	l.engine = in.Engine
	return l
}

// keep vergisst Instanzen, die nicht mehr angemeldet sind.
func (s *dbLoadState) keep(ids []string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	want := map[string]bool{}
	for _, id := range ids {
		want[id] = true
	}
	order := s.order[:0]
	for _, id := range s.order {
		if want[id] {
			order = append(order, id)
		} else {
			delete(s.insts, id)
		}
	}
	s.order = order
}

func (s *dbLoadState) digestDue(id string, now time.Time) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	l := s.insts[id]
	if l == nil {
		return true
	}
	gap := dbDigestEvery
	if l.digestFail {
		gap = 30 * time.Minute
	}
	return l.digestAt.IsZero() || now.Sub(l.digestAt) >= gap
}

// record übernimmt eine Stichprobe: neue Ausführungen zählen einmal, weiterlaufende verlängern ihre Laufzeit.
func (s *dbLoadState) record(in *databases.Instance, run []databases.Running, now time.Time) {
	mysql := in.Family != databases.FamilyPostgres
	s.mu.Lock()
	defer s.mu.Unlock()
	l := s.inst(in)
	l.sampledAt = now
	l.samples = append(l.samples, now)
	cut := now.Add(-dbLoadWindow)
	for len(l.samples) > 0 && (l.samples[0].Before(cut) || len(l.samples) > dbLoadMaxSamples) {
		l.samples = l.samples[1:]
	}
	hour := now.Truncate(time.Hour).Unix()
	nowMs := now.UnixMilli()
	next := make(map[string]dbExec, len(run))
	for _, r := range run {
		text := normalizeSQL(r.Text, mysql)
		if text == "" {
			continue
		}
		db, user, state := cleanLabel(r.DB, dbLabelMax), cleanLabel(r.User, dbLabelMax), cleanLabel(r.State, dbLabelMax)
		key := sha256.Sum256([]byte(db + "\x00" + user + "\x00" + text))
		start := r.StartMillis
		if start == 0 {
			start = nowMs - r.Millis
		}
		f := l.forms[key]
		if f == nil {
			if len(l.forms) >= dbLoadMaxForms {
				l.evict(cut)
			}
			f = &dbForm{text: text, db: db, user: user}
			l.forms[key] = f
		}
		f.state, f.lastAt = state, now
		prev, seen := l.running[r.ID]
		same := seen && prev.key == key && abs64(prev.startMs-start) <= dbSameExecSlack.Milliseconds()
		add, cnt, dur := r.Millis, 1, r.Millis
		if same {
			add, cnt, dur = max(0, r.Millis-prev.durMs), 0, max(r.Millis, prev.durMs)
			start = prev.startMs
		}
		f.add(hour, cnt, add, dur)
		next[r.ID] = dbExec{key: key, startMs: start, durMs: dur}
	}
	l.running = next
}

func (f *dbForm) add(hour int64, count int, addMs, durMs int64) {
	if n := len(f.hours); n == 0 || f.hours[n-1].hour != hour {
		f.hours = append(f.hours, dbHour{hour: hour})
	}
	h := &f.hours[len(f.hours)-1]
	h.count += count
	h.sumMs += addMs
	h.maxMs = max(h.maxMs, durMs)
}

// evict entfernt abgelaufene Formen, sonst die mit der geringsten Gesamtzeit (Aufrufer hält s.mu).
func (l *dbInstLoad) evict(cut time.Time) {
	var worst [32]byte
	worstMs := int64(math.MaxInt64)
	for k, f := range l.forms {
		f.prune(cut)
		if len(f.hours) == 0 {
			delete(l.forms, k)
			continue
		}
		if ms := f.total(); ms < worstMs {
			worst, worstMs = k, ms
		}
	}
	if len(l.forms) >= dbLoadMaxForms {
		delete(l.forms, worst)
	}
}

func (f *dbForm) prune(cut time.Time) {
	c := cut.Truncate(time.Hour).Unix()
	i := 0
	for i < len(f.hours) && f.hours[i].hour < c {
		i++
	}
	f.hours = f.hours[i:]
}

func (f *dbForm) total() int64 {
	var ms int64
	for _, h := range f.hours {
		ms += h.sumMs
	}
	return ms
}

func (s *dbLoadState) recordDigests(in *databases.Instance, res databases.DigestResult, err error, now time.Time) {
	mysql := in.Family != databases.FamilyPostgres
	s.mu.Lock()
	defer s.mu.Unlock()
	l := s.inst(in)
	l.digestAt = now
	l.digestFail = err != nil
	if err != nil {
		return
	}
	st := &api.DbStatementStats{Source: res.Source, Status: res.Status, Since: res.Since, CheckedAt: now.UTC().Truncate(time.Second), Top: []api.DbStatement{}}
	for _, d := range res.Top {
		text := normalizeSQL(d.Text, mysql)
		if text == "" {
			continue
		}
		e := api.DbStatement{Text: text, DB: cleanLabel(d.DB, dbLabelMax), User: cleanLabel(d.User, dbLabelMax), Calls: d.Calls,
			TotalSeconds: round3(d.TotalMs / 1000), Rows: d.Rows}
		if d.Calls > 0 {
			e.MeanSeconds = round3(d.TotalMs / 1000 / float64(d.Calls))
		}
		if d.MaxMs != nil {
			v := round3(*d.MaxMs / 1000)
			e.MaxSeconds = &v
		}
		st.Top = append(st.Top, e)
		if len(st.Top) >= dbLoadTop {
			break
		}
	}
	l.stmts = st
}

// snapshot liefert die Last aller Instanzen für die Details.
func (s *dbLoadState) snapshot(now time.Time) []api.DbLoadDetail {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := []api.DbLoadDetail{}
	cut := now.Add(-dbLoadWindow)
	for _, id := range s.order {
		l := s.insts[id]
		if l == nil {
			continue
		}
		d := api.DbLoadDetail{Instance: id, Engine: l.engine}
		if l.stmts != nil {
			// Kopie: fitDetails kürzt die Listen
			st := *l.stmts
			d.Statements = &st
		}
		if !l.sampledAt.IsZero() {
			at := l.sampledAt.UTC().Truncate(time.Second)
			samples := 0
			for _, t := range l.samples {
				if !t.Before(cut) {
					samples++
				}
			}
			r := &api.DbRunningStats{IntervalSeconds: int(dbSampleEvery / time.Second), ThresholdSeconds: databases.RunningMinSeconds,
				WindowHours: int(dbLoadWindow / time.Hour), Samples: samples, SampledAt: &at, Top: []api.DbRunningStatement{}}
			active := map[[32]byte]bool{}
			for _, e := range l.running {
				active[e.key] = true
			}
			type ranked struct {
				e   api.DbRunningStatement
				sum int64
			}
			var list []ranked
			for k, f := range l.forms {
				f.prune(cut)
				if len(f.hours) == 0 {
					delete(l.forms, k)
					continue
				}
				e := api.DbRunningStatement{Text: f.text, DB: f.db, User: f.user, State: f.state, LastAt: f.lastAt.UTC().Truncate(time.Second), RunningNow: active[k]}
				var sum, mx int64
				for _, h := range f.hours {
					e.Count += h.count
					sum += h.sumMs
					mx = max(mx, h.maxMs)
				}
				e.TotalSeconds, e.MaxSeconds = round3(float64(sum)/1000), round3(float64(mx)/1000)
				list = append(list, ranked{e, sum})
			}
			sort.Slice(list, func(i, j int) bool {
				if list[i].sum != list[j].sum {
					return list[i].sum > list[j].sum
				}
				return list[i].e.LastAt.After(list[j].e.LastAt)
			})
			for i := 0; i < len(list) && i < dbLoadTop; i++ {
				r.Top = append(r.Top, list[i].e)
			}
			d.Running = r
		}
		if d.Statements == nil && d.Running == nil {
			continue
		}
		out = append(out, d)
	}
	return out
}

func round3(v float64) float64 { return math.Round(v*1000) / 1000 }

func abs64(v int64) int64 {
	if v < 0 {
		return -v
	}
	return v
}
