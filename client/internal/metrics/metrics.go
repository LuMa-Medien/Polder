// Package metrics sammelt die Messwerte fürs Dashboard (API „Dashboard: Auslastung von Servern
// und Storage Boxen“): CPU, Load, Arbeitsspeicher, Netzwerk, Datenträger-Durchsatz, Laufzeit,
// Prozesse und Dateisysteme samt Erkennung von Hetzner Storage Boxen.
//
// Geringe Last: Alle 5 s werden nur Zähler aus dem Kernel gelesen (Linux: /proc, Windows/macOS:
// Systemaufrufe ohne CGO); Mittel und Maximum laufen bis zur nächsten Meldung mit. Dateisysteme
// werden nur beim Melden gemessen, jedes mit Zeitlimit: Ein hängendes Netzlaufwerk (CIFS, NFS,
// SSHFS) blockiert weder den Heartbeat noch die übrigen Messungen und wird erst wieder gefragt,
// wenn sein letzter Aufruf zurückgekehrt ist.
package metrics

import (
	"context"
	"errors"
	"math"
	"sort"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// errUnsupported: Wert gibt es auf dieser Plattform nicht.
var errUnsupported = errors.New("auf dieser Plattform nicht verfügbar")

// MaxFilesystems: höchstens so viele Dateisysteme je Meldung (Vertrag).
const MaxFilesystems = 50

// memInfo: Arbeitsspeicher und Auslagerung in Bytes (swapOK = Auslagerung bekannt).
type memInfo struct {
	total, used         uint64
	swapTotal, swapUsed uint64
	swapOK              bool
}

// mount ist ein Kandidat für die Dateisystem-Liste.
type mount struct {
	point, source, fsType string
}

// fsUsage: Belegung laut statfs.
type fsUsage struct {
	total, used             uint64
	inodesTotal, inodesUsed uint64
	inodesOK                bool
}

// source liefert die Rohwerte einer Plattform. Zähler steigen monoton (Raten bildet der Sampler).
type source interface {
	cpu() (total, idle uint64, cores int, err error)
	memory() (memInfo, error)
	network() (rx, tx uint64, err error)
	disk() (read, write uint64, err error)
	load() ([]float64, error)
	uptime() (int64, error)
	processes() (int, error)
	mounts() ([]mount, error)
	// statfs darf bei Netzlaufwerken hängen; der Sampler ruft es mit Zeitlimit auf.
	statfs(path string) (fsUsage, error)
}

// stat führt Mittel und Maximum mit.
type stat struct {
	sum, max float64
	n        int
}

func (s *stat) add(v float64) {
	if s.n == 0 || v > s.max {
		s.max = v
	}
	s.sum += v
	s.n++
}

func (s stat) avg() float64 { return s.sum / float64(s.n) }

type accum struct{ cpu, mem, rx, tx, rd, wr stat }

// counters ist der letzte Stand der Zähler.
type counters struct {
	at                time.Time
	cpuTotal, cpuIdle uint64
	cpuOK             bool
	rx, tx            uint64
	netOK             bool
	rd, wr            uint64
	diskOK            bool
}

// Sampler tastet in festem Takt ab und liefert mit Collect die Werte seit dem letzten Collect.
type Sampler struct {
	// Interval: Abtastung (Standard 5 s).
	Interval time.Duration
	// StatfsTimeout: Zeitlimit für alle Dateisysteme einer Meldung zusammen (Standard 2 s).
	StatfsTimeout time.Duration

	src source
	now func() time.Time

	mu      sync.Mutex
	prev    counters
	acc     accum
	cores   int
	since   time.Time
	pending map[string]bool  // Mountpunkte mit noch laufendem statfs
	lastFs  []api.Filesystem // Dateisysteme der letzten Collect-Messung
}

// New liefert einen Sampler für dieses System.
func New() *Sampler { return newSampler(platformSource()) }

func newSampler(src source) *Sampler {
	return &Sampler{Interval: 5 * time.Second, StatfsTimeout: 2 * time.Second, src: src, now: time.Now, pending: map[string]bool{}}
}

// BootTime: Startzeit des Rechners (jetzt − Laufzeit, auf die Sekunde; schwankt um ±1 s); false ohne Laufzeit.
func (s *Sampler) BootTime() (time.Time, bool) {
	u, err := s.src.uptime()
	if err != nil || u < 0 {
		return time.Time{}, false
	}
	return s.now().Add(-time.Duration(u) * time.Second).UTC().Truncate(time.Second), true
}

// Run tastet ab, bis ctx endet.
func (s *Sampler) Run(ctx context.Context) {
	s.Sample()
	t := time.NewTicker(s.Interval)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			s.Sample()
		}
	}
}

