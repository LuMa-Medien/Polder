package serverops

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"math/big"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// makeSignedCert legt ein von einer CA („R11“) ausgestelltes Zertifikat an, auf Wunsch mit Schlüssel und Kette
// in derselben Datei; liefert den SHA-256 des DER und den Schlüssel (PEM), um zu prüfen, dass er nie gemeldet wird.
func makeSignedCert(t *testing.T, path string, names []string, notAfter time.Time, withKey bool) (string, string) {
	t.Helper()
	caKey, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	caTpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "R11", Organization: []string{"Let's Encrypt"}},
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign, NotBefore: notAfter.AddDate(-1, 0, 0), NotAfter: notAfter.AddDate(1, 0, 0)}
	caDER, err := x509.CreateCertificate(rand.Reader, caTpl, caTpl, &caKey.PublicKey, caKey)
	if err != nil {
		t.Fatal(err)
	}
	ca, _ := x509.ParseCertificate(caDER)
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	tpl := &x509.Certificate{SerialNumber: big.NewInt(time.Now().UnixNano()), Subject: pkix.Name{CommonName: names[0]}, DNSNames: names,
		NotBefore: notAfter.Add(-90 * 24 * time.Hour), NotAfter: notAfter}
	der, err := x509.CreateCertificate(rand.Reader, tpl, ca, &key.PublicKey, caKey)
	if err != nil {
		t.Fatal(err)
	}
	kb, _ := x509.MarshalECPrivateKey(key)
	keyPEM := string(pemBlock("EC PRIVATE KEY", kb))
	out := ""
	if withKey {
		out += keyPEM
	}
	out += string(pemBlock("CERTIFICATE", der)) + string(pemBlock("CERTIFICATE", caDER))
	write(t, path, out)
	fp := sha256.Sum256(der)
	return hex.EncodeToString(fp[:]), keyPEM
}

func pemBlock(typ string, b []byte) []byte {
	return []byte("-----BEGIN " + typ + "-----\n" + base64.StdEncoding.EncodeToString(b) + "\n-----END " + typ + "-----\n")
}

func symlink(t *testing.T, target, link string) {
	t.Helper()
	if err := os.MkdirAll(link[:strings.LastIndexByte(link, '/')], 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, link); err != nil {
		t.Fatal(err)
	}
}

