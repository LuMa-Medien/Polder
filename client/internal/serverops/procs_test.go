package serverops

import (
	"encoding/json"
	"fmt"
	"os"
	"strconv"
	"strings"
	"testing"
	"time"
)

type fakeProc struct {
	pid, ppid, uid int
	comm, cmdline  string
	cgroup         string
	utime, stime   uint64
	start          uint64 // Ticks seit dem Start des Systems
	rssPages       int64
}

func writeProc(t *testing.T, root string, p fakeProc) {
	t.Helper()
	dir := root + "/proc/" + strconv.Itoa(p.pid)
	write(t, dir+"/stat", fmt.Sprintf("%d (%s) S %d 1 1 0 -1 4194304 0 0 0 0 %d %d 0 0 20 0 1 0 %d 1000000 %d 18446744073709551615 1 1 0 0 0\n",
		p.pid, p.comm, p.ppid, p.utime, p.stime, p.start, p.rssPages))
	write(t, dir+"/status", fmt.Sprintf("Name:\t%s\nUmask:\t0022\nState:\tS (sleeping)\nPid:\t%d\nPPid:\t%d\nUid:\t%d\t%d\t%d\t%d\nGid:\t0\t0\t0\t0\n", p.comm, p.pid, p.ppid, p.uid, p.uid, p.uid, p.uid))
	write(t, dir+"/cgroup", p.cgroup)
	write(t, dir+"/cmdline", p.cmdline)
}

const dockerID = "4f1c2b3a5d6e7f8091a2b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f7a8"

func procFixture(t *testing.T, root string, step int) {
	t.Helper()
	page := int64(os.Getpagesize())
	mb := func(n int64) int64 { return n << 20 / page }
	// step 0 → 1: 60 s; CPU-Ticks: 100 je Sekunde und Kern
	grow := func(base, perStep uint64) uint64 { return base + perStep*uint64(step) }
	procs := []fakeProc{
		{pid: 1, comm: "systemd", cmdline: "/sbin/init\x00", cgroup: "0::/init.scope\n", utime: grow(500, 6), start: 1, rssPages: mb(12)},
		{pid: 2, comm: "kthreadd", cgroup: "0::/\n", start: 1},
		{pid: 10, ppid: 2, comm: "kworker/0:1-events", cgroup: "0::/\n", utime: grow(10, 60), start: 2},
		{pid: 100, ppid: 1, uid: 106, comm: "mariadbd", cmdline: "/usr/sbin/mariadbd\x00--password=hunter2\x00", cgroup: "0::/system.slice/mariadb.service\n",
			utime: grow(90000, 4000), stime: grow(1000, 2000), start: 300, rssPages: mb(800)},
		{pid: 200, ppid: 150, uid: 10001, comm: "php-fpm8.3", cmdline: "php-fpm: pool example.com\x00\x00\x00", cgroup: "0::/system.slice/plesk-php83-fpm.service\n",
			utime: grow(4000, 3000), start: 500, rssPages: mb(60)},
		{pid: 201, ppid: 150, uid: 10001, comm: "php-fpm8.3", cmdline: "php-fpm: pool example.com\x00", cgroup: "0::/system.slice/plesk-php83-fpm.service\n",
			utime: grow(4000, 1200), start: 520, rssPages: mb(55)},
		{pid: 150, ppid: 1, comm: "php-fpm8.3", cmdline: "php-fpm: master process (/opt/plesk/php/8.3/etc/php-fpm.conf)\x00", cgroup: "0::/system.slice/plesk-php83-fpm.service\n",
			utime: grow(100, 6), start: 400, rssPages: mb(30)},
		{pid: 300, ppid: 290, comm: "node", cmdline: "node\x00server.js\x00--token=abc123\x00", cgroup: "0::/system.slice/docker-" + dockerID + ".scope\n",
			utime: grow(20000, 300), start: 900, rssPages: mb(1500)},
		{pid: 400, ppid: 399, uid: 1000, comm: "my (odd) prog", cgroup: "0::/user.slice/user-1000.slice/session-3.scope\n", utime: grow(10, 120), start: 1000, rssPages: mb(5)},
		{pid: 500, ppid: 1, comm: "cron", cgroup: "12:pids:/system.slice/cron.service\n1:name=systemd:/system.slice/cron.service\n", start: 50, rssPages: mb(3)},
	}
	for _, p := range procs {
		writeProc(t, root, p)
	}
	if step >= 1 {
		// nach der ersten Messung gestartet (Start nach Laufzeit 1000 s): ganze CPU-Zeit zählt
		writeProc(t, root, fakeProc{pid: 600, ppid: 1, comm: "backup.sh", cgroup: "0::/system.slice/polder-backup.service\n", utime: 600, start: 1030 * 100, rssPages: mb(20)})
	}
	write(t, root+"/proc/uptime", fmt.Sprintf("%d.00 4000.00\n", 1000+60*step))
	write(t, root+"/proc/stat", "cpu  1 2 3 4\ncpu0 1 2 3 4\ncpu1 1 2 3 4\ncpu2 1 2 3 4\ncpu3 1 2 3 4\nintr 0\n")
}

