package databases

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode"
)

// dumpLockTimeout: so lange wartet pg_dump höchstens auf eine (lesende) Tabellensperre. Kurz: Während pg_dump
// wartet, hält es die Sperren der schon gesperrten Tabellen; eine Änderung am Schema (ALTER TABLE) auf diesen
// wartet dann, und Kundenabfragen reihen sich dahinter ein. Lieber bricht der Dump ab (Warnung, nächster Lauf).
const dumpLockTimeout = 30 * time.Second

// Job beschreibt einen Dump: Programme, die nacheinander ihre Ausgabe als ein Strom nach stdout schreiben.
// Der Agent legt ihn als Datei (0600; ein Passwort nur im Ausnahmefall MYSQL_PWD, siehe mysqlOptionFile; Reste
// nach einem Absturz entfernt CleanTmp) ab und startet restic backup --stdin-from-command polder-agent db-dump
// <Datei>; restic liest den Strom direkt (keine Zwischendatei des Dumps).
type Job struct {
	Steps []Step   `json:"steps"`
	Env   []string `json:"env,omitempty"`
}

// Step ist ein Teil des Dumps.
type Step struct {
	// Comment wird als SQL-Kommentar vorangestellt.
	Comment string `json:"comment,omitempty"`
	// Argv: Programm, dessen Ausgabe unverändert in den Strom geht.
	Argv []string `json:"argv,omitempty"`
	// MySQLGlobals: Aufruf des mysql-Clients (ohne Abfrage); liefert Benutzer und Rechte als SQL
	// (SHOW CREATE USER / SHOW GRANTS).
	MySQLGlobals []string `json:"mysqlGlobals,omitempty"`
}

// mysqlCommon sind die Optionen jedes MySQL-/MariaDB-Dumps: eine konsistente, nur lesende Transaktion ohne
// Tabellensperren und ohne FLUSH. Bei mysqldump von MySQL zusätzlich --set-gtid-purged=OFF: sonst setzt
// es bei GTID-Servern ab 8.0.32 FLUSH TABLES WITH READ LOCK ab. Gegen einen MariaDB-Server braucht das
// MySQL-Programm --column-statistics=0 (MariaDB kennt die Statistik-Tabelle nicht).
func mysqlCommon(in *Instance) []string {
	args := []string{"--single-transaction", "--quick", "--skip-lock-tables", "--hex-blob",
		"--default-character-set=utf8mb4", "--no-tablespaces"}
	if in.DumpIsMySQL {
		args = append(args, "--set-gtid-purged=OFF")
		if in.Engine == "mariadb" {
			args = append(args, "--column-statistics=0")
		}
	}
	return args
}

// DatabaseJob baut den Dump einer Datenbank: zuerst die Tabellen mit Inhalt (samt Routinen, Triggern,
// Ereignissen), danach die nur-Struktur-Tabellen; übersprungene fehlen. PostgreSQL: ein pg_dump mit
// --exclude-table-data (nur Struktur) bzw. --exclude-table (übersprungen).
func DatabaseJob(in *Instance, s *Session, database string, p Plan) Job {
	job := Job{Env: s.Env()}
	if in.Family == FamilyPostgres {
		argv := append(s.PGArgs("pg_dump"), "--format=plain", "--lock-wait-timeout="+strconv.FormatInt(dumpLockTimeout.Milliseconds(), 10))
		for _, t := range p.Structure {
			argv = append(argv, "--exclude-table-data="+pgPattern(t))
		}
		for _, t := range p.Skip {
			argv = append(argv, "--exclude-table="+pgPattern(t))
		}
		argv = append(argv, "--dbname="+PGConnInfo(database))
		job.Env = append(job.Env, pgReadOnlyEnv(0, dumpLockTimeout))
		job.Steps = append(job.Steps, Step{Comment: fmt.Sprintf("Polder: PostgreSQL-Datenbank %s (Struktur; Inhalt ohne %d Tabelle(n), %d übersprungen)",
			database, len(p.Structure), len(p.Skip)), Argv: argv})
		return job
	}
	a := append(s.MySQLArgs(in.Dump), mysqlCommon(in)...)
	a = append(a, "--routines", "--events", "--triggers")
	for _, t := range append(append([]string(nil), p.Structure...), p.Skip...) {
		a = append(a, "--ignore-table="+database+"."+t)
	}
	job.Steps = append(job.Steps, Step{Comment: fmt.Sprintf("Polder: Datenbank %s – Tabellen mit Inhalt", database), Argv: append(a, "--", database)})
	if len(p.Structure) > 0 {
		b := append(s.MySQLArgs(in.Dump), mysqlCommon(in)...)
		b = append(b, "--no-data", "--triggers", "--skip-routines", "--skip-events", "--", database)
		job.Steps = append(job.Steps, Step{Comment: fmt.Sprintf("Polder: Datenbank %s – nur Struktur", database), Argv: append(b, p.Structure...)})
	}
	return job
}

