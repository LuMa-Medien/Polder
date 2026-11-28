package serverops

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"fmt"
	"io"
	"math/big"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// fakeExec spielt systemctl, apt und mariadb nach und protokolliert die Aufrufe.
type fakeExec struct {
	mu      sync.Mutex
	have    map[string]bool
	calls   [][]string
	handler func(argv []string, out io.Writer) error
}

func (f *fakeExec) LookPath(name string) (string, error) {
	if f.have[name] {
		return "/usr/bin/" + name, nil
	}
	return "", exec.ErrNotFound
}

func (f *fakeExec) Run(_ context.Context, out io.Writer, _ []string, argv ...string) error {
	f.mu.Lock()
	f.calls = append(f.calls, append([]string(nil), argv...))
	f.mu.Unlock()
	if f.handler == nil {
		return nil
	}
	return f.handler(argv, out)
}

func write(t *testing.T, path, content string) {
	t.Helper()
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
		t.Fatal(err)
	}
}

const listUnits = `nginx.service                 loaded active   running   A high performance web server
apache2.service               loaded inactive dead      The Apache HTTP Server
php8.4-fpm.service            loaded active   running   The PHP 8.4 FastCGI Process Manager
plesk-php83-fpm.service       loaded activating auto-restart PHP-FPM 8.3 (Plesk)
mariadb.service               loaded inactive dead      MariaDB database server
postgresql.service            loaded active   exited    PostgreSQL RDBMS
postgresql@17-main.service    loaded active   running   PostgreSQL Cluster 17-main
redis-server.service          loaded failed   failed    Advanced key-value store
docker.service                not-found inactive dead   docker.service
● certbot.service             loaded failed   failed    Certbot
sw-cp-server.service          loaded active   running   Plesk web server
var-backup.mount              loaded failed   failed    /var/backup
bogus line
`

func TestServices(t *testing.T) {
	rows := parseListUnits(listUnits)
	if len(rows) != 12 {
		t.Fatalf("Zeilen: %d %+v", len(rows), rows)
	}
	var asked []string
	rep := buildServices(rows, func(units []string) map[string]string {
		asked = units
		return parseUnitFileStates("Id=apache2.service\nUnitFileState=disabled\n\nId=mariadb.service\nUnitFileState=enabled\n")
	})
	if strings.Join(asked, ",") != "apache2.service,mariadb.service" {
		t.Fatalf("UnitFileState gefragt für %v", asked)
	}
	var got []string
	for _, u := range rep.Units {
		got = append(got, u.Name+"="+u.Unit+":"+u.State)
	}
	want := "mariadb=mariadb.service:inactive nginx=nginx.service:active php-fpm=php8.4-fpm.service:active " +
		"php-fpm=plesk-php83-fpm.service:failed postgresql=postgresql@17-main.service:active redis=redis-server.service:failed " +
		"plesk=sw-cp-server.service:active"
	if strings.Join(got, " ") != want {
		t.Fatalf("Dienste:\n%s\nerwartet:\n%s", strings.Join(got, " "), want)
	}
	if rep.FailedCount != 4 || strings.Join(rep.FailedUnits, ",") != "plesk-php83-fpm.service,redis-server.service,certbot.service,var-backup.mount" {
		t.Fatalf("fehlgeschlagen: %d %v", rep.FailedCount, rep.FailedUnits)
	}
	// ohne Auskunft über UnitFileState: inaktive Dienste werden ausgelassen
	rep = buildServices(rows, nil)
	for _, u := range rep.Units {
		if u.State == "inactive" {
			t.Fatalf("inaktiver Dienst gemeldet: %+v", u)
		}
	}
	// ohne Cluster-Unit zählt postgresql.service selbst
	rep = buildServices(parseListUnits("postgresql.service loaded active exited PostgreSQL\n"), nil)
	if len(rep.Units) != 1 || rep.Units[0].Name != "postgresql" {
		t.Fatalf("%+v", rep.Units)
	}
}

