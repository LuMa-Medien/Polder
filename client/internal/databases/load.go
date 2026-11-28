package databases

import (
	"context"
	"errors"
	"fmt"
	"strconv"
	"strings"
	"time"
)

// Datenbank-Last fürs Dashboard (API „Dashboard: Betriebsdetails eines Servers“, details.dbLoad): laufende
// Abfragen als Stichprobe und – falls auf der Instanz schon aktiv – die Statistik je Abfrageform aus
// performance_schema (MySQL/MariaDB) bzw. pg_stat_statements (PostgreSQL). Streng nur lesend [E]: nur SELECT, nichts
// wird eingeschaltet (kein SET GLOBAL, kein UPDATE auf setup_consumers, kein CREATE EXTENSION); fehlt die Quelle,
// meldet DigestResult.Status, was fehlt. Abfragetexte kommen roh zurück (höchstens RunningTextMax Zeichen) – der
// Aufrufer entfernt alle Werte, bevor etwas den Server verlässt.
const (
	// RunningMinSeconds: nur Abfragen, die mindestens so lange laufen
	RunningMinSeconds = 1
	// RunningTextMax: so viel Abfragetext wird höchstens gelesen
	RunningTextMax = 2000
	// DigestTop: so viele Abfrageformen (nach Gesamtzeit)
	DigestTop = 20

	sqlMySQLRunning = "SELECT ID, USER, COALESCE(DB, ''), TIME, COALESCE(STATE, ''), LEFT(INFO, 2000) FROM information_schema.PROCESSLIST " +
		"WHERE ID <> CONNECTION_ID() AND COMMAND NOT IN ('Sleep', 'Daemon', 'Binlog Dump', 'Binlog Dump GTID', 'Connect') " +
		"AND USER NOT IN ('system user', 'event_scheduler') AND INFO IS NOT NULL AND TIME >= 1 ORDER BY TIME DESC LIMIT 200"
	sqlPGRunning = "SELECT pid::text, coalesce(datname, ''), coalesce(usename, ''), " +
		"(extract(epoch FROM clock_timestamp() - query_start) * 1000)::bigint::text, (extract(epoch FROM query_start) * 1000)::bigint::text, " +
		"coalesce(wait_event_type, ''), left(query, 2000) FROM pg_stat_activity WHERE state = 'active' AND backend_type = 'client backend' " +
		"AND pid <> pg_backend_pid() AND query_start <= clock_timestamp() - interval '1 second' ORDER BY query_start LIMIT 200"
	sqlMySQLPerfSchema = "SELECT @@GLOBAL.performance_schema"
	sqlMySQLDigests    = "SELECT 'C', ENABLED FROM performance_schema.setup_consumers WHERE NAME = 'statements_digest'; " +
		"SELECT 'D', COALESCE(SCHEMA_NAME, ''), LEFT(DIGEST_TEXT, 2000), COUNT_STAR, SUM_TIMER_WAIT, MAX_TIMER_WAIT, SUM_ROWS_EXAMINED " +
		"FROM performance_schema.events_statements_summary_by_digest WHERE DIGEST_TEXT IS NOT NULL ORDER BY SUM_TIMER_WAIT DESC LIMIT 20"
	sqlPGStatementsCheck = "SELECT (SELECT count(*) FROM pg_settings WHERE name = 'shared_preload_libraries')::text, " +
		"coalesce((SELECT setting FROM pg_settings WHERE name = 'shared_preload_libraries'), ''), " +
		"coalesce((SELECT n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'pg_stat_statements'), ''), " +
		"extract(epoch FROM pg_postmaster_start_time())::bigint::text"
)

// Quellen und Zustände der Statistik je Abfrageform.
const (
	DigestSourcePerfSchema   = "performance_schema"
	DigestSourcePGStatements = "pg_stat_statements"

	DigestOK          = "ok"
	DigestOff         = "off"          // MySQL/MariaDB: performance_schema = OFF
	DigestNoConsumer  = "no_digests"   // MySQL/MariaDB: Consumer statements_digest aus
	DigestNotLoaded   = "not_loaded"   // PostgreSQL: nicht in shared_preload_libraries
	DigestNoExtension = "no_extension" // PostgreSQL: CREATE EXTENSION fehlt (in der Datenbank postgres)
	DigestNoAccess    = "no_access"    // keine Leserechte
	DigestError       = "error"
)

// Running ist eine gerade laufende Abfrage (Stichprobe).
type Running struct {
	ID          string // MySQL Thread-ID, PostgreSQL pid
	DB, User    string
	State       string // MySQL STATE, PostgreSQL wait_event_type
	Millis      int64  // Laufzeit bisher
	StartMillis int64  // PostgreSQL: query_start (Unix-ms), MySQL 0
	Text        string // roh, höchstens RunningTextMax Zeichen
}

// Digest ist die Statistik einer Abfrageform seit Since.
type Digest struct {
	DB, User string
	Text     string // roh (bei beiden Quellen schon ohne die meisten Werte)
	Calls    int64
	TotalMs  float64
	MaxMs    *float64
	Rows     *int64 // MySQL: untersuchte Zeilen, PostgreSQL: gelieferte Zeilen
}

