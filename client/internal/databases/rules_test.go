package databases

import (
	"encoding/json"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

func ip(v int) *int       { return &v }
func sp(v string) *string { return &v }
func rule(db string, table *string, mode string, every *int) api.DatabaseRule {
	return api.DatabaseRule{Instance: "mysql-default", Database: db, Table: table, Mode: mode, ContentEveryDays: every}
}

var now = time.Date(2026, 10, 17, 3, 0, 0, 0, time.UTC)

func days(n float64) time.Time { return now.Add(-time.Duration(n * float64(24*time.Hour))) }

func TestPlanModes(t *testing.T) {
	s := api.DatabaseSettings{Enabled: true, DefaultMode: "full", Rules: []api.DatabaseRule{
		rule("shop", nil, "structure", nil),
		rule("shop", sp("orders"), "full", nil),   // Tabellenregel schlägt Datenbankregel
		rule("logs", nil, "full", nil),            //
		rule("logs", sp("big"), "skip", nil),      // auch bei skip
		rule("weg", nil, "skip", nil),             //
		rule("weg", sp("wichtig"), "full", nil),   // Tabelle full in übersprungener Datenbank
		rule("leer", nil, "skip", nil),            //
		rule("andere", sp("x"), "structure", nil), //
	}}
	tables := []Table{{Name: "orders"}, {Name: "kunden"}, {Name: "v_umsatz", View: true}}
	p := PlanDatabase(s, "mysql-default", "shop", tables, nil, now)
	if !p.Dump || !reflect.DeepEqual(p.Full, []string{"orders"}) || !reflect.DeepEqual(p.Structure, []string{"kunden", "v_umsatz"}) || p.Skip != nil {
		t.Fatalf("shop: %+v", p)
	}
	p = PlanDatabase(s, "mysql-default", "logs", []Table{{Name: "big"}, {Name: "small"}}, nil, now)
	if !reflect.DeepEqual(p.Full, []string{"small"}) || !reflect.DeepEqual(p.Skip, []string{"big"}) {
		t.Fatalf("logs: %+v", p)
	}
	p = PlanDatabase(s, "mysql-default", "weg", []Table{{Name: "wichtig"}, {Name: "rest"}}, nil, now)
	if !p.Dump || !reflect.DeepEqual(p.Full, []string{"wichtig"}) || !reflect.DeepEqual(p.Skip, []string{"rest"}) {
		t.Fatalf("weg: %+v", p)
	}
	if p := PlanDatabase(s, "mysql-default", "leer", []Table{{Name: "a"}}, nil, now); p.Dump {
		t.Fatalf("leer: %+v", p)
	}
	// neue Datenbank/Tabelle: defaultMode (full) [E]; Regel einer anderen Instanz gilt nicht
	p = PlanDatabase(s, "mysql-other", "shop", []Table{{Name: "neu"}}, nil, now)
	if !reflect.DeepEqual(p.Full, []string{"neu"}) {
		t.Fatalf("neu: %+v", p)
	}
	// leere Datenbank (nur Routinen) wird gedumpt, außer sie ist skip
	if p := PlanDatabase(api.DatabaseSettings{Enabled: true, DefaultMode: "structure"}, "pg", "x", nil, nil, now); !p.Dump {
		t.Fatal("leere Datenbank")
	}
	if p := PlanDatabase(api.DatabaseSettings{Enabled: true, DefaultMode: "skip"}, "pg", "x", []Table{{Name: "t"}}, nil, now); p.Dump {
		t.Fatal("defaultMode skip")
	}
	// ungültiger defaultMode → full
	if p := PlanDatabase(api.DatabaseSettings{Enabled: true}, "pg", "x", []Table{{Name: "t"}}, nil, now); len(p.Full) != 1 {
		t.Fatal("ohne defaultMode")
	}
}

func TestInstanceEnabled(t *testing.T) {
	s := api.DatabaseSettings{Enabled: true, Instances: map[string]api.DatabaseInstance{"mysql-default": {Enabled: false}, "pg": {Enabled: true}}}
	if InstanceEnabled(s, "mysql-default") || !InstanceEnabled(s, "pg") || !InstanceEnabled(s, "ohne-eintrag") {
		t.Fatal("Instanzen")
	}
	s.Enabled = false
	if InstanceEnabled(s, "pg") {
		t.Fatal("databases.enabled=false überstimmt alles")
	}
	// ältere Server: databaseDumps
	if !(api.Settings{DatabaseDumps: true}).DatabasesEnabled() || (api.Settings{DatabaseDumps: true, Databases: &api.DatabaseSettings{}}).DatabasesEnabled() {
		t.Fatal("databaseDumps")
	}
	if c := (api.Settings{DatabaseDumps: true}).DatabaseConfig(); !c.Enabled || c.DefaultMode != "full" {
		t.Fatal(c)
	}
}

func TestPlanContentIntervals(t *testing.T) {
	s := api.DatabaseSettings{Enabled: true, DefaultMode: "full", Rules: []api.DatabaseRule{
		rule("db7", nil, "full", ip(7)),
		rule("db7", sp("t14"), "full", ip(14)),
		rule("db7", sp("immer"), "full", nil),
		rule("db1", sp("t3"), "full", ip(3)),
		rule("struct", nil, "structure", nil),
		rule("struct", sp("t5"), "full", ip(5)),
	}}
	key := func(db, t string) string { return ContentKey("mysql-default", db, t) }
	tables := []Table{{Name: "t14"}, {Name: "immer"}, {Name: "normal"}}

	// noch nie gesichert: alles mit Inhalt
	p := PlanDatabase(s, "mysql-default", "db7", tables, nil, now)
	if len(p.Full) != 3 || !reflect.DeepEqual(p.Interval, []string{"t14", "immer", "normal"}) {
		t.Fatalf("erstmals: %+v", p)
	}
	// Datenbank vor 3 Tagen mit Inhalt: in diesem Lauf nur Struktur – auch für „immer“ und t14
	last := map[string]time.Time{key("db7", "normal"): days(3), key("db7", "immer"): days(3), key("db7", "t14"): days(3)}
	p = PlanDatabase(s, "mysql-default", "db7", tables, last, now)
	if len(p.Full) != 0 || len(p.Structure) != 3 {
		t.Fatalf("D noch nicht erreicht: %+v", p)
	}
	// knapp 7 Tage (Toleranz 12 h): Datenbank bekommt Inhalt; t14 erst, wenn ≥ 14 − 3,5 Tage
	last = map[string]time.Time{key("db7", "normal"): days(6.8), key("db7", "immer"): days(6.8), key("db7", "t14"): days(6.8)}
	p = PlanDatabase(s, "mysql-default", "db7", tables, last, now)
	if !reflect.DeepEqual(p.Full, []string{"immer", "normal"}) || !reflect.DeepEqual(p.Structure, []string{"t14"}) {
		t.Fatalf("Takt 7: %+v", p)
	}
	last[key("db7", "t14")] = days(13.8)
	p = PlanDatabase(s, "mysql-default", "db7", tables, last, now)
	if len(p.Full) != 3 {
		t.Fatalf("Takt 14: %+v", p)
	}
	last[key("db7", "t14")] = days(10.4)
	if p = PlanDatabase(s, "mysql-default", "db7", tables, last, now); len(p.Full) != 2 {
		t.Fatalf("t14 unter 10,5 Tagen: %+v", p)
	}
	last[key("db7", "t14")] = days(10.6)
	if p = PlanDatabase(s, "mysql-default", "db7", tables, last, now); len(p.Full) != 3 {
		t.Fatalf("t14 ab 10,5 Tagen (T − D/2): %+v", p)
	}

	// D = 1 (keine Datenbankregel): t3 nach 2,5 Tagen (3 − 0,5)
	last = map[string]time.Time{key("db1", "t3"): days(2.4)}
	p = PlanDatabase(s, "mysql-default", "db1", []Table{{Name: "t3"}, {Name: "x"}}, last, now)
	if !reflect.DeepEqual(p.Full, []string{"x"}) || !reflect.DeepEqual(p.Structure, []string{"t3"}) || !reflect.DeepEqual(p.Interval, []string(nil)) {
		t.Fatalf("D=1: %+v", p)
	}
	last[key("db1", "t3")] = days(2.6)
	if p = PlanDatabase(s, "mysql-default", "db1", []Table{{Name: "t3"}}, last, now); !reflect.DeepEqual(p.Interval, []string{"t3"}) {
		t.Fatalf("D=1 fällig: %+v", p)
	}
	// Datenbank structure, Tabelle full mit Intervall: D = 1
	last = map[string]time.Time{key("struct", "t5"): days(4.6)}
	p = PlanDatabase(s, "mysql-default", "struct", []Table{{Name: "t5"}, {Name: "y"}}, last, now)
	if !reflect.DeepEqual(p.Full, []string{"t5"}) || !reflect.DeepEqual(p.Structure, []string{"y"}) {
		t.Fatalf("structure-Datenbank: %+v", p)
	}
}

func TestMergeAndPruneState(t *testing.T) {
	a := map[string]time.Time{"i/d/t": days(5), "i/d/u": days(1)}
	b := map[string]time.Time{"i/d/t": days(2), "i/x/v": days(3)}
	m := MergeLast(a, b)
	if !m["i/d/t"].Equal(days(2)) || !m["i/d/u"].Equal(days(1)) || len(m) != 3 {
		t.Fatal(m)
	}
	inst := []*Instance{{ID: "i", Databases: []api.DbDatabase{{Name: "d"}}}, {ID: "kaputt", Error: "x"}}
	m["kaputt/a/b"] = days(1)
	m["weg/a/b"] = days(1)
	p := pruneState(m, inst)
	if _, ok := p["i/x/v"]; ok || len(p) != 3 {
		t.Fatal(p)
	}
	path := t.TempDir() + "/state.json"
	if err := SaveState(path, p); err != nil {
		t.Fatal(err)
	}
	if got := LoadState(path); len(got) != 3 || !got["i/d/u"].Equal(days(1)) {
		t.Fatal(got)
	}
	if len(LoadState(t.TempDir()+"/fehlt")) != 0 {
		t.Fatal("fehlende Datei")
	}
}

func TestEncodeNameAndPaths(t *testing.T) {
	for in, want := range map[string]string{
		"wordpress": "wordpress", "a/b": "a%2Fb", "50%": "50%25", "x,y": "x%2Cy", `a\b`: "a%5Cb", "_globals": "%5Fglobals",
		"..": "%2E.", "tab\tx": "tab%09x", "Grüße": "Grüße", "a_b": "a_b",
	} {
		if got := EncodeName(in); got != want {
			t.Errorf("%q → %q, erwartet %q", in, got, want)
		}
	}
	if DumpPath("mysql-default", "a/b") != "/luma-db/mysql-default/a%2Fb.sql" || GlobalsPath("pg-1") != "/luma-db/pg-1/_globals.sql" {
		t.Fatal("Pfade")
	}
	if FlatPath(DumpPath("mysql-default", "wp")) != "/luma-db_mysql-default_wp.sql" || DumpTag("i", "x") != "db:i/x" {
		t.Fatal("Ausweichname/Tag")
	}
	if instanceID("mysql", "mysqld-Second Instance") != "mysql-mysqld-second-instance" || instanceID("postgresql", "5432") != "postgresql-5432" || instanceID("mysql", "") != "mysql-default" {
		t.Fatal("IDs")
	}
}

func TestSummaryEntriesTrimmed(t *testing.T) {
	many := func(prefix string, n int) []string {
		l := make([]string, n)
		for i := range l {
			l[i] = prefix + strings.Repeat("x", 20) + string(rune('a'+i%26)) + strings.Repeat("y", i%7)
		}
		return l
	}
	results := []Result{
		{Instance: "i", Database: "klein", TablesFull: []string{"a"}, TablesStructure: []string{}, Skipped: []string{}},
		{Instance: "i", Database: "gross", TablesFull: many("f", 3000), TablesStructure: many("s", 2000), Skipped: many("k", 1000), interval: []string{"f1"}},
	}
	out := SummaryEntries(results, 60000)
	b, _ := json.Marshal(out)
	if len(b) > 60000 || out[0].Truncated || !out[1].Truncated || !reflect.DeepEqual(out[1].TablesFull, []string{"f1"}) {
		t.Fatalf("%d Bytes, %+v", len(b), out[0])
	}
	if out := SummaryEntries(results[:1], 60000); out[0].Truncated {
		t.Fatal("klein unverändert")
	}
	if len(results[1].TablesFull) != 3000 {
		t.Fatal("Eingabe verändert")
	}
}