func TestProcessScanGroupsAndPrivacy(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/passwd", "root:x:0:0:root:/root:/bin/bash\nmysql:x:106:110::/nonexistent:/bin/false\nkunde1:x:10001:1004::/var/www/vhosts/example.com:/bin/false\nalice:x:1000:1000::/home/alice:/bin/bash\n")
	write(t, root+"/var/lib/docker/containers/"+dockerID+"/config.v2.json", `{"ID":"`+dockerID+`","Name":"/shop-app","Config":{"Env":["SECRET_KEY=s3cr3t"]}}`)
	t0 := time.Date(2026, 11, 8, 10, 0, 30, 0, time.UTC)
	now := t0
	c := &Collector{Root: root, now: func() time.Time { return now }}

	procFixture(t, root, 0)
	if d := c.scanProcesses(now); d != nil {
		t.Fatal("erste Messung ohne CPU-Werte gemeldet")
	}
	now = t0.Add(time.Minute)
	procFixture(t, root, 1)
	d := c.scanProcesses(now)
	if d == nil {
		t.Fatal("keine Details")
	}
	if d.Cores != 4 || d.IntervalSeconds != 60 || d.WindowHours != 24 {
		t.Fatalf("%+v", d)
	}
	groups := map[string]float64{}
	users := map[string]string{}
	procsN := map[string]int{}
	for _, g := range d.Groups {
		groups[g.Kind+":"+g.Name] = g.CPUPercent
		users[g.Kind+":"+g.Name] = g.User
		procsN[g.Kind+":"+g.Name] = g.Processes
	}
	want := map[string]float64{
		"unit:mariadb.service": 100, "pool:example.com": 70, "container:shop-app": 5, "user:alice": 2, "kernel:Kernel-Threads": 1,
		"unit:init.scope": 0.1, "unit:plesk-php83-fpm.service": 0.1, "unit:cron.service": 0, "unit:polder-backup.service": 10,
	}
	for k, v := range want {
		got, ok := groups[k]
		if !ok || got != v {
			t.Errorf("Gruppe %s: %v (vorhanden %v), erwartet %v", k, got, ok, v)
		}
	}
	if d.Groups[0].Name != "mariadb.service" || users["unit:mariadb.service"] != "mysql" || users["pool:example.com"] != "kunde1" || procsN["pool:example.com"] != 2 {
		t.Fatalf("%+v", d.Groups)
	}
	if procsN["kernel:Kernel-Threads"] != 2 {
		t.Errorf("Kernel-Threads: %d", procsN["kernel:Kernel-Threads"])
	}
	top := d.Top[0]
	if top.PID != 100 || top.Comm != "mariadbd" || top.User != "mysql" || top.Kind != "unit" || top.Group != "mariadb.service" || top.CPUPercent != 100 || top.RSSBytes != 800<<20 {
		t.Fatalf("%+v", top)
	}
	var odd bool
	for _, p := range d.Top {
		if p.PID == 400 && p.Comm == "my (odd) prog" && p.User == "alice" {
			odd = true
		}
	}
	if !odd {
		t.Errorf("Programmname mit Klammern: %+v", d.Top)
	}
	b, _ := json.Marshal(d)
	for _, secret := range []string{"hunter2", "--password", "abc123", "server.js", "SECRET", "s3cr3t", "/usr/sbin", "php-fpm.conf", dockerID} {
		if strings.Contains(string(b), secret) {
			t.Errorf("Details verraten %q", secret)
		}
	}

	// dritte Messung: MariaDB ruht – die Spitze bleibt in den 24-h-Höchstwerten
	now = t0.Add(2 * time.Minute)
	procFixture(t, root, 1)
	write(t, root+"/proc/uptime", "1120.00 4000.00\n")
	d = c.scanProcesses(now)
	if d == nil {
		t.Fatal("keine Details")
	}
	for _, g := range d.Groups {
		if g.CPUPercent != 0 {
			t.Fatalf("ruhende Gruppe mit CPU: %+v", g)
		}
	}
	var peak bool
	for _, p := range d.Peaks {
		if p.Name == "mariadb.service" {
			peak = p.MaxCPUPercent == 100 && p.MaxCPUAt.Equal(t0.Add(time.Minute)) && p.AvgCPUPercent == 50 && p.MaxRSSBytes == 800<<20
		}
	}
	if !peak || d.Peaks[0].Name != "mariadb.service" {
		t.Fatalf("Höchstwerte: %+v", d.Peaks)
	}
	if len(d.Hourly) != 1 || !d.Hourly[0].Hour.Equal(t0.Truncate(time.Hour)) || len(d.Hourly[0].Top) != 3 ||
		d.Hourly[0].Top[0].Name != "mariadb.service" || d.Hourly[0].Top[1].Name != "example.com" || d.Hourly[0].Top[2].Name != "polder-backup.service" {
		t.Fatalf("Stunden: %+v", d.Hourly)
	}

	// nach 25 h ist die Spitze vergessen
	now = t0.Add(25 * time.Hour)
	procFixture(t, root, 1)
	write(t, root+"/proc/uptime", "91000.00 4000.00\n")
	c.procs.prevAt = now.Add(-time.Minute)
	d = c.scanProcesses(now)
	for _, p := range d.Peaks {
		if p.MaxCPUPercent > 0 {
			t.Fatalf("alte Spitze noch da: %+v", p)
		}
	}
	if len(d.Hourly) != 1 {
		t.Fatalf("%+v", d.Hourly)
	}
}

