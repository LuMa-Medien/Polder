package backup

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
	"github.com/LuMa-Medien/polder/client/internal/dumps"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// TestMain: Startet restic die Test-Programmdatei als „polder-agent db-dump <Auftrag>“, führt sie den Auftrag aus.
func TestMain(m *testing.M) {
	if os.Getenv("POLDER_TEST_DBDUMP_HELPER") == "1" && len(os.Args) > 2 && os.Args[len(os.Args)-2] == "db-dump" {
		if err := databases.RunJob(context.Background(), databases.OSExec{}, os.Args[len(os.Args)-1], os.Stdout); err != nil {
			os.Stderr.WriteString(err.Error() + "\n")
			os.Exit(1)
		}
		os.Exit(0)
	}
	os.Exit(m.Run())
}

const itDB = "polder_agent_it"

func runSQL(t *testing.T, argv ...string) string {
	t.Helper()
	var out, errb bytes.Buffer
	cmd := exec.Command(argv[0], argv[1:]...)
	cmd.Dir = "/"
	cmd.Stdout, cmd.Stderr = &out, &errb
	if err := cmd.Run(); err != nil {
		t.Fatalf("%v: %v %s", argv, err, errb.String())
	}
	return out.String()
}

func mysqlStatus(t *testing.T) map[string]string {
	out := runSQL(t, "mariadb", "--no-defaults", "-u", "root", "--socket=/run/mysqld/mysqld.sock", "--batch", "--skip-column-names", "-e",
		"SHOW GLOBAL STATUS WHERE Variable_name IN ('Com_flush','Com_lock_tables','Com_insert','Com_update','Com_delete','Com_create_table','Com_drop_table','Com_alter_table','Com_set_option_global','Com_create_user','Com_grant')")
	m := map[string]string{}
	for _, l := range strings.Split(strings.TrimSpace(out), "\n") {
		if k, v, ok := strings.Cut(l, "\t"); ok {
			m[k] = v
		}
	}
	return m
}

