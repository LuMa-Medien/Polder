package serverops

import (
	"bufio"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Software-Bestand („ops.software“, API „Dashboard: Software, Dienste und HTTP-Statistik“): beim Start und alle
// 6 Stunden, nur aus Dateien und per SELECT aus den Datenbanken:
//   - Pakete aus /var/lib/dpkg/status (Name, Version), daraus die wichtigen und die Versionen der Webserver,
//     Datenbanken, Container- und weiteren Laufzeitumgebungen;
//   - Apache: Module aus mods-enabled/*.load; nginx: Version und einkompilierte Module aus der Programmdatei
//     (die Zeichenkette „configure arguments:“, die auch „nginx -V“ ausgibt – ohne nginx auszuführen), dynamische
//     aus modules-enabled/*.conf (load_module);
//   - PHP (Debian /etc/php/<Version>/<SAPI>, Plesk /opt/plesk/php/<Version>, TuxCare/CloudLinux /opt/alt/phpNN):
//     Erweiterungen aus den extension=/zend_extension=-Zeilen von php.ini und conf.d/php.d/*.ini. Bewusst ohne
//     „php -m“: das startete den Interpreter samt aller Erweiterungen (deren Initialisierung z. B. Agenten wie
//     New Relic einen Hintergrunddienst starten lässt oder Dateien anlegt) – das Lesen der Konfiguration ist
//     billiger und ohne Nebenwirkungen. Fest einkompilierte Erweiterungen (Core, date, pcre …) fehlen deshalb;
//   - Datenbanken: Version der Anmeldung, aktive Plugins bzw. Erweiterungen je Datenbank (databases, nur SELECT);
//   - Kernel, /etc/os-release (nur Name/ID/Version/Codename), Plesk-Version (/usr/local/psa/version),
//     „Neustart erforderlich“ mit /run/reboot-required.pkgs;
//   - weitere wichtige Software nach Kategorien mit Erweiterungen (apps.go).
//
// Gemeldet werden nur Namen und Versionen, keine Konfigurationsinhalte. Höchstens 384 KB (die vollständige
// Paketliste wird zuerst gekürzt); gemeldet bei Änderung, unverändert alle 24 Stunden.
const (
	inventoryEvery     = 6 * time.Hour
	inventoryResend    = 24 * time.Hour
	maxInventoryBytes  = 384 << 10
	maxPackages        = 5000
	maxModules         = 300
	maxExtensions      = 200
	maxPHPInstalls     = 40
	maxDpkgStatusBytes = 64 << 20
	maxNginxBinary     = 32 << 20
)

var (
	phpVersionDirRe = regexp.MustCompile(`^\d\.\d{1,2}$`)
	altPHPDirRe     = regexp.MustCompile(`^php(\d)(\d{1,2})$`)
	phpExtLineRe    = regexp.MustCompile(`^\s*(?:zend_)?extension\s*=\s*["']?([^"'\s;]+)`)
	extNameRe       = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.+-]{0,63}$`)
	moduleNameRe    = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}$`)
	nginxVersionRe  = regexp.MustCompile(`nginx/(\d+\.\d+\.\d+)`)
	loadModuleRe    = regexp.MustCompile(`(?m)^\s*load_module\s+["']?([^"'\s;]+)`)
	pleskVersionRe  = regexp.MustCompile(`^\d+\.\d+(\.\d+)*`)
	osFieldRe       = regexp.MustCompile(`^[A-Za-z0-9 ._()/+,:-]{1,100}$`)
)