// GlobalsJob baut den Dump der Rollen/Benutzer einer Instanz (_globals.sql).
func GlobalsJob(in *Instance, s *Session) Job {
	job := Job{Env: s.Env()}
	switch {
	case in.Family == FamilyPostgres:
		argv := append(s.PGArgs("pg_dumpall"), "--globals-only")
		if in.Conn.Cred.Source != SourcePeer {
			// ohne Superuser sind die Passwort-Hashes nicht lesbar
			argv = append(argv, "--no-role-passwords")
		}
		job.Env = append(job.Env, pgReadOnlyEnv(0, dumpLockTimeout))
		job.Steps = []Step{{Comment: "Polder: Rollen und Tablespaces (pg_dumpall --globals-only)", Argv: argv}}
	case in.Engine == "mariadb" && !in.DumpIsMySQL:
		job.Steps = []Step{{Comment: "Polder: Benutzer und Rechte (mariadb-dump --system=users)",
			Argv: append(s.MySQLArgs(in.Dump), "--system=users", "--skip-lock-tables", "--default-character-set=utf8mb4")}}
	default:
		job.Steps = []Step{{Comment: "Polder: Benutzer und Rechte (SHOW CREATE USER, SHOW GRANTS)",
			MySQLGlobals: append(s.MySQLArgs(in.Client), "--batch", "--skip-column-names", "--raw", "--default-character-set=utf8mb4")}}
	}
	return job
}

// pgPattern: Muster für pg_dump --exclude-table(-data) zu „schema.tabelle“ (in Anführungszeichen wörtlich).
func pgPattern(name string) string {
	schema, table, ok := strings.Cut(name, ".")
	q := func(s string) string { return `"` + strings.ReplaceAll(s, `"`, `""`) + `"` }
	if !ok {
		return q(name)
	}
	return q(schema) + "." + q(table)
}

// WriteJob legt den Job als Datei (0600) an.
func WriteJob(dir string, job Job) (string, error) {
	b, err := json.Marshal(job)
	if err != nil {
		return "", err
	}
	return writeSecret(dir, "job-*.json", string(b))
}

// RunJob führt einen Job aus (Unterbefehl polder-agent db-dump): Ausgabe nach out, Fehler mit stderr des
// Programms. Bricht ein Schritt ab, endet der Strom mit Fehler (restic legt dann keinen Snapshot an).
func RunJob(ctx context.Context, ex Exec, path string, out io.Writer) error {
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	var job Job
	if err := json.Unmarshal(b, &job); err != nil {
		return fmt.Errorf("Auftrag nicht lesbar: %w", err)
	}
	if len(job.Steps) == 0 {
		return errors.New("Auftrag ohne Schritte")
	}
	w := bufio.NewWriterSize(out, 1<<20)
	for _, st := range job.Steps {
		if st.Comment != "" {
			fmt.Fprintf(w, "-- %s\n", sqlCommentText(st.Comment))
		}
		switch {
		case len(st.Argv) > 0:
			if err := ex.Run(ctx, w, job.Env, st.Argv...); err != nil {
				return err
			}
		case len(st.MySQLGlobals) > 0:
			if err := mysqlGlobals(ctx, ex, job.Env, st.MySQLGlobals, w); err != nil {
				return err
			}
		}
		fmt.Fprintln(w)
	}
	return w.Flush()
}

// sqlCommentText macht aus einem Text (enthält Datenbanknamen) den Inhalt einer einzigen Kommentarzeile:
// alle Steuer- und Zeilentrennzeichen werden zu Leerzeichen (psql beendet „--“ auch an „\r“).
func sqlCommentText(s string) string {
	return strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || r == '\u2028' || r == '\u2029' || r == unicode.ReplacementChar {
			return ' '
		}
		return r
	}, s)
}

// mysqlAccountRe: 'benutzer'@'host' wie von QUOTE() geliefert, ohne Steuerzeichen. QUOTE() lässt
// Zeilenumbrüche stehen – ein Name mit Zeilenumbruch zerfiele sonst in Teile, die als SQL in die
// SHOW-Abfragen gelangten.
var mysqlAccountRe = regexp.MustCompile(`^'(?:[^'\\\x00-\x1f\x7f]|\\[^\x00-\x1f\x7f])*'@'(?:[^'\\\x00-\x1f\x7f]|\\[^\x00-\x1f\x7f])*'$`)

func mysqlGlobals(ctx context.Context, ex Exec, env, client []string, w io.Writer) error {
	var buf bytes.Buffer
	if err := ex.Run(ctx, &buf, env, append(append([]string(nil), client...), "--execute="+sqlMySQLUsers)...); err != nil {
		return err
	}
	var users []string
	skipped := 0
	for _, l := range strings.Split(buf.String(), "\n") {
		if l = strings.TrimSpace(l); l != "" {
			if !mysqlAccountRe.MatchString(l) {
				skipped++
				continue
			}
			users = append(users, l)
		}
	}
	if skipped > 0 {
		fmt.Fprintf(w, "-- Polder: %d Benutzer mit ungültigem Namen (Steuerzeichen) übersprungen\n", skipped)
	}
	for i := 0; i < len(users); i += 50 {
		chunk := users[i:min(i+50, len(users))]
		buf.Reset()
		if err := ex.Run(ctx, &buf, env, append(append([]string(nil), client...), "--execute="+mysqlGlobalsSQL(chunk))...); err != nil {
			return err
		}
		for _, l := range strings.Split(buf.String(), "\n") {
			if l = strings.TrimSpace(l); l != "" {
				fmt.Fprintln(w, strings.TrimSuffix(l, ";")+";")
			}
		}
	}
	return nil
}