// Sample liest die Zähler einmal und rechnet die Raten seit der letzten Abtastung ein.
func (s *Sampler) Sample() {
	now := s.now()
	var c counters
	c.at = now
	var cores int
	if total, idle, n, err := s.src.cpu(); err == nil {
		c.cpuTotal, c.cpuIdle, c.cpuOK, cores = total, idle, true, n
	}
	if rx, tx, err := s.src.network(); err == nil {
		c.rx, c.tx, c.netOK = rx, tx, true
	}
	if rd, wr, err := s.src.disk(); err == nil {
		c.rd, c.wr, c.diskOK = rd, wr, true
	}
	mem, memErr := s.src.memory()

	s.mu.Lock()
	defer s.mu.Unlock()
	if s.since.IsZero() {
		s.since = now
	}
	if cores > 0 {
		s.cores = cores
	}
	if memErr == nil && mem.total > 0 {
		s.acc.mem.add(float64(mem.used))
	}
	p := s.prev
	s.prev = c
	secs := now.Sub(p.at).Seconds()
	if p.at.IsZero() || secs <= 0 {
		return
	}
	if c.cpuOK && p.cpuOK && c.cpuTotal > p.cpuTotal && c.cpuIdle >= p.cpuIdle {
		dt, di := float64(c.cpuTotal-p.cpuTotal), float64(c.cpuIdle-p.cpuIdle)
		s.acc.cpu.add(clamp((dt-di)/dt*100, 0, 100))
	}
	// Zähler zurückgesetzt (Schnittstelle neu, Überlauf): diese Abtastung auslassen
	if c.netOK && p.netOK && c.rx >= p.rx && c.tx >= p.tx {
		s.acc.rx.add(float64(c.rx-p.rx) / secs)
		s.acc.tx.add(float64(c.tx-p.tx) / secs)
	}
	if c.diskOK && p.diskOK && c.rd >= p.rd && c.wr >= p.wr {
		s.acc.rd.add(float64(c.rd-p.rd) / secs)
		s.acc.wr.add(float64(c.wr-p.wr) / secs)
	}
}

// Collect liefert Mittel/Maximum seit dem letzten Collect und die Momentwerte (Load, Laufzeit,
// Dateisysteme) und beginnt ein neues Intervall.
func (s *Sampler) Collect() *api.Metrics {
	now := s.now()
	s.mu.Lock()
	acc, since, cores := s.acc, s.since, s.cores
	s.acc, s.since = accum{}, now
	s.mu.Unlock()

	interval := int(math.Round(now.Sub(since).Seconds()))
	if since.IsZero() || interval < 1 {
		interval = max(1, int(s.Interval/time.Second))
	}
	m := &api.Metrics{SampledAt: now.UTC().Truncate(time.Second), IntervalSeconds: min(interval, 3600), Filesystems: []api.Filesystem{}}
	if acc.cpu.n > 0 {
		m.CPU = &api.CPUMetrics{Percent: round(acc.cpu.avg(), 1), Max: round(acc.cpu.max, 1), Cores: cores}
	}
	if mem, err := s.src.memory(); err == nil && mem.total > 0 {
		used, maxUsed := mem.used, mem.used
		if acc.mem.n > 0 {
			used, maxUsed = uint64(acc.mem.avg()), uint64(acc.mem.max)
		}
		mm := &api.MemoryMetrics{TotalBytes: mem.total, UsedBytes: min(used, mem.total), MaxUsedBytes: min(max(maxUsed, used), mem.total)}
		if mem.swapOK && mem.swapUsed <= mem.swapTotal {
			st, su := mem.swapTotal, mem.swapUsed
			mm.SwapTotalBytes, mm.SwapUsedBytes = &st, &su
		}
		m.Memory = mm
	}
	if acc.rx.n > 0 {
		m.Network = &api.NetworkMetrics{RxBps: math.Round(acc.rx.avg()), TxBps: math.Round(acc.tx.avg()),
			MaxRxBps: math.Round(acc.rx.max), MaxTxBps: math.Round(acc.tx.max)}
	}
	if acc.rd.n > 0 {
		m.Disk = &api.DiskMetrics{ReadBps: math.Round(acc.rd.avg()), WriteBps: math.Round(acc.wr.avg())}
	}
	if l, err := s.src.load(); err == nil && len(l) == 3 {
		m.Load = []float64{round(l[0], 2), round(l[1], 2), round(l[2], 2)}
	}
	if u, err := s.src.uptime(); err == nil && u >= 0 {
		m.UptimeSeconds = &u
	}
	if n, err := s.src.processes(); err == nil && n > 0 {
		m.ProcessCount = &n
	}
	m.Filesystems = s.filesystems()
	s.mu.Lock()
	s.lastFs = m.Filesystems
	s.mu.Unlock()
	return m
}