func TestCollectServicesUsesFixedCommands(t *testing.T) {
	root := t.TempDir()
	f := &fakeExec{have: map[string]bool{"systemctl": true}}
	f.handler = func(argv []string, out io.Writer) error {
		if argv[1] == "list-units" {
			_, _ = io.WriteString(out, listUnits)
		}
		return nil
	}
	// ohne systemd als Init-System (Container): nichts fragen
	if rep, _, err := collectServices(context.Background(), f, root); rep != nil || err != nil || len(f.calls) != 0 {
		t.Fatal(rep, err, f.calls)
	}
	if err := os.MkdirAll(root+"/run/systemd/system", 0o755); err != nil {
		t.Fatal(err)
	}
	rep, failed, err := collectServices(context.Background(), f, root)
	if err != nil || rep == nil {
		t.Fatal(err)
	}
	if strings.Join(failed, ",") != "plesk-php83-fpm.service,redis-server.service,certbot.service,var-backup.mount" {
		t.Fatal(failed)
	}
	if got := strings.Join(f.calls[0], " "); got != "systemctl list-units --all --no-legend --plain --no-pager --full" {
		t.Fatal(got)
	}
	if got := strings.Join(f.calls[1], " "); got != "systemctl show --property=Id,UnitFileState --no-pager -- apache2.service mariadb.service" {
		t.Fatal(got)
	}
}

func TestRebootRequired(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/proc/sys/kernel/osrelease", "6.12.38+deb13-amd64\n")
	write(t, root+"/boot/vmlinuz-6.12.38+deb13-amd64", "")
	write(t, root+"/boot/vmlinuz-6.12.9+deb13-amd64", "")
	write(t, root+"/boot/vmlinuz-6.12.41+deb13-cloud-amd64", "")
	if *rebootRequired(root) {
		t.Fatal("kein neuerer Kernel derselben Variante: kein Neustart nötig")
	}
	write(t, root+"/boot/vmlinuz-6.12.41+deb13-amd64", "")
	if !*rebootRequired(root) {
		t.Fatal("neuerer Kernel installiert: Neustart nötig")
	}
	root2 := t.TempDir()
	write(t, root2+"/run/reboot-required", "")
	if !*rebootRequired(root2) {
		t.Fatal("/run/reboot-required")
	}
	if !newerKernel("6.1.0-18-amd64", []string{"/boot/vmlinuz-6.1.0-21-amd64"}) || newerKernel("6.1.0-21-amd64", []string{"/boot/vmlinuz-6.1.0-18-amd64"}) {
		t.Fatal("Debian-12-Kernel falsch verglichen")
	}
}