func TestTLSDetails(t *testing.T) {
	root := t.TempDir()
	now := time.Date(2026, 11, 8, 0, 0, 0, 0, time.UTC)

	// nginx: nur nginx.conf und dessen include-Ziele
	write(t, root+"/etc/nginx/nginx.conf", "user www-data;\nhttp {\n  include /etc/nginx/conf.d/*.conf;\n  include /etc/nginx/sites-enabled/*;\n}\n")
	// certbot-Zertifikat (Wildcard), genutzt per Schnipsel innerhalb eines server-Blocks
	appFP, _ := makeSignedCert(t, root+"/etc/letsencrypt/live/app.example/cert.pem", []string{"*.app.example", "app.example"}, now.Add(40*24*time.Hour), false)
	b, _ := os.ReadFile(root + "/etc/letsencrypt/live/app.example/cert.pem")
	write(t, root+"/etc/letsencrypt/live/app.example/fullchain.pem", string(b))
	write(t, root+"/etc/letsencrypt/renewal/app.example.conf", "")
	write(t, root+"/etc/nginx/snippets/app-ssl.conf", "ssl_certificate /etc/letsencrypt/live/app.example/fullchain.pem;\nssl_certificate_key /etc/letsencrypt/live/app.example/privkey.pem;\n")
	write(t, root+"/etc/nginx/sites-available/app", `# server { ssl_certificate /etc/kommentar.pem; }
server {
    listen 443 ssl;
    server_name app.example *.app.example; # Kommentar
    location / { proxy_pass http://127.0.0.1:8080; }
    include snippets/app-ssl.conf;
}
server {
    listen 80;
    server_name _;
    return 301 https://$host$request_uri;
}
`)
	symlink(t, "../sites-available/app", root+"/etc/nginx/sites-enabled/app")
	// andere aktive Seite nutzt nur den Schlüssel (eigenes Zertifikat): betroffen, wenn das certbot-Zertifikat geht
	makeCert(t, root+"/etc/ssl/certs/legacy.pem", []string{"legacy.example"}, now.Add(100*24*time.Hour), false)
	write(t, root+"/etc/nginx/conf.d/legacy.conf", "server { listen 443 ssl; server_name legacy.example; ssl_certificate /etc/ssl/certs/legacy.pem; ssl_certificate_key /etc/letsencrypt/live/app.example/privkey.pem; }\n")
	// nginx: sites-available ohne Link → inaktiv
	makeCert(t, root+"/etc/ssl/certs/nginx-old.pem", []string{"nginx-old.example"}, now.Add(-400*24*time.Hour), false)
	write(t, root+"/etc/nginx/sites-available/old", "server { server_name nginx-old.example; ssl_certificate /etc/ssl/certs/nginx-old.pem; }\n")

	// Apache: aktiv über sites-enabled; dieselbe Datei steht auch in einer inaktiven Seite
	sharedFP, _ := makeSignedCert(t, root+"/etc/ssl/certs/shared.crt", []string{"files.example", "dav.example"}, now.Add(20*24*time.Hour), false)
	write(t, root+"/etc/apache2/sites-available/files.conf", `<VirtualHost *:443>
  ServerName https://files.example:443
  ServerAlias dav.example
  SSLCertificateFile /etc/ssl/certs/shared.crt
  SSLCertificateKeyFile /etc/ssl/private/shared.key
</VirtualHost>
`)
	symlink(t, "../sites-available/files.conf", root+"/etc/apache2/sites-enabled/files.conf")
	write(t, root+"/etc/apache2/sites-available/files-alt.conf", "<VirtualHost *:443>\n  ServerName alt.example\n  SSLCertificateFile /etc/ssl/certs/shared.crt\n</VirtualHost>\n")
	// seit Langem abgelaufen, nur in deaktivierter Seite bzw. nicht aktivierter conf → gar nicht melden
	makeCert(t, root+"/etc/ssl/certs/old-2024.crt", []string{"old.example"}, time.Date(2024, 3, 1, 0, 0, 0, 0, time.UTC), false)
	write(t, root+"/etc/apache2/sites-available/old.conf", "<VirtualHost *:443>\n  ServerName old.example\n  SSLCertificateFile /etc/ssl/certs/old-2024.crt\n</VirtualHost>\n")
	write(t, root+"/etc/apache2/conf-available/old-ssl.conf", "SSLCertificateFile /etc/ssl/certs/old-2024.crt\n")
	// Link in sites-enabled, der aus /etc/apache2 hinausführt: nicht aktiv
	makeCert(t, root+"/srv/outside/cert.pem", []string{"outside.example"}, now.Add(10*24*time.Hour), false)
	write(t, root+"/srv/outside/site.conf", "<VirtualHost *:443>\n SSLCertificateFile /srv/outside/cert.pem\n</VirtualHost>\n")
	symlink(t, root+"/srv/outside/site.conf", root+"/etc/apache2/sites-enabled/outside.conf")
	// Apache: Include innerhalb eines VirtualHost, selbstsigniertes Zertifikat (Snakeoil), abgelaufen
	write(t, root+"/etc/apache2/apache2.conf", "IncludeOptional conf-enabled/*.conf\nIncludeOptional sites-enabled/*.conf\n")
	makeCert(t, root+"/etc/ssl/certs/ssl-cert-snakeoil.pem", []string{"host.local"}, now.Add(-24*time.Hour), false)
	write(t, root+"/etc/apache2/snippets/snakeoil.conf", "SSLCertificateFile /etc/ssl/certs/ssl-cert-snakeoil.pem\nSSLCertificateKeyFile /etc/ssl/private/ssl-cert-snakeoil.key\n")
	write(t, root+"/etc/apache2/sites-enabled/000-default-ssl.conf", "<VirtualHost _default_:443>\n  ServerName host.local\n  Include snippets/snakeoil.conf\n</VirtualHost>\n")

	// Plesk: Zertifikat mit Schlüssel und Kette in einer Datei (Schlüssel zuerst)
	pleskFP, keyPEM := makeSignedCert(t, root+"/opt/psa/var/certificates/scfAbC", []string{"maps.example"}, now.Add(9*24*time.Hour), true)
	write(t, root+"/var/www/vhosts/system/maps.example/conf/nginx.conf", "server {\n  server_name maps.example;\n  ssl_certificate \"/opt/psa/var/certificates/scfAbC\";\n  ssl_certificate_key \"/opt/psa/var/certificates/scfAbC\";\n}\n")
	symlink(t, root+"/var/www/vhosts/system/maps.example/conf/nginx.conf", root+"/etc/nginx/plesk.conf.d/vhosts/maps.example.conf")

	rep, certs, cut := collectTLS(root, nil)
	if rep == nil || cut {
		t.Fatalf("%+v %v", rep, cut)
	}
	byName := map[string]api.TLSCertDetail{}
	for _, c := range certs {
		byName[c.Names[0]] = c
	}
	for _, gone := range []string{"old.example", "nginx-old.example", "outside.example"} {
		if _, ok := byName[gone]; ok {
			t.Errorf("Zertifikat nur aus inaktiver Konfiguration gemeldet: %s", gone)
		}
	}
	if rep.Certificates != 5 || len(certs) != 5 {
		t.Fatalf("Anzahl %d: %+v", rep.Certificates, certs)
	}
	// nach Ablauf sortiert: Snakeoil (abgelaufen), maps, files, app, legacy
	var order []string
	for _, c := range certs {
		order = append(order, c.Names[0])
	}
	if strings.Join(order, " ") != "host.local maps.example files.example *.app.example legacy.example" {
		t.Fatalf("Reihenfolge: %v", order)
	}

	app := byName["*.app.example"]
	if app.Fingerprint != appFP || app.Issuer != "R11" || app.SelfSigned || app.CertbotName == nil || *app.CertbotName != "app.example" ||
		strings.Join(app.Names, ",") != "*.app.example,app.example" || !app.NotAfter.Equal(now.Add(40*24*time.Hour)) {
		t.Fatalf("app: %+v", app)
	}
	if strings.Join(app.Files, ",") != "/etc/letsencrypt/live/app.example/cert.pem,/etc/letsencrypt/live/app.example/fullchain.pem" ||
		strings.Join(app.UsedBy, ",") != "nginx" {
		t.Fatalf("app Dateien/Nutzung: %v %v", app.Files, app.UsedBy)
	}
	usage := func(d api.TLSCertDetail) string {
		var s []string
		for _, u := range d.UsedIn {
			s = append(s, fmt.Sprintf("%s %s %v %s", u.Server, u.Config, u.Active, strings.Join(u.ServerNames, ",")))
		}
		return strings.Join(s, " | ")
	}
	// Schnipsel zählt für die Seite, die es einbindet; die Seite mit nur dem Schlüssel ist ebenfalls betroffen
	if got := usage(app); got != "nginx /etc/nginx/conf.d/legacy.conf true legacy.example | nginx /etc/nginx/sites-enabled/app true app.example,*.app.example" {
		t.Fatalf("app usedIn: %s", got)
	}
	files := byName["files.example"]
	if files.Fingerprint != sharedFP || strings.Join(files.UsedBy, ",") != "apache2" {
		t.Fatalf("files: %+v", files)
	}
	if got := usage(files); got != "apache2 /etc/apache2/sites-enabled/files.conf true files.example,dav.example | apache2 /etc/apache2/sites-available/files-alt.conf false alt.example" {
		t.Fatalf("files usedIn: %s", got)
	}
	snake := byName["host.local"]
	if !snake.SelfSigned || !snake.NotAfter.Before(now) || usage(snake) != "apache2 /etc/apache2/sites-enabled/000-default-ssl.conf true host.local" {
		t.Fatalf("snakeoil: %+v %s", snake, usage(snake))
	}
	maps := byName["maps.example"]
	if maps.Fingerprint != pleskFP || maps.CertbotName != nil || usage(maps) != "nginx /etc/nginx/plesk.conf.d/vhosts/maps.example.conf true maps.example" {
		t.Fatalf("Plesk: %+v %s", maps, usage(maps))
	}
	// Schlüssel nie im Ergebnis
	js, _ := json.Marshal(certs)
	keyB64 := strings.Split(keyPEM, "\n")[1]
	if strings.Contains(string(js), "PRIVATE") || strings.Contains(string(js), keyB64[:40]) {
		t.Fatal("Schlüssel im Ergebnis")
	}
}

