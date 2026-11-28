package serverops

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// hex4 schreibt eine IPv4-Adresse so, wie der Kernel sie in /proc/net/tcp ausgibt (%08X der Zahl in Rechner-
// Reihenfolge), damit der Test auf jeder Architektur stimmt.
func hex4(a, b, c, d byte) string {
	return fmt.Sprintf("%08X", binary.NativeEndian.Uint32([]byte{a, b, c, d}))
}

// hex16 wie hex4 für IPv6 (vier 32-Bit-Wörter).
func hex16(ip [16]byte) string {
	var s strings.Builder
	for i := 0; i < 16; i += 4 {
		s.WriteString(fmt.Sprintf("%08X", binary.NativeEndian.Uint32(ip[i:i+4])))
	}
	return s.String()
}

const netHeader = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n"

func netLine(i int, local, remote, st string, uid int, inode uint64) string {
	return fmt.Sprintf("%4d: %s %s %s 00000000:00000000 00:00000000 00000000 %5d        0 %d 1 0000000000000000 100 0 0 10 0\n", i, local, remote, st, uid, inode)
}

func TestParseProcNet(t *testing.T) {
	any4 := hex4(0, 0, 0, 0)
	lo4 := hex4(127, 0, 0, 1)
	pub := hex4(203, 0, 113, 7)
	tcp := netHeader +
		netLine(0, any4+":0050", any4+":0000", "0A", 0, 1001) + // 0.0.0.0:80 LISTEN
		netLine(1, lo4+":0CEA", any4+":0000", "0A", 106, 1002) + // 127.0.0.1:3306 LISTEN
		netLine(2, pub+":0050", hex4(198, 51, 100, 9)+":D431", "01", 33, 1003) + // verbunden: nie melden
		netLine(3, any4+":0016", any4+":0000", "0A", 0, 0) // Inode 0: übersprungen
	got := parseProcNet(strings.NewReader(tcp), "tcp")
	if len(got) != 2 || got[0].addr.String() != "0.0.0.0" || got[0].port != 80 || got[0].inode != 1001 ||
		got[1].addr.String() != "127.0.0.1" || got[1].port != 3306 || got[1].uid != 106 {
		t.Fatalf("tcp: %+v", got)
	}
	var v6any, v6lo, v6mapped [16]byte
	v6lo[15] = 1
	copy(v6mapped[10:], []byte{0xff, 0xff, 192, 0, 2, 1})
	db8 := [16]byte{0x20, 0x01, 0x0d, 0xb8, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0x53}
	tcp6 := netHeader +
		netLine(0, hex16(v6any)+":01BB", hex16(v6any)+":0000", "0A", 0, 2001) +
		netLine(1, hex16(v6lo)+":1F90", hex16(v6any)+":0000", "0A", 1000, 2002) +
		netLine(2, hex16(v6mapped)+":0019", hex16(v6any)+":0000", "0A", 0, 2003)
	got = parseProcNet(strings.NewReader(tcp6), "tcp")
	if len(got) != 3 || got[0].addr.String() != "::" || got[0].port != 443 || got[1].addr.String() != "::1" || got[1].port != 8080 ||
		got[2].addr.Unmap().String() != "192.0.2.1" || got[2].port != 25 {
		t.Fatalf("tcp6: %+v", got)
	}
	udp := netHeader +
		netLine(0, any4+":0035", any4+":0000", "07", 0, 3001) + // 0.0.0.0:53, nicht verbunden
		netLine(1, lo4+":D6D8", lo4+":0035", "01", 0, 3002) // verbundener UDP-Socket: nicht melden
	udp6 := netHeader + netLine(0, hex16(db8)+":0035", hex16(v6any)+":0000", "07", 0, 3003)
	got = append(parseProcNet(strings.NewReader(udp), "udp"), parseProcNet(strings.NewReader(udp6), "udp")...)
	if len(got) != 2 || got[0].port != 53 || got[1].addr.String() != "2001:db8::53" {
		t.Fatalf("udp: %+v", got)
	}
	for _, bad := range []string{"zz:0050", "0100007F", "0100007F:XYZ", "01007F:0050"} {
		if _, _, ok := parseHexAddr(bad); ok {
			t.Errorf("%q angenommen", bad)
		}
	}
}

