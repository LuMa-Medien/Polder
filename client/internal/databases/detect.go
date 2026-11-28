package databases

import (
	"bytes"
	"context"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Instance ist eine erkannte Instanz samt gewählten Zugangsdaten und Bestand.
type Instance struct {
	ID       string
	Family   string
	Engine   string // mysql | mariadb | postgresql
	Version  string
	Endpoint string
	Conn     Conn
	Error    string
	// Client/Dump: Programme für Abfragen und Dumps (MySQL: mariadb/mysql bzw. mariadb-dump/mysqldump)
	Client, Dump string
	// DumpIsMySQL: das Dump-Programm stammt von MySQL (nicht MariaDB) – kennt --set-gtid-purged
	DumpIsMySQL bool
	Databases   []api.DbDatabase
}

// Inventory wandelt die Instanz in das API-Format.
func (in *Instance) Inventory() api.DbInstance {
	opt := func(s string) *string {
		if s == "" {
			return nil
		}
		return &s
	}
	return api.DbInstance{ID: in.ID, Engine: in.Engine, Version: opt(in.Version), Endpoint: opt(in.Endpoint),
		CredentialSource: in.Conn.Cred.Source, Error: opt(in.Error), Databases: in.Databases}
}

// Detector erkennt Instanzen (Konzept: Sockets, pg_lsclusters, Ports) und liest den Bestand.
type Detector struct {
	Exec Exec
	// Root ist ein Präfix für alle Dateipfade (Tests mit nachgebauten Dateien); leer = echtes System.
	Root string
	// TmpDir für temporäre Zugangsdateien (0700, Agent-Verzeichnis).
	TmpDir string
	// Manual: im Web hinterlegte Zugangsdaten (werden zuerst versucht).
	Manual []api.DbCredential
	// Dial prüft einen TCP-Port (nil = net.DialTimeout mit 1 s).
	Dial func(addr string) bool
	// TrustSocket/TrustPort: gehört ein Socket bzw. der auf 127.0.0.1:port lauschende Prozess root oder einem
	// Dienstkonto der Datenbanken (siehe trust.go)? nil = prüfen (mit Root, also nachgebauten Dateien: nicht).
	TrustSocket func(path string) bool
	TrustPort   func(port int) bool
}

func (d *Detector) path(p string) string { return d.Root + p }

func (d *Detector) exists(p string) bool {
	_, err := os.Stat(d.path(p))
	return err == nil
}

func (d *Detector) dial(addr string) bool {
	if d.Dial != nil {
		return d.Dial(addr)
	}
	c, err := net.DialTimeout("tcp", addr, time.Second)
	if err != nil {
		return false
	}
	_ = c.Close()
	return true
}

// manual liefert die im Web hinterlegten Zugangsdaten einer Instanz. Sie kommen vom Server und werden hier
// noch einmal geprüft (ein übernommener Server soll sie nicht als Hebel nutzen können): ohne Steuerzeichen
// (ein Zeilenumbruch würde in der MySQL-Optionsdatei bzw. der pgpass-Datei eine weitere Zeile – etwa
// plugin-dir, init-command oder einen anderen Host – einschleusen) und mit den Längengrenzen des Servers.
// Verbunden wird damit nur mit der lokal erkannten Instanz (Socket bzw. 127.0.0.1).
func (d *Detector) manual(id string) *api.DbCredential {
	for i := range d.Manual {
		m := &d.Manual[i]
		if m.Instance == id && m.User != "" && ValidCredential(m.User, 255) && ValidCredential(m.Password, 1024) {
			return m
		}
	}
	return nil
}

// ValidCredential: gültiges UTF-8, höchstens maxRunes Zeichen, keine Steuerzeichen.
func ValidCredential(s string, maxRunes int) bool {
	if !utf8.ValidString(s) || utf8.RuneCountInString(s) > maxRunes {
		return false
	}
	for _, r := range s {
		if unicode.IsControl(r) || r == '\u2028' || r == '\u2029' {
			return false
		}
	}
	return true
}

// Scan findet alle Instanzen und liest ihren Bestand. Fehler stehen je Instanz in Error.
func (d *Detector) Scan(ctx context.Context) []*Instance {
	var out []*Instance
	out = append(out, d.mysqlInstances(ctx)...)
	out = append(out, d.postgresInstances(ctx)...)
	return out
}

var idSanitize = regexp.MustCompile(`[^a-z0-9._-]+`)

// instanceID: stabil, <engine-familie>-<socket-name|port>; bei MySQL/MariaDB immer „mysql-…“ (die Engine ist
// erst nach der Anmeldung bekannt), Standard-Socket = „mysql-default“; PostgreSQL „postgresql-<port>“.
func instanceID(family, suffix string) string {
	s := strings.Trim(idSanitize.ReplaceAllString(strings.ToLower(suffix), "-"), "-._")
	if s == "" {
		s = "default"
	}
	id := family + "-" + s
	if len(id) > 100 {
		id = id[:100]
	}
	return id
}

// --- MySQL / MariaDB ---------------------------------------------------------------------

var mysqlSocketGlobs = []string{"/run/mysqld/*.sock", "/var/run/mysqld/*.sock", "/var/lib/mysql/mysql.sock", "/tmp/mysql.sock"}

func (d *Detector) mysqlInstances(ctx context.Context) []*Instance {
	cands := d.mysqlCandidates(ctx)
	for _, in := range cands {
		if in.Error != "" {
			continue
		}
		d.mysqlConnect(ctx, in)
		if in.Error == "" {
			d.mysqlDumpProgram(ctx, in)
			d.mysqlInventory(ctx, in)
		}
	}
	return cands
}

// mysqlCandidates findet die Instanzen (vertrauenswürdige Sockets, sonst 127.0.0.1:3306) ohne Anmeldung.
func (d *Detector) mysqlCandidates(_ context.Context) []*Instance {
	client := ""
	for _, p := range []string{"mariadb", "mysql"} {
		if _, err := d.Exec.LookPath(p); err == nil {
			client = p
			break
		}
	}
	var cands []*Instance
	var seen []os.FileInfo
	for _, g := range mysqlSocketGlobs {
		matches, _ := filepath.Glob(d.path(g))
		sort.Strings(matches)
		for _, m := range matches {
			fi, err := os.Stat(m)
			if err != nil || fi.Mode()&os.ModeSocket == 0 && d.Root == "" || !d.trustSocket(m) {
				continue
			}
			dup := false
			for _, s := range seen {
				if os.SameFile(s, fi) {
					dup = true
				}
			}
			if dup {
				continue
			}
			seen = append(seen, fi)
			name := strings.TrimSuffix(filepath.Base(m), ".sock")
			if name == "mysqld" || name == "mysql" {
				name = "default"
			}
			ep := strings.TrimPrefix(m, d.Root)
			cands = append(cands, &Instance{ID: instanceID(FamilyMySQL, name), Family: FamilyMySQL, Engine: "mysql",
				Endpoint: ep, Conn: Conn{Family: FamilyMySQL, Socket: m}})
		}
	}
	if len(cands) == 0 && d.dial("127.0.0.1:3306") && d.trustPort(3306) {
		cands = append(cands, &Instance{ID: instanceID(FamilyMySQL, "3306"), Family: FamilyMySQL, Engine: "mysql",
			Endpoint: "127.0.0.1:3306", Conn: Conn{Family: FamilyMySQL, Host: "127.0.0.1", Port: 3306}})
	}
	for _, in := range cands {
		in.Client = client
		if client == "" {
			in.Conn.Cred.Source = SourceNone
			in.Error = "mysql-/mariadb-Client nicht installiert"
		}
	}
	return cands
}

// mysqlCredentials in der Reihenfolge des Vertrags (manuelle Zugangsdaten zuerst, siehe API.md).
func (d *Detector) mysqlCredentials(in *Instance) []Credential {
	var list []Credential
	if m := d.manual(in.ID); m != nil {
		list = append(list, Credential{Source: SourceManual, User: m.User, Password: m.Password})
	}
	if in.Conn.Socket != "" {
		list = append(list, Credential{Source: SourceSocket})
	}
	if d.exists("/etc/mysql/debian.cnf") {
		list = append(list, Credential{Source: SourceDebian, DefaultsFile: d.path("/etc/mysql/debian.cnf")})
	}
	if b, err := os.ReadFile(d.path("/etc/psa/.psa.shadow")); err == nil {
		if pw := strings.TrimRight(string(b), "\r\n"); pw != "" {
			list = append(list, Credential{Source: SourcePlesk, User: "admin", Password: pw})
		}
	}
	if d.exists("/root/.my.cnf") {
		list = append(list, Credential{Source: SourceMyCnf, DefaultsFile: d.path("/root/.my.cnf")})
	}
	return list
}

func (d *Detector) mysqlConnect(ctx context.Context, in *Instance) {
	var lastErr error
	for _, cred := range d.mysqlCredentials(in) {
		c := in.Conn
		c.Cred = cred
		rows, err := d.query(ctx, c, func(s *Session) ([][]string, error) { return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLVersion) })
		if err != nil {
			lastErr = err
			continue
		}
		in.Conn = c
		if len(rows) > 0 && len(rows[0]) > 0 {
			v := rows[0][0]
			if strings.Contains(strings.ToLower(v), "mariadb") {
				in.Engine = "mariadb"
			}
			in.Version, _, _ = strings.Cut(v, "-")
		}
		return
	}
	in.Conn.Cred = Credential{Source: SourceNone}
	in.Error = "Anmeldung nicht möglich – bitte Zugangsdaten im Web hinterlegen"
	if lastErr != nil {
		in.Error += " (" + shortError(lastErr) + ")"
	}
}

