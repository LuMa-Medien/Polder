package databases

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// fakeExec spielt die Datenbank-Programme nach und protokolliert jeden Aufruf.
type fakeExec struct {
	mu      sync.Mutex
	have    map[string]bool
	calls   [][]string
	envs    [][]string
	handler func(argv, env []string, out io.Writer) error
}

func (f *fakeExec) LookPath(name string) (string, error) {
	if f.have[name] {
		return "/usr/bin/" + name, nil
	}
	return "", exec.ErrNotFound
}

func (f *fakeExec) Run(_ context.Context, out io.Writer, env []string, argv ...string) error {
	f.mu.Lock()
	f.calls = append(f.calls, append([]string(nil), argv...))
	f.envs = append(f.envs, append([]string(nil), env...))
	f.mu.Unlock()
	if f.handler == nil {
		return nil
	}
	return f.handler(argv, env, out)
}

func (f *fakeExec) allArgs() string {
	f.mu.Lock()
	defer f.mu.Unlock()
	var b strings.Builder
	for _, c := range f.calls {
		b.WriteString(strings.Join(c, " "))
		b.WriteString("\n")
	}
	return b.String()
}

func arg(argv []string, prefix string) string {
	for _, a := range argv {
		if strings.HasPrefix(a, prefix) {
			return strings.TrimPrefix(a, prefix)
		}
	}
	return ""
}

func has(argv []string, v string) bool {
	for _, a := range argv {
		if a == v {
			return true
		}
	}
	return false
}

