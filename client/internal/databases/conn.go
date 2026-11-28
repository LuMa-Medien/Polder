package databases

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// Familien und Engines.
const (
	FamilyMySQL    = "mysql" // MySQL und MariaDB
	FamilyPostgres = "postgresql"
)

// Herkunft der Zugangsdaten (credentialSource).
const (
	SourceSocket  = "socket"
	SourceDebian  = "debian.cnf"
	SourcePlesk   = "plesk"
	SourceMyCnf   = "my.cnf"
	SourcePeer    = "peer"
	SourceManual  = "manual"
	SourceNone    = "none"
	pgSocketDir   = "/var/run/postgresql"
	connectSecs   = "10"
	maxStderr     = 8192
	waitDelay     = 10 * time.Second
	defaultsGroup = "[client]\n"
)

// Exec führt Programme aus (austauschbar für Tests).
type Exec interface {
	LookPath(name string) (string, error)
	// Run führt argv aus; env ergänzt die Umgebung, stdout geht nach out, stdin bleibt leer.
	// Ein Exit-Code ≠ 0 ist ein Fehler mit (gekürztem) stderr.
	Run(ctx context.Context, out io.Writer, env []string, argv ...string) error
}

// OSExec nutzt os/exec. Arbeitsverzeichnis „/“ (der Benutzer postgres darf das des Dienstes oft nicht lesen).
type OSExec struct{}

// LookPath sucht im PATH und in den sbin-/bin-Verzeichnissen (bei Diensten fehlen sie mitunter im PATH).
func (OSExec) LookPath(name string) (string, error) {
	if p, err := exec.LookPath(name); err == nil {
		return p, nil
	}
	for _, dir := range []string{"/usr/sbin", "/sbin", "/usr/bin", "/bin", "/usr/local/bin"} {
		p := filepath.Join(dir, name)
		if fi, err := os.Stat(p); err == nil && !fi.IsDir() && fi.Mode()&0o111 != 0 {
			return p, nil
		}
	}
	return "", exec.ErrNotFound
}

// Run führt das Programm aus.
func (e OSExec) Run(ctx context.Context, out io.Writer, env []string, argv ...string) error {
	if len(argv) == 0 {
		return errors.New("kein Programm")
	}
	name := argv[0]
	if p, err := e.LookPath(name); err == nil {
		name = p
	}
	cmd := exec.CommandContext(ctx, name, argv[1:]...)
	cmd.Env = append(os.Environ(), env...)
	cmd.Dir = "/"
	cmd.Stdout = out
	var stderr limitedBuffer
	cmd.Stderr = &stderr
	cmd.WaitDelay = waitDelay
	if err := cmd.Run(); err != nil {
		if msg := strings.TrimSpace(stderr.String()); msg != "" {
			return fmt.Errorf("%s: %w: %s", filepath.Base(argv[0]), err, msg)
		}
		return fmt.Errorf("%s: %w", filepath.Base(argv[0]), err)
	}
	return nil
}

type limitedBuffer struct{ bytes.Buffer }

func (l *limitedBuffer) Write(p []byte) (int, error) {
	if room := maxStderr - l.Len(); room > 0 {
		if len(p) > room {
			l.Buffer.Write(p[:room])
		} else {
			l.Buffer.Write(p)
		}
	}
	return len(p), nil
}

// Credential sind Zugangsdaten einer Instanz. Passwörter bleiben im Speicher und gehen nur über temporäre
// Dateien (0600, im Agent-Verzeichnis, nach dem Aufruf gelöscht) an die Programme – nie über Argumente.
type Credential struct {
	Source       string
	DefaultsFile string // MySQL: vorhandene Optionsdatei (debian.cnf, /root/.my.cnf)
	User         string // Plesk/manuell
	Password     string
}

// Conn beschreibt, wie eine Instanz erreicht wird.
type Conn struct {
	Family    string
	Socket    string // MySQL: Socket-Datei
	Host      string // TCP (127.0.0.1)
	Port      int
	SocketDir string // PostgreSQL: Verzeichnis der Sockets
	Cluster   string // PostgreSQL (Debian): „16/main“ für pg_wrapper
	Cred      Credential
}

