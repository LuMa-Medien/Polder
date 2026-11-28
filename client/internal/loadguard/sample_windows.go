package loadguard

import (
	"runtime"
	"unsafe"

	"golang.org/x/sys/windows"
)

var procGlobalMemoryStatusEx = windows.NewLazySystemDLL("kernel32.dll").NewProc("GlobalMemoryStatusEx")

// memoryStatusEx entspricht MEMORYSTATUSEX.
type memoryStatusEx struct {
	Length               uint32
	MemoryLoad           uint32
	TotalPhys            uint64
	AvailPhys            uint64
	TotalPageFile        uint64
	AvailPageFile        uint64
	TotalVirtual         uint64
	AvailVirtual         uint64
	AvailExtendedVirtual uint64
}

// ReadSample: Windows kennt keine Load – nur der verfügbare Arbeitsspeicher (GlobalMemoryStatusEx).
func ReadSample() (Sample, error) {
	ms := memoryStatusEx{Length: uint32(unsafe.Sizeof(memoryStatusEx{}))}
	r, _, err := procGlobalMemoryStatusEx.Call(uintptr(unsafe.Pointer(&ms)))
	if r == 0 || ms.TotalPhys == 0 {
		return Sample{}, err
	}
	return Sample{CPUs: runtime.NumCPU(), MemTotal: ms.TotalPhys, MemAvailable: min(ms.AvailPhys, ms.TotalPhys), MemOK: true}, nil
}

// ReadDisk misst ein Laufwerk (frei = für den Aufrufer verfügbar).
func ReadDisk(path string) (Disk, error) {
	p, err := windows.UTF16PtrFromString(path)
	if err != nil {
		return Disk{}, err
	}
	var avail, total, free uint64
	if err := windows.GetDiskFreeSpaceEx(p, &avail, &total, &free); err != nil {
		return Disk{}, err
	}
	return Disk{Total: total, Free: avail}, nil
}