func TestLeafCertIgnoresKeyAndChainOnly(t *testing.T) {
	dir := t.TempDir()
	// nur ein Schlüssel unter einem Zertifikatsnamen: nichts
	key, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	kb, _ := x509.MarshalECPrivateKey(key)
	write(t, dir+"/only-key.pem", string(pemBlock("EC PRIVATE KEY", kb)))
	if leafCert(dir+"/only-key.pem") != nil {
		t.Fatal("Schlüssel als Zertifikat")
	}
	// Datei, die wie ein Schlüssel heißt, wird nie geöffnet
	w := &webConf{usedBy: map[string]map[string]bool{}}
	w.addCert(dir+"/privkey.pem", "nginx")
	w.addCert(dir+"/server.key", "nginx")
	if len(w.certs) != 0 {
		t.Fatal(w.certs)
	}
}

func TestUpdateDetails(t *testing.T) {
	out := "Listing... Done\n" +
		"tzdata/trixie-updates 2026a-1 all [upgradable from: 2025b-1]\n" +
		"openssl/trixie-security,trixie 3.5.1-1+deb13u1 amd64 [upgradable from: 3.5.1-1]\n" +
		"libssl3t64/trixie-security 3.5.1-1+deb13u1 amd64 [upgradable from: 3.5.1-1]\n" +
		"plesk-core/plesk 18.0.70 amd64 [upgradable from: 18.0.69]\n" +
		"Böse$(x)/trixie 1 amd64 [upgradable from: 0]\n"
	got := parseAptDetails(out)
	var s []string
	for _, u := range got {
		s = append(s, fmt.Sprintf("%s %s>%s %v %s", u.Package, u.Installed, u.Candidate, u.Security, u.Origin))
	}
	want := "libssl3t64 3.5.1-1>3.5.1-1+deb13u1 true trixie-security|openssl 3.5.1-1>3.5.1-1+deb13u1 true trixie-security|" +
		"plesk-core 18.0.69>18.0.70 false plesk|tzdata 2025b-1>2026a-1 false trixie-updates"
	if strings.Join(s, "|") != want {
		t.Fatalf("\n%s\n%s", strings.Join(s, "|"), want)
	}
	if p, _ := parseAptUpgradable(out); p != 5 {
		t.Fatal("Zähler geändert", p)
	}
}

