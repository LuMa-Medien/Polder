package metrics

import (
	"errors"
	"os"
	"path/filepath"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

// writeProc legt ein Fake-/proc an.
func writeProc(t *testing.T, files map[string]string) string {
	t.Helper()
	root := t.TempDir()
	for name, content := range files {
		p := filepath.Join(root, name)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	return root
}

const fakeMounts = `sysfs /sys sysfs rw 0 0
proc /proc proc rw 0 0
udev /dev devtmpfs rw 0 0
tmpfs /run tmpfs rw 0 0
/dev/sda1 / ext4 rw,relatime 0 0
/dev/sda1 /var/lib/docker/overlay2/x/merged ext4 rw 0 0
overlay /var/lib/docker/overlay2/y/merged overlay rw 0 0
/dev/sda2 /srv/data btrfs rw,subvol=/data 0 0
/dev/sda2 /srv/data/backup btrfs rw,subvol=/backup 0 0
/dev/loop0 /snap/core/1 squashfs ro 0 0
systemd-1 /mnt/files autofs rw 0 0
//u123456-sub1.your-storagebox.de/u123456-sub1 /mnt/files cifs rw 0 0
u123456-sub2@backupbox:/home /mnt/mit\040leer fuse.sshfs rw 0 0
nas:/export /mnt/nas nfs4 rw 0 0
tmpfs /tmp tmpfs rw 0 0
`

func TestProcParsers(t *testing.T) {
	root := writeProc(t, map[string]string{
		"stat": "cpu  100 5 50 800 20 1 2 3 7 0\ncpu0 50 2 25 400 10 0 1 1 0 0\ncpu1 50 3 25 400 10 1 1 2 0 0\nintr 1 2 3\n",
		"meminfo": "MemTotal:        4000000 kB\nMemFree:          500000 kB\nMemAvailable:    1000000 kB\nBuffers:  1 kB\n" +
			"SwapTotal:       2000000 kB\nSwapFree:        1500000 kB\n",
		"net/dev": "Inter-|   Receive                                                |  Transmit\n" +
			" face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed\n" +
			"    lo: 9999 1 0 0 0 0 0 0 9999 1 0 0 0 0 0 0\n" +
			"  eth0: 1000 10 0 0 0 0 0 0 2000 20 0 0 0 0 0 0\n" +
			"  ens4: 500 10 0 0 0 0 0 0 700 20 0 0 0 0 0 0\n" +
			"docker0: 77777 1 0 0 0 0 0 0 77777 1 0 0 0 0 0 0\n" +
			"vethab12: 66666 1 0 0 0 0 0 0 66666 1 0 0 0 0 0 0\n" +
			"br-1234: 55555 1 0 0 0 0 0 0 55555 1 0 0 0 0 0 0\n",
		"diskstats": "   8       0 sda 100 0 2000 0 50 0 4000 0 0 0 0\n" +
			"   8       1 sda1 100 0 2000 0 50 0 4000 0 0 0 0\n" +
			" 259       0 nvme0n1 1 0 10 0 1 0 20 0 0 0 0\n" +
			"   7       0 loop0 1 0 99999 0 1 0 99999 0 0 0 0\n" +
			" 253       0 dm-0 1 0 99999 0 1 0 99999 0 0 0 0\n",
		"loadavg":     "0.40 0.30 0.20 1/180 1234\n",
		"uptime":      "123456.78 200000.00\n",
		"self/mounts": fakeMounts,
		"1/stat":      "x", "42/stat": "x", "acpi/x": "x", "self/x": "x",
	})
	p := procFS{root: root}

	total, idle, cores, err := p.cpu()
	if err != nil || total != 100+5+50+800+20+1+2+3 || idle != 820 || cores != 2 {
		t.Fatalf("cpu = %d %d %d %v", total, idle, cores, err)
	}
	m, err := p.memory()
	if err != nil || m.total != 4000000*1024 || m.used != 3000000*1024 || !m.swapOK || m.swapTotal != 2000000*1024 || m.swapUsed != 500000*1024 {
		t.Fatalf("memory = %+v %v", m, err)
	}
	rx, tx, err := p.network()
	if err != nil || rx != 1500 || tx != 2700 {
		t.Fatalf("network = %d %d %v (lo/docker/veth/br- müssen fehlen)", rx, tx, err)
	}
	rd, wr, err := p.disk()
	if err != nil || rd != (2000+10)*512 || wr != (4000+20)*512 {
		t.Fatalf("disk = %d %d %v (nur ganze Datenträger)", rd, wr, err)
	}
	l, err := p.load()
	if err != nil || len(l) != 3 || l[0] != 0.4 || l[2] != 0.2 {
		t.Fatalf("load = %v %v", l, err)
	}
	if u, err := p.uptime(); err != nil || u != 123456 {
		t.Fatalf("uptime = %d %v", u, err)
	}
	if n, err := p.processes(); err != nil || n != 2 {
		t.Fatalf("processes = %d %v", n, err)
	}

	ms, err := p.mounts()
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, mt := range ms {
		got = append(got, mt.point+"|"+mt.fsType)
	}
	want := []string{"/|ext4", "/mnt/nas|nfs4", "/srv/data|btrfs", "/mnt/files|cifs", "/mnt/mit leer|fuse.sshfs"}
	if len(got) != len(want) {
		t.Fatalf("mounts = %v, erwartet %v", got, want)
	}
	for i := range want {
		if got[i] != want[i] {
			t.Fatalf("mounts = %v, erwartet %v", got, want)
		}
	}
}

func TestProcMemoryWithoutMemAvailable(t *testing.T) {
	root := writeProc(t, map[string]string{"meminfo": "MemTotal: 1000 kB\nMemFree: 100 kB\nBuffers: 50 kB\nCached: 250 kB\n"})
	m, err := procFS{root: root}.memory()
	if err != nil || m.used != 600*1024 || m.swapOK {
		t.Fatalf("memory = %+v %v", m, err)
	}
	if _, err := (procFS{root: t.TempDir()}).memory(); err == nil {
		t.Fatal("fehlende Datei muss Fehler liefern")
	}
}

func TestDetectStorageBox(t *testing.T) {
	cases := []struct {
		source, fsType, account, sub, host string
	}{
		{"//u123456-sub1.your-storagebox.de/u123456-sub1", "cifs", "u123456", "u123456-sub1", "u123456-sub1.your-storagebox.de"},
		{"//U123456.Your-StorageBox.de/backup", "smb3", "u123456", "", "u123456.your-storagebox.de"},
		{`\\u42-sub3.your-storagebox.de\backup`, "smb", "u42", "u42-sub3", "u42-sub3.your-storagebox.de"},
		{"u777@u777.your-storagebox.de:/home", "fuse.sshfs", "u777", "", "u777.your-storagebox.de"},
		{"u777-sub2@backupbox:/", "fuse.sshfs", "u777", "u777-sub2", "u777-sub2.your-storagebox.de"},
		{"https://u9.your-storagebox.de/", "fuse", "u9", "", "u9.your-storagebox.de"},
		{"u9.your-storagebox.de:/data", "nfs4", "u9", "", "u9.your-storagebox.de"},
		{"u777-sub2@backupbox:/", "cifs", "", "", ""},
		{"//nas.local/share", "cifs", "", "", ""},
		{"//xu1.your-storagebox.de.evil/x", "cifs", "", "", ""},
		{"/dev/sda1", "ext4", "", "", ""},
	}
	for _, c := range cases {
		id := DetectStorageBox(c.source, c.fsType)
		if c.account == "" {
			if id != nil {
				t.Errorf("%q: keine Storage Box erwartet, bekam %+v", c.source, id)
			}
			continue
		}
		if id == nil || id.Account != c.account || id.Host != c.host || (c.sub == "") != (id.SubAccount == nil) || (id.SubAccount != nil && *id.SubAccount != c.sub) {
			t.Errorf("%q: %+v, erwartet %s/%s/%s", c.source, id, c.account, c.sub, c.host)
		}
	}
}

// fakeSource liefert vorgegebene Zähler; statfs kann für einzelne Mounts hängen.
type fakeSource struct {
	mu           sync.Mutex
	cpuTotal     uint64
	cpuIdle      uint64
	rx, tx       uint64
	memUsed      uint64
	mounts_      []mount
	hang         chan struct{}
	statfsCalls  atomic.Int32
	noCPU, noNet bool
}

func (f *fakeSource) cpu() (uint64, uint64, int, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.noCPU {
		return 0, 0, 0, errUnsupported
	}
	return f.cpuTotal, f.cpuIdle, 4, nil
}
func (f *fakeSource) memory() (memInfo, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	return memInfo{total: 1000, used: f.memUsed, swapOK: true, swapTotal: 100, swapUsed: 10}, nil
}
func (f *fakeSource) network() (uint64, uint64, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.noNet {
		return 0, 0, errUnsupported
	}
	return f.rx, f.tx, nil
}
func (f *fakeSource) disk() (uint64, uint64, error) { return 0, 0, errUnsupported }
func (f *fakeSource) load() ([]float64, error)      { return []float64{1.234, 1, 0.5}, nil }
func (f *fakeSource) uptime() (int64, error)        { return 77, nil }
func (f *fakeSource) processes() (int, error)       { return 0, errUnsupported }
func (f *fakeSource) mounts() ([]mount, error)      { return f.mounts_, nil }
func (f *fakeSource) statfs(path string) (fsUsage, error) {
	f.statfsCalls.Add(1)
	if path == "/mnt/hang" {
		<-f.hang
	}
	if path == "/kaputt" {
		return fsUsage{}, errors.New("EIO")
	}
	return fsUsage{total: 1000, used: 250, inodesTotal: 10, inodesUsed: 1, inodesOK: true}, nil
}

// step setzt die Zähler und tastet zum Zeitpunkt now ab.
func (f *fakeSource) step(s *Sampler, clock *time.Time, d time.Duration, cpuBusy, cpuIdle, rx, tx, mem uint64) {
	f.mu.Lock()
	f.cpuTotal += cpuBusy + cpuIdle
	f.cpuIdle += cpuIdle
	f.rx += rx
	f.tx += tx
	f.memUsed = mem
	f.mu.Unlock()
	*clock = clock.Add(d)
	s.Sample()
}

func newFake() (*fakeSource, *Sampler, *time.Time) {
	f := &fakeSource{hang: make(chan struct{})}
	s := newSampler(f)
	clock := time.Date(2026, 10, 1, 12, 0, 0, 0, time.UTC)
	s.now = func() time.Time { return clock }
	return f, s, &clock
}

func TestSamplerAverageAndMax(t *testing.T) {
	f, s, clock := newFake()
	s.Sample()                                               // Ausgangsstand
	f.step(s, clock, 5*time.Second, 10, 90, 5000, 500, 400)  // 10 %, 1000 B/s
	f.step(s, clock, 5*time.Second, 50, 50, 15000, 500, 600) // 50 %, 3000 B/s
	f.step(s, clock, 10*time.Second, 0, 0, 0, 0, 500)        // CPU-Zähler unverändert: keine CPU-Abtastung
	*clock = clock.Add(time.Second)
	m := s.Collect()
	if m.IntervalSeconds != 21 {
		t.Fatalf("intervalSeconds = %d", m.IntervalSeconds)
	}
	if m.CPU == nil || m.CPU.Percent != 30 || m.CPU.Max != 50 || m.CPU.Cores != 4 {
		t.Fatalf("cpu = %+v", m.CPU)
	}
	if m.Network == nil || m.Network.RxBps != 1333 || m.Network.MaxRxBps != 3000 || m.Network.MaxTxBps != 100 {
		t.Fatalf("network = %+v", m.Network)
	}
	if m.Memory == nil || m.Memory.TotalBytes != 1000 || m.Memory.UsedBytes != 375 || m.Memory.MaxUsedBytes != 600 || *m.Memory.SwapUsedBytes != 10 {
		t.Fatalf("memory = %+v", m.Memory)
	}
	if m.Disk != nil || m.ProcessCount != nil {
		t.Fatalf("nicht gelieferte Werte müssen fehlen: %+v %+v", m.Disk, m.ProcessCount)
	}
	if len(m.Load) != 3 || m.Load[0] != 1.23 || *m.UptimeSeconds != 77 {
		t.Fatalf("load/uptime = %v %v", m.Load, m.UptimeSeconds)
	}

	// neues Intervall: Werte beginnen von vorn; Zähler-Rücksprung wird ausgelassen
	f.mu.Lock()
	f.rx = 0
	f.mu.Unlock()
	*clock = clock.Add(5 * time.Second)
	s.Sample()
	f.step(s, clock, 5*time.Second, 1, 1, 50, 50, 100)
	m = s.Collect()
	if m.IntervalSeconds != 10 || m.CPU.Max != 50 || m.CPU.Percent != 50 || m.Network.RxBps != 10 {
		t.Fatalf("zweites Intervall: %d %+v %+v", m.IntervalSeconds, m.CPU, m.Network)
	}
	// ohne Abtastung: keine Raten, Speicher als Momentwert
	m = s.Collect()
	if m.CPU != nil || m.Network != nil || m.Memory == nil || m.Memory.UsedBytes != 100 || m.IntervalSeconds < 1 {
		t.Fatalf("ohne Abtastung: %+v", m)
	}
}

func TestHangingFilesystemDoesNotBlock(t *testing.T) {
	f, s, _ := newFake()
	s.StatfsTimeout = 200 * time.Millisecond
	f.mounts_ = []mount{
		{point: "/", source: "/dev/sda1", fsType: "ext4"},
		{point: "/mnt/hang", source: "//u1-sub1.your-storagebox.de/u1-sub1", fsType: "cifs"},
		{point: "/kaputt", source: "/dev/sdb1", fsType: "xfs"},
		{point: "/mnt/box", source: "//u1-sub2.your-storagebox.de/u1-sub2", fsType: "cifs"},
	}
	start := time.Now()
	m := s.Collect()
	if d := time.Since(start); d > 2*time.Second {
		t.Fatalf("Collect blockiert %v", d)
	}
	if len(m.Filesystems) != 2 || m.Filesystems[0].Mount != "/" || m.Filesystems[1].Mount != "/mnt/box" {
		t.Fatalf("filesystems = %+v", m.Filesystems)
	}
	fs := m.Filesystems[1]
	if fs.StorageBox == nil || fs.StorageBox.Account != "u1" || *fs.StorageBox.SubAccount != "u1-sub2" || fs.TotalBytes != 1000 || fs.UsedBytes != 250 || *fs.InodesUsed != 1 {
		t.Fatalf("storage box = %+v", fs)
	}
	if m.Filesystems[0].StorageBox != nil {
		t.Fatal("lokaler Datenträger ist keine Storage Box")
	}
	// zweite Meldung: der hängende Aufruf läuft noch → kein weiterer Aufruf, keine Wartezeit
	calls := f.statfsCalls.Load()
	start = time.Now()
	m = s.Collect()
	if d := time.Since(start); d > 150*time.Millisecond {
		t.Fatalf("zweite Meldung wartet erneut auf das hängende Laufwerk: %v", d)
	}
	if got := f.statfsCalls.Load() - calls; got != 3 || len(m.Filesystems) != 2 {
		t.Fatalf("statfs-Aufrufe %d, filesystems %d", got, len(m.Filesystems))
	}
	// Laufwerk antwortet wieder → beim nächsten Mal dabei
	close(f.hang)
	deadline := time.Now().Add(2 * time.Second)
	for {
		s.mu.Lock()
		pending := len(s.pending)
		s.mu.Unlock()
		if pending == 0 || time.Now().After(deadline) {
			break
		}
		time.Sleep(5 * time.Millisecond)
	}
	if m = s.Collect(); len(m.Filesystems) != 3 {
		t.Fatalf("nach Erholung: %+v", m.Filesystems)
	}
}

func TestFilesystemLimit(t *testing.T) {
	f, s, _ := newFake()
	for i := 0; i < 60; i++ {
		f.mounts_ = append(f.mounts_, mount{point: "/m" + string(rune('A'+i)), source: "x", fsType: "ext4"})
	}
	if m := s.Collect(); len(m.Filesystems) != MaxFilesystems {
		t.Fatalf("%d Dateisysteme", len(m.Filesystems))
	}
}

func TestLastFilesystemsAndNetworkType(t *testing.T) {
	f, s, _ := newFake()
	if len(s.LastFilesystems()) != 0 {
		t.Fatal("vor dem ersten Collect leer")
	}
	f.mounts_ = []mount{{point: "/", source: "/dev/sda1", fsType: "ext4"}, {point: "/nas", source: "h:/x", fsType: "nfs4"}}
	m := s.Collect()
	if got := s.LastFilesystems(); len(got) != 2 || len(m.Filesystems) != 2 || got[1].Mount != "/nas" {
		t.Fatalf("%+v", got)
	}
	for typ, want := range map[string]bool{"nfs4": true, "CIFS": true, "fuse.sshfs": true, "fuse.rclone": true, "ext4": false, "fuseblk": false, "zfs": false, "": false} {
		if IsNetworkFs(typ) != want {
			t.Errorf("%q: %v", typ, !want)
		}
	}
}

func TestPlatformSourceSmoke(t *testing.T) {
	// Auf dem Testrechner: Collect liefert ohne Fehler eine Meldung (Werte je nach Plattform)
	s := New()
	s.Sample()
	m := s.Collect()
	if m == nil || m.IntervalSeconds < 1 || m.Filesystems == nil {
		t.Fatalf("Collect = %+v", m)
	}
}