// Session hält die temporären Zugangsdateien eines Aufrufs (bzw. eines Dumps) und räumt sie auf.
type Session struct {
	conn         Conn
	defaultsFile string   // MySQL --defaults-file
	env          []string // zusätzliche Umgebung (PGPASSFILE, PGOPTIONS, MYSQL_PWD im Ausnahmefall)
	runAs        []string // PostgreSQL peer: runuser -u postgres --
	files        []string
}

// Clock und Rechte (Tests).
var geteuid = os.Geteuid

// NewSession bereitet einen Aufruf vor. tmpDir: Verzeichnis für temporäre Zugangsdateien (0700).
func NewSession(c Conn, tmpDir string) (*Session, error) {
	s := &Session{conn: c}
	switch c.Family {
	case FamilyMySQL:
		switch {
		case c.Cred.DefaultsFile != "":
			s.defaultsFile = c.Cred.DefaultsFile
		case c.Cred.User != "":
			content, env := mysqlOptionFile(c.Cred.User, c.Cred.Password)
			f, err := writeSecret(tmpDir, "my-*.cnf", content)
			if err != nil {
				return nil, err
			}
			s.files = append(s.files, f)
			s.defaultsFile = f
			s.env = append(s.env, env...)
		}
	case FamilyPostgres:
		s.env = append(s.env, "PGCONNECT_TIMEOUT="+connectSecs, "PGAPPNAME=polder-agent")
		if c.Cred.User != "" {
			f, err := writeSecret(tmpDir, "pgpass-*", "*:*:*:"+pgpassEscape(c.Cred.User)+":"+pgpassEscape(c.Cred.Password)+"\n")
			if err != nil {
				return nil, err
			}
			s.files = append(s.files, f)
			s.env = append(s.env, "PGPASSFILE="+f)
		} else if c.Cred.Source == SourcePeer && geteuid() == 0 {
			s.runAs = []string{"runuser", "-u", "postgres", "--"}
		}
	}
	return s, nil
}

// Close löscht die temporären Dateien.
func (s *Session) Close() {
	for _, f := range s.files {
		_ = os.Remove(f)
	}
	s.files = nil
}

// Files liefert die temporären Dateien (Tests).
func (s *Session) Files() []string { return s.files }

// Env liefert die zusätzliche Umgebung.
func (s *Session) Env() []string { return append([]string(nil), s.env...) }

// writeSecret legt eine Datei mit 0600 an (Name zufällig, nicht vorhersagbar).
func writeSecret(dir, pattern, content string) (string, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return "", err
	}
	_ = os.Chmod(dir, 0o700)
	var rnd [12]byte
	if _, err := rand.Read(rnd[:]); err != nil {
		return "", err
	}
	name := filepath.Join(dir, strings.Replace(pattern, "*", hex.EncodeToString(rnd[:]), 1))
	f, err := os.OpenFile(name, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return "", err
	}
	_, werr := f.WriteString(content)
	cerr := f.Close()
	if err := errors.Join(werr, cerr); err != nil {
		_ = os.Remove(name)
		return "", err
	}
	return name, nil
}

// CleanTmp entfernt liegengebliebene Zugangs- und Auftragsdateien (z. B. nach einem Absturz mitten im Dump), die
// älter als olderThan sind: Sie können Passwörter enthalten und sollen weder auf der Platte bleiben noch in ein
// Backup gelangen. Andere Dateien im Verzeichnis bleiben unberührt.
func CleanTmp(dir string, olderThan time.Duration) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return
	}
	for _, e := range entries {
		n := e.Name()
		ours := (strings.HasPrefix(n, "my-") && strings.HasSuffix(n, ".cnf")) || strings.HasPrefix(n, "pgpass-") ||
			(strings.HasPrefix(n, "job-") && strings.HasSuffix(n, ".json"))
		if !ours || !e.Type().IsRegular() {
			continue
		}
		if info, err := e.Info(); err == nil && time.Since(info.ModTime()) > olderThan {
			_ = os.Remove(filepath.Join(dir, n))
		}
	}
}

