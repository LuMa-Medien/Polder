package serverops

import (
	"strings"
	"testing"
	"unicode/utf8"
)

func TestNormalizeSQL(t *testing.T) {
	cases := []struct {
		in, want string
		mysql    bool
	}{
		{"SELECT * FROM wp_posts WHERE ID = 42 AND post_status = 'publish'", "SELECT * FROM wp_posts WHERE ID = ? AND post_status = ?", true},
		// Verdopplung und Backslash in Zeichenketten, MySQL "…" ist eine Zeichenkette
		{`UPDATE u SET pw = 'it''s \' geheim', note = "a \"b\" c" WHERE name='x'`, "UPDATE u SET pw = ?, note = ? WHERE name=?", true},
		// Bezeichner bleiben (Backticks, PostgreSQL "…"), Ziffern in Namen auch
		{"SELECT `t1`.`col2`, t2.x3 FROM `table1` t1 JOIN table2 t2 ON t1.id=t2.id WHERE t1.v > -5.25e-3", "SELECT `t1`.`col2`, t2.x3 FROM `table1` t1 JOIN table2 t2 ON t1.id=t2.id WHERE t1.v > -?", true},
		{`SELECT "Kunde"."E-Mail" FROM "Kunde" WHERE "Kunde".id = $1 AND name = 'Bob'`, `SELECT "Kunde"."E-Mail" FROM "Kunde" WHERE "Kunde".id = ? AND name = ?`, false},
		// IN-Listen und mehrzeilige VALUES
		{"SELECT a FROM t WHERE id IN (1, 2, 3,4) OR k IN ('a','b')", "SELECT a FROM t WHERE id IN (?) OR k IN (?)", true},
		{"INSERT INTO log (a, b) VALUES (1, 'x'), (2, 'y'),\n (3, 'z')", "INSERT INTO log (a, b) VALUES (?)", true},
		{"SELECT * FROM t WHERE id IN ($1, $2, $3)", "SELECT * FROM t WHERE id IN (?)", false},
		{"SELECT * FROM `t` WHERE `id` IN (...) LIMIT ?", "SELECT * FROM `t` WHERE `id` IN (?) LIMIT ?", true},
		// Hex, Bit, nationale Zeichenketten, Zeichensatz-Präfix, Exponent, .5 (Folgen „?, ?“ werden zu „?“)
		{"SELECT 0xDEADBEEF, X'4142', b'0101', N'Müller', _utf8mb4'geheim' COLLATE utf8mb4_bin, .5, 1e10", "SELECT ? COLLATE utf8mb4_bin, ?", true},
		// Kommentare entfallen (auch mit Werten darin), auch # bei MySQL
		{"SELECT /* user=alice@example.org */ id FROM t -- token=abc\nWHERE x = 1 # passwort\n", "SELECT id FROM t WHERE x = ?", true},
		{"SELECT /*+ MAX_EXECUTION_TIME(1000) */ 1", "SELECT ?", true},
		// PostgreSQL: Dollar-Quoting, E'…', U&'…', Casts; # ist dort ein Operator
		{"SELECT $body$ geheim 'x' $body$, $$ auch $$, E'a\\'b', U&'d\\0061t', '2024-01-01'::date, 5 # 3", "SELECT ?::date, ? # ?", false},
		// abgeschnittener Text: offene Zeichenkette gilt bis zum Ende als Wert
		{"SELECT * FROM t WHERE secret = 'abc", "SELECT * FROM t WHERE secret = ?", true},
		{"SELECT * FROM t WHERE x = $tag$ offen", "SELECT * FROM t WHERE x = ?", false},
		{"SELECT 1 /* offen", "SELECT ?", true},
		// Anmeldedaten in Befehlen
		{"CREATE USER 'bob'@'%' IDENTIFIED BY 'Sup3r$ecret'", "CREATE USER ?@? IDENTIFIED BY ?", true},
		{"ALTER ROLE bob PASSWORD 'hunter2'", "ALTER ROLE bob PASSWORD ?", false},
		// Leerraum und Steuerzeichen, Semikolon am Ende
		{"  SELECT\t\n  1\r\n;  ", "SELECT ?", true},
		{"SELECT a$1, x FROM t", "SELECT a$1, x FROM t", false},
	}
	for _, c := range cases {
		if got := normalizeSQL(c.in, c.mysql); got != c.want {
			t.Errorf("normalizeSQL(%q)\n got %q\nwant %q", c.in, got, c.want)
		}
	}
}

func TestNormalizeSQLLimits(t *testing.T) {
	long := "SELECT " + strings.Repeat("spalte_mit_namen, ", 100) + "x FROM t WHERE a = 'geheim'"
	got := normalizeSQL(long, true)
	if utf8.RuneCountInString(got) > sqlTextMax || !strings.HasSuffix(got, "…") || strings.Contains(got, "geheim") {
		t.Fatalf("%d %q", utf8.RuneCountInString(got), got)
	}
	// ungültiges UTF-8 und Steuerzeichen in Bezeichnern
	got = normalizeSQL("SELECT \"a\x00b\" FROM t WHERE x = '\xff\xfe'", false)
	if !utf8.ValidString(got) || strings.ContainsRune(got, 0) {
		t.Fatalf("%q", got)
	}
	// sehr lange Werte werden nicht vollständig durchsucht, aber nie gemeldet
	huge := "INSERT INTO t VALUES ('" + strings.Repeat("x", 1<<20) + "')"
	if got := normalizeSQL(huge, true); got != "INSERT INTO t VALUES (?)" {
		t.Fatalf("%q", got)
	}
	// Bezeichner mit Backslash (PostgreSQL) verschluckt keine folgenden Werte
	if got := normalizeSQL(`SELECT "a\" FROM t WHERE x = 'geheim'`, false); strings.Contains(got, "geheim") {
		t.Fatalf("%q", got)
	}
	// keine Ziffernfolgen, Zeichenketten oder E-Mail-Adressen übrig (Stichprobe)
	for _, in := range []string{"SELECT * FROM users WHERE email='a@b.de' AND pin=1234", "SELECT * FROM t WHERE ip = '203.0.113.9'"} {
		got := normalizeSQL(in, true)
		if strings.ContainsAny(got, "0123456789'") || strings.Contains(got, "@") {
			t.Errorf("%q → %q", in, got)
		}
	}
}
