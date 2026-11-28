package databases

import (
	"context"
	"errors"
	"strconv"
	"strings"
)

// Betriebsdaten der Datenbanken fürs Dashboard (API „Dashboard: Betriebsdaten der Server“): Verbindungen,
// Abfragen und langsame Abfragen. Streng nur lesend [E] – SHOW GLOBAL STATUS bzw. SELECT auf pg_stat_*, über
// dieselben Zugangswege wie die Erkennung (vertrauenswürdige Sockets, debian.cnf, Plesk, peer); PostgreSQL läuft
// wie alle Abfragen in einer nur lesenden Sitzung (default_transaction_read_only).
const (
	sqlMySQLStatus = "SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected', 'Questions', 'Slow_queries', 'Uptime')"
	// Verbindungen von Clients (ohne Hintergrundprozesse) und Transaktionen aller Datenbanken seit dem Start
	sqlPGStatus = "SELECT (SELECT count(*) FROM pg_stat_activity WHERE backend_type = 'client backend')::text, " +
		"(SELECT coalesce(sum(xact_commit + xact_rollback), 0) FROM pg_stat_database)::text"
)

// Status sind die Zähler einer Instanz. Queries/Slow steigen seit dem Start der Datenbank (Raten bildet der
// Aufrufer); Connections enthält die eigene Abfrage-Verbindung nicht.
type Status struct {
	Connections int64
	Queries     int64
	Slow        int64
	SlowOK      bool  // MySQL/MariaDB: Slow_queries; PostgreSQL kennt keinen Zähler
	Uptime      int64 // MySQL/MariaDB: Sekunden seit dem Start (0 = unbekannt)
}

// Connect erkennt die Instanzen und meldet sich an – wie Scan, aber ohne Bestand (kein Lesen der Tabellen).
func (d *Detector) Connect(ctx context.Context) []*Instance {
	var out []*Instance
	out = append(out, d.mysqlCandidates(ctx)...)
	for _, in := range out {
		if in.Error == "" {
			d.mysqlConnect(ctx, in)
		}
	}
	pg := d.postgresCandidates(ctx)
	for _, in := range pg {
		if in.Error == "" {
			in.Client = "psql"
			d.pgConnect(ctx, in)
		}
	}
	return append(out, pg...)
}

// Status liest die Zähler einer angemeldeten Instanz (nur lesend).
func (d *Detector) Status(ctx context.Context, in *Instance) (Status, error) {
	if in.Error != "" || in.Conn.Cred.Source == SourceNone {
		return Status{}, errors.New("Instanz nicht angemeldet")
	}
	if in.Family == FamilyPostgres {
		rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGStatus) })
		if err != nil {
			return Status{}, err
		}
		return parsePGStatus(rows)
	}
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLStatus) })
	if err != nil {
		return Status{}, err
	}
	return parseMySQLStatus(rows)
}

func parseMySQLStatus(rows [][]string) (Status, error) {
	var st Status
	found := 0
	for _, r := range rows {
		if len(r) != 2 {
			continue
		}
		n, err := strconv.ParseInt(strings.TrimSpace(r[1]), 10, 64)
		if err != nil || n < 0 {
			continue
		}
		switch strings.ToLower(r[0]) {
		case "threads_connected":
			st.Connections = max(0, n-1) // ohne die eigene Verbindung
			found++
		case "questions":
			st.Queries = n
		case "slow_queries":
			st.Slow, st.SlowOK = n, true
		case "uptime":
			st.Uptime = n
		}
	}
	if found == 0 {
		return Status{}, errors.New("SHOW GLOBAL STATUS ohne Threads_connected")
	}
	return st, nil
}

func parsePGStatus(rows [][]string) (Status, error) {
	if len(rows) != 1 || len(rows[0]) != 2 {
		return Status{}, errors.New("unerwartete Antwort von pg_stat_activity")
	}
	conn, err1 := strconv.ParseInt(strings.TrimSpace(rows[0][0]), 10, 64)
	xact, err2 := strconv.ParseInt(strings.TrimSpace(rows[0][1]), 10, 64)
	if err1 != nil || err2 != nil || conn < 0 || xact < 0 {
		return Status{}, errors.New("unerwartete Zahlen von pg_stat_activity")
	}
	return Status{Connections: max(0, conn-1), Queries: xact}, nil
}