func TestCgroupMapping(t *testing.T) {
	cases := []struct{ cgroup, kind, name, id string }{
		{"0::/system.slice/nginx.service\n", KindUnit, "nginx.service", ""},
		{"0::/system.slice/system-postgresql.slice/postgresql@16-main.service\n", KindUnit, "postgresql@16-main.service", ""},
		{"0::/system.slice/docker-" + dockerID + ".scope\n", KindContainer, dockerID[:12], dockerID},
		{"0::/system.slice/docker-" + dockerID + ".scope/init.scope\n", KindContainer, dockerID[:12], dockerID},
		{"11:memory:/docker/" + dockerID + "\n1:name=systemd:/docker/" + dockerID + "\n", KindContainer, dockerID[:12], dockerID},
		{"0::/machine.slice/libpod-" + dockerID + ".scope/container\n", KindContainer, dockerID[:12], dockerID},
		{"0::/kubepods.slice/kubepods-burstable.slice/cri-containerd-" + dockerID + ".scope\n", KindContainer, dockerID[:12], dockerID},
		{"0::/lxc.payload.web01/system.slice/nginx.service\n", KindContainer, "web01", ""},
		{"0::/user.slice/user-1000.slice/user@1000.service/app.slice/dbus.service\n", KindUser, "1000", ""},
		{"0::/user.slice/user-0.slice/session-12.scope\n", KindUser, "0", ""},
		{"0::/init.scope\n", KindUnit, "init.scope", ""},
		{"0::/system.slice\n", KindUnit, "system.slice", ""},
		{"0::/\n", "", "", ""},
		{"", "", "", ""},
	}
	for _, c := range cases {
		kind, name, id := cgroupGroup(cgroupPath(c.cgroup))
		if kind != c.kind || name != c.name || id != c.id {
			t.Errorf("%q → %q %q %q", c.cgroup, kind, name, id)
		}
	}
}

func TestContainerNameFallback(t *testing.T) {
	root := t.TempDir()
	other := strings.Repeat("ab", 32)
	write(t, root+"/var/lib/docker/containers/"+other+"/config.v2.json", `{"Name":"/$(rm -rf /)"}`)
	c := &Collector{Root: root}
	if n := c.containerName(other); n != other[:12] {
		t.Fatalf("ungültiger Name übernommen: %q", n)
	}
	if n := c.containerName(dockerID); n != dockerID[:12] {
		t.Fatalf("ohne Datei: %q", n)
	}
}

func TestProcessHistoryIsBounded(t *testing.T) {
	s := &procState{}
	now := time.Date(2026, 11, 8, 10, 0, 0, 0, time.UTC)
	for round := range 3 {
		groups := map[string]*procGroup{}
		for i := range 300 {
			name := fmt.Sprintf("g%d-%d", round, i)
			groups[groupKey(KindOther, name)] = &procGroup{kind: KindOther, name: name, cpu: float64(i), rss: uint64(i)}
		}
		s.record(groups, now.Add(time.Duration(round)*time.Minute))
	}
	if len(s.hist) != procMaxGroups {
		t.Fatalf("%d Gruppen", len(s.hist))
	}
	for k := range s.hist {
		if strings.HasPrefix(k, KindOther+"\x00g0-") {
			t.Fatal("älteste Gruppen nicht verdrängt")
		}
	}
	if p := s.peaks(now); len(p) > procPeaksCPU+procPeaksRSS {
		t.Fatalf("%d Höchstwerte", len(p))
	}
}