func TestListenPortsMapsInodesToProcesses(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/passwd", "root:x:0:0::/root:/bin/bash\nmysql:x:106:110::/nonexistent:/bin/false\nwww-data:x:33:33::/var/www:/usr/sbin/nologin\n")
	any4 := hex4(0, 0, 0, 0)
	var v6any [16]byte
	write(t, root+"/proc/net/tcp", netHeader+
		netLine(0, any4+":0050", any4+":0000", "0A", 0, 1001)+
		netLine(1, hex4(127, 0, 0, 1)+":0CEA", any4+":0000", "0A", 106, 1002)+
		netLine(2, any4+":1F90", any4+":0000", "0A", 0, 1004)+
		netLine(3, hex4(203, 0, 113, 7)+":0050", hex4(198, 51, 100, 9)+":D431", "01", 33, 1003))
	write(t, root+"/proc/net/tcp6", netHeader+netLine(0, hex16(v6any)+":0050", hex16(v6any)+":0000", "0A", 0, 1005))
	write(t, root+"/proc/net/udp", netHeader)
	writeProc(t, root, fakeProc{pid: 700, ppid: 1, comm: "nginx", cmdline: "nginx: master process /usr/sbin/nginx -g daemon on;\x00", cgroup: "0::/system.slice/nginx.service\n"})
	writeProc(t, root, fakeProc{pid: 100, ppid: 1, uid: 106, comm: "mariadbd", cmdline: "/usr/sbin/mariadbd\x00--password=hunter2\x00", cgroup: "0::/system.slice/mariadb.service\n"})
	writeProc(t, root, fakeProc{pid: 300, ppid: 290, comm: "docker-proxy", cgroup: "0::/system.slice/docker.service\n"})
	for pid, links := range map[int][]string{700: {"/dev/null", "socket:[1001]", "socket:[1005]", "pipe:[77]"}, 100: {"socket:[1002]"}, 300: {"socket:[1004]", "socket:[1003]"}} {
		if err := os.MkdirAll(fmt.Sprintf("%s/proc/%d/fd", root, pid), 0o755); err != nil {
			t.Fatal(err)
		}
		for i, l := range links {
			if err := os.Symlink(l, fmt.Sprintf("%s/proc/%d/fd/%d", root, pid, i+3)); err != nil {
				t.Fatal(err)
			}
		}
	}
	c := &Collector{Root: root, now: time.Now}
	c.procs.users = readPasswd(root + "/etc/passwd")
	ports, cut := c.listenPorts()
	if cut || len(ports) != 4 {
		t.Fatalf("Ports: %+v", ports)
	}
	b, _ := json.Marshal(ports)
	for _, bad := range []string{"203.0.113.7", "198.51.100.9", "hunter2", "master process", "daemon"} {
		if strings.Contains(string(b), bad) {
			t.Fatalf("%q gemeldet: %s", bad, b)
		}
	}
	want := []struct {
		addr    string
		port    int
		process string
		group   string
		user    string
	}{
		{"0.0.0.0", 80, "nginx", "nginx.service", "root"},
		{"::", 80, "nginx", "nginx.service", "root"},
		{"127.0.0.1", 3306, "mariadbd", "mariadb.service", "mysql"},
		{"0.0.0.0", 8080, "docker-proxy", "docker.service", "root"},
	}
	for i, w := range want {
		p := ports[i]
		if p.Address != w.addr || p.Port != w.port || p.Process != w.process || p.Group != w.group || p.Kind != KindUnit || p.User != w.user || p.Proto != "tcp" || p.PID == nil {
			t.Errorf("Port %d: %+v, erwartet %+v", i, p, w)
		}
	}
}

const showServices = `Id=nginx.service
Description=A high performance web server
SubState=running
ActiveEnterTimestamp=@1762600000
MainPID=700
MemoryCurrent=52428800
NRestarts=2
UnitFileState=enabled

MainPID=100
Id=mariadb.service
Description=MariaDB 11.8 database server
SubState=running
ActiveEnterTimestamp=@1762500000
MemoryCurrent=[not set]
NRestarts=0
UnitFileState=enabled
`

const showTimers = `Id=certbot.timer
Description=Run certbot twice daily
Unit=certbot.service
ActiveState=active
NextElapseUSecRealtime=@1762650000
LastTriggerUSec=@1762606400

Id=bogus.timer
Description=Kaputt
Unit=$(id)
ActiveState=inactive
NextElapseUSecRealtime=
LastTriggerUSec=n/a
`

