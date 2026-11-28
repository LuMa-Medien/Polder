package metrics

import (
	"bufio"
	"bytes"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
)

// procFS liest die Linux-Werte aus /proc (Root austauschbar für Tests mit Fake-Dateien).
// Die Parser haben keine Build-Einschränkung, damit ihre Tests überall laufen.
type procFS struct {
	root string
	// statfsFn misst ein Dateisystem (Linux: unix.Statfs; Tests: Fake).
	statfsFn func(path string) (fsUsage, error)
}

var errFormat = errors.New("unerwartetes Format")

func (p procFS) read(name string) ([]byte, error) { return os.ReadFile(filepath.Join(p.root, name)) }

// cpu: erste Zeile „cpu user nice system idle iowait irq softirq steal …“ von /proc/stat;
// Leerlauf = idle + iowait, Kerne = Anzahl der cpuN-Zeilen.
func (p procFS) cpu() (total, idle uint64, cores int, err error) {
	b, err := p.read("stat")
	if err != nil {
		return 0, 0, 0, err
	}
	found := false
	for _, line := range strings.Split(string(b), "\n") {
		f := strings.Fields(line)
		if len(f) == 0 || !strings.HasPrefix(f[0], "cpu") {
			continue
		}
		if f[0] != "cpu" {
			cores++
			continue
		}
		if len(f) < 5 {
			return 0, 0, 0, errFormat
		}
		// user nice system idle iowait irq softirq steal (guest ist in user enthalten)
		for i := 1; i < len(f) && i <= 8; i++ {
			v, err := strconv.ParseUint(f[i], 10, 64)
			if err != nil {
				return 0, 0, 0, errFormat
			}
			total += v
			if i == 4 || i == 5 {
				idle += v
			}
		}
		found = true
	}
	if !found {
		return 0, 0, 0, errFormat
	}
	return total, idle, cores, nil
}

// memory: /proc/meminfo (kB); belegt = MemTotal − MemAvailable (ältere Kernel: Free+Buffers+Cached).
func (p procFS) memory() (memInfo, error) {
	b, err := p.read("meminfo")
	if err != nil {
		return memInfo{}, err
	}
	v := map[string]uint64{}
	for _, line := range strings.Split(string(b), "\n") {
		k, rest, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		f := strings.Fields(rest)
		if len(f) == 0 {
			continue
		}
		n, err := strconv.ParseUint(f[0], 10, 64)
		if err != nil {
			continue
		}
		if len(f) > 1 && f[1] == "kB" {
			n *= 1024
		}
		v[k] = n
	}
	total := v["MemTotal"]
	if total == 0 {
		return memInfo{}, errFormat
	}
	avail, ok := v["MemAvailable"]
	if !ok {
		avail = v["MemFree"] + v["Buffers"] + v["Cached"]
	}
	m := memInfo{total: total, used: total - min(avail, total)}
	if st, ok := v["SwapTotal"]; ok {
		m.swapTotal, m.swapUsed, m.swapOK = st, st-min(v["SwapFree"], st), true
	}
	return m, nil
}

// network: Summe aller Schnittstellen aus /proc/net/dev außer lo, veth*, docker*, br-*.
func (p procFS) network() (rx, tx uint64, err error) {
	b, err := p.read("net/dev")
	if err != nil {
		return 0, 0, err
	}
	found := false
	for _, line := range strings.Split(string(b), "\n") {
		name, rest, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		name = strings.TrimSpace(name)
		if name == "lo" || strings.HasPrefix(name, "veth") || strings.HasPrefix(name, "docker") || strings.HasPrefix(name, "br-") {
			continue
		}
		f := strings.Fields(rest)
		if len(f) < 9 {
			continue
		}
		r, err1 := strconv.ParseUint(f[0], 10, 64)
		t, err2 := strconv.ParseUint(f[8], 10, 64)
		if err1 != nil || err2 != nil {
			continue
		}
		rx += r
		tx += t
		found = true
	}
	if !found {
		return 0, 0, errFormat
	}
	return rx, tx, nil
}