// keyPackagePatterns: wichtige Pakete (Webserver, PHP, Datenbanken, Mail, Sicherheit, Laufzeitumgebungen, Plesk).
var keyPackagePatterns = regexp.MustCompile(`^(` + strings.Join([]string{
	`apache2`, `apache2-bin`, `nginx`, `nginx-(core|full|light|extras)`, `sw-nginx`, `sw-engine`, `sw-cp-server`, `psa`, `plesk-core`,
	`php\d\.\d+(-cli|-fpm|-common)?`, `libapache2-mod-php\d\.\d+`, `plesk-php\d+`, `alt-php\d+`,
	`mariadb-server`, `mariadb-server-core`, `mysql-server`, `mysql-server-core-[\d.]+`, `percona-server-server`, `postgresql-\d+`, `redis-server`,
	`memcached`, `docker-ce`, `docker\.io`, `containerd(\.io)?`, `podman`, `openssl`, `openssh-server`, `linux-image-[\w.+-]+`,
	`certbot`, `fail2ban`, `nftables`, `iptables`, `ufw`, `postfix`, `exim4-daemon-\w+`, `dovecot-core`, `bind9`, `haproxy`, `varnish`,
	`nodejs`, `python3`, `openjdk-\d+-jre(-headless)?`, `default-jre(-headless)?`, `golang-go`, `golang-\d\.\d+-go`, `ruby`, `perl`,
	`restic`, `rsync`, `sudo`, `systemd`, `polder-agent`,
}, "|") + `)$`)

// dpkgPackage: ein installiertes Paket aus /var/lib/dpkg/status.
type dpkgPackage struct {
	name, arch, version string
}

// parseDpkgStatus liest die installierten Pakete (Status „… installed“) aus /var/lib/dpkg/status; Mehrfach-
// Architekturen (libc6:amd64 und libc6:i386) erscheinen für die zweite Architektur als „name:arch“.
func parseDpkgStatus(r io.Reader) []dpkgPackage {
	var out []dpkgPackage
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	var cur dpkgPackage
	installed := false
	seen := map[string]bool{}
	flush := func() {
		if installed && debPackageRe.MatchString(cur.name) && debVersionRe.MatchString(cur.version) {
			name := cur.name
			if seen[name] && debPackageRe.MatchString(cur.arch) {
				name += ":" + cur.arch
			}
			if !seen[name] {
				seen[name] = true
				out = append(out, dpkgPackage{name: name, arch: cur.arch, version: cur.version})
			}
		}
		cur, installed = dpkgPackage{}, false
	}
	for sc.Scan() {
		line := sc.Text()
		if line == "" {
			flush()
			continue
		}
		if line[0] == ' ' || line[0] == '\t' {
			continue // Fortsetzungszeile (Beschreibung, Conffiles)
		}
		k, v, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		v = strings.TrimSpace(v)
		switch k {
		case "Package":
			cur.name = v
		case "Version":
			cur.version = v
		case "Architecture":
			cur.arch = v
		case "Status":
			f := strings.Fields(v)
			installed = len(f) == 3 && f[2] == "installed"
		}
	}
	flush()
	sort.SliceStable(out, func(i, j int) bool { return out[i].name < out[j].name })
	return out
}

// pkgIndex: Name → Version der installierten Pakete.
type pkgIndex map[string]string

func (p pkgIndex) first(names ...string) (name, version string) {
	for _, n := range names {
		if v, ok := p[n]; ok {
			return n, v
		}
	}
	return "", ""
}

// readOSRelease: nur PRETTY_NAME, ID, VERSION_ID und VERSION_CODENAME.
func readOSRelease(root string) *api.OSRelease {
	text := readSmall(root+"/etc/os-release", 64<<10)
	if text == "" {
		text = readSmall(root+"/usr/lib/os-release", 64<<10)
	}
	if text == "" {
		return nil
	}
	o := &api.OSRelease{}
	for _, line := range strings.Split(text, "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok {
			continue
		}
		v = strings.Trim(v, `"'`)
		if !osFieldRe.MatchString(v) {
			continue
		}
		switch k {
		case "PRETTY_NAME":
			o.Name = v
		case "ID":
			o.ID = v
		case "VERSION_ID":
			o.VersionID = v
		case "VERSION_CODENAME":
			o.Codename = v
		}
	}
	if *o == (api.OSRelease{}) {
		return nil
	}
	return o
}

