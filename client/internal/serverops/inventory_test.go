package serverops

import (
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

const dpkgStatus = `Package: apache2-bin
Status: install ok installed
Priority: optional
Architecture: amd64
Version: 2.4.62-1~deb12u2
Description: Apache HTTP Server (modules and other binary files)
 Apache HTTP Server is a powerful, efficient, and extensible
 web server.

Package: php8.2-common
Status: install ok installed
Architecture: amd64
Version: 8.2.26-1~deb12u1

Package: php8.2-cli
Status: install ok installed
Architecture: amd64
Version: 8.2.26-1~deb12u1

Package: php8.2-fpm
Status: install ok installed
Architecture: amd64
Version: 8.2.26-1~deb12u1

Package: php7.4-common
Status: deinstall ok config-files
Architecture: amd64
Version: 7.4.33-1

Package: libc6
Status: install ok installed
Architecture: amd64
Version: 2.36-9+deb12u9

Package: libc6
Status: install ok installed
Architecture: i386
Version: 2.36-9+deb12u9

Package: plesk-php83
Status: install ok installed
Architecture: amd64
Version: 8.3.14-debian12.0.build1801241121.19

Package: mariadb-server
Status: hold ok installed
Architecture: amd64
Version: 1:10.11.9-0+deb12u1

Package: docker-ce
Status: install ok installed
Architecture: amd64
Version: 5:27.3.1-1~debian.12~bookworm

Package: containerd.io
Status: install ok installed
Architecture: amd64
Version: 1.7.22-1

Package: nodejs
Status: install ok installed
Architecture: amd64
Version: 20.18.0-1nodesource1

Package: python3
Status: install ok installed
Architecture: amd64
Version: 3.11.2-1+b1

Package: openjdk-17-jre-headless
Status: install ok installed
Architecture: amd64
Version: 17.0.13+11-2~deb12u1

Package: Bad Name
Status: install ok installed
Version: 1.0

Package: zsh
Status: install ok installed
Architecture: amd64
Version: 5.9-4+b5; rm -rf /
`

func TestParseDpkgStatus(t *testing.T) {
	list := parseDpkgStatus(strings.NewReader(dpkgStatus))
	names := []string{}
	for _, p := range list {
		names = append(names, p.name+"="+p.version)
	}
	got := strings.Join(names, " ")
	want := "apache2-bin=2.4.62-1~deb12u2 containerd.io=1.7.22-1 docker-ce=5:27.3.1-1~debian.12~bookworm libc6=2.36-9+deb12u9 libc6:i386=2.36-9+deb12u9 " +
		"mariadb-server=1:10.11.9-0+deb12u1 nodejs=20.18.0-1nodesource1 openjdk-17-jre-headless=17.0.13+11-2~deb12u1 php8.2-cli=8.2.26-1~deb12u1 " +
		"php8.2-common=8.2.26-1~deb12u1 php8.2-fpm=8.2.26-1~deb12u1 plesk-php83=8.3.14-debian12.0.build1801241121.19 python3=3.11.2-1+b1"
	if got != want {
		t.Fatalf("Pakete:\n%s\nerwartet\n%s", got, want)
	}
}

func inventoryFixture(t *testing.T, root string) {
	t.Helper()
	write(t, root+"/var/lib/dpkg/status", dpkgStatus)
	write(t, root+"/etc/os-release", "PRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"12\"\nVERSION_CODENAME=bookworm\nID=debian\nHOME_URL=\"https://www.debian.org/\"\nSECRET=$(id)\n")
	write(t, root+"/proc/sys/kernel/osrelease", "6.1.0-27-amd64\n")
	write(t, root+"/usr/local/psa/version", "18.0.65 Debian 12.0 1800241031.10\n")
	write(t, root+"/run/reboot-required", "")
	write(t, root+"/run/reboot-required.pkgs", "linux-image-6.1.0-28-amd64\nlibc6\nlibc6\n$(id)\n")
	// Apache: aktivierte Module (Links in mods-enabled)
	if err := os.MkdirAll(root+"/etc/apache2/mods-enabled", 0o755); err != nil {
		t.Fatal(err)
	}
	for _, m := range []string{"rewrite", "ssl", "proxy_fcgi", "mpm_event"} {
		write(t, root+"/etc/apache2/mods-available/"+m+".load", "LoadModule "+m+"_module /usr/lib/apache2/modules/mod_"+m+".so\n")
		if err := os.Symlink("../mods-available/"+m+".load", root+"/etc/apache2/mods-enabled/"+m+".load"); err != nil {
			t.Fatal(err)
		}
	}
	write(t, root+"/etc/apache2/mods-available/status.load", "LoadModule status_module x\n") // nicht aktiviert
	// nginx: Programmdatei mit eingebetteter Version und configure-Argumenten, dazu ein dynamisches Modul
	write(t, root+"/usr/sbin/nginx", "\x7fELF\x00\x00junk\x00nginx/1.22.1\x00more\x00configure arguments: --with-cc-opt='-g -O2' --prefix=/usr/share/nginx "+
		"--with-http_ssl_module --with-http_v2_module --with-stream=dynamic --with-http_geoip_module=dynamic --add-dynamic-module=/build/nginx/debian/modules/http-echo "+
		"--add-module=/tmp/ngx_brotli/ --with-pcre-jit\x00tail")
	write(t, root+"/etc/nginx/modules-enabled/50-mod-http-geoip.conf", "load_module modules/ngx_http_geoip_module.so;\n")
	write(t, root+"/etc/nginx/modules-enabled/70-mod-stream.conf", "# kommentiert\nload_module \"modules/ngx_stream_module.so\";\n")
	// PHP Debian: CLI und FPM mit verschiedenen Erweiterungen; 7.4 nur noch Konfiguration
	write(t, root+"/etc/php/8.2/mods-available/mysqli.ini", "; priority=20\nextension=mysqli.so\n")
	write(t, root+"/etc/php/8.2/mods-available/opcache.ini", "zend_extension=opcache.so\nopcache.enable=1\n")
	write(t, root+"/etc/php/8.2/mods-available/redis.ini", "extension = \"redis\"\n")
	write(t, root+"/etc/php/8.2/mods-available/xdebug.ini", ";zend_extension=xdebug.so\n")
	write(t, root+"/etc/php/8.2/cli/php.ini", "[PHP]\n;extension=bz2\nmemory_limit = -1\n")
	write(t, root+"/etc/php/8.2/fpm/php.ini", "[PHP]\nextension=/usr/lib/php/20220829/ioncube_loader_lin_8.2.so\n")
	for sapi, mods := range map[string][]string{"cli": {"20-mysqli", "10-opcache", "20-xdebug"}, "fpm": {"20-mysqli", "10-opcache", "20-redis"}} {
		if err := os.MkdirAll(root+"/etc/php/8.2/"+sapi+"/conf.d", 0o755); err != nil {
			t.Fatal(err)
		}
		for _, m := range mods {
			// wie phpenmod: Link auf mods-available (hier relativ, damit er unter Root bleibt)
			if err := os.Symlink("../../mods-available/"+m[3:]+".ini", root+"/etc/php/8.2/"+sapi+"/conf.d/"+m+".ini"); err != nil {
				t.Fatal(err)
			}
		}
	}
	write(t, root+"/etc/php/7.4/cli/conf.d/20-json.ini", "extension=json.so\n")
	// Plesk-PHP und TuxCare alt-php
	write(t, root+"/opt/plesk/php/8.3/etc/php.ini", "[PHP]\n")
	write(t, root+"/opt/plesk/php/8.3/etc/php.d/imagick.ini", "extension=imagick.so\n")
	write(t, root+"/opt/plesk/php/8.3/etc/php.d/opcache.ini", "zend_extension=opcache.so\n")
	write(t, root+"/opt/alt/php74/etc/php.d/ioncube.ini", "zend_extension=ioncube_loader_lin_7.4.so\n")
	write(t, root+"/opt/alt/php74/etc/php.d/notes.txt", "extension=ignored\n")
	write(t, root+"/opt/plesk/php/8.3/bin/php", "")
	write(t, root+"/opt/alt/php74/usr/bin/php", "")
	// entferntes Plesk-PHP: nur die Konfiguration ist übrig – darf nicht als installiert erscheinen
	write(t, root+"/opt/plesk/php/8.0/etc/php.ini", "[PHP]\n")
	write(t, root+"/opt/plesk/php/8.0/etc/php.d/opcache.ini", "zend_extension=opcache.so\n")
	write(t, root+"/opt/alt/php56/etc/php.d/opcache.ini", "zend_extension=opcache.so\n")
	write(t, root+"/usr/local/go/VERSION", "go1.23.4\ntime 2024-12-02T00:00:00Z\n")
}

func TestCollectInventory(t *testing.T) {
	root := t.TempDir()
	inventoryFixture(t, root)
	now := time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC)
	inv := collectInventory(root, now)
	if inv.OS == nil || *inv.OS != (api.OSRelease{Name: "Debian GNU/Linux 12 (bookworm)", ID: "debian", VersionID: "12", Codename: "bookworm"}) {
		t.Errorf("OS: %+v", inv.OS)
	}
	if inv.Kernel != "6.1.0-27-amd64" || !inv.RebootRequired || strings.Join(inv.RebootPackages, ",") != "libc6,linux-image-6.1.0-28-amd64" {
		t.Errorf("Kernel/Neustart: %q %v %v", inv.Kernel, inv.RebootRequired, inv.RebootPackages)
	}
	if inv.Plesk == nil || *inv.Plesk != "18.0.65 Debian 12.0 1800241031.10" {
		t.Errorf("Plesk: %v", inv.Plesk)
	}
	if len(inv.WebServers) != 2 {
		t.Fatalf("Webserver: %+v", inv.WebServers)
	}
	ap, ng := inv.WebServers[0], inv.WebServers[1]
	mods := func(w api.WebServerInfo) string {
		var s []string
		for _, m := range w.Modules {
			s = append(s, m.Name+"/"+m.Source)
		}
		return strings.Join(s, " ")
	}
	if ap.Name != "apache2" || ap.Version != "2.4.62-1~deb12u2" || ap.Package != "apache2-bin" || mods(ap) != "mpm_event/enabled proxy_fcgi/enabled rewrite/enabled ssl/enabled" {
		t.Errorf("Apache: %+v %s", ap, mods(ap))
	}
	if ng.Name != "nginx" || ng.Version != "1.22.1" || ng.Package != "" ||
		mods(ng) != "http_ssl_module/builtin http_v2_module/builtin stream/dynamic http_geoip_module/dynamic http-echo/dynamic ngx_brotli/builtin ngx_http_geoip_module/dynamic ngx_stream_module/dynamic" {
		t.Errorf("nginx: %+v %s", ng, mods(ng))
	}
	if len(inv.PHP) != 3 {
		t.Fatalf("PHP: %+v", inv.PHP)
	}
	deb := inv.PHP[0]
	if deb.Version != "8.2" || deb.Flavor != "debian" || deb.Package != "php8.2-common" || deb.PackageVersion != "8.2.26-1~deb12u1" || len(deb.SAPIs) != 2 {
		t.Fatalf("Debian-PHP: %+v", deb)
	}
	if s := deb.SAPIs[0]; s.Name != "cli" || strings.Join(s.Extensions, ",") != "mysqli,opcache" {
		t.Errorf("CLI: %+v", s)
	}
	if s := deb.SAPIs[1]; s.Name != "fpm" || strings.Join(s.Extensions, ",") != "ioncube_loader_lin_8.2,mysqli,opcache,redis" {
		t.Errorf("FPM: %+v", s)
	}
	if p := inv.PHP[1]; p.Flavor != "plesk" || p.Version != "8.3" || p.Package != "plesk-php83" || strings.Join(p.SAPIs[0].Extensions, ",") != "imagick,opcache" {
		t.Errorf("Plesk-PHP: %+v", p)
	}
	if p := inv.PHP[2]; p.Flavor != "alt" || p.Version != "7.4" || p.Path != "/opt/alt/php74" || strings.Join(p.SAPIs[0].Extensions, ",") != "ioncube_loader_lin_7.4" {
		t.Errorf("alt-php: %+v", p)
	}
	if inv.Containers == nil || inv.Containers.Docker != "5:27.3.1-1~debian.12~bookworm" || inv.Containers.Containerd != "1.7.22-1" || inv.Containers.Podman != "" {
		t.Errorf("Container: %+v", inv.Containers)
	}
	var rts []string
	for _, r := range inv.Runtimes {
		rts = append(rts, r.Name+"="+r.Version)
	}
	if strings.Join(rts, " ") != "node=20.18.0-1nodesource1 python3=3.11.2-1+b1 java=17.0.13+11-2~deb12u1 go=1.23.4" {
		t.Errorf("Laufzeiten: %v", rts)
	}
	var keys []string
	for _, k := range inv.KeyPackages {
		keys = append(keys, k.Name)
	}
	if strings.Join(keys, " ") != "apache2-bin containerd.io docker-ce mariadb-server nodejs openjdk-17-jre-headless php8.2-cli php8.2-common php8.2-fpm plesk-php83 python3" {
		t.Errorf("wichtige Pakete: %v", keys)
	}
	if inv.PackagesTotal != 13 || len(inv.Packages) != 13 || inv.Truncated {
		t.Errorf("Pakete: %d/%d", len(inv.Packages), inv.PackagesTotal)
	}
	b, _ := json.Marshal(inv)
	for _, bad := range []string{"$(id)", "HOME_URL", "memory_limit", "opcache.enable", "rm -rf", "xdebug", "json"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
	// Prüfsumme ohne Zeitpunkt
	k := inventoryKey(inv)
	inv.CollectedAt = now.Add(time.Hour)
	if inventoryKey(inv) != k {
		t.Error("Prüfsumme hängt vom Zeitpunkt ab")
	}
}

func TestInventoryWithoutDpkgAndFit(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/php/8.4/cli/conf.d/20-curl.ini", "extension=curl\n")
	inv := collectInventory(root, time.Now())
	// ohne dpkg-Daten zählt das Verzeichnis
	if len(inv.PHP) != 1 || inv.PHP[0].Version != "8.4" || inv.PHP[0].SAPIs[0].Extensions[0] != "curl" || inv.Containers != nil || len(inv.WebServers) != 0 {
		t.Fatalf("%+v", inv)
	}
	for i := range 8000 {
		inv.Packages = append(inv.Packages, api.PackageVersion{Name: fmt.Sprintf("paket-mit-langem-namen-%d", i), Version: "1.2.3-4+deb12u5~bpo12+1"})
	}
	fitInventory(inv, maxInventoryBytes)
	if b, _ := json.Marshal(inv); len(b) > maxInventoryBytes || !inv.Truncated || len(inv.Packages) == 0 {
		t.Fatalf("%d Bytes, %d Pakete", len(b), len(inv.Packages))
	}
}

func TestNginxConfigureModules(t *testing.T) {
	got := nginxConfigureModules("--with-http_ssl_module --with-file-aio --with-threads --add-module=../a/$(id) --with-mail=dynamic --with-mail_ssl_module")
	var s []string
	for _, m := range got {
		s = append(s, m.Name)
	}
	if strings.Join(s, " ") != "http_ssl_module mail mail_ssl_module" {
		t.Fatal(s)
	}
	if v, mods := nginxBinaryInfo(t.TempDir() + "/fehlt"); v != "" || mods != nil {
		t.Fatal("fehlende Datei")
	}
}

func TestDbSoftwareParsing(t *testing.T) {
	// nur lesende Abfragen (der Test „nur lesen“ in databases prüft dieselben Texte)
	for _, q := range databases.SoftwareStatements() {
		if !strings.HasPrefix(q, "SELECT ") {
			t.Errorf("Abfrage %q", q)
		}
	}
}
