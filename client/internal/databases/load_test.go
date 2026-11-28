package databases

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strings"
	"testing"
	"time"
)

func TestParseRunning(t *testing.T) {
	my := parseMySQLRunning([][]string{
		{"7", "wp", "wordpress", "12", "Sending data", "SELECT 1"},
		{"8", "wp", mysqlNullMarker, "3", mysqlNullMarker, "SELECT 2"},
		{"9", "wp", "x", "0", "", "SELECT 3"},       // zu kurz
		{"10", "wp", "x", "5", "", mysqlNullMarker}, // ohne Text
		{"11", "wp", "x", "kaputt", "", "SELECT 4"}, // keine Zahl
		{"12", "wp", "x", "5", ""},                  // zu wenige Spalten
	})
	if len(my) != 2 || my[0] != (Running{ID: "7", User: "wp", DB: "wordpress", Millis: 12000, State: "Sending data", Text: "SELECT 1"}) || my[1].DB != "" || my[1].State != "" {
		t.Fatalf("%+v", my)
	}
	pg := parsePGRunning([][]string{
		{"4711", "app", "web", "2500", "1762596000000", "Lock", "UPDATE t SET x = $1"},
		{"4712", "app", "web", "900", "1762596000000", "", "SELECT 1"},
		{"4713", "app", "other", "5000", "1762596000000", "", "<insufficient privilege>"},
	})
	if len(pg) != 1 || pg[0] != (Running{ID: "4711", DB: "app", User: "web", Millis: 2500, StartMillis: 1762596000000, State: "Lock", Text: "UPDATE t SET x = $1"}) {
		t.Fatalf("%+v", pg)
	}
}

// pg_stat_statements: nur gelesen, wenn geladen und angelegt; sonst sagt der Zustand, was fehlt.
func TestPGDigests(t *testing.T) {
	check := ""
	stmtErr := error(nil)
	f := &fakeExec{have: map[string]bool{"psql": true}}
	var sqls []string
	f.handler = func(argv, env []string, out io.Writer) error {
		if !strings.Contains(strings.Join(env, " "), "default_transaction_read_only=on") {
			t.Errorf("ohne nur lesende Sitzung: %v", env)
		}
		sql := argv[len(argv)-1]
		sqls = append(sqls, sql)
		switch {
		case sql == sqlPGStatementsCheck:
			fmt.Fprint(out, check)
		case strings.Contains(sql, "pg_stat_statements s"):
			if stmtErr != nil {
				return stmtErr
			}
			fmt.Fprint(out, strings.Join([]string{"shop", "web", "120", "6000.5", "900.25", "4000", "SELECT * FROM orders WHERE id = $1", "1762500000"}, pgFieldSep)+pgRecordSep+
				strings.Join([]string{"", "", "x", "1", "1", "1", "kaputt", ""}, pgFieldSep)+pgRecordSep)
		default:
			return fmt.Errorf("unerwartet: %q", sql)
		}
		return nil
	}
	d := &Detector{Exec: f, TmpDir: t.TempDir()}
	in := &Instance{ID: "postgresql-16-main", Family: FamilyPostgres, Engine: "postgresql", Version: "16.4",
		Conn: Conn{Family: FamilyPostgres, Cluster: "16/main", Cred: Credential{Source: SourcePeer}}}
	row := func(n, preload, schema string) string {
		return strings.Join([]string{n, preload, schema, "1762000000"}, pgFieldSep) + pgRecordSep
	}
	ctx := context.Background()
	now := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	for _, c := range []struct{ check, want string }{
		{row("1", "", ""), DigestNotLoaded},
		{row("1", "auto_explain", "public"), DigestNotLoaded},
		{row("1", "pg_stat_statements", ""), DigestNoExtension},
		{row("0", "", ""), DigestNoExtension}, // ohne Rechte auf die Einstellung: Erweiterung entscheidet
	} {
		check = c.check
		res, err := d.Digests(ctx, in, now, 0)
		if err != nil || res.Status != c.want || res.Source != DigestSourcePGStatements || len(res.Top) != 0 {
			t.Fatalf("%q: %+v %v", c.check, res, err)
		}
	}
	check = row("1", `"pg_stat_statements", auto_explain`, "public")
	res, err := d.Digests(ctx, in, now, 0)
	if err != nil || res.Status != DigestOK || len(res.Top) != 1 || res.Since == nil || res.Since.Unix() != 1762500000 {
		t.Fatalf("%+v %v", res, err)
	}
	if g := res.Top[0]; g.DB != "shop" || g.User != "web" || g.Calls != 120 || g.TotalMs != 6000.5 || *g.MaxMs != 900.25 || *g.Rows != 4000 {
		t.Fatalf("%+v", g)
	}
	if !strings.Contains(sqls[len(sqls)-1], `FROM "public".pg_stat_statements s`) || !strings.Contains(sqls[len(sqls)-1], "total_exec_time") {
		t.Fatal(sqls[len(sqls)-1])
	}
	// PostgreSQL 12: alte Spaltennamen, Since = Start des Servers
	in.Version = "12.20"
	if res, _ := d.Digests(ctx, in, now, 0); res.Since == nil || res.Since.Unix() != 1762000000 || !strings.Contains(sqls[len(sqls)-1], "total_time") ||
		strings.Contains(sqls[len(sqls)-1], "pg_stat_statements_info") {
		t.Fatalf("%+v %s", res, sqls[len(sqls)-1])
	}
	for _, c := range []struct {
		err  error
		want string
	}{
		{errors.New("psql: ERROR: permission denied for view pg_stat_statements"), DigestNoAccess},
		{errors.New("psql: ERROR: pg_stat_statements must be loaded via shared_preload_libraries"), DigestNotLoaded},
		{errors.New("psql: kaputt"), DigestError},
	} {
		stmtErr = c.err
		if res, err := d.Digests(ctx, in, now, 0); err != nil || res.Status != c.want {
			t.Fatalf("%v: %+v %v", c.err, res, err)
		}
	}
	if _, err := d.Digests(ctx, &Instance{Error: "x"}, now, 0); err == nil {
		t.Fatal("nicht angemeldete Instanz gefragt")
	}
	if !strings.Contains(pgStatementsSQL(`a"b`, 17), `"a""b".pg_stat_statements`) {
		t.Fatal(pgStatementsSQL(`a"b`, 17))
	}
}

func TestMySQLDigestsConsumer(t *testing.T) {
	top, status := parseMySQLDigests([][]string{{"C", "NO"}, {"D", "shop", "SELECT ?", "3", "3000000000", "2000000000", "9"}, {"D", "x", mysqlNullMarker, "1", "1", "1", "1"}})
	if status != DigestNoConsumer || len(top) != 1 || top[0].TotalMs != 3 || *top[0].MaxMs != 2 {
		t.Fatalf("%+v %s", top, status)
	}
}