func TestFailedUnitDetails(t *testing.T) {
	show := `ExecMainStatus=1
Result=exit-code
Id=certbot.service
Description=Certbot
FragmentPath=/usr/lib/systemd/system/certbot.service
StateChangeTimestamp=@1793000000

Result=resources
Id=var-backup.mount
Description=/var/backup
FragmentPath=/run/systemd/generator/var-backup.mount
StateChangeTimestamp=@1793000100

ExecMainStatus=203
Result=exit-code
Id=custom.service
Description=Eigener Dienst	mit Tab
FragmentPath=/etc/systemd/system/custom.service
StateChangeTimestamp=n/a
`
	f := &fakeExec{have: map[string]bool{"systemctl": true, "dpkg": true}}
	f.handler = func(argv []string, out io.Writer) error {
		switch {
		case argv[0] == "systemctl" && argv[1] == "show":
			_, _ = io.WriteString(out, show)
		case argv[0] == "dpkg" && argv[3] == "/lib/systemd/system/certbot.service":
			_, _ = io.WriteString(out, "certbot: /lib/systemd/system/certbot.service\n")
		case argv[0] == "dpkg":
			return errors.New("dpkg-query: no path found matching pattern")
		}
		return nil
	}
	c := &Collector{Exec: f, now: func() time.Time { return time.Unix(1793000200, 0) }}
	ctx := context.Background()
	got := c.failedUnitDetails(ctx, []string{"certbot.service", "var-backup.mount", "custom.service", "x;rm -rf /.service"})
	if len(got) != 3 {
		t.Fatalf("%+v", got)
	}
	cb := got[0]
	if cb.Unit != "certbot.service" || cb.Description != "Certbot" || cb.Result != "exit-code" || cb.ExecMainStatus == nil || *cb.ExecMainStatus != 1 ||
		cb.Since == nil || cb.Since.Unix() != 1793000000 || strings.Join(cb.Packages, ",") != "certbot" || *cb.UnitFile != "/usr/lib/systemd/system/certbot.service" {
		t.Fatalf("certbot: %+v", cb)
	}
	if m := got[1]; m.ExecMainStatus != nil || m.Result != "resources" || len(m.Packages) != 0 {
		t.Fatalf("mount: %+v", m)
	}
	if cu := got[2]; cu.Since != nil || cu.Description != "Eigener Dienst mit Tab" || len(cu.Packages) != 0 || *cu.ExecMainStatus != 203 {
		t.Fatalf("custom: %+v", cu)
	}
	// feste Argumentlisten, ungültiger Unit-Name nicht übergeben
	if a := strings.Join(f.calls[0], " "); a != "systemctl show "+failedUnitProps+" --timestamp=unix --no-pager -- certbot.service var-backup.mount custom.service" {
		t.Fatal(a)
	}
	var dpkg []string
	for _, call := range f.calls {
		if call[0] == "dpkg" {
			dpkg = append(dpkg, strings.Join(call, " "))
		}
	}
	if strings.Join(dpkg, "|") != "dpkg -S -- /usr/lib/systemd/system/certbot.service|dpkg -S -- /lib/systemd/system/certbot.service|"+
		"dpkg -S -- /run/systemd/generator/var-backup.mount|dpkg -S -- /etc/systemd/system/custom.service" {
		t.Fatal(dpkg)
	}
	// zwischengespeichert: kein weiteres dpkg
	n := len(f.calls)
	c.failedUnitDetails(ctx, []string{"certbot.service"})
	if len(f.calls) != n+1 {
		t.Fatal("dpkg erneut gefragt", f.calls[n:])
	}
	// ältere systemd ohne --timestamp=unix
	f2 := &fakeExec{have: map[string]bool{"systemctl": true}, handler: func(argv []string, out io.Writer) error {
		for _, a := range argv {
			if a == "--timestamp=unix" {
				return errors.New("unknown option")
			}
		}
		_, _ = io.WriteString(out, "Id=certbot.service\nResult=exit-code\nStateChangeTimestamp=Thu 2026-10-15 12:00:00 UTC\n")
		return nil
	}}
	c2 := &Collector{Exec: f2}
	got = c2.failedUnitDetails(ctx, []string{"certbot.service"})
	if len(got) != 1 || got[0].Since == nil || !got[0].Since.Equal(time.Date(2026, 10, 15, 12, 0, 0, 0, time.UTC)) {
		t.Fatalf("%+v", got)
	}
}

func TestHTTP5xxDetails(t *testing.T) {
	root := t.TempDir()
	logPath := root + "/var/log/nginx/shop.example-access.log"
	write(t, logPath, "203.0.113.9 - - [08/Nov/2026:09:00:00 +0100] \"GET /alt HTTP/1.1\" 500 1 \"-\" \"x\"\n")
	now := time.Date(2026, 11, 8, 9, 0, 0, 0, time.UTC)
	c := &Collector{Root: root, now: func() time.Time { return now }, StatusURLs: []StatusURL{}}
	c.readLogs(now) // nur Position merken: Altes nicht melden
	if d := c.h5.snapshot(now); d == nil || len(d.Top) != 0 {
		t.Fatalf("Altes gemeldet: %+v", d)
	}
	fh, _ := os.OpenFile(logPath, os.O_APPEND|os.O_WRONLY, 0)
	for _, l := range []string{
		`203.0.113.9 - alice [08/Nov/2026:09:58:00 +0100] "GET /api/x?token=geheim&id=1 HTTP/1.1" 502 0 "https://ref.example/?q=1" "Mozilla/5.0 Geheim-UA" rt=30.001 urt="30.000"`,
		`203.0.113.10 - - [08/Nov/2026:09:59:00 +0100] "GET /api/x;jsessionid=ABC HTTP/1.1" 502 0 "-" "curl/8"`,
		`198.51.100.7 - - [08/Nov/2026:09:59:30 +0100] "POST /login HTTP/2.0" 503 0 "-" "x" urt="0.5, 1.25"`,
		`198.51.100.7 - - [08/Nov/2026:09:59:40 +0100] "GET / HTTP/1.1" 200 10 "-" "x"`,
	} {
		fmt.Fprintln(fh, l)
	}
	_ = fh.Close()
	now = now.Add(time.Minute)
	c.readLogs(now)
	d := c.h5.snapshot(now)
	if d == nil || d.Source != "nginx" || d.WindowHours != 24 || len(d.Top) != 2 || len(d.Recent) != 3 {
		t.Fatalf("%+v", d)
	}
	top := d.Top[0]
	if top.Host != "shop.example" || top.Method != "GET" || top.Path != "/api/x" || top.Status != 502 || top.Count != 2 ||
		!top.LastAt.Equal(time.Date(2026, 11, 8, 8, 59, 0, 0, time.UTC)) {
		t.Fatalf("top: %+v", top)
	}
	r := d.Recent[0]
	if r.Path != "/login" || r.Method != "POST" || r.Status != 503 || r.UpstreamSeconds == nil || *r.UpstreamSeconds != 1.75 {
		t.Fatalf("neuester: %+v", r)
	}
	if last := d.Recent[2]; last.UpstreamSeconds == nil || *last.UpstreamSeconds != 30 {
		t.Fatalf("ältester: %+v", last)
	}
	js, _ := json.Marshal(d)
	for _, bad := range []string{"203.0.113", "198.51.100", "alice", "Mozilla", "curl", "token", "geheim", "jsessionid", "ref.example", "?"} {
		if strings.Contains(string(js), bad) {
			t.Errorf("%q in den Details: %s", bad, js)
		}
	}
	// nach 24 h nicht mehr im Fenster
	if d := c.h5.snapshot(now.Add(25 * time.Hour)); len(d.Top) != 0 || len(d.Recent) != 0 {
		t.Fatalf("Fenster: %+v", d)
	}
}

