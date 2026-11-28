package serverops

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Stichproben der laufenden Abfragen: gleiche Ausführung über mehrere Stichproben zählt einmal, Werte verlassen den
// Server nicht, performance_schema wird nur gelesen (aus → Hinweis), alles nur mit SELECT/SHOW.
func TestDBLoadSamplingAndDigests(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/run/mysqld/mysqld.sock", "")
	var mu sync.Mutex
	processlist := ""
	perfSchema := "0"
	f := &fakeExec{have: map[string]bool{"mariadb": true}}
	f.handler = func(argv []string, out io.Writer) error {
		sql := ""
		for _, a := range argv {
			if strings.HasPrefix(a, "--execute=") {
				sql = strings.TrimPrefix(a, "--execute=")
			}
		}
		mu.Lock()
		defer mu.Unlock()
		switch {
		case sql == "SELECT VERSION()":
			fmt.Fprintln(out, "11.8.3-MariaDB-0+deb13u1")
		case strings.HasPrefix(sql, "SHOW GLOBAL STATUS"):
			fmt.Fprint(out, "Questions\t100\nSlow_queries\t1\nThreads_connected\t6\nUptime\t7200\n")
		case strings.Contains(sql, "information_schema.PROCESSLIST"):
			fmt.Fprint(out, processlist)
		case sql == "SELECT @@GLOBAL.performance_schema":
			fmt.Fprintln(out, perfSchema)
		case strings.Contains(sql, "events_statements_summary_by_digest"):
			fmt.Fprint(out, "C\tYES\n"+
				"D\tshop\tSELECT * FROM `orders` WHERE `customer_id` = ? AND `email` = 'x@example.org'\t1000\t5000000000000\t2000000000000\t12345\n"+
				"D\tNULL\tCOMMIT\t50\t1000000000\t1000000000\t0\n")
		default:
			return fmt.Errorf("unerwartet: %q", sql)
		}
		return nil
	}
	t0 := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	now := t0
	c := &Collector{now: func() time.Time { return now }}
	c.Detector = func() *databases.Detector {
		return &databases.Detector{Exec: f, Root: root, TmpDir: t.TempDir(), TrustSocket: func(string) bool { return true },
			TrustPort: func(int) bool { return false }, Dial: func(string) bool { return false }}
	}
	ctx := context.Background()
	if c.pollDatabases(ctx, now) == nil {
		t.Fatal("keine Instanz")
	}
	sample := func(at time.Time, rows ...string) {
		mu.Lock()
		processlist = strings.Join(rows, "")
		mu.Unlock()
		now = at
		c.TickDBLoad(ctx)
	}
	// ID, USER, DB, TIME, STATE, INFO (Batch-Kodierung: \n als „\n“)
	sample(t0, "7\twp\twordpress\t3\tSending data\tSELECT * FROM wp_posts WHERE ID = 5 AND post_title = 'Geheimer\\nEntwurf'\n",
		"8\twp\twordpress\t1\tUpdating\tUPDATE wp_options SET option_value = 's3cr3t' WHERE option_name = 'api_key'\n")
	sample(t0.Add(30*time.Second), "7\twp\twordpress\t33\tSending data\tSELECT * FROM wp_posts WHERE ID = 5 AND post_title = 'Geheimer\\nEntwurf'\n",
		"9\twp\twordpress\t2\tSending data\tSELECT * FROM wp_posts WHERE ID = 6 AND post_title = 'x'\n")
	sample(t0.Add(60*time.Second), "7\twp\twordpress\t1\tSending data\tSELECT * FROM wp_posts WHERE ID = 7 AND post_title = 'y'\n")

	load := c.dbl.snapshot(now)
	if len(load) != 1 || load[0].Instance != "mysql-default" || load[0].Engine != "mariadb" {
		t.Fatalf("%+v", load)
	}
	st := load[0].Statements
	if st == nil || st.Source != "performance_schema" || st.Status != "off" || len(st.Top) != 0 {
		t.Fatalf("performance_schema aus: %+v", st)
	}
	r := load[0].Running
	if r == nil || r.Samples != 3 || r.IntervalSeconds != 30 || r.ThresholdSeconds != 1 || r.WindowHours != 24 || len(r.Top) != 2 || !r.SampledAt.Equal(now) {
		t.Fatalf("%+v", r)
	}
	top := r.Top[0]
	if top.Text != "SELECT * FROM wp_posts WHERE ID = ? AND post_title = ?" || top.DB != "wordpress" || top.User != "wp" || top.State != "Sending data" ||
		top.Count != 3 || top.TotalSeconds != 36 || top.MaxSeconds != 33 || !top.RunningNow || !top.LastAt.Equal(now) {
		t.Fatalf("%+v", top)
	}
	if u := r.Top[1]; u.Text != "UPDATE wp_options SET option_value = ? WHERE option_name = ?" || u.Count != 1 || u.TotalSeconds != 1 || u.RunningNow {
		t.Fatalf("%+v", u)
	}

	// performance_schema an: gelesen (nach 5 min), Werte auch aus DIGEST_TEXT entfernt
	mu.Lock()
	perfSchema = "1"
	mu.Unlock()
	sample(t0.Add(2 * time.Minute))
	if load = c.dbl.snapshot(now); load[0].Statements.Status != "off" {
		t.Fatal("vor Ablauf von 5 min erneut gelesen")
	}
	sample(t0.Add(6 * time.Minute))
	load = c.dbl.snapshot(now)
	st = load[0].Statements
	if st.Status != "ok" || len(st.Top) != 2 || st.Since == nil || !st.Since.Equal(now.Add(-2*time.Hour)) {
		t.Fatalf("%+v", st)
	}
	d := st.Top[0]
	if d.Text != "SELECT * FROM `orders` WHERE `customer_id` = ? AND `email` = ?" || d.DB != "shop" || d.Calls != 1000 || d.TotalSeconds != 5 ||
		d.MeanSeconds != 0.005 || d.MaxSeconds == nil || *d.MaxSeconds != 2 || d.Rows == nil || *d.Rows != 12345 {
		t.Fatalf("%+v", d)
	}
	if st.Top[1].DB != "" || st.Top[1].Text != "COMMIT" {
		t.Fatalf("%+v", st.Top[1])
	}
	if load[0].Running.Top[0].RunningNow {
		t.Fatal("letzte Stichprobe ohne laufende Abfragen, trotzdem „läuft gerade“")
	}

	b, _ := json.Marshal(load)
	for _, secret := range []string{"Geheimer", "Entwurf", "s3cr3t", "api_key", "x@example.org", "= 5", "= 6"} {
		if strings.Contains(string(b), secret) {
			t.Errorf("Details verraten %q", secret)
		}
	}
	readOnly := regexp.MustCompile(`^(SELECT|SHOW) `)
	for _, call := range f.calls {
		for _, a := range call {
			if sql, ok := strings.CutPrefix(a, "--execute="); ok {
				for _, part := range strings.Split(sql, ";") {
					if part = strings.TrimSpace(part); part != "" && !readOnly.MatchString(part) {
						t.Errorf("nicht nur lesend: %q", part)
					}
				}
				if regexp.MustCompile(`(?i)\b(SET|UPDATE|INSERT|CREATE|INSTALL)\b`).MatchString(sql) {
					t.Errorf("schreibend: %q", sql)
				}
			}
		}
	}

	// Instanz nicht mehr angemeldet → vergessen
	c.setDBTargets(nil, nil)
	c.dbl.keep(nil)
	if got := c.dbl.snapshot(now); len(got) != 0 {
		t.Fatalf("%+v", got)
	}
}

