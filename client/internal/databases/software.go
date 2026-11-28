package databases

import (
	"context"
	"regexp"
	"strings"
)

// Software-Bestand der Datenbanken (API „Dashboard: Software, Dienste und HTTP-Statistik“): aktive Plugins von
// MySQL/MariaDB und Erweiterungen je PostgreSQL-Datenbank. Streng nur lesend – nur SELECT auf
// information_schema.PLUGINS bzw. pg_database/pg_extension, über dieselben Anmeldungen wie die Zähler; PostgreSQL
// in einer nur lesenden Sitzung (pgQuery). Höchstens alle 6 Stunden (Aufrufer).
const (
	// ohne die vielen INFORMATION_SCHEMA-Tabellen (INNODB_TRX …), die MariaDB als Plugins führt
	sqlMySQLPlugins = "SELECT PLUGIN_NAME, PLUGIN_VERSION, PLUGIN_TYPE FROM information_schema.PLUGINS " +
		"WHERE PLUGIN_STATUS = 'ACTIVE' AND PLUGIN_TYPE <> 'INFORMATION SCHEMA' ORDER BY PLUGIN_TYPE, PLUGIN_NAME"
	sqlPGExtDatabases = "SELECT datname FROM pg_database WHERE datallowconn AND NOT datistemplate " +
		"AND has_database_privilege(datname, 'CONNECT') ORDER BY datname LIMIT 100"
	sqlPGExtensions = "SELECT extname, extversion FROM pg_extension ORDER BY extname"
	// MaxExtDatabases: höchstens so viele PostgreSQL-Datenbanken nach Erweiterungen fragen
	MaxExtDatabases = 50
	maxPlugins      = 200
)

// SoftwareStatements liefert die festen Abfragen (für den Test „nur lesen“).
func SoftwareStatements() []string {
	return []string{sqlMySQLPlugins, sqlPGExtDatabases, sqlPGExtensions}
}

// Plugin ist ein aktives Plugin einer MySQL-/MariaDB-Instanz.
type Plugin struct {
	Name, Version, Type string
}

// Extension ist eine Erweiterung einer PostgreSQL-Datenbank.
type Extension struct {
	Database, Name, Version string
}

var softwareNameRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_ .+:-]{0,63}$`)

func cleanName(v string) string {
	v = strings.TrimSpace(v)
	if v == mysqlNullMarker || !softwareNameRe.MatchString(v) {
		return ""
	}
	return v
}

// Plugins liest die aktiven Plugins einer MySQL-/MariaDB-Instanz (PostgreSQL: nil).
func (d *Detector) Plugins(ctx context.Context, in *Instance) ([]Plugin, error) {
	if err := d.ready(in); err != nil || in.Family == FamilyPostgres {
		return nil, err
	}
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLPlugins) })
	if err != nil {
		return nil, err
	}
	return parsePlugins(rows), nil
}

func parsePlugins(rows [][]string) []Plugin {
	var out []Plugin
	for _, r := range rows {
		if len(r) != 3 || len(out) >= maxPlugins {
			continue
		}
		if name := cleanName(r[0]); name != "" {
			out = append(out, Plugin{Name: name, Version: cleanName(r[1]), Type: cleanName(r[2])})
		}
	}
	return out
}

// Extensions liest die Erweiterungen aller (höchstens MaxExtDatabases) Datenbanken einer PostgreSQL-Instanz, die
// der Agent betreten darf (MySQL: nil). Eine nicht lesbare Datenbank wird übersprungen.
func (d *Detector) Extensions(ctx context.Context, in *Instance) ([]Extension, error) {
	if err := d.ready(in); err != nil || in.Family != FamilyPostgres {
		return nil, err
	}
	dbs, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGExtDatabases) })
	if err != nil {
		return nil, err
	}
	var out []Extension
	n := 0
	for _, r := range dbs {
		if len(r) != 1 || r[0] == "" || n >= MaxExtDatabases {
			continue
		}
		n++
		db := r[0]
		rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, db, sqlPGExtensions) })
		if err != nil {
			continue
		}
		out = append(out, parseExtensions(db, rows)...)
	}
	return out, nil
}

func parseExtensions(db string, rows [][]string) []Extension {
	var out []Extension
	for _, r := range rows {
		if len(r) != 2 {
			continue
		}
		if name := cleanName(r[0]); name != "" {
			out = append(out, Extension{Database: db, Name: name, Version: cleanName(r[1])})
		}
	}
	return out
}