func TestParse5xxFormats(t *testing.T) {
	now := time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC)
	// Apache vhost_combined: Host steht vorn
	e := parse5xx([]byte(`files.example:443 192.0.2.1 - bob [08/Nov/2026:10:00:00 +0000] "PUT http://files.example/dav/a.txt?x=1 HTTP/1.1" 500 12 "-" "UA"`), 500, "", now)
	if e.Host != "files.example" || e.Method != "PUT" || e.Path != "/dav/a.txt" || !e.At.Equal(time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)) || e.UpstreamSeconds != nil {
		t.Fatalf("%+v", e)
	}
	// Apache combined ohne Host, Plesk: Host aus dem Verzeichnis
	info := accessLogInfo("/r", "/r/var/www/vhosts/system/maps.example/logs/access_ssl_log")
	if info.host != "maps.example" || info.source != "apache" {
		t.Fatal(info)
	}
	if info := accessLogInfo("/r", "/r/var/www/vhosts/system/maps.example/logs/proxy_access_ssl_log"); info.source != "nginx" {
		t.Fatal(info)
	}
	if info := accessLogInfo("", "/var/log/nginx/access.log"); info.host != "" {
		t.Fatal(info)
	}
	if info := accessLogInfo("", "/var/log/apache2/other_vhosts_access.log"); info.host != "" || info.source != "apache" {
		t.Fatal(info)
	}
	e = parse5xx([]byte(`192.0.2.1 - - [08/Nov/2026:10:00:00 +0000] "GET /x HTTP/1.1" 504 0 "-" "UA"`), 504, "maps.example", now)
	if e.Host != "maps.example" {
		t.Fatalf("%+v", e)
	}
	// IP als erstes Feld wird nie zum Host; kaputte Anfrage ohne Methode
	e = parse5xx([]byte(`192.0.2.1 x y z [08/Nov/2026:10:00:00 +0000] "\x16\x03" 500 0`), 500, "", now)
	if e.Host != "" || e.Method != "" || e.Path != "" {
		t.Fatalf("%+v", e)
	}
	e = parse5xx([]byte(`10.0.0.1:443 192.0.2.1 - - [08/Nov/2026:10:00:00 +0000] "GET /x HTTP/1.1" 500 0`), 500, "", now)
	if e.Host != "" {
		t.Fatalf("IP als Host: %+v", e)
	}
}

