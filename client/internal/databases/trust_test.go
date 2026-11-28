package databases

import (
	"context"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Sockets und Ports, die ein normaler Benutzer bereitgestellt haben kann, bekommen keine Zugangsdaten.
func TestUntrustedSocketsAndPortsIgnored(t *testing.T) {
	root := t.TempDir()
	for _, p := range []string{"/tmp/mysql.sock", "/tmp/.s.PGSQL.5433"} {
		if err := os.MkdirAll(filepath.Dir(filepath.Join(root, p)), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(root, p), nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	f := &fakeExec{have: map[string]bool{"mariadb": true, "mysql": true, "psql": true},
		handler: func([]string, []string, io.Writer) error { return nil }}
	d := &Detector{Exec: f, Root: root, TmpDir: t.TempDir(),
		Manual:      []api.DbCredential{{Instance: "mysql-3306", User: "u", Password: "geheim"}, {Instance: "postgresql-5433", User: "u", Password: "geheim"}},
		Dial:        func(string) bool { return true },
		TrustSocket: func(string) bool { return false },
		TrustPort:   func(int) bool { return false }}
	if list := d.Scan(context.Background()); len(list) != 0 {
		t.Fatalf("Instanzen erkannt: %+v", list)
	}
	if args := f.allArgs(); args != "" {
		t.Fatalf("Programme aufgerufen: %s", args)
	}
}

// Manuelle PostgreSQL-Zugangsdaten gehen über TCP – nur, wenn der Port der Datenbank gehört.
func TestPGManualCredentialsOnlyToTrustedPort(t *testing.T) {
	f := &fakeExec{handler: func([]string, []string, io.Writer) error { return nil }}
	d := &Detector{Exec: f, TmpDir: t.TempDir(), Root: t.TempDir(),
		Manual:    []api.DbCredential{{Instance: "postgresql-5432", User: "u", Password: "geheim"}},
		TrustPort: func(int) bool { return false }}
	in := &Instance{ID: "postgresql-5432", Family: FamilyPostgres, Conn: Conn{Family: FamilyPostgres, SocketDir: "/var/run/postgresql", Port: 5432}}
	d.pgConnect(context.Background(), in)
	if strings.Contains(f.allArgs(), "--username=u") {
		t.Fatalf("manuelle Zugangsdaten über einen fremden Port: %s", f.allArgs())
	}
}

func TestMySQLClientWithoutLocalInfile(t *testing.T) {
	s, err := NewSession(Conn{Family: FamilyMySQL, Socket: "/run/mysqld/mysqld.sock", Cred: Credential{Source: SourceSocket}}, t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	if a := strings.Join(s.MySQLArgs("mariadb"), " "); !strings.Contains(a, "--local-infile=0") {
		t.Fatalf("Client ohne --local-infile=0: %s", a)
	}
	if a := strings.Join(s.MySQLArgs("mariadb-dump"), " "); strings.Contains(a, "local-infile") {
		t.Fatalf("Dump-Programm kennt --local-infile nicht: %s", a)
	}
}

func TestListenerUIDs(t *testing.T) {
	p := filepath.Join(t.TempDir(), "tcp")
	content := `  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 0100007F:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000   106        0 1 1 0000000000000000 100 0 0 10 0
   1: 00000000:1538 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1000        0 2 1 0000000000000000 100 0 0 10 0
   2: 0100007F:1538 0100007F:9999 01 00000000:00000000 00:00000000 00000000     0        0 3 1 0000000000000000 100 0 0 10 0
`
	if err := os.WriteFile(p, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
	if u := listenerUIDs(p, 3306, []string{"0100007F", "00000000"}); len(u) != 1 || u[0] != 106 {
		t.Fatalf("3306: %v", u)
	}
	if u := listenerUIDs(p, 5432, []string{"0100007F", "00000000"}); len(u) != 1 || u[0] != 1000 {
		t.Fatalf("5432: %v", u)
	}
}

// Zugangsdaten vom Server werden nur ohne Steuerzeichen verwendet: ein Zeilenumbruch schleuste sonst
// weitere Zeilen (plugin-dir, init-command …) in die MySQL-Optionsdatei bzw. die pgpass-Datei ein.
func TestManualCredentialsValidated(t *testing.T) {
	d := &Detector{Manual: []api.DbCredential{
		{Instance: "a", User: "leser\nplugin-dir=/tmp", Password: "x"},
		{Instance: "b", User: "leser", Password: "geheim\ninit-command=DROP DATABASE x"},
		{Instance: "c", User: "leser", Password: `Ge"heim'2\`},
		{Instance: "d", User: strings.Repeat("u", 256), Password: "x"},
	}}
	for _, id := range []string{"a", "b", "d"} {
		if d.manual(id) != nil {
			t.Errorf("%s angenommen", id)
		}
	}
	if d.manual("c") == nil {
		t.Error("gültige Zugangsdaten abgelehnt")
	}
}
