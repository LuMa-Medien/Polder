package databases

import (
	"bytes"
	"context"
	"strings"
	"time"
)

// Alle Abfragen des Agents an Datenbanken. Sie lesen nur (SELECT/SHOW auf Information-Schema bzw.
// pg_catalog) und laufen in nur lesenden Transaktionen; ReadOnlyStatements prüft das im Test.
const (
	sqlMySQLVersion = "SELECT VERSION()"
	// Bestand in einer Abfrage-Folge: S = Datenbank, T = Tabelle/Sicht
	sqlMySQLInventory = "START TRANSACTION READ ONLY; " +
		"SELECT 'S', SCHEMA_NAME FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME; " +
		"SELECT 'T', TABLE_SCHEMA, TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS, DATA_LENGTH + INDEX_LENGTH " +
		"FROM information_schema.TABLES ORDER BY TABLE_SCHEMA, TABLE_NAME; ROLLBACK"
	sqlMySQLUsers   = "SELECT CONCAT(QUOTE(User), '@', QUOTE(Host)) FROM mysql.user ORDER BY User, Host"
	sqlPGVersion    = "SHOW server_version"
	sqlPGDatabases  = "SELECT datname, CASE WHEN has_database_privilege(datname, 'CONNECT') THEN pg_database_size(datname)::text ELSE '' END, datistemplate::text, datallowconn::text FROM pg_database ORDER BY datname"
	sqlPGRelations  = "SELECT n.nspname, c.relname, c.relkind::text, c.reltuples::bigint::text, pg_total_relation_size(c.oid)::text FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'p', 'v', 'm', 'f') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname NOT LIKE 'pg_toast%' AND n.nspname NOT LIKE 'pg_temp%' ORDER BY 1, 2"
	queryTimeout    = 90 * time.Second
	pgFieldSep      = "\x1f"
	pgRecordSep     = "\x1e"
	mysqlNullMarker = "\x00NULL"
)

// ReadOnlyStatements liefert alle festen Abfragen (für den Test „nur lesen“).
func ReadOnlyStatements() []string {
	return []string{sqlMySQLVersion, sqlMySQLInventory, sqlMySQLUsers, sqlPGVersion, sqlPGDatabases, sqlPGRelations,
		mysqlGlobalsSQL([]string{"'u'@'h'"}), sqlMySQLStatus, sqlPGStatus}
}

// mysqlGlobalsSQL: Benutzer und Rechte als SQL-Text (SHOW CREATE USER, SHOW GRANTS).
func mysqlGlobalsSQL(users []string) string {
	var b strings.Builder
	for _, u := range users {
		b.WriteString("SHOW CREATE USER " + u + "; SHOW GRANTS FOR " + u + "; ")
	}
	return b.String()
}

// mysqlQuery führt SQL mit dem mysql-Client aus (Ausgabe tabulatorgetrennt, NULL → mysqlNullMarker).
func mysqlQuery(ctx context.Context, ex Exec, s *Session, client, sql string) ([][]string, error) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	var out bytes.Buffer
	argv := append(s.MySQLArgs(client), "--connect-timeout="+connectSecs, "--batch", "--skip-column-names", "--default-character-set=utf8mb4", "--execute="+sql)
	if err := ex.Run(ctx, &out, s.Env(), argv...); err != nil {
		return nil, err
	}
	var rows [][]string
	for _, line := range strings.Split(strings.TrimRight(out.String(), "\n"), "\n") {
		if line == "" {
			continue
		}
		f := strings.Split(line, "\t")
		for i := range f {
			f[i] = unescapeMySQL(f[i])
		}
		rows = append(rows, f)
	}
	return rows, nil
}

// unescapeMySQL macht die Batch-Kodierung des mysql-Clients rückgängig (\t, \n, \\, \0; NULL).
func unescapeMySQL(v string) string {
	if v == "NULL" {
		return mysqlNullMarker
	}
	if !strings.Contains(v, `\`) {
		return v
	}
	var b strings.Builder
	for i := 0; i < len(v); i++ {
		if v[i] == '\\' && i+1 < len(v) {
			i++
			switch v[i] {
			case 't':
				b.WriteByte('\t')
			case 'n':
				b.WriteByte('\n')
			case '0':
				b.WriteByte(0)
			default:
				b.WriteByte(v[i])
			}
			continue
		}
		b.WriteByte(v[i])
	}
	return b.String()
}

// pgQuery führt SQL mit psql in einer nur lesenden Sitzung aus (Felder \x1f, Datensätze \x1e).
func pgQuery(ctx context.Context, ex Exec, s *Session, database, sql string) ([][]string, error) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	var out bytes.Buffer
	argv := append(s.PGArgs("psql"), "-X", "-q", "-A", "-t", "-F", pgFieldSep, "-R", pgRecordSep,
		"-v", "ON_ERROR_STOP=1", "-d", PGConnInfo(database), "-c", sql)
	env := append(s.Env(), pgReadOnlyEnv(queryTimeout, 10*time.Second))
	if err := ex.Run(ctx, &out, env, argv...); err != nil {
		return nil, err
	}
	var rows [][]string
	for _, rec := range strings.Split(strings.TrimRight(out.String(), "\n"+pgRecordSep), pgRecordSep) {
		rec = strings.TrimPrefix(rec, "\n")
		if rec == "" {
			continue
		}
		rows = append(rows, strings.Split(rec, pgFieldSep))
	}
	return rows, nil
}