// DigestResult: Quelle, Zustand (DigestOK …) und die teuersten Abfrageformen.
type DigestResult struct {
	Source string
	Status string
	Since  *time.Time
	Top    []Digest
}

// LoadStatements liefert die festen Abfragen (für den Test „nur lesen“).
func LoadStatements() []string {
	return []string{sqlMySQLRunning, sqlPGRunning, sqlMySQLPerfSchema, sqlMySQLDigests, sqlPGStatementsCheck,
		pgStatementsSQL("public", 17), pgStatementsSQL(`a"b`, 12)}
}

func (d *Detector) ready(in *Instance) error {
	if in == nil || in.Error != "" || in.Conn.Cred.Source == SourceNone {
		return errors.New("Instanz nicht angemeldet")
	}
	return nil
}

// RunningQueries liest die Abfragen, die seit mindestens RunningMinSeconds laufen (ohne die eigene Verbindung,
// ohne ruhende Verbindungen und Hintergrund-Threads).
func (d *Detector) RunningQueries(ctx context.Context, in *Instance) ([]Running, error) {
	if err := d.ready(in); err != nil {
		return nil, err
	}
	if in.Family == FamilyPostgres {
		rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGRunning) })
		if err != nil {
			return nil, err
		}
		return parsePGRunning(rows), nil
	}
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLRunning) })
	if err != nil {
		return nil, err
	}
	return parseMySQLRunning(rows), nil
}

func parseMySQLRunning(rows [][]string) []Running {
	var out []Running
	for _, r := range rows {
		if len(r) != 6 || r[5] == mysqlNullMarker {
			continue
		}
		secs, err := strconv.ParseInt(strings.TrimSpace(r[3]), 10, 64)
		if err != nil || secs < RunningMinSeconds {
			continue
		}
		out = append(out, Running{ID: r[0], User: nullEmpty(r[1]), DB: nullEmpty(r[2]), Millis: secs * 1000, State: nullEmpty(r[4]), Text: r[5]})
	}
	return out
}

func parsePGRunning(rows [][]string) []Running {
	var out []Running
	for _, r := range rows {
		if len(r) != 7 {
			continue
		}
		ms, err1 := strconv.ParseInt(strings.TrimSpace(r[3]), 10, 64)
		start, err2 := strconv.ParseInt(strings.TrimSpace(r[4]), 10, 64)
		// ohne Rechte zeigt PostgreSQL „<insufficient privilege>“ statt des Textes
		if err1 != nil || err2 != nil || ms < RunningMinSeconds*1000 || r[6] == "" || strings.HasPrefix(r[6], "<insufficient privilege>") {
			continue
		}
		out = append(out, Running{ID: r[0], DB: r[1], User: r[2], Millis: ms, StartMillis: start, State: r[5], Text: r[6]})
	}
	return out
}

func nullEmpty(v string) string {
	if v == mysqlNullMarker {
		return ""
	}
	return v
}

// Digests liest die Statistik je Abfrageform, wenn die Instanz sie schon führt; schaltet nie etwas ein.
// uptime: Laufzeit der Datenbank (MySQL Uptime) für Since, 0 = unbekannt.
func (d *Detector) Digests(ctx context.Context, in *Instance, now time.Time, uptime int64) (DigestResult, error) {
	if err := d.ready(in); err != nil {
		return DigestResult{}, err
	}
	if in.Family == FamilyPostgres {
		return d.pgDigests(ctx, in)
	}
	res := DigestResult{Source: DigestSourcePerfSchema}
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLPerfSchema) })
	if err != nil {
		return res, err
	}
	if len(rows) == 0 || len(rows[0]) == 0 || !truthy(rows[0][0]) {
		res.Status = DigestOff
		return res, nil
	}
	rows, err = d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLDigests) })
	if err != nil {
		res.Status = accessStatus(err)
		return res, nil
	}
	res.Status = DigestOK
	if uptime > 0 {
		t := now.Add(-time.Duration(uptime) * time.Second).UTC().Truncate(time.Second)
		res.Since = &t
	}
	res.Top, res.Status = parseMySQLDigests(rows)
	return res, nil
}

func parseMySQLDigests(rows [][]string) ([]Digest, string) {
	status := DigestOK
	var top []Digest
	for _, r := range rows {
		switch {
		case len(r) == 2 && r[0] == "C":
			if !truthy(r[1]) {
				status = DigestNoConsumer
			}
		case len(r) == 7 && r[0] == "D" && r[2] != mysqlNullMarker:
			calls, err1 := strconv.ParseInt(strings.TrimSpace(r[3]), 10, 64)
			sum, err2 := strconv.ParseFloat(strings.TrimSpace(r[4]), 64)
			if err1 != nil || err2 != nil || calls < 0 || sum < 0 {
				continue
			}
			// Zeiten in Pikosekunden
			dg := Digest{DB: nullEmpty(r[1]), Text: r[2], Calls: calls, TotalMs: sum / 1e9}
			if v, err := strconv.ParseFloat(strings.TrimSpace(r[5]), 64); err == nil && v >= 0 {
				ms := v / 1e9
				dg.MaxMs = &ms
			}
			if v, err := strconv.ParseInt(strings.TrimSpace(r[6]), 10, 64); err == nil && v >= 0 {
				dg.Rows = &v
			}
			top = append(top, dg)
		}
	}
	return top, status
}