func TestCollectRuntime(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/proc/net/tcp", netHeader)
	write(t, root+"/var/lib/docker/containers/"+dockerID+"/config.v2.json", `{"ID":"`+dockerID+`","Name":"/shop-app","RestartCount":3,`+
		`"Config":{"Image":"ghcr.io/example/shop:2.4.1","Env":["SECRET_KEY=s3cr3t"],"Cmd":["--token=abc"]},`+
		`"State":{"Running":true,"Paused":false,"Restarting":false,"Dead":false,"ExitCode":0,"StartedAt":"2026-11-08T09:00:00.123456789Z","FinishedAt":"0001-01-01T00:00:00Z","Health":{"Status":"healthy"}}}`)
	other := strings.Repeat("ab", 32)
	write(t, root+"/var/lib/docker/containers/"+other+"/config.v2.json", `{"Name":"/old-job","Config":{"Image":"busybox:1.36"},`+
		`"State":{"Running":false,"ExitCode":137,"StartedAt":"2026-11-01T08:00:00Z","FinishedAt":"2026-11-01T08:05:00Z"}}`)
	write(t, root+"/var/lib/docker/containers/broken/config.v2.json", `{kaputt`)
	f := &fakeExec{have: map[string]bool{"systemctl": true}, handler: func(argv []string, out io.Writer) error {
		if strings.Contains(strings.Join(argv, " "), "NextElapseUSecRealtime") {
			_, _ = io.WriteString(out, showTimers)
		} else {
			_, _ = io.WriteString(out, showServices)
		}
		return nil
	}}
	c := &Collector{Root: root, Exec: f, now: time.Now}
	rows := parseListUnits("nginx.service loaded active running nginx\nmariadb.service loaded active running MariaDB\n" +
		"cron.service loaded active exited Cron\nfoo.service loaded failed failed Foo\ncertbot.timer loaded active waiting Certbot\n" +
		"bogus.timer loaded inactive dead Bogus\nnot.timer not-found inactive dead x\n")
	now := time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC)
	rt := c.collectRuntime(context.Background(), rows, now)
	if len(rt.Services) != 2 || rt.Services[0].Unit != "mariadb.service" || rt.Services[1].Unit != "nginx.service" {
		t.Fatalf("Dienste: %+v", rt.Services)
	}
	n := rt.Services[1]
	if n.Sub != "running" || n.Since == nil || n.Since.Unix() != 1762600000 || n.MainPID == nil || *n.MainPID != 700 ||
		n.MemoryBytes == nil || *n.MemoryBytes != 52428800 || n.Restarts == nil || *n.Restarts != 2 || n.Enabled != "enabled" {
		t.Errorf("nginx: %+v", n)
	}
	if rt.Services[0].MemoryBytes != nil {
		t.Error("[not set] als Speicher übernommen")
	}
	// nur laufende Dienste (exited/failed nicht), systemctl show mit festen Argumenten
	for _, call := range f.calls {
		if call[0] != "systemctl" || call[1] != "show" || call[len(call)-1] == "cron.service" || strings.Contains(strings.Join(call, " "), "foo.service") {
			t.Errorf("Aufruf %v", call)
		}
	}
	if len(rt.Timers) != 2 || rt.Timers[1].Unit != "certbot.timer" || rt.Timers[1].Activates != "certbot.service" || !rt.Timers[1].Active ||
		rt.Timers[1].Next == nil || rt.Timers[1].Next.Unix() != 1762650000 || rt.Timers[1].Last == nil || rt.Timers[0].Activates != "" || rt.Timers[0].Next != nil {
		t.Errorf("Timer: %+v", rt.Timers)
	}
	if len(rt.Containers) != 2 {
		t.Fatalf("Container: %+v", rt.Containers)
	}
	shop, old := rt.Containers[0], rt.Containers[1]
	if shop.Name != "shop-app" || shop.Image != "ghcr.io/example/shop:2.4.1" || shop.State != "running" || shop.Health != "healthy" ||
		shop.RestartCount != 3 || shop.StartedAt == nil || !shop.StartedAt.Equal(time.Date(2026, 11, 8, 9, 0, 0, 0, time.UTC)) || shop.FinishedAt != nil || shop.ExitCode != nil {
		t.Errorf("shop-app: %+v", shop)
	}
	if old.Name != "old-job" || old.State != "exited" || old.ExitCode == nil || *old.ExitCode != 137 || old.FinishedAt == nil {
		t.Errorf("old-job: %+v", old)
	}
	b, _ := json.Marshal(rt)
	for _, bad := range []string{"s3cr3t", "abc", "$(id)"} {
		if strings.Contains(string(b), bad) {
			t.Fatalf("%q gemeldet", bad)
		}
	}
	// Prüfsumme ohne Speicher und Timer-Zeiten
	k := runtimeKey(rt)
	m := uint64(1)
	rt.Services[1].MemoryBytes = &m
	next := now.Add(time.Hour)
	rt.Timers[1].Next = &next
	rt.CollectedAt = now.Add(time.Minute)
	if runtimeKey(rt) != k {
		t.Error("Prüfsumme hängt von Speicher/Timer-Zeiten ab")
	}
	rt.Containers[0].State = "exited"
	if runtimeKey(rt) == k {
		t.Error("Zustandswechsel ändert die Prüfsumme nicht")
	}
}

func TestFitRuntime(t *testing.T) {
	rt := &api.RuntimeDetails{}
	for i := range 3000 {
		rt.Services = append(rt.Services, api.RunningService{Unit: fmt.Sprintf("svc-%d.service", i), Description: strings.Repeat("x", 150)})
	}
	fitRuntime(rt, maxRuntimeBytes)
	if b, _ := json.Marshal(rt); len(b) > maxRuntimeBytes || !rt.Truncated || len(rt.Services) == 0 {
		t.Fatalf("%d Bytes, %d Dienste", len(b), len(rt.Services))
	}
}