// query öffnet eine Session (temporäre Zugangsdatei), führt f aus und räumt auf.
func (d *Detector) query(ctx context.Context, c Conn, f func(*Session) ([][]string, error)) ([][]string, error) {
	s, err := NewSession(c, d.TmpDir)
	if err != nil {
		return nil, err
	}
	defer s.Close()
	return f(s)
}

func (d *Detector) mysqlDumpProgram(ctx context.Context, in *Instance) {
	order := []string{"mysqldump", "mariadb-dump"}
	if in.Engine == "mariadb" {
		order = []string{"mariadb-dump", "mysqldump"}
	}
	for _, p := range order {
		if _, err := d.Exec.LookPath(p); err == nil {
			in.Dump = p
			var out bytes.Buffer
			vctx, cancel := context.WithTimeout(ctx, 10*time.Second)
			err := d.Exec.Run(vctx, &out, nil, p, "--version")
			cancel()
			in.DumpIsMySQL = err == nil && !strings.Contains(strings.ToLower(out.String()), "mariadb")
			return
		}
	}
}

// MySQL-Systemdatenbanken: nicht gesichert außer „mysql“ (eigene Datei, Struktur und Inhalt).
var mysqlSystem = map[string]bool{"information_schema": true, "performance_schema": true, "sys": true, "mysql": true}