func TestStatusPagesAndLogs(t *testing.T) {
	var total atomic.Int64
	total.Store(1000)
	nginx := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("User-Agent") != statusAgent {
			t.Errorf("User-Agent %q", r.Header.Get("User-Agent"))
		}
		if r.URL.Path != "/nginx_status" {
			http.NotFound(w, r)
			return
		}
		fmt.Fprintf(w, "Active connections: 7 \nserver accepts handled requests\n 50 50 %d \nReading: 0 Writing: 1 Waiting: 6 \n", total.Load())
	}))
	defer nginx.Close()

	root := t.TempDir()
	log := root + "/var/log/nginx/access.log"
	write(t, log, "1.2.3.4 - - [17/Oct/2026:10:00:00 +0200] \"GET /alt HTTP/1.1\" 500 1 \"-\" \"x\"\n")
	now := time.Date(2026, 10, 17, 10, 0, 0, 0, time.UTC)
	c := &Collector{Root: root, now: func() time.Time { return now },
		StatusURLs: []StatusURL{{"nginx", nginx.URL + "/stub_status"}, {"nginx", nginx.URL + "/nginx_status"}}}
	ctx := context.Background()
	c.sampleWeb(ctx, now) // Status-Seite gefunden, Protokoll-Position gemerkt
	if c.web.status == nil || c.web.status.URL != nginx.URL+"/nginx_status" {
		t.Fatalf("Status-Seite nicht erkannt: %+v", c.web.status)
	}
	appendLog := func(lines ...string) {
		fh, err := os.OpenFile(log, os.O_APPEND|os.O_WRONLY, 0)
		if err != nil {
			t.Fatal(err)
		}
		for _, l := range lines {
			fmt.Fprintln(fh, l)
		}
		_ = fh.Close()
	}
	appendLog(
		`1.2.3.4 - - [17/Oct/2026:10:00:05 +0200] "GET / HTTP/1.1" 200 512 "-" "Mozilla"`,
		`1.2.3.4 - - [17/Oct/2026:10:00:06 +0200] "GET /api HTTP/1.1" 502 0 "-" "Mozilla"`,
		`127.0.0.1 - - [17/Oct/2026:10:00:07 +0200] "GET /nginx_status HTTP/1.1" 200 97 "-" "polder-agent-status"`,
		`1.2.3.4 - - [17/Oct/2026:10:00:08 +0200] "GET /x\" 500 y HTTP/1.1" 404 0 "-" "Mozilla"`,
		`kaputte Zeile`,
	)
	total.Add(200)
	now = now.Add(20 * time.Second)
	c.sampleWeb(ctx, now)
	web, _, _ := c.Fast()
	if web == nil || web.Source != "nginx" || web.RequestsPerSecond != 10 || web.MaxRequestsPerSecond != 10 {
		t.Fatalf("Anfragen/s: %+v", web)
	}
	if web.ActiveConnections == nil || *web.ActiveConnections != 7 {
		t.Fatalf("aktive Verbindungen: %+v", web.ActiveConnections)
	}
	// 3 gezählte Zeilen (eigener Abruf und kaputte Zeile nicht), davon eine 5xx
	if web.ErrorPercent5xx == nil || *web.ErrorPercent5xx != 33.33 {
		t.Fatalf("5xx: %v", web.ErrorPercent5xx)
	}
	if w2, _, _ := c.Fast(); w2 != nil {
		t.Fatalf("zweimal gemeldet: %+v", w2)
	}

	// Status-Seite fällt dreimal aus → Anfragen/s aus den Protokollen
	nginx.Close()
	for i := 0; i < 3; i++ {
		now = now.Add(20 * time.Second)
		c.sampleWeb(ctx, now)
	}
	if c.web.status != nil {
		t.Fatal("ausgefallene Status-Seite weiter benutzt")
	}
	_, _, _ = c.Fast()
	appendLog(strings.Repeat(`1.2.3.4 - - [x] "GET / HTTP/1.1" 200 1 "-" "M"`+"\n", 40))
	now = now.Add(20 * time.Second)
	c.sampleWeb(ctx, now)
	web, _, _ = c.Fast()
	if web == nil || web.Source != "logs" || web.RequestsPerSecond != 2 || *web.ErrorPercent5xx != 0 {
		t.Fatalf("aus Protokollen: %+v", web)
	}
}

func TestParseStatusPages(t *testing.T) {
	if _, _, ok := parseStubStatus([]byte("<html>nicht gefunden</html>")); ok {
		t.Fatal("HTML als stub_status erkannt")
	}
	total, busy, ok := parseApacheStatus([]byte("localhost\nServerVersion: Apache/2.4\nTotal Accesses: 4711\nTotal kBytes: 9\nBusyWorkers: 3\nIdleWorkers: 7\n"))
	if !ok || total != 4711 || busy == nil || *busy != 3 {
		t.Fatal(total, busy, ok)
	}
	if _, _, ok := parseApacheStatus([]byte("Scoreboard: ____\n")); ok {
		t.Fatal("ohne Total Accesses erkannt")
	}
}

func TestReadLogRotationAndLimit(t *testing.T) {
	dir := t.TempDir()
	p := dir + "/access.log"
	write(t, p, "a \"GET / HTTP/1.1\" 200 1\n")
	pos, _, _, err := readLog(p, nil, maxLogRead, nil)
	if err != nil || pos.off != 25 {
		t.Fatal(pos, err)
	}
	// halbe Zeile wird erst gezählt, wenn sie vollständig ist
	fh, _ := os.OpenFile(p, os.O_APPEND|os.O_WRONLY, 0)
	_, _ = io.WriteString(fh, "b \"GET / HTTP/1.1\" 503 1\nc \"GET / HT")
	_ = fh.Close()
	pos, lines, errs, _ := readLog(p, pos, maxLogRead, nil)
	if lines != 1 || errs != 1 || pos.off != 50 {
		t.Fatal(lines, errs, pos.off)
	}
	// rotiert: neue, kürzere Datei → von vorn
	_ = os.Remove(p)
	write(t, p, "d \"GET / HTTP/1.1\" 200 1\n")
	pos, lines, _, _ = readLog(p, pos, maxLogRead, nil)
	if lines != 1 || pos.off != 25 {
		t.Fatal(lines, pos.off)
	}
	// mehr als maxLogRead neu: nur das Ende lesen und hochrechnen
	line := "e \"GET / HTTP/1.1\" 500 1\n"
	big := strings.Repeat(line, maxLogRead/len(line)*2)
	fh, _ = os.OpenFile(p, os.O_APPEND|os.O_WRONLY, 0)
	_, _ = io.WriteString(fh, big)
	_ = fh.Close()
	pos, lines, errs, _ = readLog(p, pos, maxLogRead, nil)
	want := float64(len(big) / len(line))
	if lines < want*0.99 || lines > want*1.01 || errs != lines {
		t.Fatalf("hochgerechnet %v, erwartet %v", lines, want)
	}
	fi, _ := os.Stat(p)
	if pos.off != fi.Size() {
		t.Fatal(pos.off, fi.Size())
	}
}

