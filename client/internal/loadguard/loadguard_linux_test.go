package loadguard

import (
	"os"
	"path/filepath"
	"strconv"
	"testing"

	"golang.org/x/sys/unix"
)

func TestReadSampleProc(t *testing.T) {
	dir := t.TempDir()
	old := procRoot
	procRoot = dir
	defer func() { procRoot = old }()
	_ = os.WriteFile(filepath.Join(dir, "loadavg"), []byte("2.50 1.75 0.90 3/412 12345\n"), 0o644)
	_ = os.WriteFile(filepath.Join(dir, "meminfo"), []byte("MemTotal:        4000000 kB\nMemFree:          100000 kB\nMemAvailable:     500000 kB\n"), 0o644)
	s, err := ReadSample()
	if err != nil || !s.LoadOK || s.Load1 != 2.5 || s.Load5 != 1.75 || !s.MemOK || s.MemTotal != 4000000*1024 || s.MemAvailable != 500000*1024 || s.CPUs < 1 {
		t.Fatalf("%+v %v", s, err)
	}
	// ohne MemAvailable kein Speicherwert
	_ = os.WriteFile(filepath.Join(dir, "meminfo"), []byte("MemTotal: 4000000 kB\nMemFree: 1 kB\n"), 0o644)
	if s, _ := ReadSample(); s.MemOK {
		t.Fatal("MemAvailable fehlt")
	}
}

func TestReadDisk(t *testing.T) {
	d, err := ReadDisk(t.TempDir())
	if err != nil || d.Total == 0 || d.Free > d.Total {
		t.Fatalf("%+v %v", d, err)
	}
}

func TestLowerPriority(t *testing.T) {
	if err := LowerPriority(); err != nil {
		t.Fatal(err)
	}
	ents, err := os.ReadDir("/proc/self/task")
	if err != nil {
		t.Skip(err)
	}
	for _, e := range ents {
		tid, _ := strconv.Atoi(e.Name())
		p, err := unix.Getpriority(unix.PRIO_PROCESS, tid)
		if err != nil {
			continue // Thread inzwischen beendet
		}
		if nice := 20 - p; nice < targetNice {
			t.Errorf("Thread %d: nice %d", tid, nice)
		}
	}
}