// mysqlOptionFile baut eine Optionsdatei mit Benutzer und Passwort. MySQL entfernt nur die äußeren
// Anführungszeichen und wertet „\\“ aus; enthält das Passwort beide Arten von Anführungszeichen, lässt es
// sich in der Datei nicht sicher schreiben – dann geht es über MYSQL_PWD (nur Umgebung des Kindprozesses).
func mysqlOptionFile(user, password string) (content string, env []string) {
	content = defaultsGroup + "user=" + optionValue(user) + "\n"
	if strings.Contains(password, `"`) && strings.Contains(password, `'`) {
		return content, []string{"MYSQL_PWD=" + password}
	}
	return content + "password=" + optionValue(password) + "\n", nil
}

func optionValue(v string) string {
	v = strings.ReplaceAll(v, `\`, `\\`)
	if strings.Contains(v, `"`) {
		return "'" + v + "'"
	}
	return `"` + v + `"`
}

func pgpassEscape(v string) string {
	return strings.NewReplacer(`\`, `\\`, `:`, `\:`).Replace(v)
}

// MySQLArgs baut den Aufruf eines MySQL-Programms (mysql, mysqldump, mariadb-dump): Optionsdatei zuerst
// (--defaults-file liest nur diese Datei; ohne Datei --no-defaults), dann der Endpunkt der Instanz.
func (s *Session) MySQLArgs(prog string) []string {
	args := []string{prog}
	if s.defaultsFile != "" {
		args = append(args, "--defaults-file="+s.defaultsFile)
	} else {
		args = append(args, "--no-defaults")
	}
	c := s.conn
	if c.Socket != "" {
		args = append(args, "--protocol=socket", "--socket="+c.Socket)
	} else {
		args = append(args, "--protocol=tcp", "--host="+c.Host, "--port="+strconv.Itoa(c.Port))
	}
	if c.Cred.Source == SourceSocket {
		args = append(args, "--user=root")
	}
	if prog == "mysql" || prog == "mariadb" {
		// Der Server darf dem Client keine lokalen Dateien abverlangen (LOAD DATA LOCAL INFILE, Agent = root).
		args = append(args, "--local-infile=0")
	}
	return args
}

// PGArgs baut den Aufruf eines PostgreSQL-Programms (psql, pg_dump, pg_dumpall) samt runuser bei peer.
func (s *Session) PGArgs(prog string) []string {
	args := append(append([]string(nil), s.runAs...), prog)
	c := s.conn
	switch {
	case c.Cred.User != "":
		host := c.Host
		if host == "" {
			host = "127.0.0.1"
		}
		args = append(args, "--host="+host, "--port="+strconv.Itoa(c.Port), "--username="+c.Cred.User)
	case c.Cluster != "":
		args = append(args, "--cluster", c.Cluster)
	default:
		dir := c.SocketDir
		if dir == "" {
			dir = pgSocketDir
		}
		args = append(args, "--host="+dir, "--port="+strconv.Itoa(c.Port))
	}
	return append(args, "--no-password")
}

// PGConnInfo baut „dbname='…'“ (Datenbankname nie als Option oder Verbindungszeichenkette deutbar).
func PGConnInfo(database string) string {
	return "dbname='" + strings.NewReplacer(`\`, `\\`, `'`, `\'`).Replace(database) + "'"
}

// pgReadOnlyEnv: Sitzung nur lesend, Zeitlimits (Anmeldeparameter, kein SET auf dem Server).
func pgReadOnlyEnv(statementTimeout, lockTimeout time.Duration) string {
	return fmt.Sprintf("PGOPTIONS=-c default_transaction_read_only=on -c statement_timeout=%d -c lock_timeout=%d",
		statementTimeout.Milliseconds(), lockTimeout.Milliseconds())
}