// Integrationstest mit echter MariaDB, echtem PostgreSQL (peer als postgres), echtem restic und rest-server.
// Übersprungen, wenn etwas davon fehlt oder der Test nicht als root läuft.
func TestDatabaseDumpsWithRealServers(t *testing.T) {
	bin := fakeserver.FindTool("restic")
	if v := os.Getenv("POLDER_TEST_RESTIC"); v != "" {
		bin = v
	}
	switch {
	case os.Geteuid() != 0:
		t.Skip("nur als root (PostgreSQL peer über runuser)")
	case bin == "" || fakeserver.FindTool("rest-server") == "":
		t.Skip("restic oder rest-server nicht installiert")
	}
	if _, err := os.Stat("/run/mysqld/mysqld.sock"); err != nil {
		t.Skip("MariaDB/MySQL läuft nicht")
	}
	if out, err := exec.Command("pg_lsclusters", "--no-header").Output(); err != nil || !strings.Contains(string(out), "online") {
		t.Skip("PostgreSQL läuft nicht")
	}
	my := []string{"mariadb", "--no-defaults", "-u", "root", "--socket=/run/mysqld/mysqld.sock", "-e"}
	pg := func(db, sql string) []string {
		return []string{"runuser", "-u", "postgres", "--", "psql", "-X", "-q", "-v", "ON_ERROR_STOP=1", "-d", db, "-c", sql}
	}
	// Testdaten (schreibt der Test, nicht der Agent)
	runSQL(t, append(my, "DROP DATABASE IF EXISTS "+itDB+"; CREATE DATABASE "+itDB+"; USE "+itDB+";"+
		"CREATE TABLE full_t (id int primary key, v text); INSERT INTO full_t VALUES (1, 'VOLL-INHALT');"+
		"CREATE TABLE struct_t (id int); INSERT INTO struct_t VALUES (4242);"+
		"CREATE TABLE skip_t (geheim int); INSERT INTO skip_t VALUES (7);"+
		"CREATE TABLE interval_t (x int); INSERT INTO interval_t VALUES (99);"+
		"CREATE VIEW v_full AS SELECT id FROM full_t;")...)
	runSQL(t, pg("postgres", "DROP DATABASE IF EXISTS "+itDB)...)
	runSQL(t, pg("postgres", "CREATE DATABASE "+itDB)...)
	runSQL(t, pg(itDB, "CREATE TABLE full_t (id int primary key, v text); INSERT INTO full_t VALUES (1, 'PG-VOLL');"+
		"CREATE TABLE struct_t (id int); INSERT INTO struct_t VALUES (4243); CREATE TABLE skip_t (geheim int); INSERT INTO skip_t VALUES (8);")...)
	t.Cleanup(func() {
		_ = exec.Command("mariadb", "--no-defaults", "-u", "root", "--socket=/run/mysqld/mysqld.sock", "-e", "DROP DATABASE IF EXISTS "+itDB).Run()
		c := exec.Command("runuser", "-u", "postgres", "--", "psql", "-X", "-q", "-d", "postgres", "-c", "DROP DATABASE IF EXISTS "+itDB)
		c.Dir = "/"
		_ = c.Run()
	})

	dir := t.TempDir()
	rsURL, stop, err := fakeserver.StartRestServer(filepath.Join(dir, "repos"))
	if err != nil {
		t.Skip(err)
	}
	defer stop()
	srv := fakeserver.New()
	defer srv.Close()
	src := filepath.Join(dir, "daten")
	_ = os.MkdirAll(src, 0o755)
	_ = os.WriteFile(filepath.Join(src, "a.txt"), []byte("a"), 0o644)
	rule := func(inst, table string, mode string, every any) map[string]any {
		var tbl any
		if table != "" {
			tbl = table
		}
		return map[string]any{"instance": inst, "database": itDB, "table": tbl, "mode": mode, "contentEveryDays": every}
	}
	srv.Mu.Lock()
	srv.ResticBackend = rsURL
	srv.Settings["includePaths"] = []any{src}
	// nur die Testdatenbanken (die anderen Datenbanken des Testrechners bleiben außen vor)
	srv.Settings["databases"] = map[string]any{"enabled": true, "defaultMode": "skip", "instances": map[string]any{}, "rules": []any{
		rule("mysql-default", "", "full", nil), rule("mysql-default", "struct_t", "structure", nil), rule("mysql-default", "skip_t", "skip", nil),
		rule("mysql-default", "interval_t", "full", 7),
		rule("postgresql-5432", "", "full", nil), rule("postgresql-5432", "public.struct_t", "structure", nil), rule("postgresql-5432", "public.skip_t", "skip", nil),
	}}
	srv.Mu.Unlock()

	c := api.New(srv.URL(), fakeserver.Token)
	ctx := context.Background()
	cfg, err := c.AgentConfig(ctx)
	if err != nil {
		t.Fatal(err)
	}
	log := slog.New(slog.NewTextHandler(io.Discard, nil))
	rr := &restic.Runner{Bin: bin, CacheDir: filepath.Join(dir, "cache"), Logger: log, ExtraEnv: []string{"POLDER_TEST_DBDUMP_HELPER=1"}}
	var inv *api.DbInventory
	r := &Runner{API: c, Restic: rr, Dirs: platform.Dirs{Data: filepath.Join(dir, "data")}, DeviceID: srv.DeviceID,
		Token: fakeserver.Token, DeviceName: "DB-Server", Logger: log, PlatformName: "linux", Reload: c.AgentConfig,
		Dumper: noDumps{}, DBSelfCmd: []string{os.Args[0], "db-dump"},
		OnDatabases: func(_ context.Context, i api.DbInventory) { inv = &i }}
	before := mysqlStatus(t)
	out := r.Run(ctx, cfg, false, nil)
	if out.Status != StatusSuccess && !(out.Status == StatusWarning && strings.Contains(strings.Join(out.Warnings, " "), "0.18.0")) {
		t.Fatalf("Lauf: %+v", out)
	}
	if after := mysqlStatus(t); !mapsEqual(before, after) {
		t.Fatalf("MariaDB wurde verändert/gesperrt:\nvorher  %v\nnachher %v", before, after)
	}
	if inv == nil || len(inv.Instances) < 2 {
		t.Fatalf("Bestand: %+v", inv)
	}
	b, _ := json.Marshal(out.Summary["databases"])
	var entries []databases.Result
	_ = json.Unmarshal(b, &entries)
	got := map[string]databases.Result{}
	for _, e := range entries {
		got[e.Instance+"/"+e.Database] = e
		if e.Error != nil {
			t.Errorf("%s/%s: %s", e.Instance, e.Database, *e.Error)
		}
	}
	m := got["mysql-default/"+itDB]
	if strings.Join(m.TablesFull, ",") != "full_t,interval_t" || strings.Join(m.TablesStructure, ",") != "struct_t,v_full" || strings.Join(m.Skipped, ",") != "skip_t" {
		t.Fatalf("MariaDB: %+v", m)
	}
	if p := got["postgresql-5432/"+itDB]; strings.Join(p.TablesFull, ",") != "public.full_t" || strings.Join(p.Skipped, ",") != "public.skip_t" {
		t.Fatalf("PostgreSQL: %+v", p)
	}
	if _, ok := got["mysql-default/"+databases.GlobalsName]; !ok {
		t.Fatal("_globals fehlt")
	}

	// Snapshots: je Datenbank einer mit Tags; Inhalt laut Regeln
	repo := r.RepoFor(cfg.Repo.URL, *cfg.ResticPassword)
	snaps, err := rr.Snapshots(ctx, repo)
	if err != nil {
		t.Fatal(err)
	}
	ver, _ := rr.Version(ctx)
	flat := ver == restic.Version{0, 18, 0}
	dump := func(inst, path string) string {
		var id string
		for _, s := range snaps {
			for _, tag := range s.Tags {
				if tag == "db:"+inst+"/"+itDB {
					id = s.ID
				}
			}
		}
		if id == "" {
			t.Fatalf("Snapshot %s fehlt: %+v", inst, snaps)
		}
		if flat {
			path = databases.FlatPath(path)
		}
		cmd := exec.Command(bin, "dump", "--no-lock", id, path)
		cmd.Env = rr.Env(repo)
		o, err := cmd.Output()
		if err != nil {
			t.Fatalf("restic dump %s: %v", path, err)
		}
		return string(o)
	}
	sqlMy := dump("mysql-default", databases.DumpPath("mysql-default", itDB))
	for _, want := range []string{"VOLL-INHALT", "CREATE TABLE `struct_t`", "-- Polder: Datenbank " + itDB + " – nur Struktur", "(99)"} {
		if !strings.Contains(sqlMy, want) {
			t.Errorf("MariaDB-Dump ohne %q", want)
		}
	}
	for _, unwanted := range []string{"4242", "skip_t", "FLUSH"} {
		if strings.Contains(sqlMy, unwanted) {
			t.Errorf("MariaDB-Dump enthält %q", unwanted)
		}
	}
	sqlPG := dump("postgresql-5432", databases.DumpPath("postgresql-5432", itDB))
	if !strings.Contains(sqlPG, "PG-VOLL") || !strings.Contains(sqlPG, "CREATE TABLE public.struct_t") || strings.Contains(sqlPG, "4243") || strings.Contains(sqlPG, "skip_t") {
		t.Errorf("PostgreSQL-Dump:\n%s", sqlPG)
	}

	// zweiter Lauf: interval_t (alle 7 Tage) nur noch mit Struktur (Stand lokal gemerkt)
	cfg, _ = c.AgentConfig(ctx)
	out = r.Run(ctx, cfg, false, nil)
	b, _ = json.Marshal(out.Summary["databases"])
	entries = nil
	_ = json.Unmarshal(b, &entries)
	for _, e := range entries {
		if e.Instance == "mysql-default" && e.Database == itDB && strings.Join(e.TablesFull, ",") != "full_t" {
			t.Fatalf("zweiter Lauf: %+v", e)
		}
	}
	if entries, _ := os.ReadDir(filepath.Join(dir, "data", "db-tmp")); len(entries) != 0 {
		t.Fatalf("temporäre Dateien übrig: %v", entries)
	}
}

type noDumps struct{}

func (noDumps) Run(context.Context) (*dumps.Result, error) { return &dumps.Result{}, nil }

func mapsEqual(a, b map[string]string) bool {
	if len(a) != len(b) {
		return false
	}
	for k, v := range a {
		if b[k] != v {
			return false
		}
	}
	return true
}
