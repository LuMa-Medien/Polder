package serverops

import (
	"encoding/json"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

func TestCollectAppsWithExtensions(t *testing.T) {
	root := t.TempDir()
	pkgs := pkgIndex{"postfix": "3.7.11-0+deb12u1", "dovecot-core": "1:2.3.19.1+dfsg1-2.1+deb12u1", "redis-server": "5:7.0.15-1~deb12u1",
		"fail2ban": "1.0.2-2", "openssh-server": "1:9.2p1-2+deb12u3", "nodejs": "20.18.0-1nodesource1", "python3": "3.11.2-1+b1",
		"imunify360-firewall": "7.10.2-1", "psa": "18.0.65", "restic": "0.16.4-1", "zsh": "5.9"}
	// globale Node-Module (auch mit Scope), kaputte package.json wird übersprungen
	write(t, root+"/usr/lib/node_modules/npm/package.json", `{"name":"npm","version":"10.8.2","scripts":{"x":"rm -rf /"}}`)
	write(t, root+"/usr/local/lib/node_modules/pm2/package.json", `{"name":"pm2","version":"5.4.2"}`)
	write(t, root+"/usr/local/lib/node_modules/@vue/cli/package.json", `{"name":"@vue/cli","version":"5.0.8"}`)
	write(t, root+"/usr/local/lib/node_modules/kaputt/package.json", `{kaputt`)
	// pip systemweit
	write(t, root+"/usr/local/lib/python3.11/dist-packages/requests-2.32.3.dist-info/METADATA", "Name: requests\n")
	write(t, root+"/usr/local/lib/python3.11/dist-packages/certbot_dns_cloudflare-2.11.0.dist-info/METADATA", "x")
	write(t, root+"/usr/local/lib/python3.11/dist-packages/old_tool-1.0-py3.11.egg-info/PKG-INFO", "x")
	// fail2ban: jail.conf (alles aus), Debian aktiviert sshd, jail.local schaltet nginx-http-auth an und recidive wieder aus
	write(t, root+"/etc/fail2ban/jail.conf", "[DEFAULT]\nenabled = false\nignoreip = 127.0.0.1/8 203.0.113.0/24\n[sshd]\nport = ssh\n[recidive]\nenabled = true\n")
	write(t, root+"/etc/fail2ban/jail.d/defaults-debian.conf", "[sshd]\nenabled = true\n")
	write(t, root+"/etc/fail2ban/jail.local", "[nginx-http-auth]\nenabled = yes\n# [kommentiert]\n[recidive]\nenabled = false\n[plesk-apache]\nenabled=true\n")
	// Redis: Modul mit Argumenten (Passwort darf nicht hinaus)
	write(t, root+"/etc/redis/redis.conf", "requirepass geheim123\nloadmodule /usr/lib/redis/modules/redisearch.so MAXSEARCHRESULTS 100 PASSWORD geheim123\n# loadmodule /x/alt.so\n")
	// Plesk-Erweiterungen
	write(t, root+"/usr/local/psa/admin/plib/modules/wp-toolkit/meta.xml", "<?xml version=\"1.0\"?><module><id>wp-toolkit</id><name>WP Toolkit</name><version>6.5.1</version><release>9038</release></module>")
	write(t, root+"/usr/local/psa/admin/plib/modules/letsencrypt/meta.xml", "<module><id>letsencrypt</id><version>3.2.6</version></module>")
	// acme.sh ohne Paket
	write(t, root+"/root/.acme.sh/acme.sh", "#!/usr/bin/env sh\nVER=3.0.7\nPROJECT_NAME=\"acme.sh\"\n")
	write(t, root+"/root/.acme.sh/account.conf", "SAVED_CF_Key='geheim'\n")

	apps := collectApps(root, pkgs)
	by := map[string]api.SoftwareApp{}
	for _, a := range apps {
		by[a.Category+"/"+a.Name] = a
	}
	for _, k := range []string{"mail/Postfix", "mail/Dovecot", "cache/Redis", "security/fail2ban", "security/OpenSSH", "security/imunify360-firewall",
		"runtime/Node.js", "runtime/Python 3", "panel/Plesk", "backup/restic", "tls/acme.sh"} {
		if _, ok := by[k]; !ok {
			t.Errorf("%s fehlt: %+v", k, apps)
		}
	}
	if _, ok := by["mail/Exim"]; ok {
		t.Error("nicht installiertes Exim gemeldet")
	}
	if a := by["mail/Postfix"]; a.Version != "3.7.11-0+deb12u1" || a.Source != "postfix" {
		t.Errorf("Postfix: %+v", a)
	}
	if a := by["tls/acme.sh"]; a.Version != "3.0.7" || a.Source != "/root/.acme.sh" {
		t.Errorf("acme.sh: %+v", a)
	}
	check := func(key, label, want string) {
		t.Helper()
		a := by[key]
		if strings.Join(a.Extensions, ",") != want || a.ExtensionsLabel != label || a.ExtensionsTotal != len(a.Extensions) {
			t.Errorf("%s: %q (%s, %d), erwartet %q", key, a.Extensions, a.ExtensionsLabel, a.ExtensionsTotal, want)
		}
	}
	check("runtime/Node.js", "globale Module", "@vue/cli@5.0.8,npm@10.8.2,pm2@5.4.2")
	check("runtime/Python 3", "systemweit per pip installiert", "certbot_dns_cloudflare==2.11.0,old_tool==1.0,requests==2.32.3")
	check("security/fail2ban", "aktive Jails", "nginx-http-auth,plesk-apache,sshd")
	check("cache/Redis", "Module", "redisearch")
	check("panel/Plesk", "Erweiterungen", "letsencrypt 3.2.6,wp-toolkit 6.5.1-9038")
	b, _ := json.Marshal(apps)
	for _, bad := range []string{"geheim", "203.0.113", "rm -rf", "MAXSEARCHRESULTS", "SAVED_CF", "zsh"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
}

func TestAppsInInventoryAndFit(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/var/lib/dpkg/status", "Package: postfix\nStatus: install ok installed\nArchitecture: amd64\nVersion: 3.7.11\n\n")
	inv := collectInventory(root, time.Now())
	if len(inv.Apps) != 1 || inv.Apps[0].Name != "Postfix" || inv.Apps[0].Extensions == nil {
		t.Fatalf("%+v", inv.Apps)
	}
	exts := make([]string, maxAppExtensions)
	for i := range exts {
		exts[i] = strings.Repeat("x", 120)
	}
	for range 20 {
		inv.Apps = append(inv.Apps, api.SoftwareApp{Category: "runtime", Name: "Python 3", Extensions: exts})
	}
	fitInventory(inv, maxInventoryBytes)
	if b, _ := json.Marshal(inv); len(b) > maxInventoryBytes || !inv.Truncated {
		t.Fatalf("%d Bytes", len(b))
	}
	_ = databases.MaxExtDatabases
}