// apacheModules: aktivierte Module (mods-enabled/*.load, Name ohne Endung).
func apacheModules(root string) []api.WebModule {
	files, _ := filepath.Glob(root + "/etc/apache2/mods-enabled/*.load")
	out := []api.WebModule{}
	for _, f := range files {
		name := strings.TrimSuffix(filepath.Base(f), ".load")
		if moduleNameRe.MatchString(name) && len(out) < maxModules {
			out = append(out, api.WebModule{Name: name, Source: "enabled"})
		}
	}
	return out
}

// nginxBinaryInfo liest Version und einkompilierte Module aus der Programmdatei (ohne sie auszuführen).
func nginxBinaryInfo(path string) (version string, modules []api.WebModule) {
	f, err := openFile(path)
	if err != nil {
		return "", nil
	}
	defer f.Close()
	if fi, err := f.Stat(); err != nil || !fi.Mode().IsRegular() {
		return "", nil
	}
	b, err := io.ReadAll(io.LimitReader(f, maxNginxBinary))
	if err != nil {
		return "", nil
	}
	if m := nginxVersionRe.FindSubmatch(b); m != nil {
		version = string(m[1])
	}
	i := bytes.Index(b, []byte("configure arguments:"))
	if i < 0 {
		return version, nil
	}
	args := b[i+len("configure arguments:"):]
	if j := bytes.IndexByte(args, 0); j >= 0 {
		args = args[:j]
	}
	if len(args) > 64<<10 {
		args = args[:64<<10]
	}
	return version, nginxConfigureModules(string(args))
}

// nginxConfigureModules: Module aus den configure-Argumenten (--with-*_module, --add-module=…, --add-dynamic-module=…).
func nginxConfigureModules(args string) []api.WebModule {
	out := []api.WebModule{}
	seen := map[string]bool{}
	add := func(name, src string) {
		if moduleNameRe.MatchString(name) && !seen[name] && len(out) < maxModules {
			seen[name] = true
			out = append(out, api.WebModule{Name: name, Source: src})
		}
	}
	for _, a := range strings.Fields(args) {
		switch {
		case strings.HasPrefix(a, "--with-") && strings.HasSuffix(a, "_module") && !strings.Contains(a, "="):
			add(strings.TrimPrefix(a, "--with-"), "builtin")
		case strings.HasPrefix(a, "--with-") && strings.HasSuffix(a, "=dynamic"):
			add(strings.TrimSuffix(strings.TrimPrefix(a, "--with-"), "=dynamic"), "dynamic")
		case strings.HasPrefix(a, "--add-module="):
			add(filepath.Base(strings.TrimRight(strings.TrimPrefix(a, "--add-module="), "/")), "builtin")
		case strings.HasPrefix(a, "--add-dynamic-module="):
			add(filepath.Base(strings.TrimRight(strings.TrimPrefix(a, "--add-dynamic-module="), "/")), "dynamic")
		}
	}
	return out
}

// nginxDynamicModules: load_module-Zeilen in modules-enabled/*.conf (Name der .so ohne Endung).
func nginxDynamicModules(root string) []api.WebModule {
	files, _ := filepath.Glob(root + "/etc/nginx/modules-enabled/*.conf")
	out := []api.WebModule{}
	for _, f := range files {
		for _, m := range loadModuleRe.FindAllStringSubmatch(readSmall(f, 64<<10), -1) {
			name := strings.TrimSuffix(filepath.Base(m[1]), ".so")
			if moduleNameRe.MatchString(name) && len(out) < maxModules {
				out = append(out, api.WebModule{Name: name, Source: "dynamic"})
			}
		}
	}
	return out
}

