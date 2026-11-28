package serverops

import (
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Weitere wichtige Software (software.apps): Version aus dpkg (nur installierte Pakete) bzw. aus einer Versionsdatei,
// nach Kategorien. Dazu – nur wo lokal lesbar und ohne etwas auszuführen – „Erweiterungen“: globale Node-Module
// (package.json: nur name/version), systemweit per pip installierte Python-Pakete (Namen der *.dist-info-
// Verzeichnisse), aktive fail2ban-Jails (Abschnittsnamen mit enabled = true), Redis-Module (Dateiname aus loadmodule,
// ohne Argumente) und Plesk-Erweiterungen (meta.xml: id/version). Keine Konfigurationsinhalte, keine Zugangsdaten,
// keine Adressen.
const (
	maxApps          = 150
	maxAppExtensions = 300
)

// appDef: Software einer Kategorie und die Pakete, die sie liefern (das erste installierte zählt).
type appDef struct {
	category, name string
	packages       []string
}

var appDefs = []appDef{
	{"mail", "Postfix", []string{"postfix"}},
	{"mail", "Exim", []string{"exim4-daemon-heavy", "exim4-daemon-light", "exim4"}},
	{"mail", "Dovecot", []string{"dovecot-core"}},
	{"mail", "Rspamd", []string{"rspamd"}},
	{"mail", "SpamAssassin", []string{"spamassassin", "spamd"}},
	{"mail", "OpenDKIM", []string{"opendkim"}},
	{"mail", "ClamAV", []string{"clamav-daemon", "clamav"}},
	{"cache", "Redis", []string{"redis-server"}},
	{"cache", "Valkey", []string{"valkey-server", "valkey"}},
	{"cache", "Memcached", []string{"memcached"}},
	{"cache", "RabbitMQ", []string{"rabbitmq-server"}},
	{"proxy", "HAProxy", []string{"haproxy"}},
	{"proxy", "Varnish", []string{"varnish"}},
	{"proxy", "Traefik", []string{"traefik"}},
	{"proxy", "Squid", []string{"squid"}},
	{"security", "OpenSSH", []string{"openssh-server"}},
	{"security", "fail2ban", []string{"fail2ban"}},
	{"security", "ufw", []string{"ufw"}},
	{"security", "nftables", []string{"nftables"}},
	{"security", "iptables", []string{"iptables"}},
	{"security", "CrowdSec", []string{"crowdsec"}},
	{"security", "AppArmor", []string{"apparmor"}},
	{"security", "ModSecurity", []string{"libapache2-mod-security2", "libnginx-mod-http-modsecurity", "modsecurity-crs"}},
	{"tls", "OpenSSL", []string{"openssl"}},
	{"tls", "certbot", []string{"certbot"}},
	{"dns", "BIND", []string{"bind9"}},
	{"dns", "Unbound", []string{"unbound"}},
	{"dns", "PowerDNS", []string{"pdns-server"}},
	{"dns", "dnsmasq", []string{"dnsmasq-base", "dnsmasq"}},
	{"files", "Samba", []string{"samba"}},
	{"files", "ProFTPD", []string{"proftpd-core", "proftpd-basic", "proftpd"}},
	{"files", "Pure-FTPd", []string{"pure-ftpd", "pure-ftpd-common"}},
	{"files", "vsftpd", []string{"vsftpd"}},
	{"files", "NFS-Server", []string{"nfs-kernel-server"}},
	{"files", "rsync", []string{"rsync"}},
	{"backup", "restic", []string{"restic"}},
	{"backup", "BorgBackup", []string{"borgbackup"}},
	{"backup", "polder-agent", []string{"polder-agent"}},
	{"panel", "Plesk", []string{"plesk-core", "psa"}},
	{"panel", "Webmin", []string{"webmin"}},
	{"search", "Elasticsearch", []string{"elasticsearch"}},
	{"search", "OpenSearch", []string{"opensearch"}},
	{"search", "Solr", []string{"solr"}},
	{"monitoring", "Zabbix-Agent", []string{"zabbix-agent2", "zabbix-agent"}},
	{"monitoring", "Prometheus Node Exporter", []string{"prometheus-node-exporter"}},
	{"monitoring", "Netdata", []string{"netdata"}},
	{"monitoring", "Monit", []string{"monit"}},
	{"runtime", "Node.js", []string{"nodejs"}},
	{"runtime", "Python 3", []string{"python3"}},
	{"runtime", "Ruby", []string{"ruby"}},
	{"runtime", "Perl", []string{"perl"}},
	{"runtime", "Java", []string{"default-jre-headless", "openjdk-21-jre-headless", "openjdk-17-jre-headless", "openjdk-11-jre-headless"}},
	{"runtime", "Go", []string{"golang-go"}},
	{"runtime", "Composer", []string{"composer"}},
}

var (
	extItemRe     = regexp.MustCompile(`^[@A-Za-z0-9_][A-Za-z0-9_.+/@~-]{0,127}$`)
	acmeVerRe     = regexp.MustCompile(`(?m)^VER=([0-9][0-9A-Za-z.+-]{0,30})\s*$`)
	jailSectionRe = regexp.MustCompile(`^\[([A-Za-z0-9_.-]{1,64})\]$`)
	loadModRe     = regexp.MustCompile(`(?m)^\s*loadmodule\s+(\S+)`)
	xmlIDRe       = regexp.MustCompile(`<id>\s*([A-Za-z0-9_.-]{1,64})\s*</id>`)
	xmlVersionRe  = regexp.MustCompile(`<version>\s*([0-9A-Za-z.+_-]{1,40})\s*</version>`)
	xmlReleaseRe  = regexp.MustCompile(`<release>\s*([0-9A-Za-z.+_-]{1,20})\s*</release>`)
	eggPyRe       = regexp.MustCompile(`-py\d+(\.\d+)?$`)
)

// collectApps: weitere Software aus dpkg und Versionsdateien, mit Erweiterungen.
func collectApps(root string, pkgs pkgIndex) []api.SoftwareApp {
	out := []api.SoftwareApp{}
	add := func(a api.SoftwareApp) {
		if len(out) < maxApps {
			if a.Extensions == nil {
				a.Extensions = []string{}
			}
			out = append(out, a)
		}
	}
	for _, d := range appDefs {
		if p, v := pkgs.first(d.packages...); p != "" {
			add(api.SoftwareApp{Category: d.category, Name: d.name, Version: v, Source: p})
		}
	}
	// imunify* (CloudLinux/Imunify360): alle installierten Pakete dieser Familie
	var imunify []string
	for name := range pkgs {
		if strings.HasPrefix(name, "imunify") {
			imunify = append(imunify, name)
		}
	}
	sort.Strings(imunify)
	for _, p := range imunify {
		add(api.SoftwareApp{Category: "security", Name: p, Version: pkgs[p], Source: p})
	}
	// ohne Paket: Traefik bzw. acme.sh als Datei (nur Existenz, acme.sh: VER= aus dem Skript)
	if _, ok := pkgs["traefik"]; !ok {
		for _, p := range []string{"/usr/local/bin/traefik", "/usr/bin/traefik"} {
			if fi, err := os.Stat(root + p); err == nil && fi.Mode().IsRegular() {
				add(api.SoftwareApp{Category: "proxy", Name: "Traefik", Source: p})
				break
			}
		}
	}
	if fi, err := os.Stat(root + "/root/.acme.sh/acme.sh"); err == nil && fi.Mode().IsRegular() {
		v := ""
		if m := acmeVerRe.FindStringSubmatch(readSmall(root+"/root/.acme.sh/acme.sh", 256<<10)); m != nil {
			v = m[1]
		}
		add(api.SoftwareApp{Category: "tls", Name: "acme.sh", Version: v, Source: "/root/.acme.sh"})
	}
	if v := strings.TrimSpace(strings.SplitN(readSmall(root+"/usr/local/go/VERSION", 256), "\n", 2)[0]); strings.HasPrefix(v, "go") && debVersionRe.MatchString(v) {
		add(api.SoftwareApp{Category: "runtime", Name: "Go", Version: strings.TrimPrefix(v, "go"), Source: "/usr/local/go"})
	}
	// Erweiterungen an die passenden Einträge hängen (fehlt der Eintrag, aber gibt es Erweiterungen: eigener Eintrag)
	attach := func(category, name, label string, exts []string, fallbackSource string) {
		if len(exts) == 0 {
			return
		}
		total := len(exts)
		if len(exts) > maxAppExtensions {
			exts = exts[:maxAppExtensions]
		}
		for i := range out {
			if out[i].Category == category && out[i].Name == name {
				out[i].Extensions, out[i].ExtensionsLabel, out[i].ExtensionsTotal = exts, label, total
				return
			}
		}
		add(api.SoftwareApp{Category: category, Name: name, Source: fallbackSource, Extensions: exts, ExtensionsLabel: label, ExtensionsTotal: total})
	}
	attach("runtime", "Node.js", "globale Module", nodeGlobalModules(root), "/usr/local/lib/node_modules")
	attach("runtime", "Python 3", "systemweit per pip installiert", pipPackages(root), "/usr/local/lib/python3")
	attach("security", "fail2ban", "aktive Jails", fail2banJails(root), "/etc/fail2ban")
	attach("cache", "Redis", "Module", redisModules(root), "/etc/redis")
	attach("panel", "Plesk", "Erweiterungen", pleskExtensions(root), "/usr/local/psa")
	return out
}

// nodeGlobalModules: name@version aus package.json der global installierten Module (auch @scope/name).
func nodeGlobalModules(root string) []string {
	var files []string
	for _, dir := range []string{"/usr/lib/node_modules", "/usr/local/lib/node_modules"} {
		a, _ := filepath.Glob(root + dir + "/*/package.json")
		b, _ := filepath.Glob(root + dir + "/@*/*/package.json")
		files = append(files, a...)
		files = append(files, b...)
	}
	seen := map[string]bool{}
	var out []string
	for _, f := range files {
		if len(out) >= maxAppExtensions*2 {
			break
		}
		var p struct {
			Name    string `json:"name"`
			Version string `json:"version"`
		}
		if json.Unmarshal([]byte(readSmall(f, 256<<10)), &p) != nil || !extItemRe.MatchString(p.Name) {
			continue
		}
		item := p.Name
		if debVersionRe.MatchString(p.Version) {
			item += "@" + p.Version
		}
		if !seen[item] {
			seen[item] = true
			out = append(out, item)
		}
	}
	sort.Strings(out)
	return out
}

// pipPackages: name==version aus den Verzeichnisnamen <name>-<version>.dist-info bzw. .egg-info unter
// /usr/local/lib/python3*/{dist,site}-packages (Pakete von Debian unter /usr/lib/python3 zählen zu dpkg).
func pipPackages(root string) []string {
	var dirs []string
	for _, pat := range []string{"/usr/local/lib/python3*/dist-packages/*.dist-info", "/usr/local/lib/python3*/site-packages/*.dist-info",
		"/usr/local/lib/python3*/dist-packages/*.egg-info", "/usr/local/lib/python3*/site-packages/*.egg-info"} {
		m, _ := filepath.Glob(root + pat)
		dirs = append(dirs, m...)
	}
	seen := map[string]bool{}
	var out []string
	for _, d := range dirs {
		base := strings.TrimSuffix(strings.TrimSuffix(filepath.Base(d), ".dist-info"), ".egg-info")
		base = eggPyRe.ReplaceAllString(base, "") // egg-info: name-1.0-py3.11
		i := strings.LastIndexByte(base, '-')
		if i <= 0 {
			continue
		}
		name, ver := base[:i], base[i+1:]
		item := name + "==" + ver
		if !extItemRe.MatchString(name) || !debVersionRe.MatchString(ver) || seen[item] || len(out) >= maxAppExtensions*2 {
			continue
		}
		seen[item] = true
		out = append(out, item)
	}
	sort.Strings(out)
	return out
}

// fail2banJails: Namen der aktiven Jails (enabled = true/yes/1) aus jail.conf, jail.local, jail.d/*.conf und
// jail.d/*.local in der Reihenfolge, in der fail2ban sie liest (spätere Einträge überschreiben frühere).
func fail2banJails(root string) []string {
	base := root + "/etc/fail2ban"
	if !dirExists(base) {
		return nil
	}
	files := []string{base + "/jail.conf"}
	confs, _ := filepath.Glob(base + "/jail.d/*.conf")
	sort.Strings(confs)
	files = append(files, confs...)
	files = append(files, base+"/jail.local")
	locals, _ := filepath.Glob(base + "/jail.d/*.local")
	sort.Strings(locals)
	files = append(files, locals...)
	enabled := map[string]bool{}
	for _, f := range files {
		section := ""
		for _, line := range strings.Split(readSmall(f, 1<<20), "\n") {
			line = strings.TrimSpace(line)
			if line == "" || line[0] == '#' || line[0] == ';' {
				continue
			}
			if m := jailSectionRe.FindStringSubmatch(line); m != nil {
				section = m[1]
				continue
			}
			k, v, ok := strings.Cut(line, "=")
			if !ok || section == "" || section == "DEFAULT" || section == "INCLUDES" || strings.TrimSpace(k) != "enabled" {
				continue
			}
			switch strings.ToLower(strings.TrimSpace(v)) {
			case "true", "yes", "1", "on":
				enabled[section] = true
			case "false", "no", "0", "off":
				enabled[section] = false
			}
		}
	}
	var out []string
	for name, on := range enabled {
		if on {
			out = append(out, name)
		}
	}
	sort.Strings(out)
	return out
}

// redisModules: Dateinamen der loadmodule-Zeilen (ohne Pfad, Endung und Argumente – die können Passwörter enthalten).
func redisModules(root string) []string {
	files, _ := filepath.Glob(root + "/etc/redis/*.conf")
	seen := map[string]bool{}
	var out []string
	for _, f := range files {
		for _, m := range loadModRe.FindAllStringSubmatch(readSmall(f, 1<<20), -1) {
			name := strings.TrimSuffix(filepath.Base(m[1]), ".so")
			if extItemRe.MatchString(name) && !seen[name] {
				seen[name] = true
				out = append(out, name)
			}
		}
	}
	sort.Strings(out)
	return out
}

// pleskExtensions: id und Version aus /usr/local/psa/admin/plib/modules/*/meta.xml.
func pleskExtensions(root string) []string {
	files, _ := filepath.Glob(root + "/usr/local/psa/admin/plib/modules/*/meta.xml")
	var out []string
	for _, f := range files {
		if len(out) >= maxAppExtensions*2 {
			break
		}
		x := readSmall(f, 256<<10)
		m := xmlIDRe.FindStringSubmatch(x)
		if m == nil {
			continue
		}
		item := m[1]
		if v := xmlVersionRe.FindStringSubmatch(x); v != nil {
			item += " " + v[1]
			if r := xmlReleaseRe.FindStringSubmatch(x); r != nil {
				item += "-" + r[1]
			}
		}
		out = append(out, item)
	}
	sort.Strings(out)
	return out
}
