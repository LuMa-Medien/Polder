package databases

import (
	"bytes"
	"context"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// Datenbanknamen stehen in den Kommentaren des Dumps. psql beendet einen „--“-Kommentar auch an „\r“;
// ein Name mit Zeilenumbruch darf beim Einspielen keine eigene SQL-Zeile ergeben.
func TestRunJobCommentStaysOneLine(t *testing.T) {
	dir := t.TempDir()
	job := Job{Steps: []Step{{Comment: "Polder: Datenbank a\rDROP ROLE x;\n\x0bb c\u0085d"}}}
	p, err := WriteJob(dir, job)
	if err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	if err := RunJob(context.Background(), &fakeExec{}, p, &out); err != nil {
		t.Fatal(err)
	}
	s := strings.TrimSuffix(out.String(), "\n\n")
	if strings.Count(s, "\n") != 0 || strings.ContainsAny(s, "\r\x0b \u0085") || !strings.HasPrefix(s, "-- ") {
		t.Fatalf("Kommentar nicht auf einer Zeile: %q", out.String())
	}
}

// Benutzernamen mit Steuerzeichen (QUOTE() lässt Zeilenumbrüche stehen) dürfen nicht in die
// SHOW-Abfragen gelangen, die der Agent mit seinen Zugangsdaten ausführt.
func TestMySQLGlobalsSkipsMalformedUsers(t *testing.T) {
	var shows []string
	f := &fakeExec{handler: func(argv, _ []string, out io.Writer) error {
		q := argv[len(argv)-1]
		if strings.Contains(q, "FROM mysql.user") {
			_, _ = io.WriteString(out, "'gut'@'%'\n'x\n; DROP USER root; --'@'%'\n'o\\'k'@'localhost'\n")
			return nil
		}
		shows = append(shows, q)
		_, _ = io.WriteString(out, "GRANT USAGE ON *.* TO 'gut'@'%'\n")
		return nil
	}}
	dir := t.TempDir()
	p, err := WriteJob(dir, Job{Steps: []Step{{Comment: "Benutzer", MySQLGlobals: []string{"mysql"}}}})
	if err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	if err := RunJob(context.Background(), f, p, &out); err != nil {
		t.Fatal(err)
	}
	all := strings.Join(shows, "\n")
	if strings.Contains(all, "DROP") || !strings.Contains(all, "'gut'@'%'") || !strings.Contains(all, `'o\'k'@'localhost'`) {
		t.Fatalf("Abfragen: %q", all)
	}
	_ = os.Remove(filepath.Join(dir, "x"))
}
