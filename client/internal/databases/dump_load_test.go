package databases

import (
	"strings"
	"testing"
)

// Dumps belasten die Datenbank so wenig wie möglich und blockieren keine Kundenabfragen: eine konsistente
// Transaktion ohne Tabellensperren, zeilenweise (MySQL --quick), ein einziger pg_dump-Prozess (kein -j) und
// kurze Wartezeit auf Sperren (Dump bricht ab, statt Schemaänderungen und dahinter Kunden warten zu lassen).
func TestDumpArgsGentleOnDatabase(t *testing.T) {
	tmp := t.TempDir()
	plan := Plan{Dump: true, Full: []string{"orders"}, Structure: []string{"log"}}
	my := &Instance{ID: "mysql-default", Family: FamilyMySQL, Engine: "mysql", Client: "mysql", Dump: "mysqldump", DumpIsMySQL: true,
		Conn: Conn{Family: FamilyMySQL, Socket: "/run/mysqld/mysqld.sock", Cred: Credential{Source: SourceSocket}}}
	pg := &Instance{ID: "postgresql-5432", Family: FamilyPostgres, Engine: "postgresql", Client: "psql", Dump: "pg_dump",
		Conn: Conn{Family: FamilyPostgres, Cluster: "17/main", Port: 5432, Cred: Credential{Source: SourcePeer}}}
	for _, in := range []*Instance{my, pg} {
		s, err := NewSession(in.Conn, tmp)
		if err != nil {
			t.Fatal(err)
		}
		job := DatabaseJob(in, s, "shop", plan)
		s.Close()
		for _, st := range job.Steps {
			a := " " + strings.Join(st.Argv, " ") + " "
			for _, bad := range []string{" -j", "--jobs", "--lock-all-tables", " -x ", "--master-data", "--source-data", "--flush-logs", "--add-locks"} {
				if strings.Contains(a, bad) {
					t.Errorf("%s: %q in %s", in.ID, bad, a)
				}
			}
			if in.Family == FamilyMySQL {
				for _, want := range []string{"--single-transaction", "--quick", "--skip-lock-tables"} {
					if !strings.Contains(a, want) {
						t.Errorf("%s: %s fehlt in %s", in.ID, want, a)
					}
				}
			} else if !strings.Contains(a, "--lock-wait-timeout=30000 ") {
				t.Errorf("pg_dump ohne kurze Sperr-Wartezeit: %s", a)
			}
		}
		if in.Family == FamilyPostgres {
			env := strings.Join(job.Env, " ")
			if !strings.Contains(env, "lock_timeout=30000") || !strings.Contains(env, "default_transaction_read_only=on") {
				t.Errorf("PGOPTIONS: %s", env)
			}
		}
	}
}