// MySQLNeverDumped sind Datenbanken ohne Dump (virtuell bzw. nur Sichten auf andere Daten).
var mysqlNeverDumped = map[string]bool{"information_schema": true, "performance_schema": true, "sys": true}

func (d *Detector) mysqlInventory(ctx context.Context, in *Instance) {
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) {
		return mysqlQuery(ctx, d.Exec, s, in.Client, sqlMySQLInventory)
	})
	if err != nil {
		in.Error = "Bestand nicht lesbar: " + shortError(err)
		return
	}
	idx := map[string]int{}
	for _, r := range rows {
		switch {
		case len(r) == 2 && r[0] == "S":
			idx[r[1]] = len(in.Databases)
			in.Databases = append(in.Databases, api.DbDatabase{Name: r[1], System: mysqlSystem[r[1]], Tables: []api.DbTable{}})
		case len(r) == 7 && r[0] == "T":
			i, ok := idx[r[1]]
			if !ok {
				continue
			}
			kind := "table"
			if strings.Contains(r[3], "VIEW") {
				kind = "view"
			}
			t := api.DbTable{Name: r[2], Kind: kind, Engine: nullString(r[4]), Rows: nullInt(r[5]), SizeBytes: nullInt(r[6])}
			db := &in.Databases[i]
			db.Tables = append(db.Tables, t)
			if t.SizeBytes != nil {
				if db.SizeBytes == nil {
					db.SizeBytes = new(int64)
				}
				*db.SizeBytes += *t.SizeBytes
			}
		}
	}
}