func TestLogFileSelection(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/var/log/nginx/access.log", "")
	write(t, root+"/var/log/nginx/shop_access.log", "")
	write(t, root+"/var/log/nginx/access.log.1", "")
	write(t, root+"/var/log/apache2/access.log", "")
	got := logFiles(root)
	if len(got) != 2 || !strings.HasSuffix(got[0], "nginx/access.log") || !strings.HasSuffix(got[1], "shop_access.log") {
		t.Fatalf("ohne Plesk: nur nginx: %v", got)
	}
	// Plesk: je Domain die Protokolle des vorgeschalteten nginx, sonst die von Apache
	write(t, root+"/var/www/vhosts/system/a.example/logs/proxy_access_ssl_log", "")
	write(t, root+"/var/www/vhosts/system/a.example/logs/access_ssl_log", "")
	write(t, root+"/var/www/vhosts/system/b.example/logs/access_log", "")
	got = logFiles(root)
	var rel []string
	for _, g := range got {
		rel = append(rel, strings.TrimPrefix(g, root))
	}
	want := "/var/log/nginx/access.log /var/log/nginx/shop_access.log /var/www/vhosts/system/a.example/logs/proxy_access_ssl_log /var/www/vhosts/system/b.example/logs/access_log"
	if strings.Join(rel, " ") != want {
		t.Fatalf("Plesk: %v", rel)
	}
}

func TestCountFPM(t *testing.T) {
	root := t.TempDir()
	proc := root + "/proc"
	add := func(pid int, ppid int, cmd string) {
		write(t, fmt.Sprintf("%s/%d/cmdline", proc, pid), cmd)
		write(t, fmt.Sprintf("%s/%d/stat", proc, pid), fmt.Sprintf("%d (php-fpm8.4) S %d 1 1 0", pid, ppid))
	}
	add(100, 1, "php-fpm: master process (/etc/php/8.4/fpm/php-fpm.conf)\x00\x00\x00")
	add(101, 100, "php-fpm: pool www\x00\x00")
	add(102, 100, "php-fpm: pool www\x00\x00")
	add(103, 100, "php-fpm: pool shop.example\x00")
	add(200, 1, "php-fpm: master process (/opt/plesk/php/8.3/etc/php-fpm.conf)")
	add(201, 200, "php-fpm: pool www")
	add(300, 1, "/usr/sbin/nginx -g daemon on;")
	write(t, proc+"/self/cmdline", "x")
	m, err := countFPM(proc)
	if err != nil || m == nil || m.Masters != 2 || m.Processes != 4 || m.Pools != 3 {
		t.Fatalf("%+v %v", m, err)
	}
	empty := t.TempDir()
	add2 := empty + "/1/cmdline"
	write(t, add2, "/sbin/init")
	if m, err := countFPM(empty); m != nil || err != nil {
		t.Fatal(m, err)
	}
}

func makeCert(t *testing.T, path string, names []string, notAfter time.Time, withKey bool) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tpl := &x509.Certificate{SerialNumber: big.NewInt(time.Now().UnixNano()), Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
		NotBefore: notAfter.Add(-90 * 24 * time.Hour), NotAfter: notAfter}
	der, err := x509.CreateCertificate(rand.Reader, tpl, tpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	var out []byte
	if withKey {
		kb, _ := x509.MarshalECPrivateKey(key)
		out = append(out, pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: kb})...)
	}
	out = append(out, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})...)
	write(t, path, string(out))
}