// installedWebServers: installierte Webserver (Paket oder Konfigurationsverzeichnis) mit Version, Laufzustand und Modulen.
func installedWebServers(root string, pkgs pkgIndex) []api.WebServerInfo {
	out := []api.WebServerInfo{}
	if pkg, ver := pkgs.first("apache2-bin", "apache2"); pkg != "" || dirExists(root+"/etc/apache2/mods-enabled") {
		out = append(out, api.WebServerInfo{Name: "apache2", Version: ver, Package: pkg, Running: webServerRunning(root, "apache2"), Modules: apacheModules(root)})
	}
	pkg, ver := pkgs.first("nginx", "nginx-core", "nginx-full", "nginx-light", "nginx-extras", "sw-nginx")
	bin := ""
	for _, p := range []string{"/usr/sbin/nginx", "/usr/local/sbin/nginx"} {
		if fi, err := os.Stat(root + p); err == nil && fi.Mode().IsRegular() {
			bin = root + p
			break
		}
	}
	if pkg != "" || bin != "" {
		w := api.WebServerInfo{Name: "nginx", Version: ver, Package: pkg, Running: webServerRunning(root, "nginx"), Modules: []api.WebModule{}}
		if bin != "" {
			v, mods := nginxBinaryInfo(bin)
			if v != "" && w.Version == "" {
				w.Version = v
			}
			w.Modules = append(w.Modules, mods...)
		}
		seen := map[string]bool{}
		for _, m := range w.Modules {
			seen[m.Name] = true
		}
		for _, m := range nginxDynamicModules(root) {
			if !seen[m.Name] && len(w.Modules) < maxModules {
				seen[m.Name] = true
				w.Modules = append(w.Modules, m)
			}
		}
		out = append(out, w)
	}
	return out
}

// phpExtensions liest die Erweiterungen aus php.ini und den Dateien eines conf.d-Verzeichnisses (sortiert, ohne
// Doppelte). Nur reguläre Dateien (Links in conf.d zeigen auf mods-available), je Datei höchstens 256 KB.
func phpExtensions(ini string, confDir string) []string {
	files := []string{ini}
	more, _ := filepath.Glob(confDir + "/*.ini")
	sort.Strings(more)
	files = append(files, more...)
	seen := map[string]bool{}
	out := []string{}
	for _, f := range files {
		fi, err := os.Stat(f)
		if err != nil || !fi.Mode().IsRegular() {
			continue
		}
		for _, line := range strings.Split(readSmall(f, 256<<10), "\n") {
			m := phpExtLineRe.FindStringSubmatch(line)
			if m == nil {
				continue
			}
			name := strings.TrimSuffix(filepath.Base(m[1]), ".so")
			name = strings.TrimPrefix(name, "php_")
			if extNameRe.MatchString(name) && !seen[name] && len(out) < maxExtensions {
				seen[name] = true
				out = append(out, name)
			}
		}
	}
	sort.Strings(out)
	return out
}

// sapiPackages: Debian-Paket je SAPI (für „installiert?“; ohne dpkg-Daten zählt das Verzeichnis).
var sapiPackages = map[string]string{"cli": "php%s-cli", "fpm": "php%s-fpm", "apache2": "libapache2-mod-php%s", "cgi": "php%s-cgi", "phpdbg": "php%s-phpdbg"}