func TestDBLoadBoundsAndWindow(t *testing.T) {
	in := &databases.Instance{ID: "postgresql-16-main", Family: databases.FamilyPostgres, Engine: "postgresql"}
	s := &dbLoadState{}
	t0 := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	var run []databases.Running
	for i := range 250 {
		run = append(run, databases.Running{ID: fmt.Sprint(i), DB: "app", User: "app", Millis: int64(1000 + i), StartMillis: t0.UnixMilli() - int64(i),
			Text: fmt.Sprintf("SELECT * FROM t%d WHERE x = $1", i)})
	}
	s.record(in, run, t0)
	if n := len(s.insts[in.ID].forms); n > dbLoadMaxForms {
		t.Fatalf("%d Formen", n)
	}
	got := s.snapshot(t0)
	if len(got[0].Running.Top) != dbLoadTop || got[0].Running.Top[0].Text != "SELECT * FROM t249 WHERE x = ?" {
		t.Fatalf("%+v", got[0].Running.Top[0])
	}
	// PostgreSQL: gleiche pid mit anderem query_start = neue Ausführung
	s = &dbLoadState{}
	one := func(start, ms int64) []databases.Running {
		return []databases.Running{{ID: "42", DB: "app", User: "app", Millis: ms, StartMillis: start, State: "Lock", Text: "UPDATE konto SET saldo = saldo - 100 WHERE id = 7"}}
	}
	s.record(in, one(1000, 1500), t0)
	s.record(in, one(1000, 31500), t0.Add(30*time.Second))
	s.record(in, one(40000, 2000), t0.Add(60*time.Second))
	e := s.snapshot(t0.Add(time.Minute))[0].Running.Top[0]
	if e.Count != 2 || e.TotalSeconds != 33.5 || e.MaxSeconds != 31.5 || e.State != "Lock" || e.Text != "UPDATE konto SET saldo = saldo - ? WHERE id = ?" {
		t.Fatalf("%+v", e)
	}
	// nach 24 h vergessen
	s.record(in, nil, t0.Add(25*time.Hour))
	r := s.snapshot(t0.Add(25 * time.Hour))[0].Running
	if len(r.Top) != 0 || r.Samples != 1 {
		t.Fatalf("%+v", r)
	}
}

// Große Datenbank-Last und Prozesslisten werden wie die übrigen Listen gekürzt, ohne den gemerkten Stand zu ändern.
func TestFitDetailsCutsLoadLists(t *testing.T) {
	in := &databases.Instance{ID: "mysql-default", Family: databases.FamilyMySQL, Engine: "mysql"}
	c := &Collector{}
	t0 := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	var run []databases.Running
	for i := range 20 {
		run = append(run, databases.Running{ID: fmt.Sprint(i), Millis: 5000, Text: fmt.Sprintf("SELECT x%d, %s FROM t", i, strings.Repeat("spalte, ", 30))})
	}
	c.dbl.record(in, run, t0)
	c.buildDetails(t0)
	full := len(c.details.DbLoad[0].Running.Top)
	d := *c.details
	d.DbLoad = c.dbl.snapshot(t0)
	b := fitDetails(&d, 3000)
	if len(b) > 3000 || !d.Truncated || len(d.DbLoad[0].Running.Top) >= full {
		t.Fatalf("%d Bytes, %d Einträge", len(b), len(d.DbLoad[0].Running.Top))
	}
	if again := c.dbl.snapshot(t0); len(again[0].Running.Top) != full {
		t.Fatal("gemerkter Stand gekürzt")
	}
}
