package serverops

import (
	"context"
	"encoding/json"
	"io"
	"strings"
	"testing"
	"time"
)

const mdstatText = `Personalities : [raid1] [raid6] [raid5] [raid4] [linear] [multipath] [raid0] [raid10]
md2 : active raid1 nvme0n1p3[0] nvme1n1p3[1]
      965467456 blocks super 1.2 [2/2] [UU]
      bitmap: 3/8 pages [12KB], 65536KB chunk

md1 : active raid1 nvme1n1p2[1] nvme0n1p2[0](F)
      1046528 blocks super 1.2 [2/1] [_U]

md0 : active raid5 sdc1[3] sdb1[1] sda1[0]
      3906764800 blocks super 1.2 level 5, 512k chunk, algorithm 2 [3/3] [UUU]
      [=====>...............]  check = 27.3% (533600000/1953382400) finish=120.5min speed=196000K/sec

md3 : inactive sdd1[0](S)
      976630464 blocks super 1.2

unused devices: <none>
`

func TestParseMdstat(t *testing.T) {
	a := parseMdstat(mdstatText)
	if len(a) != 4 {
		t.Fatalf("%+v", a)
	}
	if a[0].Name != "md2" || a[0].Level != "raid1" || a[0].Status != "UU" || a[0].Degraded || strings.Join(a[0].Devices, ",") != "nvme0n1p3,nvme1n1p3" {
		t.Errorf("md2: %+v", a[0])
	}
	if !a[1].Degraded || a[1].Status != "_U" || a[1].Devices[1] != "nvme0n1p2 (ausgefallen)" {
		t.Errorf("md1: %+v", a[1])
	}
	if a[2].Degraded || a[2].SyncAction != "check" || a[2].SyncPercent == nil || *a[2].SyncPercent != 27.3 {
		t.Errorf("md0: %+v", a[2])
	}
	if !a[3].Degraded || a[3].State != "inactive" {
		t.Errorf("md3: %+v", a[3])
	}
	if len(parseMdstat("Personalities : \nunused devices: <none>\n")) != 0 {
		t.Error("ohne Arrays")
	}
}

func TestSmartDisk(t *testing.T) {
	ata := `{"smartctl":{"exit_status":0},"device":{"name":"/dev/sda","type":"sat"},"model_name":"WDC WD40EFRX","serial_number":"WD-GEHEIM123",
		"smart_status":{"passed":true},"temperature":{"current":34},"power_on_time":{"hours":31000},
		"ata_smart_attributes":{"table":[{"id":5,"raw":{"value":0}},{"id":197,"raw":{"value":8}},{"id":198,"raw":{"value":0}},{"id":9,"raw":{"value":31000}}]}}`
	d, ok := smartDisk("/dev/sda", ata)
	if !ok || d.Model != "WDC WD40EFRX" || *d.Passed != true || *d.TemperatureC != 34 || *d.Pending != 8 || *d.Reallocated != 0 || !diskFailing(d) {
		t.Fatalf("ATA: %+v", d)
	}
	b, _ := json.Marshal(d)
	if strings.Contains(string(b), "GEHEIM") {
		t.Fatal("Seriennummer gemeldet")
	}
	nvme := `{"smartctl":{"exit_status":0},"device":{"type":"nvme"},"model_name":"Samsung SSD 980","smart_status":{"passed":true},"temperature":{"current":41},
		"nvme_smart_health_information_log":{"percentage_used":7,"media_errors":0,"critical_warning":0}}`
	d, _ = smartDisk("/dev/nvme0", nvme)
	if *d.PercentUsed != 7 || *d.MediaErrors != 0 || diskFailing(d) {
		t.Fatalf("NVMe: %+v", d)
	}
	d, _ = smartDisk("/dev/sdb", `{"smartctl":{"exit_status":2},"device":{"type":"sat"},"power_mode":"STANDBY"}`)
	if !d.Standby || d.Passed != nil || diskFailing(d) {
		t.Fatalf("Standby: %+v", d)
	}
	d, _ = smartDisk("/dev/sdc", `{"smartctl":{"exit_status":8},"smart_status":{"passed":false}}`)
	if !diskFailing(d) {
		t.Fatal("FAILED nicht erkannt")
	}
	if _, ok := smartDisk("/dev/sdx", "kein json"); ok {
		t.Fatal("kaputte Ausgabe angenommen")
	}
}