// phpInstalls findet die PHP-Versionen (Debian, Plesk, TuxCare/CloudLinux alt-php) mit ihren Erweiterungen.
func phpInstalls(root string, pkgs pkgIndex) []api.PHPInstall {
	out := []api.PHPInstall{}
	haveDpkg := len(pkgs) > 0
	// Debian: /etc/php/<Version>/<SAPI>/{php.ini,conf.d}
	dirs, _ := filepath.Glob(root + "/etc/php/*")
	sort.Strings(dirs)
	for _, d := range dirs {
		ver := filepath.Base(d)
		if !phpVersionDirRe.MatchString(ver) || len(out) >= maxPHPInstalls {
			continue
		}
		in := api.PHPInstall{Version: ver, Flavor: "debian", Path: "/etc/php/" + ver, SAPIs: []api.PHPSAPI{}}
		in.Package, in.PackageVersion = pkgs.first("php"+ver+"-common", "php"+ver+"-cli", "php"+ver+"-fpm")
		sapis, _ := filepath.Glob(d + "/*/conf.d")
		sort.Strings(sapis)
		for _, s := range sapis {
			name := filepath.Base(filepath.Dir(s))
			if tpl, ok := sapiPackages[name]; ok && haveDpkg {
				if _, installed := pkgs[strings.Replace(tpl, "%s", ver, 1)]; !installed {
					continue // nur Konfiguration übrig (Paket entfernt)
				}
			}
			if !moduleNameRe.MatchString(name) {
				continue
			}
			in.SAPIs = append(in.SAPIs, api.PHPSAPI{Name: name, Extensions: phpExtensions(filepath.Dir(s)+"/php.ini", s)})
		}
		if len(in.SAPIs) > 0 && (!haveDpkg || in.Package != "") {
			out = append(out, in)
		}
	}
	// Plesk: /opt/plesk/php/<Version>/etc/{php.ini,php.d} (gemeinsam für CLI und FPM)
	dirs, _ = filepath.Glob(root + "/opt/plesk/php/*")
	sort.Strings(dirs)
	for _, d := range dirs {
		ver := filepath.Base(d)
		if !phpVersionDirRe.MatchString(ver) || !dirExists(d+"/etc") || !phpBinaryExists(d) || len(out) >= maxPHPInstalls {
			continue // nach dem Entfernen bleibt oft nur etc/ (Konfiguration) übrig
		}
		in := api.PHPInstall{Version: ver, Flavor: "plesk", Path: "/opt/plesk/php/" + ver,
			SAPIs: []api.PHPSAPI{{Name: "cli/fpm", Extensions: phpExtensions(d+"/etc/php.ini", d+"/etc/php.d")}}}
		in.Package, in.PackageVersion = pkgs.first("plesk-php" + strings.ReplaceAll(ver, ".", ""))
		out = append(out, in)
	}
	// TuxCare/CloudLinux: /opt/alt/phpNN/etc/{php.ini,php.d}
	dirs, _ = filepath.Glob(root + "/opt/alt/php*")
	sort.Strings(dirs)
	for _, d := range dirs {
		m := altPHPDirRe.FindStringSubmatch(filepath.Base(d))
		if m == nil || !dirExists(d+"/etc") || !phpBinaryExists(d) || len(out) >= maxPHPInstalls {
			continue
		}
		ver := m[1] + "." + m[2]
		in := api.PHPInstall{Version: ver, Flavor: "alt", Path: "/opt/alt/" + filepath.Base(d),
			SAPIs: []api.PHPSAPI{{Name: "cli/fpm", Extensions: phpExtensions(d+"/etc/php.ini", d+"/etc/php.d")}}}
		in.Package, in.PackageVersion = pkgs.first("alt-php" + m[1] + m[2])
		out = append(out, in)
	}
	return out
}

// phpBinaryExists: PHP-Programm (CLI oder FPM) unter dem Präfix vorhanden – Plesk: bin/, sbin/; alt-php: usr/bin/, usr/sbin/.
func phpBinaryExists(prefix string) bool {
	for _, rel := range []string{"/bin/php", "/sbin/php-fpm", "/usr/bin/php", "/usr/sbin/php-fpm"} {
		if fi, err := os.Stat(prefix + rel); err == nil && fi.Mode().IsRegular() {
			return true
		}
	}
	return false
}