func (d *Detector) pgDigests(ctx context.Context, in *Instance) (DigestResult, error) {
	res := DigestResult{Source: DigestSourcePGStatements}
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGStatementsCheck) })
	if err != nil {
		return res, err
	}
	if len(rows) != 1 || len(rows[0]) != 4 {
		return res, errors.New("unerwartete Antwort von pg_settings")
	}
	known := strings.TrimSpace(rows[0][0]) == "1"
	preload := hasLibrary(rows[0][1], "pg_stat_statements")
	schema := rows[0][2]
	if known && !preload {
		res.Status = DigestNotLoaded
		return res, nil
	}
	if schema == "" {
		res.Status = DigestNoExtension
		return res, nil
	}
	major, _ := strconv.Atoi(strings.SplitN(in.Version, ".", 2)[0])
	if major < 14 {
		if v, err := strconv.ParseInt(strings.TrimSpace(rows[0][3]), 10, 64); err == nil && v > 0 {
			t := time.Unix(v, 0).UTC()
			res.Since = &t
		}
	}
	sql := pgStatementsSQL(schema, major)
	rows, err = d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sql) })
	if err != nil {
		if strings.Contains(err.Error(), "shared_preload_libraries") {
			res.Status = DigestNotLoaded
		} else {
			res.Status = accessStatus(err)
		}
		return res, nil
	}
	res.Status = DigestOK
	for _, r := range rows {
		if len(r) != 8 {
			continue
		}
		calls, err1 := strconv.ParseInt(strings.TrimSpace(r[2]), 10, 64)
		total, err2 := strconv.ParseFloat(strings.TrimSpace(r[3]), 64)
		if err1 != nil || err2 != nil || calls < 0 || total < 0 || strings.HasPrefix(r[6], "<insufficient privilege>") {
			continue
		}
		dg := Digest{DB: r[0], User: r[1], Calls: calls, TotalMs: total, Text: r[6]}
		if v, err := strconv.ParseFloat(strings.TrimSpace(r[4]), 64); err == nil && v >= 0 {
			dg.MaxMs = &v
		}
		if v, err := strconv.ParseInt(strings.TrimSpace(r[5]), 10, 64); err == nil && v >= 0 {
			dg.Rows = &v
		}
		if v, err := strconv.ParseInt(strings.TrimSpace(r[7]), 10, 64); err == nil && v > 0 && res.Since == nil {
			t := time.Unix(v, 0).UTC()
			res.Since = &t
		}
		res.Top = append(res.Top, dg)
	}
	return res, nil
}

// pgStatementsSQL: die teuersten Abfrageformen aus <schema>.pg_stat_statements (ab PostgreSQL 13 heißen die
// Spalten total_exec_time/max_exec_time; ab 14 nennt pg_stat_statements_info den letzten Reset).
func pgStatementsSQL(schema string, major int) string {
	q := `"` + strings.ReplaceAll(schema, `"`, `""`) + `"`
	total, maxc := "total_exec_time", "max_exec_time"
	if major > 0 && major < 13 {
		total, maxc = "total_time", "max_time"
	}
	since := "''"
	if major >= 14 {
		since = fmt.Sprintf("coalesce((SELECT extract(epoch FROM stats_reset)::bigint::text FROM %s.pg_stat_statements_info), '')", q)
	}
	return fmt.Sprintf("SELECT coalesce(d.datname, ''), coalesce(r.rolname, ''), s.calls::text, s.%s::text, s.%s::text, s.rows::text, left(s.query, 2000), %s "+
		"FROM %s.pg_stat_statements s LEFT JOIN pg_database d ON d.oid = s.dbid LEFT JOIN pg_roles r ON r.oid = s.userid "+
		"ORDER BY s.%s DESC LIMIT 20", total, maxc, since, q, total)
}

func hasLibrary(list, name string) bool {
	for _, p := range strings.Split(list, ",") {
		if strings.Trim(strings.TrimSpace(p), `"'`) == name {
			return true
		}
	}
	return false
}

func truthy(v string) bool {
	switch strings.ToUpper(strings.TrimSpace(v)) {
	case "1", "ON", "YES", "TRUE":
		return true
	}
	return false
}

// accessStatus: fehlende Rechte von anderen Fehlern unterscheiden.
func accessStatus(err error) string {
	m := strings.ToLower(err.Error())
	if strings.Contains(m, "denied") || strings.Contains(m, "permission") || strings.Contains(m, "privilege") {
		return DigestNoAccess
	}
	return DigestError
}