// --- PostgreSQL --------------------------------------------------------------------------

// Cluster ist eine Zeile aus pg_lsclusters.
type Cluster struct {
	Version, Name, Status string
	Port                  int
}

// ParseClusters liest „pg_lsclusters --no-header“ (Kopfzeile wird übersprungen).
func ParseClusters(out string) []Cluster {
	var cl []Cluster
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		if len(f) < 4 || f[0] == "Ver" {
			continue
		}
		port, err := strconv.Atoi(f[2])
		if err != nil {
			continue
		}
		cl = append(cl, Cluster{Version: f[0], Name: f[1], Port: port, Status: f[3]})
	}
	return cl
}

var pgSocketRe = regexp.MustCompile(`\.s\.PGSQL\.(\d+)$`)

func (d *Detector) postgresInstances(ctx context.Context) []*Instance {
	cands := d.postgresCandidates(ctx)
	for _, in := range cands {
		if in.Error != "" {
			continue
		}
		in.Client, in.Dump = "psql", "pg_dump"
		d.pgConnect(ctx, in)
		if in.Error == "" {
			d.pgInventory(ctx, in)
		}
	}
	return cands
}

// postgresCandidates findet die Cluster (pg_lsclusters, sonst vertrauenswürdige Sockets bzw. 127.0.0.1:5432)
// ohne Anmeldung; ohne psql keine.
func (d *Detector) postgresCandidates(ctx context.Context) []*Instance {
	if _, err := d.Exec.LookPath("psql"); err != nil {
		return nil
	}
	var cands []*Instance
	if _, err := d.Exec.LookPath("pg_lsclusters"); err == nil {
		var out bytes.Buffer
		lctx, cancel := context.WithTimeout(ctx, 30*time.Second)
		err := d.Exec.Run(lctx, &out, nil, "pg_lsclusters", "--no-header")
		cancel()
		if err == nil {
			for _, c := range ParseClusters(out.String()) {
				in := &Instance{ID: instanceID(FamilyPostgres, strconv.Itoa(c.Port)), Family: FamilyPostgres, Engine: "postgresql",
					Endpoint: pgSocketDir + "/.s.PGSQL." + strconv.Itoa(c.Port),
					Conn:     Conn{Family: FamilyPostgres, Cluster: c.Version + "/" + c.Name, Port: c.Port, SocketDir: d.path(pgSocketDir)}}
				if !strings.HasPrefix(c.Status, "online") {
					in.Conn.Cred.Source = SourceNone
					in.Error = "Cluster " + c.Version + "/" + c.Name + " läuft nicht"
				}
				cands = append(cands, in)
			}
		}
	}
	if len(cands) == 0 {
		for _, g := range []string{pgSocketDir + "/.s.PGSQL.*", "/tmp/.s.PGSQL.*"} {
			matches, _ := filepath.Glob(d.path(g))
			for _, m := range matches {
				sm := pgSocketRe.FindStringSubmatch(m)
				if sm == nil || strings.HasSuffix(m, ".lock") || !d.trustSocket(m) {
					continue
				}
				port, _ := strconv.Atoi(sm[1])
				id := instanceID(FamilyPostgres, sm[1])
				dup := false
				for _, c := range cands {
					dup = dup || c.ID == id
				}
				if dup {
					continue
				}
				cands = append(cands, &Instance{ID: id, Family: FamilyPostgres, Engine: "postgresql", Endpoint: strings.TrimPrefix(m, d.Root),
					Conn: Conn{Family: FamilyPostgres, SocketDir: filepath.Dir(m), Port: port}})
			}
		}
	}
	if len(cands) == 0 && d.dial("127.0.0.1:5432") && d.trustPort(5432) {
		cands = append(cands, &Instance{ID: instanceID(FamilyPostgres, "5432"), Family: FamilyPostgres, Engine: "postgresql",
			Endpoint: "127.0.0.1:5432", Conn: Conn{Family: FamilyPostgres, Host: "127.0.0.1", Port: 5432}})
	}
	return cands
}

