package databases

import (
	"context"
	"fmt"
	"io"
	"path/filepath"
	"strings"
	"testing"
)

func TestParseStatus(t *testing.T) {
	st, err := parseMySQLStatus([][]string{{"Questions", "4711"}, {"Slow_queries", "3"}, {"Threads_connected", "9"}, {"Kaputt", "x"}, {"Uptime", "7200"}})
	if err != nil || st.Connections != 8 || st.Queries != 4711 || st.Slow != 3 || !st.SlowOK || st.Uptime != 7200 {
		t.Fatal(st, err)
	}
	if _, err := parseMySQLStatus([][]string{{"Questions", "1"}}); err == nil {
		t.Fatal("ohne Threads_connected angenommen")
	}
	st, err = parsePGStatus([][]string{{"4", "123456"}})
	if err != nil || st.Connections != 3 || st.Queries != 123456 || st.SlowOK {
		t.Fatal(st, err)
	}
	for _, bad := range [][][]string{nil, {{"1"}}, {{"a", "1"}}, {{"-1", "1"}}} {
		if _, err := parsePGStatus(bad); err == nil {
			t.Fatalf("angenommen: %v", bad)
		}
	}
}

// Connect meldet sich an, liest aber keinen Bestand; Status fragt nur SHOW GLOBAL STATUS bzw. pg_stat_*.
func TestConnectAndStatusWithoutInventory(t *testing.T) {
	root := fakeRoot(t, map[string]string{"/run/mysqld/mysqld.sock": "", "/run/postgresql/.s.PGSQL.5432": ""})
	f := &fakeExec{have: map[string]bool{"mysql": true, "psql": true}}
	f.handler = func(argv, env []string, out io.Writer) error {
		joined := strings.Join(argv, " ")
		switch {
		case strings.Contains(joined, "--execute="+sqlMySQLVersion):
			fmt.Fprintln(out, "8.4.6")
		case strings.Contains(joined, "--execute="+sqlMySQLStatus):
			fmt.Fprint(out, "Questions\t10\nSlow_queries\t0\nThreads_connected\t2\n")
		case has(argv, sqlPGVersion):
			fmt.Fprint(out, "17.6 (Debian 17.6-1)"+pgRecordSep)
		case has(argv, sqlPGStatus):
			if !strings.Contains(strings.Join(env, " "), "default_transaction_read_only=on") {
				t.Errorf("PostgreSQL-Abfrage ohne nur lesende Sitzung: %v", env)
			}
			fmt.Fprint(out, "3"+pgFieldSep+"77"+pgRecordSep)
		default:
			t.Errorf("unerwarteter Aufruf: %v", argv)
			return fmt.Errorf("unerwartet")
		}
		return nil
	}
	d := &Detector{Exec: f, Root: root, TmpDir: filepath.Join(t.TempDir(), "tmp"), TrustSocket: func(string) bool { return true },
		TrustPort: func(int) bool { return false }, Dial: func(string) bool { return false }}
	ins := d.Connect(context.Background())
	if len(ins) != 2 || ins[0].Error != "" || ins[1].Error != "" {
		t.Fatalf("%+v", ins)
	}
	if ins[0].Engine != "mysql" || ins[0].Version != "8.4.6" || ins[1].Engine != "postgresql" || len(ins[0].Databases)+len(ins[1].Databases) != 0 {
		t.Fatalf("%+v %+v", ins[0], ins[1])
	}
	my, err := d.Status(context.Background(), ins[0])
	if err != nil || my.Connections != 1 || my.Queries != 10 {
		t.Fatal(my, err)
	}
	pg, err := d.Status(context.Background(), ins[1])
	if err != nil || pg.Connections != 2 || pg.Queries != 77 {
		t.Fatal(pg, err)
	}
	if _, err := d.Status(context.Background(), &Instance{Error: "x"}); err == nil {
		t.Fatal("nicht angemeldete Instanz gefragt")
	}
}