// Ganze Datenträger in /proc/diskstats (keine Partitionen, loop, ram, dm – sonst doppelt gezählt).
var wholeDisk = regexp.MustCompile(`^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|hd[a-z]+|nvme[0-9]+n[0-9]+|mmcblk[0-9]+)$`)

// disk: gelesene/geschriebene Bytes aller ganzen Datenträger (Sektoren à 512 Byte).
func (p procFS) disk() (read, write uint64, err error) {
	b, err := p.read("diskstats")
	if err != nil {
		return 0, 0, err
	}
	found := false
	for _, line := range strings.Split(string(b), "\n") {
		f := strings.Fields(line)
		if len(f) < 10 || !wholeDisk.MatchString(f[2]) {
			continue
		}
		r, err1 := strconv.ParseUint(f[5], 10, 64)
		w, err2 := strconv.ParseUint(f[9], 10, 64)
		if err1 != nil || err2 != nil {
			continue
		}
		read += r * 512
		write += w * 512
		found = true
	}
	if !found {
		return 0, 0, errFormat
	}
	return read, write, nil
}

// load: /proc/loadavg „0.40 0.30 0.20 1/180 1234“.
func (p procFS) load() ([]float64, error) {
	b, err := p.read("loadavg")
	if err != nil {
		return nil, err
	}
	f := strings.Fields(string(b))
	if len(f) < 3 {
		return nil, errFormat
	}
	out := make([]float64, 3)
	for i := range out {
		if out[i], err = strconv.ParseFloat(f[i], 64); err != nil {
			return nil, errFormat
		}
	}
	return out, nil
}

// uptime: /proc/uptime „123456.78 …“.
func (p procFS) uptime() (int64, error) {
	b, err := p.read("uptime")
	if err != nil {
		return 0, err
	}
	f := strings.Fields(string(b))
	if len(f) < 1 {
		return 0, errFormat
	}
	v, err := strconv.ParseFloat(f[0], 64)
	if err != nil || v < 0 {
		return 0, errFormat
	}
	return int64(v), nil
}

// processes: Anzahl der Prozessverzeichnisse /proc/<pid> (nur Namen, keine Inhalte).
func (p procFS) processes() (int, error) {
	d, err := os.Open(p.root)
	if err != nil {
		return 0, err
	}
	defer d.Close()
	names, err := d.Readdirnames(-1)
	if err != nil {
		return 0, err
	}
	n := 0
	for _, name := range names {
		if name != "" && name[0] >= '1' && name[0] <= '9' && strings.Trim(name, "0123456789") == "" {
			n++
		}
	}
	return n, nil
}

// mounts: /proc/self/mounts, nur echte Datenträger und Netzlaufwerke.
func (p procFS) mounts() ([]mount, error) {
	b, err := p.read("self/mounts")
	if err != nil {
		return nil, err
	}
	var out []mount
	sc := bufio.NewScanner(bytes.NewReader(b))
	sc.Buffer(make([]byte, 64*1024), 1024*1024)
	for sc.Scan() {
		f := strings.Fields(sc.Text())
		if len(f) < 3 {
			continue
		}
		src, point, typ := unescapeMount(f[0]), unescapeMount(f[1]), f[2]
		if wantMount(point, src, typ) {
			out = append(out, mount{point: point, source: src, fsType: typ})
		}
	}
	return sortMounts(out), nil
}

func (p procFS) statfs(path string) (fsUsage, error) {
	if p.statfsFn == nil {
		return fsUsage{}, errUnsupported
	}
	return p.statfsFn(path)
}

// unescapeMount löst die Oktal-Escapes der mounts-Datei auf (\040 = Leerzeichen).
func unescapeMount(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+4 <= len(s) {
			if v, err := strconv.ParseUint(s[i+1:i+4], 8, 8); err == nil {
				b.WriteByte(byte(v))
				i += 3
				continue
			}
		}
		b.WriteByte(s[i])
	}
	return b.String()
}