func (d *Detector) pgConnect(ctx context.Context, in *Instance) {
	var creds []Credential
	// manuelle Zugangsdaten gehen über TCP an 127.0.0.1:port (siehe PGArgs) – nur, wenn dort die Datenbank lauscht
	if m := d.manual(in.ID); m != nil && (in.Conn.Host != "" || d.trustPort(in.Conn.Port)) {
		creds = append(creds, Credential{Source: SourceManual, User: m.User, Password: m.Password})
	}
	if in.Conn.Host == "" {
		creds = append(creds, Credential{Source: SourcePeer})
	}
	var lastErr error
	for _, cred := range creds {
		c := in.Conn
		c.Cred = cred
		rows, err := d.query(ctx, c, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGVersion) })
		if err != nil {
			lastErr = err
			continue
		}
		in.Conn = c
		if len(rows) > 0 && len(rows[0]) > 0 {
			in.Version = strings.Fields(rows[0][0] + " ")[0]
		}
		return
	}
	in.Conn.Cred = Credential{Source: SourceNone}
	in.Error = "Anmeldung nicht möglich – bitte Zugangsdaten im Web hinterlegen"
	if lastErr != nil {
		in.Error += " (" + shortError(lastErr) + ")"
	}
}

func (d *Detector) pgInventory(ctx context.Context, in *Instance) {
	rows, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, "postgres", sqlPGDatabases) })
	if err != nil {
		in.Error = "Bestand nicht lesbar: " + shortError(err)
		return
	}
	for _, r := range rows {
		if len(r) != 4 {
			continue
		}
		db := api.DbDatabase{Name: r[0], SizeBytes: nullInt(r[1]), System: r[0] == "template0" || r[0] == "template1", Tables: []api.DbTable{}}
		if r[3] == "true" && !db.System {
			rels, err := d.query(ctx, in.Conn, func(s *Session) ([][]string, error) { return pgQuery(ctx, d.Exec, s, r[0], sqlPGRelations) })
			if err == nil {
				for _, t := range rels {
					if len(t) != 5 {
						continue
					}
					kind := "table"
					if t[2] == "v" || t[2] == "m" {
						kind = "view"
					}
					db.Tables = append(db.Tables, api.DbTable{Name: t[0] + "." + t[1], Kind: kind, Rows: nullInt(t[3]), SizeBytes: nullInt(t[4])})
				}
			}
		}
		in.Databases = append(in.Databases, db)
	}
}

// PGNeverDumped sind PostgreSQL-Datenbanken ohne Dump.
var pgNeverDumped = map[string]bool{"template0": true, "template1": true}

// NeverDumped meldet Systemdatenbanken, die nie gedumpt werden.
func NeverDumped(family, database string) bool {
	if family == FamilyPostgres {
		return pgNeverDumped[database]
	}
	return mysqlNeverDumped[database]
}

// --- Hilfen ------------------------------------------------------------------------------

func nullString(v string) *string {
	if v == mysqlNullMarker || v == "" {
		return nil
	}
	return &v
}

func nullInt(v string) *int64 {
	n, err := strconv.ParseInt(strings.TrimSpace(v), 10, 64)
	if err != nil || n < 0 {
		return nil
	}
	return &n
}

// shortError kürzt Fehlermeldungen für Bestand und Lauf (erste Zeile, höchstens 300 Zeichen).
func shortError(err error) string {
	if err == nil {
		return ""
	}
	msg := strings.Join(strings.Fields(err.Error()), " ")
	if r := []rune(msg); len(r) > 300 {
		msg = string(r[:299]) + "…"
	}
	return msg
}