func TestErrorLogs(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/nginx/nginx.conf", "error_log /var/log/nginx/error.log warn;\nhttp {\n include /etc/nginx/sites-enabled/*;\n}\n")
	write(t, root+"/etc/nginx/sites-enabled/shop", "server {\n server_name shop.example;\n error_log /var/log/nginx/shop.error.log;\n error_log syslog:server=unix:/dev/log;\n}\n")
	write(t, root+"/etc/nginx/sites-available/inaktiv", "server { error_log /var/log/nginx/inaktiv.error.log; }\n")
	write(t, root+"/etc/apache2/envvars", "export APACHE_LOG_DIR=/var/log/apache2$SUFFIX\n")
	write(t, root+"/etc/apache2/apache2.conf", "ErrorLog ${APACHE_LOG_DIR}/error.log\nErrorLog \"|/usr/bin/rotatelogs x\"\n")
	write(t, root+"/etc/php/8.4/fpm/php-fpm.conf", "[global]\nerror_log = /var/log/php8.4-fpm.log\n")
	logs := map[string]string{
		"nginx":   root + "/var/log/nginx/error.log",
		"shop":    root + "/var/log/nginx/shop.error.log",
		"apache2": root + "/var/log/apache2/error.log",
		"php-fpm": root + "/var/log/php8.4-fpm.log",
	}
	for _, p := range logs {
		write(t, p, "2026/11/08 08:00:00 [error] 1#1: alt\n")
	}
	write(t, root+"/var/log/nginx/inaktiv.error.log", "")
	files := errorLogFiles(root, scanWebConf(root))
	var got []string
	for _, f := range files {
		got = append(got, strings.TrimPrefix(f.path, root)+"="+f.source)
	}
	if strings.Join(got, " ") != "/var/log/nginx/error.log=nginx /var/log/nginx/shop.error.log=nginx /var/log/apache2/error.log=apache2 /var/log/php8.4-fpm.log=php-fpm" {
		t.Fatalf("Fehlerprotokolle: %v", got)
	}
	now := time.Date(2026, 11, 8, 9, 0, 0, 0, time.UTC)
	c := &Collector{Root: root, errFiles: files}
	c.readErrorLogs(now) // nur Positionen merken
	if len(c.errs.entries) != 0 {
		t.Fatalf("Altes gelesen: %+v", c.errs.entries)
	}
	appendTo := func(p string, lines ...string) {
		fh, err := os.OpenFile(p, os.O_APPEND|os.O_WRONLY, 0)
		if err != nil {
			t.Fatal(err)
		}
		for _, l := range lines {
			fmt.Fprintln(fh, l)
		}
		_ = fh.Close()
	}
	local := func(layout, v string) time.Time {
		tm, _ := time.ParseInLocation(layout, v, time.Local)
		return tm.UTC()
	}
	appendTo(logs["nginx"],
		`2026/11/08 09:30:00 [warn] 12#12: *1 an upstream response is buffered`,
		`2026/11/08 09:31:00 [error] 12#12: *7 connect() failed (111: Connection refused) while connecting to upstream, client: 203.0.113.5, server: shop.example, request: "GET /api/orders?token=abc123&page=2 HTTP/2.0", upstream: "http://127.0.0.1:9000/api/orders?token=abc123", host: "shop.example", referrer: "https://evil.example/?q=1"`,
		`2026/11/08 09:32:00 [crit] 12#12: *8 SSL_do_handshake() failed, client: 2001:db8:85a3::8a2e:370:7334, server: 0.0.0.0:443`)
	appendTo(logs["apache2"],
		`[Sun Nov 08 09:33:00.123456 2026] [proxy_fcgi:error] [pid 4711:tid 4712] [client 198.51.100.23:51234] AH01071: Got error 'PHP message: PDOException: SQLSTATE[HY000] [1045] Access denied (password=Sup3rGeheim) connecting mysql://shop:Sup3rGeheim@db.internal:3306/shop', referer: https://shop.example/checkout?id=5`,
		`[Sun Nov 08 09:34:00.000001 2026] [ssl:warn] [pid 1] AH01909: server certificate does not include an ID`,
		`[Sun Nov 08 09:35:00 2026] [core:error] [pid 2] AH00037: Symbolic link not allowed: Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.e30.abc, Cookie: sid=abc; theme=dark, api_key=XYZ12345, from 203.0.113.77`)
	appendTo(logs["php-fpm"],
		`[08-Nov-2026 09:36:00] NOTICE: fpm is running, pid 100`,
		`[08-Nov-2026 09:37:00.123] ERROR: unable to bind listening socket for address '/run/php/php8.4-fpm.sock': Address already in use (98)`,
		`PHP Stack trace: folgende Zeile ohne Kopf`)
	appendTo(logs["shop"], `2026/11/08 09:38:00 [emerg] 1#1: `+strings.Repeat("x", 500))
	c.readErrorLogs(now)
	e := c.errs.entries
	if len(e) != 6 {
		t.Fatalf("%d Einträge: %+v", len(e), e)
	}
	byMin := map[int]api.ErrorLogEntry{}
	for _, x := range e {
		byMin[x.At.In(time.Local).Minute()] = x
	}
	n := byMin[31]
	if n.Source != "nginx" || n.Level != "error" || !n.At.Equal(local("2006/01/02 15:04:05", "2026/11/08 09:31:00")) ||
		n.Message != `connect() failed (111: Connection refused) while connecting to upstream, server: shop.example, request: "GET /api/orders HTTP/2.0", upstream: "http://127.0.0.1:9000/api/orders"` {
		t.Fatalf("nginx: %+v", n)
	}
	if m := byMin[32].Message; m != "SSL_do_handshake() failed, server: 0.0.0.0:443" || byMin[32].Level != "crit" {
		t.Fatalf("nginx IPv6-Client: %q", m)
	}
	a := byMin[33]
	if a.Source != "apache2" || a.Level != "error" ||
		a.Message != `AH01071: Got error 'PHP message: PDOException: SQLSTATE[HY000] [1045] Access denied (password=***) connecting mysql://db.internal:3306/shop'` {
		t.Fatalf("apache: %+v", a)
	}
	if m := byMin[35].Message; m != `AH00037: Symbolic link not allowed: Authorization: *** Cookie: *** api_key=*** from •.•.•.•` &&
		m != `AH00037: Symbolic link not allowed: Authorization: ***, Cookie: ***, api_key=***, from •.•.•.•` {
		t.Fatalf("Zugangsdaten: %q", m)
	}
	if p := byMin[37]; p.Source != "php-fpm" || p.Level != "error" || !strings.HasPrefix(p.Message, "unable to bind listening socket") {
		t.Fatalf("php-fpm: %+v", p)
	}
	if long := byMin[38]; long.Level != "emerg" || len([]rune(long.Message)) != 300 {
		t.Fatalf("Kürzung: %d", len(long.Message))
	}
	js, _ := json.Marshal(e)
	for _, bad := range []string{"203.0.113", "198.51.100", "2001:db8", "abc123", "Sup3rGeheim", "evil.example", "eyJhbGci", "sid=abc", "XYZ12345", "checkout", "page=2"} {
		if strings.Contains(string(js), bad) {
			t.Errorf("%q gemeldet: %s", bad, js)
		}
	}
	// nur Neues: erneutes Lesen ohne neue Zeilen ändert nichts, neue Zeile kommt dazu
	c.readErrorLogs(now)
	if len(c.errs.entries) != 6 {
		t.Fatal("doppelt gelesen")
	}
	appendTo(logs["nginx"], `2026/11/08 09:40:00 [error] 1#1: neu`)
	c.readErrorLogs(now)
	if len(c.errs.entries) != 7 || c.errs.entries[6].Message != "neu" {
		t.Fatalf("%+v", c.errs.entries)
	}
	// älter als 24 h fällt heraus
	c.readErrorLogs(now.Add(48 * time.Hour))
	if len(c.errs.entries) != 0 {
		t.Fatal("altes behalten")
	}
}

func TestDetailsSizeLimit(t *testing.T) {
	d := &api.OpsDetails{TLS: []api.TLSCertDetail{}, FailedUnits: []api.FailedUnit{}, ErrorLog: []api.ErrorLogEntry{}}
	for i := 0; i < 2000; i++ {
		d.Updates = append(d.Updates, api.UpdateDetail{Package: fmt.Sprintf("paket-mit-langem-namen-%04d", i), Installed: strings.Repeat("1", 60),
			Candidate: strings.Repeat("2", 60), Origin: "trixie"})
	}
	for i := 0; i < 100; i++ {
		d.ErrorLog = append(d.ErrorLog, api.ErrorLogEntry{Source: "nginx", Level: "error", Message: strings.Repeat("m", 300)})
	}
	b := fitDetails(d, maxDetailsBytes)
	if len(b) > maxDetailsBytes || !d.Truncated || len(d.Updates) == 0 || len(d.Updates) == 2000 {
		t.Fatalf("%d Bytes, gekürzt %v, %d Updates", len(b), d.Truncated, len(d.Updates))
	}
	var back api.OpsDetails
	if err := json.Unmarshal(b, &back); err != nil || !back.Truncated {
		t.Fatal(err)
	}
	small := &api.OpsDetails{}
	if fitDetails(small, maxDetailsBytes); small.Truncated {
		t.Fatal("kleine Meldung gekürzt")
	}
}

func TestReportDetailsCadence(t *testing.T) {
	if !supported {
		t.Skip("nur Linux")
	}
	now := time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC)
	c := &Collector{now: func() time.Time { return now }}
	v := true
	c.reboot = &v
	c.updateItems = []api.UpdateDetail{{Package: "openssl", Installed: "1", Candidate: "2", Security: true, Origin: "trixie-security"}}
	c.buildDetails(now)
	r, key := c.Report()
	if r == nil || r.Details == nil || len(r.Details.Updates) != 1 || r.Details.HTTP5xx != nil || r.Details.TLS == nil || r.Details.ErrorLog == nil {
		t.Fatalf("%+v", r)
	}
	b, _ := json.Marshal(r.Details)
	if !strings.Contains(string(b), `"http5xx":null`) || !strings.Contains(string(b), `"tls":[]`) || !strings.Contains(string(b), `"truncated":false`) {
		t.Fatal(string(b))
	}
	// unbestätigt: erneut mit Details
	if r2, _ := c.Report(); r2 == nil || r2.Details == nil {
		t.Fatal("unbestätigte Details nicht wiederholt")
	}
	c.Sent(key)
	if r, _ := c.Report(); r != nil {
		t.Fatal("unverändert erneut gemeldet")
	}
	// nach 5 min: ops erneut, Details nicht (unverändert)
	now = now.Add(opsResend)
	r, key = c.Report()
	if r == nil || r.Details != nil {
		t.Fatalf("%+v", r)
	}
	c.Sent(key)
	// Änderung: Details mit der nächsten Meldung (frühestens 5 min nach der letzten)
	c.updateItems = nil
	c.buildDetails(now)
	if r, _ := c.Report(); r == nil || r.Details == nil || len(r.Details.Updates) != 0 {
		t.Fatalf("Änderung nicht gemeldet: %+v", r)
	}
	r, key = c.Report()
	c.Sent(key)
	now = now.Add(time.Minute)
	c.updateItems = []api.UpdateDetail{{Package: "a", Installed: "1", Candidate: "2"}}
	c.buildDetails(now)
	if r, _ := c.Report(); r != nil && r.Details != nil {
		t.Fatal("Details öfter als alle 5 Minuten")
	}
	now = now.Add(detailsMinGap)
	if r, _ := c.Report(); r == nil || r.Details == nil {
		t.Fatal("geänderte Details nach 5 Minuten nicht gemeldet")
	}
	r, key = c.Report()
	c.Sent(key)
	// unverändert: nach 30 min erneut
	now = now.Add(detailsResend - time.Second)
	if r, k := c.Report(); r != nil {
		if r.Details != nil {
			t.Fatal("zu früh wiederholt")
		}
		c.Sent(k)
	}
	now = now.Add(time.Second)
	if r, _ := c.Report(); r == nil || r.Details == nil {
		t.Fatal("nach 30 Minuten nicht wiederholt")
	}
}

// Plesk mit Apache allein: die liegengebliebene nginx-Konfiguration verweist auf ein ersetztes Zertifikat
func TestWebConfSkipsStoppedServer(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/nginx/nginx.conf", "http { include /etc/nginx/plesk.conf.d/*.conf; }\n")
	write(t, root+"/etc/nginx/plesk.conf.d/server.conf", "server { ssl_certificate /opt/psa/var/certificates/scfOld; error_log /var/log/nginx/err.log; }\n")
	write(t, root+"/etc/apache2/apache2.conf", "SSLCertificateFile /opt/psa/var/certificates/scfNew\n")
	write(t, root+"/proc/1/comm", "systemd\n")
	write(t, root+"/proc/812/comm", "apache2\n")
	write(t, root+"/proc/self/comm", "nginx\n") // kein PID-Verzeichnis: zählt nicht

	w := scanWebConf(root)
	if w.usedBy[root+"/opt/psa/var/certificates/scfOld"] != nil {
		t.Fatalf("nginx läuft nicht, sein Zertifikat zählt trotzdem: %v", w.certs)
	}
	if w.usedBy[root+"/opt/psa/var/certificates/scfNew"] == nil {
		t.Fatalf("Apache-Zertifikat fehlt: %v", w.certs)
	}
	for _, l := range w.errorLogs {
		if l.source == "nginx" {
			t.Fatalf("Fehlerprotokoll des gestoppten nginx: %v", l)
		}
	}

	write(t, root+"/proc/900/comm", "nginx\n")
	if w := scanWebConf(root); w.usedBy[root+"/opt/psa/var/certificates/scfOld"] == nil {
		t.Fatalf("laufender nginx wird ignoriert: %v", w.certs)
	}
}

// Journal der fehlgeschlagenen Units: letzte Zeilen, bereinigt, je Fehlerzeitpunkt zwischengespeichert.
func TestFailedUnitLog(t *testing.T) {
	since := "1793000000"
	journal := "2026-10-15T12:00:00+0000 web1 backup.sh[123]: Verbindung zu 203.0.113.7 fehlgeschlagen\n" +
		"2026-10-15T12:00:01+0000 web1 backup.sh[123]: login password=geheim123 abgelehnt\n" +
		"2026-10-15T12:00:01+0000 web1 systemd[1]: backup.service: Main process exited, code=exited, status=1/FAILURE\n"
	f := &fakeExec{have: map[string]bool{"systemctl": true, "journalctl": true}}
	f.handler = func(argv []string, out io.Writer) error {
		switch argv[0] {
		case "systemctl":
			_, _ = io.WriteString(out, "Id=backup.service\nResult=exit-code\nExecMainStatus=1\nStateChangeTimestamp=@"+since+"\n")
		case "journalctl":
			_, _ = io.WriteString(out, journal)
		}
		return nil
	}
	c := &Collector{Exec: f, now: func() time.Time { return time.Unix(1793000200, 0) }}
	ctx := context.Background()
	got := c.failedUnitDetails(ctx, []string{"backup.service"})
	if len(got) != 1 || len(got[0].Log) != 3 {
		t.Fatalf("%+v", got)
	}
	log := strings.Join(got[0].Log, "\n")
	if strings.Contains(log, "203.0.113.7") || strings.Contains(log, "geheim123") || !strings.Contains(log, "status=1/FAILURE") {
		t.Fatal(log)
	}
	journalCalls := func() (n int, last string) {
		for _, call := range f.calls {
			if call[0] == "journalctl" {
				n++
				last = strings.Join(call, " ")
			}
		}
		return n, last
	}
	if n, last := journalCalls(); n != 1 || last != "journalctl --no-pager -q -o short-iso -n 15 -u backup.service" {
		t.Fatal(n, last)
	}
	// gleicher Fehlerzeitpunkt: zwischengespeichert
	c.failedUnitDetails(ctx, []string{"backup.service"})
	if n, _ := journalCalls(); n != 1 {
		t.Fatal("journalctl erneut gefragt")
	}
	// erneut fehlgeschlagen (neuer Zeitpunkt): neu lesen
	since = "1793000500"
	c.failedUnitDetails(ctx, []string{"backup.service"})
	if n, _ := journalCalls(); n != 2 {
		t.Fatal("neuer Fehler nicht gelesen")
	}
	// nicht mehr fehlgeschlagen: aus dem Zwischenspeicher
	c.failedUnitDetails(ctx, nil)
	c.failedUnitDetails(ctx, []string{"other.service"})
	if _, ok := c.unitLogs["backup.service"]; ok {
		t.Fatal("Zwischenspeicher nicht bereinigt")
	}
}

// Ändern sich die fehlgeschlagenen Units, gehen die Details sofort mit (ohne Mindestabstand).
func TestDetailsDueOnFailedChange(t *testing.T) {
	now := time.Unix(1793000000, 0)
	c := &Collector{now: func() time.Time { return now }}
	c.details, c.detailsKey = &api.OpsDetails{}, "a"
	c.detSentKey, c.detSentAt = "b", now.Add(-time.Minute)
	if c.detailsDue(now) {
		t.Fatal("geänderte Details vor detailsMinGap gesendet")
	}
	c.detFailed, c.detSentFailed = "neu", "alt"
	if !c.detailsDue(now) {
		t.Fatal("geänderte fehlgeschlagene Units nicht sofort gesendet")
	}
	// Bestätigung übernimmt Prüfsumme und Units
	c.Sent("ops" + partSep + "details:a/neu")
	if c.detSentKey != "a" || c.detSentFailed != "neu" || c.detailsDue(now) {
		t.Fatalf("%q %q", c.detSentKey, c.detSentFailed)
	}
}