// otherRuntimes: node, python3, java, go (Version aus dpkg; Go auch aus /usr/local/go/VERSION).
func otherRuntimes(root string, pkgs pkgIndex) []api.RuntimeVersion {
	out := []api.RuntimeVersion{}
	if p, v := pkgs.first("nodejs"); p != "" {
		out = append(out, api.RuntimeVersion{Name: "node", Version: v, Source: p})
	}
	if p, v := pkgs.first("python3"); p != "" {
		out = append(out, api.RuntimeVersion{Name: "python3", Version: v, Source: p})
	}
	var javas []string
	for name := range pkgs {
		if strings.HasPrefix(name, "openjdk-") && (strings.HasSuffix(name, "-jre-headless") || strings.HasSuffix(name, "-jdk-headless")) {
			javas = append(javas, name)
		}
	}
	sort.Strings(javas)
	for _, j := range javas {
		out = append(out, api.RuntimeVersion{Name: "java", Version: pkgs[j], Source: j})
	}
	if p, v := pkgs.first("golang-go"); p != "" {
		out = append(out, api.RuntimeVersion{Name: "go", Version: v, Source: p})
	}
	if v := strings.TrimSpace(strings.SplitN(readSmall(root+"/usr/local/go/VERSION", 256), "\n", 2)[0]); strings.HasPrefix(v, "go") && debVersionRe.MatchString(v) {
		out = append(out, api.RuntimeVersion{Name: "go", Version: strings.TrimPrefix(v, "go"), Source: "/usr/local/go"})
	}
	return out
}

// rebootPackages: Pakete aus /run/reboot-required.pkgs (sortiert, ohne Doppelte).
func rebootPackages(root string) []string {
	out := []string{}
	for _, line := range strings.Split(readSmall(root+"/run/reboot-required.pkgs", 64<<10), "\n") {
		if p := strings.TrimSpace(line); debPackageRe.MatchString(p) && !contains(out, p) && len(out) < 100 {
			out = append(out, p)
		}
	}
	sort.Strings(out)
	return out
}

// collectInventory stellt den Software-Bestand zusammen (ohne Datenbanken – die ergänzt TickInventory).
func collectInventory(root string, now time.Time) *api.SoftwareInventory {
	inv := &api.SoftwareInventory{CollectedAt: truncSecond(now), RebootPackages: rebootPackages(root), WebServers: []api.WebServerInfo{},
		PHP: []api.PHPInstall{}, Databases: []api.DbSoftware{}, Runtimes: []api.RuntimeVersion{}, KeyPackages: []api.PackageVersion{},
		Packages: []api.PackageVersion{}, Apps: []api.SoftwareApp{}}
	inv.OS = readOSRelease(root)
	inv.Kernel = cleanText(strings.TrimSpace(readSmall(root+"/proc/sys/kernel/osrelease", 256)), 100)
	if r := rebootRequired(root); r != nil {
		inv.RebootRequired = *r
	}
	if v := strings.TrimSpace(strings.SplitN(readSmall(root+"/usr/local/psa/version", 1024), "\n", 2)[0]); pleskVersionRe.MatchString(v) {
		v = cleanText(v, 100)
		inv.Plesk = &v
	}
	var list []dpkgPackage
	if f, err := openFile(root + "/var/lib/dpkg/status"); err == nil {
		if fi, err := f.Stat(); err == nil && fi.Mode().IsRegular() {
			list = parseDpkgStatus(io.LimitReader(f, maxDpkgStatusBytes))
		}
		f.Close()
	}
	pkgs := pkgIndex{}
	for _, p := range list {
		if _, dup := pkgs[p.name]; !dup {
			pkgs[p.name] = p.version
		}
		inv.Packages = append(inv.Packages, api.PackageVersion{Name: p.name, Version: p.version})
		if keyPackagePatterns.MatchString(p.name) {
			inv.KeyPackages = append(inv.KeyPackages, api.PackageVersion{Name: p.name, Version: p.version})
		}
	}
	inv.PackagesTotal = len(inv.Packages)
	if len(inv.Packages) > maxPackages {
		inv.Packages, inv.Truncated = inv.Packages[:maxPackages], true
	}
	inv.WebServers = installedWebServers(root, pkgs)
	inv.PHP = phpInstalls(root, pkgs)
	inv.Runtimes = otherRuntimes(root, pkgs)
	inv.Apps = collectApps(root, pkgs)
	ct := &api.ContainerRuntimes{}
	_, ct.Docker = pkgs.first("docker-ce", "docker.io", "docker-engine")
	_, ct.Containerd = pkgs.first("containerd.io", "containerd")
	_, ct.Podman = pkgs.first("podman")
	if *ct != (api.ContainerRuntimes{}) {
		inv.Containers = ct
	}
	return inv
}