// fakeRoot baut die Dateien eines Servers nach (Sockets als einfache Dateien, /var/run → /run).
func fakeRoot(t *testing.T, files map[string]string) string {
	t.Helper()
	root := t.TempDir()
	for p, content := range files {
		full := filepath.Join(root, p)
		if err := os.MkdirAll(filepath.Dir(full), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(full, []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	_ = os.MkdirAll(filepath.Join(root, "var"), 0o755)
	if err := os.Symlink("../run", filepath.Join(root, "var", "run")); err != nil {
		t.Fatal(err)
	}
	return root
}

func TestMySQLCredentialOrderAndTempFiles(t *testing.T) {
	root := fakeRoot(t, map[string]string{
		"/run/mysqld/mysqld.sock":      "",
		"/etc/mysql/debian.cnf":        "[client]\nuser=debian-sys-maint\npassword=falsch\n",
		"/etc/psa/.psa.shadow":         "Plesk\"Pass\\wort\n",
		"/root/.my.cnf":                "[client]\nuser=root\n",
		"/run/mysqld/mysqld-zwei.sock": "",
	})
	tmp := filepath.Join(t.TempDir(), "db-tmp")
	var tried []string
	f := &fakeExec{have: map[string]bool{"mariadb": true, "mariadb-dump": true}}
	f.handler = func(argv, env []string, out io.Writer) error {
		if argv[0] == "mariadb-dump" {
			fmt.Fprintln(out, "mariadb-dump  Ver 10.19 Distrib 10.11.6-MariaDB")
			return nil
		}
		sock := arg(argv, "--socket=")
		file := arg(argv, "--defaults-file=")
		src := "socket"
		if file != "" {
			b, err := os.ReadFile(file)
			if err != nil {
				return err
			}
			fi, _ := os.Stat(file)
			switch {
			case strings.HasSuffix(file, "debian.cnf"):
				src = "debian"
			case strings.HasSuffix(file, ".my.cnf") && strings.HasPrefix(file, root):
				src = "my.cnf"
			default:
				src = "temp"
				if fi.Mode().Perm() != 0o600 || filepath.Dir(file) != tmp {
					return fmt.Errorf("Zugangsdatei %s mit %v", file, fi.Mode().Perm())
				}
				if !strings.Contains(string(b), "user=\"admin\"") || !strings.Contains(string(b), `password='Plesk"Pass\\wort'`) {
					return fmt.Errorf("Inhalt: %q", b)
				}
			}
		}
		if strings.HasSuffix(sock, "mysqld.sock") {
			tried = append(tried, src)
		}
		sql := arg(argv, "--execute=")
		// Instanz 1 nur mit Plesk, Instanz 2 mit Socket-root
		ok := (strings.HasSuffix(sock, "mysqld.sock") && src == "temp") || (strings.HasSuffix(sock, "zwei.sock") && src == "socket")
		if !ok {
			return errors.New("ERROR 1045 (28000): Access denied")
		}
		switch {
		case sql == sqlMySQLVersion:
			fmt.Fprintln(out, "10.11.6-MariaDB-0+deb12u1")
		case strings.HasPrefix(sql, "START TRANSACTION READ ONLY"):
			fmt.Fprint(out, "S\tmysql\nS\tshop\nS\tsys\n"+
				"T\tshop\torders\tBASE TABLE\tInnoDB\t12\t16384\n"+
				"T\tshop\tmit\\ttab\tBASE TABLE\tInnoDB\tNULL\tNULL\n"+
				"T\tshop\tv\tVIEW\tNULL\tNULL\tNULL\n")
		}
		return nil
	}
	d := &Detector{Exec: f, Root: root, TmpDir: tmp, Dial: func(string) bool { return false }}
	list := d.Scan(context.Background())
	if len(list) != 2 {
		t.Fatalf("Instanzen: %+v", list)
	}
	byID := func(l []*Instance, id string) *Instance {
		for _, x := range l {
			if x.ID == id {
				return x
			}
		}
		t.Fatalf("%s fehlt", id)
		return nil
	}
	in := byID(list, "mysql-default")
	if in.ID != "mysql-default" || in.Engine != "mariadb" || in.Version != "10.11.6" || in.Conn.Cred.Source != SourcePlesk || in.Error != "" || in.Endpoint != "/run/mysqld/mysqld.sock" {
		t.Fatalf("%+v", in)
	}
	if strings.Join(tried, ",") != "socket,debian,temp,temp" {
		t.Fatalf("Reihenfolge: %v", tried)
	}
	if zwei := byID(list, "mysql-mysqld-zwei"); zwei.Conn.Cred.Source != SourceSocket {
		t.Fatalf("%+v", zwei)
	}
	inv := in.Inventory()
	if len(inv.Databases) != 3 || !inv.Databases[0].System || inv.Databases[1].System || len(inv.Databases[1].Tables) != 3 {
		t.Fatalf("%+v", inv)
	}
	tab := inv.Databases[1].Tables
	if tab[1].Name != "mit\ttab" || tab[1].Rows != nil || tab[2].Kind != "view" || *tab[0].Rows != 12 || *inv.Databases[1].SizeBytes != 16384 {
		t.Fatalf("%+v", tab)
	}
	entries, _ := os.ReadDir(tmp)
	if len(entries) != 0 {
		t.Fatalf("temporäre Zugangsdateien übrig: %v", entries)
	}
	if strings.Contains(f.allArgs(), "Pass") {
		t.Fatal("Passwort in Argumenten")
	}

	// manuelle Zugangsdaten werden zuerst versucht
	tried = nil
	d.Manual = []api.DbCredential{{Instance: "mysql-default", User: "admin", Password: `Plesk"Pass\wort`}}
	list = d.Scan(context.Background())
	if byID(list, "mysql-default").Conn.Cred.Source != SourceManual || strings.Join(tried, ",") != "temp,temp" {
		t.Fatalf("manuell: %v", tried)
	}
}

func TestMySQLNoCredentials(t *testing.T) {
	root := fakeRoot(t, map[string]string{"/run/mysqld/mysqld.sock": ""})
	f := &fakeExec{have: map[string]bool{"mysql": true}, handler: func([]string, []string, io.Writer) error {
		return errors.New("ERROR 1698 (28000): Access denied for user 'root'@'localhost'")
	}}
	list := (&Detector{Exec: f, Root: root, TmpDir: t.TempDir()}).Scan(context.Background())
	if len(list) != 1 || list[0].Conn.Cred.Source != SourceNone || !strings.Contains(list[0].Error, "Zugangsdaten im Web") || !strings.Contains(list[0].Error, "1698") {
		t.Fatalf("%+v", list[0])
	}
	// ohne Socket: TCP 3306
	f2 := &fakeExec{have: map[string]bool{"mysql": true}}
	list = (&Detector{Exec: f2, Root: t.TempDir(), TmpDir: t.TempDir(), Dial: func(a string) bool { return a == "127.0.0.1:3306" }}).Scan(context.Background())
	if len(list) != 1 || list[0].ID != "mysql-3306" || list[0].Conn.Host != "127.0.0.1" {
		t.Fatalf("%+v", list)
	}
}

func TestPostgresDetection(t *testing.T) {
	old := geteuid
	geteuid = func() int { return 0 }
	defer func() { geteuid = old }()
	tmp := t.TempDir()
	f := &fakeExec{have: map[string]bool{"psql": true, "pg_lsclusters": true}}
	f.handler = func(argv, env []string, out io.Writer) error {
		if argv[0] == "pg_lsclusters" {
			fmt.Fprintln(out, "16  main    5432 online postgres /var/lib/postgresql/16/main /var/log/postgresql/x.log")
			fmt.Fprintln(out, "15  alt     5433 down   postgres /var/lib/postgresql/15/alt /var/log/postgresql/y.log")
			return nil
		}
		peer := argv[0] == "runuser" && strings.Join(argv[:4], " ") == "runuser -u postgres --"
		var pass string
		for _, e := range env {
			if strings.HasPrefix(e, "PGPASSFILE=") {
				b, _ := os.ReadFile(strings.TrimPrefix(e, "PGPASSFILE="))
				pass = string(b)
			}
		}
		if !strings.Contains(strings.Join(env, " "), "default_transaction_read_only=on") {
			return errors.New("Sitzung nicht nur lesend")
		}
		if !peer && pass != `*:*:*:leser:ge\:heim\\`+"\n" {
			return errors.New("FATAL: password authentication failed")
		}
		sql := argv[len(argv)-1]
		db := arg(argv, "dbname='")
		switch {
		case sql == sqlPGVersion:
			fmt.Fprint(out, "16.4 (Debian 16.4-1)\n")
		case sql == sqlPGDatabases:
			fmt.Fprint(out, "app\x1f8000\x1ffalse\x1ftrue\x1epostgres\x1f7000\x1ffalse\x1ftrue\x1etemplate0\x1f\x1ftrue\x1ffalse\x1e")
		case sql == sqlPGRelations && db == "app'":
			fmt.Fprint(out, "public\x1fusers\x1fr\x1f-1\x1f8192\x1epublic\x1fv\x1fv\x1f0\x1f0\x1e")
		}
		return nil
	}
	d := &Detector{Exec: f, TmpDir: tmp, Root: t.TempDir(), Dial: func(string) bool { return false }}
	list := d.Scan(context.Background())
	if len(list) != 2 || list[0].ID != "postgresql-5432" || list[0].Conn.Cred.Source != SourcePeer || list[0].Version != "16.4" || list[1].Error == "" {
		t.Fatalf("%+v / %+v", list[0], list[1])
	}
	inv := list[0].Inventory()
	if len(inv.Databases) != 3 || inv.Databases[0].Tables[0].Name != "public.users" || inv.Databases[0].Tables[0].Rows != nil || inv.Databases[0].Tables[1].Kind != "view" || !inv.Databases[2].System {
		t.Fatalf("%+v", inv)
	}
	if !strings.Contains(f.allArgs(), "runuser -u postgres -- psql --cluster 16/main --no-password") {
		t.Fatal(f.allArgs())
	}
	// manuell (TCP, Passwortdatei 0600, danach gelöscht)
	d.Manual = []api.DbCredential{{Instance: "postgresql-5432", User: "leser", Password: `ge:heim\`}}
	list = d.Scan(context.Background())
	if list[0].Conn.Cred.Source != SourceManual || list[0].Error != "" {
		t.Fatalf("%+v", list[0])
	}
	if entries, _ := os.ReadDir(tmp); len(entries) != 0 {
		t.Fatal("Passwortdatei übrig")
	}
	if strings.Contains(f.allArgs(), "ge:heim") {
		t.Fatal("Passwort in Argumenten")
	}
}

// Verbotene (schreibende bzw. sperrende) Optionen der Dump-Programme.
var forbidden = []string{
	"--master-data", "--source-data", "--flush-logs", "-F", "--flush-privileges", "--lock-all-tables", "-x",
	"--lock-tables", "-l", "--dump-slave", "--dump-replica", "--apply-slave-statements", "--apply-replica-statements",
	"--delete-master-logs", "--delete-source-logs", "--include-master-host-port", "--add-drop-database", "--clean",
	"--single-transaction=0", "--skip-single-transaction",
}

var writeSQL = regexp.MustCompile(`(?i)\b(FLUSH|SET\s+GLOBAL|CREATE|INSERT|UPDATE|DELETE|DROP|ALTER|GRANT|REVOKE|LOCK\s+TABLE|TRUNCATE|RESET|PURGE|KILL)\b`)

func checkArgv(t *testing.T, argv []string, secrets ...string) {
	t.Helper()
	for _, a := range argv {
		name, _, _ := strings.Cut(a, "=")
		for _, f := range forbidden {
			if a == f || name == f {
				t.Errorf("verbotene Option %q in %v", a, argv)
			}
		}
		if strings.HasPrefix(a, "--execute=") && writeSQL.MatchString(a) {
			t.Errorf("schreibendes SQL in %q", a)
		}
		for _, s := range secrets {
			if strings.Contains(a, s) {
				t.Errorf("Passwort in Argument %q", a)
			}
		}
	}
}

func TestDumpCommandLinesNeverWrite(t *testing.T) {
	tmp := t.TempDir()
	plan := Plan{Dump: true, Full: []string{"orders"}, Structure: []string{"log", "v"}, Skip: []string{"cache"}}
	cases := []*Instance{
		{ID: "mysql-default", Family: FamilyMySQL, Engine: "mysql", Client: "mysql", Dump: "mysqldump", DumpIsMySQL: true,
			Conn: Conn{Family: FamilyMySQL, Socket: "/run/mysqld/mysqld.sock", Cred: Credential{Source: SourceSocket}}},
		{ID: "mysql-default", Family: FamilyMySQL, Engine: "mariadb", Client: "mariadb", Dump: "mariadb-dump",
			Conn: Conn{Family: FamilyMySQL, Socket: "/run/mysqld/mysqld.sock", Cred: Credential{Source: SourcePlesk, User: "admin", Password: "Geheim-1"}}},
		{ID: "mysql-3306", Family: FamilyMySQL, Engine: "mariadb", Client: "mysql", Dump: "mysqldump", DumpIsMySQL: true,
			Conn: Conn{Family: FamilyMySQL, Host: "127.0.0.1", Port: 3306, Cred: Credential{Source: SourceManual, User: "u", Password: `Ge"heim'2`}}},
		{ID: "mysql-default", Family: FamilyMySQL, Engine: "mysql", Client: "mysql", Dump: "mysqldump", DumpIsMySQL: true,
			Conn: Conn{Family: FamilyMySQL, Socket: "/s", Cred: Credential{Source: SourceDebian, DefaultsFile: "/etc/mysql/debian.cnf"}}},
		{ID: "postgresql-5432", Family: FamilyPostgres, Engine: "postgresql", Client: "psql", Dump: "pg_dump",
			Conn: Conn{Family: FamilyPostgres, Cluster: "16/main", Port: 5432, Cred: Credential{Source: SourcePeer}}},
		{ID: "postgresql-5432", Family: FamilyPostgres, Engine: "postgresql", Client: "psql", Dump: "pg_dump",
			Conn: Conn{Family: FamilyPostgres, Port: 5432, Cred: Credential{Source: SourceManual, User: "leser", Password: "Geheim-3"}}},
	}
	secrets := []string{"Geheim-1", `Ge"heim'2`, "Geheim-3"}
	for _, in := range cases {
		s, err := NewSession(in.Conn, tmp)
		if err != nil {
			t.Fatal(err)
		}
		jobs := []Job{DatabaseJob(in, s, "shop", plan), GlobalsJob(in, s)}
		for _, j := range jobs {
			for _, st := range j.Steps {
				checkArgv(t, st.Argv, secrets...)
				checkArgv(t, st.MySQLGlobals, secrets...)
			}
			for _, e := range j.Env {
				if strings.HasPrefix(e, "MYSQL_PWD=") && in.Conn.Cred.Password != `Ge"heim'2` {
					t.Errorf("MYSQL_PWD ohne Not: %q", e)
				}
			}
		}
		db := jobs[0]
		if in.Family == FamilyMySQL {
			a := db.Steps[0].Argv
			for _, need := range []string{"--single-transaction", "--quick", "--skip-lock-tables", "--routines", "--triggers", "--events", "--hex-blob",
				"--default-character-set=utf8mb4", "--no-tablespaces", "--ignore-table=shop.log", "--ignore-table=shop.v", "--ignore-table=shop.cache"} {
				if !has(a, need) {
					t.Errorf("%s fehlt: %v", need, a)
				}
			}
			if !strings.HasPrefix(a[1], "--defaults-file=") && a[1] != "--no-defaults" {
				t.Errorf("Optionsdatei nicht zuerst: %v", a)
			}
			if has(a, "--set-gtid-purged=OFF") != in.DumpIsMySQL {
				t.Errorf("--set-gtid-purged: %v", a)
			}
			if has(a, "--column-statistics=0") != (in.DumpIsMySQL && in.Engine == "mariadb") {
				t.Errorf("--column-statistics: %v", a)
			}
			if a[len(a)-2] != "--" || a[len(a)-1] != "shop" {
				t.Errorf("Datenbankname nicht nach --: %v", a)
			}
			b := db.Steps[1].Argv
			if !has(b, "--no-data") || strings.Join(b[len(b)-4:], " ") != "-- shop log v" || has(b, "--routines") {
				t.Errorf("Struktur-Teil: %v", b)
			}
		} else {
			a := db.Steps[0].Argv
			if !has(a, `--exclude-table-data="log"`) && !has(a, "--exclude-table-data=\"log\"") {
				// Tabellen ohne Schema
				t.Errorf("exclude-table-data: %v", a)
			}
			if !has(a, `--exclude-table="cache"`) || !has(a, "--format=plain") || a[len(a)-1] != "--dbname=dbname='shop'" {
				t.Errorf("pg_dump: %v", a)
			}
			if in.Conn.Cred.Source == SourcePeer && strings.Join(a[:7], " ") != "runuser -u postgres -- pg_dump --cluster 16/main" {
				// nur als root
				if geteuid() == 0 {
					t.Errorf("peer: %v", a)
				}
			}
			g := jobs[1].Steps[0].Argv
			if !has(g, "--globals-only") || has(g, "--no-role-passwords") != (in.Conn.Cred.Source != SourcePeer) {
				t.Errorf("pg_dumpall: %v", g)
			}
		}
		s.Close()
	}
	for _, q := range append(append(ReadOnlyStatements(), LoadStatements()...), SoftwareStatements()...) {
		for _, st := range strings.Split(q, ";") {
			st = strings.TrimSpace(st)
			if st == "" {
				continue
			}
			if !regexp.MustCompile(`^(SELECT|SHOW|START TRANSACTION READ ONLY|ROLLBACK)\b`).MatchString(st) || writeSQL.MatchString(strings.ReplaceAll(st, "SHOW CREATE USER", "SHOW")) {
				t.Errorf("Abfrage nicht nur lesend: %q", st)
			}
		}
	}
	if entries, _ := os.ReadDir(tmp); len(entries) != 0 {
		t.Fatal("Session.Close räumt nicht auf")
	}
	if pgPattern(`app."Kunden"`) != `"app"."""Kunden"""` || PGConnInfo(`a'b\c`) != `dbname='a\'b\\c'` {
		t.Fatal(pgPattern(`app."Kunden"`), PGConnInfo(`a'b\c`))
	}
}

func TestRunJobStreamsWithFakePrograms(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("Shell-Skripte")
	}
	bin := t.TempDir()
	write := func(name, script string) {
		if err := os.WriteFile(filepath.Join(bin, name), []byte("#!/bin/sh\n"+script), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	write("mysqldump", `if [ "$1" = "--fail" ]; then echo "mysqldump: Got error: 1044: Access denied" >&2; exit 2; fi
for a in "$@"; do last="$a"; done
echo "CREATE TABLE $last;"; echo "-- PGOPTIONS=$PGOPTIONS"`)
	write("mysql", `case "$*" in *"FROM mysql.user"*) printf "'a'@'%%'\n'b'@'localhost'\n";; *) echo "CREATE USER 'a'@'%' IDENTIFIED BY PASSWORD '*X'"; echo "GRANT SELECT ON *.* TO 'a'@'%'"; echo "CREATE USER 'b'@'localhost';";; esac`)
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	dir := t.TempDir()
	job := Job{Env: []string{"PGOPTIONS=-c x=1"}, Steps: []Step{
		{Comment: "Tabellen mit Inhalt", Argv: []string{"mysqldump", "--", "shop"}},
		{Comment: "nur Struktur", Argv: []string{"mysqldump", "--", "shop", "log"}},
		{Comment: "Benutzer", MySQLGlobals: []string{"mysql", "--batch"}},
	}}
	p, err := WriteJob(dir, job)
	if err != nil {
		t.Fatal(err)
	}
	if fi, _ := os.Stat(p); fi.Mode().Perm() != 0o600 {
		t.Fatal("Auftrag nicht 0600")
	}
	var out bytes.Buffer
	if err := RunJob(context.Background(), OSExec{}, p, &out); err != nil {
		t.Fatal(err)
	}
	want := "-- Tabellen mit Inhalt\nCREATE TABLE shop;\n-- PGOPTIONS=-c x=1\n\n-- nur Struktur\nCREATE TABLE log;\n-- PGOPTIONS=-c x=1\n\n" +
		"-- Benutzer\nCREATE USER 'a'@'%' IDENTIFIED BY PASSWORD '*X';\nGRANT SELECT ON *.* TO 'a'@'%';\nCREATE USER 'b'@'localhost';\n\n"
	if out.String() != want {
		t.Fatalf("%q", out.String())
	}
	job.Steps[1].Argv = []string{"mysqldump", "--fail"}
	p2, _ := WriteJob(dir, job)
	err = RunJob(context.Background(), OSExec{}, p2, io.Discard)
	if err == nil || !strings.Contains(err.Error(), "1044") {
		t.Fatalf("Fehler nicht weitergegeben: %v", err)
	}
	if RunJob(context.Background(), OSExec{}, filepath.Join(dir, "fehlt"), io.Discard) == nil {
		t.Fatal("fehlender Auftrag")
	}
}

func TestBackupRunStreamsEachDatabase(t *testing.T) {
	root := fakeRoot(t, map[string]string{"/run/mysqld/mysqld.sock": ""})
	data := t.TempDir()
	f := &fakeExec{have: map[string]bool{"mariadb": true, "mariadb-dump": true}}
	f.handler = func(argv, env []string, out io.Writer) error {
		switch argv[0] {
		case "mariadb-dump":
			if has(argv, "--version") {
				fmt.Fprintln(out, "mariadb-dump Ver 10.19 Distrib 10.11.6-MariaDB")
				return nil
			}
			if has(argv, "kaputt") {
				return errors.New("mariadb-dump: Got error: 1045")
			}
			fmt.Fprintf(out, "DUMP %s\n", strings.Join(argv[len(argv)-2:], " "))
			return nil
		}
		sql := arg(argv, "--execute=")
		switch {
		case sql == sqlMySQLVersion:
			fmt.Fprintln(out, "10.11.6-MariaDB")
		case strings.HasPrefix(sql, "START TRANSACTION"):
			fmt.Fprint(out, "S\tinformation_schema\nS\tkaputt\nS\tlogs\nS\tshop\nT\tshop\torders\tBASE TABLE\tInnoDB\t1\t1\nT\tlogs\tbig\tBASE TABLE\tInnoDB\t1\t1\nT\tkaputt\tt\tBASE TABLE\tInnoDB\t1\t1\n")
		}
		return nil
	}
	var mu sync.Mutex
	var opts []restic.BackupOptions
	streams := map[string]string{}
	b := &Backup{
		Exec:      f,
		Detector:  &Detector{Exec: f, Root: root, TmpDir: filepath.Join(data, "db-tmp")},
		TmpDir:    filepath.Join(data, "db-tmp"),
		StateFile: filepath.Join(data, "db-content.json"),
		SelfCmd:   []string{"/usr/bin/polder-agent", "db-dump"},
		Host:      "Server",
		Now:       func() time.Time { return now },
		Restic: func(ctx context.Context, o restic.BackupOptions) (*restic.BackupResult, error) {
			// wie restic --stdin-from-command: Unterbefehl mit dem Auftrag ausführen
			var out bytes.Buffer
			err := RunJob(ctx, f, o.Paths[len(o.Paths)-1], &out)
			mu.Lock()
			opts = append(opts, o)
			streams[o.StdinFilename] = out.String()
			mu.Unlock()
			if err != nil {
				return nil, &restic.ExitError{Code: 1, Message: err.Error()}
			}
			return &restic.BackupResult{Summary: &restic.BackupSummary{SnapshotID: strings.Repeat("a", 64), TotalBytesProcessed: int64(out.Len())}}, nil
		},
	}
	s := api.DatabaseSettings{Enabled: true, DefaultMode: "full", Rules: []api.DatabaseRule{rule("logs", sp("big"), "structure", nil)}}
	inv, results, warnings := b.Run(context.Background(), s, map[string]time.Time{"mysql-default/shop/orders": days(3)})
	if len(inv.Instances) != 1 || len(inv.Instances[0].Databases) != 4 {
		t.Fatalf("%+v", inv)
	}
	if len(results) != 4 || len(warnings) != 1 || !strings.Contains(warnings[0], "kaputt") || !strings.Contains(warnings[0], "1045") {
		t.Fatalf("%+v %v", results, warnings)
	}
	byDB := map[string]Result{}
	for _, r := range results {
		byDB[r.Database] = r
	}
	if r := byDB["kaputt"]; r.Error == nil || len(r.TablesFull) != 0 {
		t.Fatalf("%+v", r)
	}
	if r := byDB["logs"]; r.Error != nil || len(r.TablesStructure) != 1 || r.Bytes == 0 {
		t.Fatalf("%+v", r)
	}
	if _, ok := byDB["information_schema"]; ok {
		t.Fatal("information_schema gedumpt")
	}
	if byDB[GlobalsName].Error != nil {
		t.Fatalf("%+v", byDB[GlobalsName])
	}
	o := opts[len(opts)-1]
	if !o.StdinFromCommand || o.StdinFilename != "/luma-db/mysql-default/_globals.sql" || strings.Join(o.Tags, ",") != "luma-db,db:mysql-default/_globals" ||
		o.Host != "Server" || strings.Join(o.Paths[:2], " ") != "/usr/bin/polder-agent db-dump" {
		t.Fatalf("%+v", o)
	}
	if !strings.Contains(streams["/luma-db/mysql-default/shop.sql"], "DUMP -- shop") || !strings.Contains(streams["/luma-db/mysql-default/logs.sql"], "DUMP logs big") {
		t.Fatalf("%v", streams)
	}
	if g := streams["/luma-db/mysql-default/_globals.sql"]; !strings.Contains(g, "--system=users") || !strings.Contains(g, "DUMP --skip-lock-tables --default-character-set=utf8mb4") {
		t.Fatalf("Globals: %q", streams["/luma-db/mysql-default/_globals.sql"])
	}
	st := LoadState(b.StateFile)
	if !st["mysql-default/shop/orders"].Equal(now) || len(st) != 1 {
		t.Fatalf("lokaler Stand: %v", st)
	}
	if entries, _ := os.ReadDir(b.TmpDir); len(entries) != 0 {
		t.Fatalf("Aufträge/Zugangsdateien übrig: %v", entries)
	}

	// Instanz abgeschaltet → kein Dump, aber Bestand; restic 0.18.0 → Ausweichname
	opts = nil
	s.Instances = map[string]api.DatabaseInstance{"mysql-default": {Enabled: false}}
	if _, results, _ := b.Run(context.Background(), s, nil); len(results) != 0 || len(opts) != 0 {
		t.Fatal("abgeschaltete Instanz gesichert")
	}
	s.Instances = nil
	b.FlatPaths = true
	b.Run(context.Background(), s, nil)
	if opts[0].StdinFilename != "/luma-db_mysql-default_kaputt.sql" {
		t.Fatalf("%+v", opts[0])
	}
}