// LastFilesystems liefert die Dateisysteme der letzten Messung (Collect); die Liste wird nicht verändert.
func (s *Sampler) LastFilesystems() []api.Filesystem {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.lastFs
}

// filesystems misst alle Kandidaten parallel mit gemeinsamem Zeitlimit. Mountpunkte, deren
// letzter Aufruf noch hängt, werden übersprungen (kein Stapeln hängender Aufrufe).
func (s *Sampler) filesystems() []api.Filesystem {
	mounts, err := s.src.mounts()
	if err != nil {
		return []api.Filesystem{}
	}
	if len(mounts) > MaxFilesystems {
		mounts = mounts[:MaxFilesystems]
	}
	type result struct {
		i   int
		u   fsUsage
		err error
	}
	ch := make(chan result, len(mounts))
	started := 0
	for i, mt := range mounts {
		s.mu.Lock()
		busy := s.pending[mt.point]
		if !busy {
			s.pending[mt.point] = true
		}
		s.mu.Unlock()
		if busy {
			continue
		}
		started++
		go func(i int, point string) {
			u, err := s.src.statfs(point)
			s.mu.Lock()
			delete(s.pending, point)
			s.mu.Unlock()
			ch <- result{i, u, err}
		}(i, mt.point)
	}
	usage := make(map[int]fsUsage, started)
	timeout := time.NewTimer(s.StatfsTimeout)
	defer timeout.Stop()
wait:
	for n := 0; n < started; n++ {
		select {
		case r := <-ch:
			if r.err == nil && r.u.total > 0 && r.u.used <= r.u.total {
				usage[r.i] = r.u
			}
		case <-timeout.C:
			break wait
		}
	}
	out := []api.Filesystem{}
	for i, mt := range mounts {
		u, ok := usage[i]
		if !ok {
			continue
		}
		f := api.Filesystem{Mount: mt.point, FsType: mt.fsType, Source: mt.source, TotalBytes: u.total, UsedBytes: u.used,
			StorageBox: DetectStorageBox(mt.source, mt.fsType)}
		if u.inodesOK && u.inodesUsed <= u.inodesTotal {
			it, iu := u.inodesTotal, u.inodesUsed
			f.InodesTotal, f.InodesUsed = &it, &iu
		}
		out = append(out, f)
	}
	return out
}

// sortMounts ordnet nach Mountpunkt („/“ zuerst) und entfernt doppelte lokale Datenträger
// (Bind-Mounts, btrfs-Subvolumes: gleiche Quelle unter /dev → nur der kürzeste Mountpunkt).
func sortMounts(ms []mount) []mount {
	sort.SliceStable(ms, func(i, j int) bool {
		if len(ms[i].point) != len(ms[j].point) {
			return len(ms[i].point) < len(ms[j].point)
		}
		return ms[i].point < ms[j].point
	})
	seenPoint := map[string]bool{}
	seenDev := map[string]bool{}
	out := ms[:0]
	for _, m := range ms {
		if seenPoint[m.point] {
			continue
		}
		seenPoint[m.point] = true
		if isDevice(m.source) {
			if seenDev[m.source] {
				continue
			}
			seenDev[m.source] = true
		}
		out = append(out, m)
	}
	return out
}

func isDevice(src string) bool { return len(src) > 5 && src[:5] == "/dev/" }

func clamp(v, lo, hi float64) float64 { return math.Max(lo, math.Min(hi, v)) }

func round(v float64, digits int) float64 {
	p := math.Pow(10, float64(digits))
	return math.Round(v*p) / p
}
