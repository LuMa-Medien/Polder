package loadguard

import (
	"bufio"
	"bytes"
	"errors"
	"os"
	"runtime"
	"strconv"
	"strings"

	"golang.org/x/sys/unix"
)

// procRoot: Präfix für /proc (Tests).
var procRoot = "/proc"

// ReadSample liest Load (/proc/loadavg) und verfügbaren Arbeitsspeicher (/proc/meminfo, MemAvailable).
func ReadSample() (Sample, error) {
	s := Sample{CPUs: runtime.NumCPU()}
	if b, err := os.ReadFile(procRoot + "/loadavg"); err == nil {
		f := strings.Fields(string(b))
		if len(f) >= 2 {
			l1, err1 := strconv.ParseFloat(f[0], 64)
			l5, err2 := strconv.ParseFloat(f[1], 64)
			if err1 == nil && err2 == nil {
				s.Load1, s.Load5, s.LoadOK = l1, l5, true
			}
		}
	}
	if b, err := os.ReadFile(procRoot + "/meminfo"); err == nil {
		s.MemTotal, s.MemAvailable, s.MemOK = parseMeminfo(b)
	}
	if !s.LoadOK && !s.MemOK {
		return s, errors.New("/proc nicht lesbar")
	}
	return s, nil
}

// parseMeminfo liest MemTotal und MemAvailable (kB); ohne MemAvailable (sehr alte Kernel) kein Wert.
func parseMeminfo(b []byte) (total, avail uint64, ok bool) {
	var haveTotal, haveAvail bool
	sc := bufio.NewScanner(bytes.NewReader(b))
	for sc.Scan() {
		key, rest, found := strings.Cut(sc.Text(), ":")
		if !found {
			continue
		}
		f := strings.Fields(rest)
		if len(f) == 0 {
			continue
		}
		v, err := strconv.ParseUint(f[0], 10, 64)
		if err != nil {
			continue
		}
		switch key {
		case "MemTotal":
			total, haveTotal = v*1024, true
		case "MemAvailable":
			avail, haveAvail = v*1024, true
		}
	}
	return total, avail, haveTotal && haveAvail && total > 0
}

// ReadDisk misst ein Dateisystem (wie df: Blöcke × Fragmentgröße; frei = für Nicht-root verfügbar).
func ReadDisk(path string) (Disk, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(path, &st); err != nil {
		return Disk{}, err
	}
	bs := uint64(st.Frsize)
	if bs == 0 {
		bs = uint64(st.Bsize)
	}
	return Disk{Total: st.Blocks * bs, Free: st.Bavail * bs}, nil
}