// TickInventory ermittelt den Software-Bestand (beim Start und alle 6 Stunden).
func (c *Collector) TickInventory(ctx context.Context) {
	inv := collectInventory(c.Root, c.clock())
	c.mu.Lock()
	t := c.dbTarget
	c.mu.Unlock()
	if t != nil && t.det != nil {
		for _, in := range t.ins {
			ds := api.DbSoftware{Instance: in.ID, Engine: in.Engine, Version: cleanText(in.Version, 64), Plugins: []api.DbPlugin{}, Extensions: []api.DbExtension{}}
			qctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
			plugins, err := t.det.Plugins(qctx, in)
			for _, p := range plugins {
				ds.Plugins = append(ds.Plugins, api.DbPlugin{Name: p.Name, Version: p.Version, Type: p.Type})
			}
			if err == nil {
				var exts []databases.Extension
				exts, err = t.det.Extensions(qctx, in)
				for _, e := range exts {
					ds.Extensions = append(ds.Extensions, api.DbExtension{Database: cleanText(e.Database, 64), Name: e.Name, Version: e.Version})
				}
			}
			cancel()
			if err != nil {
				ds.Error = "nicht lesbar"
				c.logger().Debug("Betriebsdaten: Software der Datenbank nicht lesbar", "instanz", in.ID, "err", err)
			}
			inv.Databases = append(inv.Databases, ds)
		}
	}
	fitInventory(inv, maxInventoryBytes)
	key := inventoryKey(inv)
	c.mu.Lock()
	c.software, c.softwareKey = inv, key
	c.mu.Unlock()
}

// fitInventory kürzt (zuerst die vollständige Paketliste), bis der Bestand höchstens limit Bytes groß ist.
func fitInventory(inv *api.SoftwareInventory, limit int) {
	for range 32 {
		b, err := json.Marshal(inv)
		if err != nil || len(b) <= limit {
			return
		}
		inv.Truncated = true
		switch {
		case len(inv.Packages) > 0:
			inv.Packages = inv.Packages[:len(inv.Packages)/2]
		case len(inv.KeyPackages) > 0:
			inv.KeyPackages = inv.KeyPackages[:len(inv.KeyPackages)/2]
		default:
			for i := range inv.Apps {
				inv.Apps[i].Extensions = inv.Apps[i].Extensions[:len(inv.Apps[i].Extensions)/2]
			}
			for i := range inv.Databases {
				inv.Databases[i].Extensions = inv.Databases[i].Extensions[:len(inv.Databases[i].Extensions)/2]
				inv.Databases[i].Plugins = inv.Databases[i].Plugins[:len(inv.Databases[i].Plugins)/2]
			}
			for i := range inv.PHP {
				for j := range inv.PHP[i].SAPIs {
					e := inv.PHP[i].SAPIs[j].Extensions
					inv.PHP[i].SAPIs[j].Extensions = e[:len(e)/2]
				}
			}
		}
	}
}

// inventoryKey: Prüfsumme ohne den Zeitpunkt der Erhebung.
func inventoryKey(inv *api.SoftwareInventory) string {
	cp := *inv
	cp.CollectedAt = time.Time{}
	b, _ := json.Marshal(cp)
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}