func TestTLS(t *testing.T) {
	root := t.TempDir()
	now := time.Date(2026, 10, 17, 0, 0, 0, 0, time.UTC)
	if rep, _, _ := collectTLS(root, nil); rep != nil {
		t.Fatal("ohne Zertifikate: nil")
	}
	write(t, root+"/etc/nginx/nginx.conf", "http {\n  include /etc/nginx/conf.d/*.conf;\n  include /etc/nginx/sites-enabled/*;\n}\n")
	// certbot: live/<Name> mit renewal-Konfiguration; nginx verweist auf fullchain (gleiches Blatt → einmal gezählt)
	makeCert(t, root+"/etc/letsencrypt/live/app.example/cert.pem", []string{"app.example", "www.app.example"}, now.Add(60*24*time.Hour), false)
	b, _ := os.ReadFile(root + "/etc/letsencrypt/live/app.example/cert.pem")
	write(t, root+"/etc/letsencrypt/live/app.example/fullchain.pem", string(b))
	write(t, root+"/etc/letsencrypt/renewal/app.example.conf", "")
	// ohne renewal-Konfiguration (Überbleibsel): nicht gezählt
	makeCert(t, root+"/etc/letsencrypt/live/alt.example/cert.pem", []string{"alt.example"}, now.Add(-10*24*time.Hour), false)
	write(t, root+"/etc/nginx/sites-available/app", "server {\n  # ssl_certificate /etc/kommentar.pem;\n  ssl_certificate /etc/letsencrypt/live/app.example/fullchain.pem;\n  ssl_certificate_key /etc/letsencrypt/live/app.example/privkey.pem;\n  ssl_certificate $ssl_server_name.pem;\n}\n")
	if err := os.MkdirAll(root+"/etc/nginx/sites-enabled", 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("../sites-available/app", root+"/etc/nginx/sites-enabled/app"); err != nil {
		t.Fatal(err)
	}
	// Plesk: Zertifikat mit Schlüssel in einer Datei, relativ angegebener Pfad bei Apache
	makeCert(t, root+"/opt/psa/var/certificates/scfAbC", []string{"maps.example"}, now.Add(9*24*time.Hour), true)
	write(t, root+"/etc/nginx/plesk.conf.d/vhosts/maps.example.conf", "ssl_certificate             \"/opt/psa/var/certificates/scfAbC\";\n")
	makeCert(t, root+"/etc/apache2/ssl/files.pem", []string{"files.example"}, now.Add(30*24*time.Hour), false)
	write(t, root+"/etc/apache2/sites-enabled/files.conf", "<VirtualHost *:443>\n  SSLCertificateFile ssl/files.pem\n</VirtualHost>\n")

	rep, _, _ := collectTLS(root, nil)
	if rep == nil || rep.Certificates != 3 {
		t.Fatalf("%+v", rep)
	}
	if rep.Domain != "maps.example" || !rep.EarliestExpiry.Equal(now.Add(9*24*time.Hour)) {
		t.Fatalf("frühestes: %v %s", rep.EarliestExpiry, rep.Domain)
	}
}

func TestUpdates(t *testing.T) {
	out := "Listing...\n" +
		"libssl3t64/trixie-security 3.5.1-1+deb13u1 amd64 [upgradable from: 3.5.1-1]\n" +
		"openssl/trixie-security,trixie 3.5.1-1+deb13u1 amd64 [upgradable from: 3.5.1-1]\n" +
		"plesk-core/plesk 18.0.70 amd64 [upgradable from: 18.0.69]\n" +
		"tzdata/trixie-updates 2026a-1 all [upgradable from: 2025b-1]\n"
	if p, s := parseAptUpgradable(out); p != 4 || s != 2 {
		t.Fatal(p, s)
	}
	f := &fakeExec{have: map[string]bool{"apt": true}, handler: func(argv []string, w io.Writer) error {
		_, _ = io.WriteString(w, out)
		return nil
	}}
	now := time.Date(2026, 10, 17, 12, 0, 0, 0, time.UTC)
	u, _, err := collectUpdates(context.Background(), f, now)
	if err != nil || u == nil || u.Pending != 4 || u.Security != 2 || !u.CheckedAt.Equal(now) {
		t.Fatal(u, err)
	}
	if strings.Join(f.calls[0], " ") != "apt list --upgradable -o Dir::Cache::pkgcache= -o Dir::Cache::srcpkgcache=" {
		t.Fatal(f.calls) // nie „apt update“, keine Zwischenspeicher schreiben
	}
	if u, _, _ := collectUpdates(context.Background(), &fakeExec{}, now); u != nil {
		t.Fatal("ohne apt: nil")
	}
}

func TestDatabasesReadOnly(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/run/mysqld/mysqld.sock", "")
	var questions atomic.Int64
	questions.Store(1000)
	f := &fakeExec{have: map[string]bool{"mariadb": true}}
	f.handler = func(argv []string, out io.Writer) error {
		sql := ""
		for _, a := range argv {
			if strings.HasPrefix(a, "--execute=") {
				sql = strings.TrimPrefix(a, "--execute=")
			}
		}
		switch {
		case sql == "SELECT VERSION()":
			fmt.Fprintln(out, "11.8.3-MariaDB-0+deb13u1")
		case strings.HasPrefix(sql, "SHOW GLOBAL STATUS"):
			fmt.Fprintf(out, "Questions\t%d\nSlow_queries\t%d\nThreads_connected\t6\n", questions.Load(), questions.Load()/100)
		default:
			return fmt.Errorf("unerwartet: %q", sql)
		}
		return nil
	}
	now := time.Date(2026, 10, 17, 12, 0, 0, 0, time.UTC)
	c := &Collector{now: func() time.Time { return now }}
	detections := 0
	c.Detector = func() *databases.Detector {
		detections++
		return &databases.Detector{Exec: f, Root: root, TmpDir: t.TempDir(), TrustSocket: func(string) bool { return true },
			TrustPort: func(int) bool { return false }, Dial: func(string) bool { return false }}
	}
	ctx := context.Background()
	got := c.pollDatabases(ctx, now)
	if len(got) != 1 || got[0].Instance != "mysql-default" || got[0].Engine != "mariadb" || got[0].Connections != 5 || got[0].QueriesPerSecond != nil {
		t.Fatalf("erste Abfrage: %+v", got)
	}
	// zu früh: nichts
	if c.pollDatabases(ctx, now.Add(10*time.Second)) != nil {
		t.Fatal("öfter als einmal pro Minute gefragt")
	}
	questions.Add(6000)
	now = now.Add(time.Minute)
	got = c.pollDatabases(ctx, now)
	if len(got) != 1 || got[0].QueriesPerSecond == nil || *got[0].QueriesPerSecond != 100 || *got[0].SlowQueriesPerMinute != 60 {
		t.Fatalf("Raten: %+v", got)
	}
	if detections != 1 {
		t.Fatalf("Anmeldung %d-mal ermittelt", detections)
	}
	// nur lesende Abfragen, nie Bestand/Dump
	readOnly := regexp.MustCompile(`^(SELECT|SHOW) `)
	for _, call := range f.calls {
		for _, a := range call {
			if sql, ok := strings.CutPrefix(a, "--execute="); ok && !readOnly.MatchString(sql) {
				t.Errorf("nicht nur lesend: %q", sql)
			}
		}
	}
}

func TestReportOnlyOnChange(t *testing.T) {
	if !supported {
		t.Skip("nur Linux")
	}
	now := time.Date(2026, 10, 17, 12, 0, 0, 0, time.UTC)
	c := &Collector{now: func() time.Time { return now }}
	if r, _ := c.Report(); r != nil {
		t.Fatal("ohne Werte: nil")
	}
	v := true
	c.reboot = &v
	r, key := c.Report()
	if r == nil || r.RebootRequired == nil || !*r.RebootRequired {
		t.Fatal(r)
	}
	// nicht bestätigt (Heartbeat fehlgeschlagen): erneut
	if r2, _ := c.Report(); r2 == nil {
		t.Fatal("unbestätigte Meldung nicht wiederholt")
	}
	c.Sent(key)
	if r, _ := c.Report(); r != nil {
		t.Fatal("unverändert erneut gemeldet")
	}
	now = now.Add(opsResend)
	if r, _ := c.Report(); r == nil {
		t.Fatal("nach 5 Minuten nicht erneut gemeldet")
	}
	c.Sent(key)
	f := false
	c.reboot = &f
	if r, _ := c.Report(); r == nil || *r.RebootRequired {
		t.Fatal("Änderung nicht gemeldet")
	}
	// abgeschaltet (kein Server): nichts
	c.Enabled = func() bool { return false }
	if r, _ := c.Report(); r != nil {
		t.Fatal("abgeschaltet gemeldet")
	}
}