func TestParseKernelLog(t *testing.T) {
	log := strings.Join([]string{
		`1762600000.123456 web1 kernel: Out of memory: Killed process 4242 (php-fpm8.2) total-vm:1234kB, anon-rss:999kB, UID:33 pgtables:1kB oom_score_adj:0`,
		`1762600100.000000 web1 kernel: Memory cgroup out of memory: Killed process 77 (node) total-vm:1kB`,
		`1762600200.000000 web1 kernel: php[1234]: segfault at 0 ip 00007f sp 00007ffd error 4 in libc.so.6[7f+1000]`,
		`1762600300.000000 web1 kernel: EXT4-fs error (device md2): ext4_find_entry:1455: inode #2: comm ls: reading directory lblock 0`,
		`1762600400.000000 web1 kernel: blk_update_request: I/O error, dev sdb, sector 123456 op 0x0:(READ) flags 0x0`,
		`1762600500.000000 web1 kernel: ata3.00: exception Emask 0x0 SAct 0x0 SErr 0x0 action 0x6 frozen`,
		`1762600600.000000 web1 kernel: XFS (sdc1): Corruption detected. Unmount and run xfs_repair`,
		`1762600700.000000 web1 kernel: e1000e: eth0 NIC Link is Up 1000 Mbps`,
		`kaputt`,
	}, "\n")
	k := parseKernelLog(log)
	want := map[string]int{"oom": 2, "segfault": 1, "fs": 2, "io": 1, "ata": 1}
	for kind, n := range want {
		if k.Counts[kind] != n {
			t.Errorf("%s: %d, erwartet %d", kind, k.Counts[kind], n)
		}
	}
	if len(k.Recent) != 7 || k.Recent[0].Kind != "fs" || k.Recent[0].Subject != "sdc1 (XFS)" || k.Recent[6].Subject != "php-fpm8.2" {
		t.Fatalf("%+v", k.Recent)
	}
	b, _ := json.Marshal(k)
	for _, bad := range []string{"total-vm", "ext4_find_entry", "sector", "UID", "libc"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
}

func TestCronWithoutCommands(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/etc/crontab", "SHELL=/bin/sh\nMAILTO=admin@example.org\n17 * * * * root cd / && run-parts --report /etc/cron.hourly\n@reboot root /usr/local/bin/start --token=GEHEIM\n")
	write(t, root+"/etc/cron.d/certbot", "# kommentar\n0 */12 * * * root test -x /usr/bin/certbot && certbot -q renew\n*/5 * * * * www-data php /var/www/cron.php\n")
	write(t, root+"/var/spool/cron/crontabs/kunde1", "*/15 * * * * /usr/bin/php -d memory_limit=1G /var/www/vhosts/shop/cron.php --pass=GEHEIM\n")
	write(t, root+"/etc/cron.daily/logrotate", "#!/bin/sh\n")
	write(t, root+"/etc/cron.daily/.placeholder", "")
	list, cut := collectCron(root)
	if cut || len(list) != 6 {
		t.Fatalf("%+v", list)
	}
	got := []string{}
	for _, e := range list {
		got = append(got, e.File+"|"+e.User+"|"+e.Schedule)
	}
	want := "/etc/crontab|root|17 * * * * /etc/crontab|root|@reboot /etc/cron.d/certbot|root|0 */12 * * * /etc/cron.d/certbot|www-data|*/5 * * * * " +
		"/var/spool/cron/crontabs/kunde1|kunde1|*/15 * * * * /etc/cron.daily/logrotate|root|@daily"
	if strings.Join(got, " ") != want {
		t.Fatalf("%s", strings.Join(got, " "))
	}
	b, _ := json.Marshal(list)
	for _, bad := range []string{"GEHEIM", "certbot -q", "admin@example.org", "php", "run-parts"} {
		if strings.Contains(string(b), bad) {
			t.Errorf("%q gemeldet", bad)
		}
	}
}

func TestTimeMailSSHFail2banParsing(t *testing.T) {
	ntp, synced := parseTimedatectl("Timezone=Europe/Berlin\nNTP=yes\nNTPSynchronized=no\n")
	if !*ntp || *synced {
		t.Fatal("timedatectl")
	}
	for in, want := range map[string]float64{"       Offset: -1.234ms\n": -0.001234, "Offset: +250us": 0.00025, "Offset: 2s": 2} {
		if v := parseTimesyncOffset(in); v == nil || (*v-want) > 1e-9 || (want-*v) > 1e-9 {
			t.Errorf("%q → %v", in, v)
		}
	}
	off, ok := parseChronyTracking("C0A80101,192.0.2.1,3,1762600000.1,-0.000012345,0.0001,0.0002,-12.3,0.1,0.01,0.001,0.002,64.0,Normal\n")
	if off == nil || *off != -0.000012345 || !*ok {
		t.Fatal("chrony")
	}
	q := parsePostqueue(`{"queue_name":"deferred","queue_id":"4F1","sender":"a@example.org","recipients":[{"address":"b@example.org"}]}
{"queue_name":"active","queue_id":"4F2","sender":"x@example.org"}
{"queue_name":"deferred","queue_id":"4F3"}
kaputt`)
	if q.Total != 3 || *q.Deferred != 2 || *q.Active != 1 || *q.Hold != 0 {
		t.Fatalf("%+v", q)
	}
	if b, _ := json.Marshal(q); strings.Contains(string(b), "example.org") {
		t.Fatal("Adresse gemeldet")
	}
	s := countSSH(`Failed password for root from 203.0.113.9 port 4242 ssh2
Invalid user admin from 203.0.113.9 port 4243
Failed password for invalid user admin from 203.0.113.9 port 4243 ssh2
Accepted publickey for deploy from 198.51.100.2 port 5000 ssh2: ED25519 SHA256:x
Disconnected from 203.0.113.9 port 4242 [preauth]`)
	if s.Failed != 2 || s.InvalidUsers != 1 || s.Accepted != 1 {
		t.Fatalf("%+v", s)
	}
	j := parseFail2ban("sshd", "Status for the jail: sshd\n|- Filter\n|  |- Currently failed:\t3\n|  |- Total failed:\t120\n|  `- File list:\t/var/log/auth.log\n`- Actions\n   |- Currently banned:\t2\n   |- Total banned:\t17\n   `- Banned IP list:\t203.0.113.9 198.51.100.7\n")
	if j.CurrentlyFailed != 3 || j.TotalFailed != 120 || j.CurrentlyBanned != 2 || j.TotalBanned != 17 {
		t.Fatalf("%+v", j)
	}
}

func TestTickSystem(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/proc/mdstat", mdstatText)
	write(t, root+"/etc/postfix/main.cf", "")
	write(t, root+"/etc/crontab", "17 * * * * root run-parts /etc/cron.hourly\n")
	f := &fakeExec{have: map[string]bool{"smartctl": true, "journalctl": true, "timedatectl": true, "postqueue": true, "fail2ban-client": true},
		handler: func(argv []string, out io.Writer) error {
			cmd := strings.Join(argv, " ")
			switch {
			case cmd == "smartctl --scan -j":
				_, _ = io.WriteString(out, `{"devices":[{"name":"/dev/sda","type":"sat"},{"name":"/dev/sda; rm -rf /","type":"x"}]}`)
			case strings.HasPrefix(cmd, "smartctl -H -A -j -n standby /dev/sda"):
				_, _ = io.WriteString(out, `{"smartctl":{"exit_status":8},"smart_status":{"passed":false},"model_name":"X"}`)
			case strings.Contains(cmd, "journalctl") && strings.Contains(cmd, "-k"):
				_, _ = io.WriteString(out, "1762600000.0 h kernel: Out of memory: Killed process 1 (mysqld) x\n")
			case strings.Contains(cmd, "journalctl"):
				_, _ = io.WriteString(out, "Failed password for root from 203.0.113.9 port 1 ssh2\n")
			case cmd == "timedatectl show":
				_, _ = io.WriteString(out, "NTP=yes\nNTPSynchronized=yes\n")
			case cmd == "timedatectl timesync-status":
				_, _ = io.WriteString(out, "Offset: +3.5ms\n")
			case cmd == "postqueue -j":
				_, _ = io.WriteString(out, `{"queue_name":"deferred"}`+"\n")
			case cmd == "fail2ban-client status":
				_, _ = io.WriteString(out, "Status\n|- Number of jail:\t1\n`- Jail list:\tsshd, bad;jail\n")
			case cmd == "fail2ban-client status sshd":
				_, _ = io.WriteString(out, "Currently banned:\t1\nTotal banned:\t4\nBanned IP list:\t203.0.113.9\n")
			}
			return nil
		}}
	c := &Collector{Root: root, Exec: f, now: func() time.Time { return time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC) }}
	c.TickSystem(context.Background())
	h, st := c.system, c.storage
	if h == nil || len(h.Raid) != 4 || len(h.Disks) != 1 || h.Kernel.Counts["oom"] != 1 || h.TimeSync.Source != "timesyncd" || !*h.TimeSync.Synchronized ||
		*h.TimeSync.OffsetSeconds != 0.0035 || h.MailQueue.Total != 1 || h.SSH.Failed != 1 || len(h.Fail2ban) != 1 || h.Fail2ban[0].TotalBanned != 4 || len(h.Cron) != 1 {
		t.Fatalf("%+v", h)
	}
	if strings.Join(st.RaidDegraded, ",") != "md1,md3" || strings.Join(st.SmartFailing, ",") != "sda" {
		t.Fatalf("Kurzfassung: %+v", st)
	}
	for _, call := range f.calls {
		if strings.Contains(strings.Join(call, " "), ";") {
			t.Errorf("unsicherer Aufruf %v", call)
		}
	}
	b, _ := json.Marshal(h)
	if strings.Contains(string(b), "203.0.113.9") {
		t.Fatal("Adresse gemeldet")
	}
	// Details enthalten den Stand
	c.buildDetails(c.clock())
	if c.details.System == nil || len(c.details.System.Raid) != 4 {
		t.Fatal("Details ohne System")
	}
	if rep, _ := c.Report(); rep == nil || rep.Storage == nil || len(rep.Storage.RaidDegraded) != 2 {
		t.Fatalf("ops.storage: %+v", rep)
	}
}
