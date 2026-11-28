package metrics

import (
	"strings"
	"unsafe"

	"golang.org/x/sys/windows"
)

// Windows: CPU über GetSystemTimes, Arbeitsspeicher über GlobalMemoryStatusEx, Laufwerke über
// GetLogicalDriveStrings/GetDiskFreeSpaceEx, Netzwerk über GetIfTable2 (nur Hardware-Schnittstellen),
// Laufzeit über GetTickCount64. Load, Datenträger-Durchsatz und Prozesszahl fehlen.
type windowsSource struct{}

func platformSource() source { return windowsSource{} }

var (
	kernel32                 = windows.NewLazySystemDLL("kernel32.dll")
	procGetSystemTimes       = kernel32.NewProc("GetSystemTimes")
	procGlobalMemoryStatusEx = kernel32.NewProc("GlobalMemoryStatusEx")
	procGetTickCount64       = kernel32.NewProc("GetTickCount64")
	procGetIfTable2          = windows.NewLazySystemDLL("iphlpapi.dll").NewProc("GetIfTable2")
	procWNetGetConnection    = windows.NewLazySystemDLL("mpr.dll").NewProc("WNetGetConnectionW")
)

func ft(f windows.Filetime) uint64 { return uint64(f.HighDateTime)<<32 | uint64(f.LowDateTime) }

// cpu: Kernelzeit enthält die Leerlaufzeit.
func (windowsSource) cpu() (uint64, uint64, int, error) {
	var idle, kernel, user windows.Filetime
	r, _, err := procGetSystemTimes.Call(uintptr(unsafe.Pointer(&idle)), uintptr(unsafe.Pointer(&kernel)), uintptr(unsafe.Pointer(&user)))
	if r == 0 {
		return 0, 0, 0, err
	}
	return ft(kernel) + ft(user), ft(idle), int(windows.GetActiveProcessorCount(windows.ALL_PROCESSOR_GROUPS)), nil
}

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

// memory: Auslagerung = Commit-Grenze − physischer Speicher (Näherung für die Auslagerungsdatei).
func (windowsSource) memory() (memInfo, error) {
	ms := memoryStatusEx{Length: uint32(unsafe.Sizeof(memoryStatusEx{}))}
	r, _, err := procGlobalMemoryStatusEx.Call(uintptr(unsafe.Pointer(&ms)))
	if r == 0 || ms.TotalPhys == 0 {
		return memInfo{}, err
	}
	m := memInfo{total: ms.TotalPhys, used: ms.TotalPhys - min(ms.AvailPhys, ms.TotalPhys)}
	if ms.TotalPageFile >= ms.TotalPhys {
		m.swapTotal = ms.TotalPageFile - ms.TotalPhys
		committed := ms.TotalPageFile - min(ms.AvailPageFile, ms.TotalPageFile)
		if committed > m.used {
			m.swapUsed = min(committed-m.used, m.swapTotal)
		}
		m.swapOK = true
	}
	return m, nil
}

// network: Summe der Hardware-Schnittstellen, die verbunden sind (ohne Loopback und Filter-Layer).
func (windowsSource) network() (uint64, uint64, error) {
	if err := procGetIfTable2.Find(); err != nil {
		return 0, 0, errUnsupported
	}
	var table unsafe.Pointer
	if r, _, _ := procGetIfTable2.Call(uintptr(unsafe.Pointer(&table))); r != 0 || table == nil {
		return 0, 0, errUnsupported
	}
	defer windows.FreeMibTable(table)
	// MIB_IF_TABLE2 { ULONG NumEntries; MIB_IF_ROW2 Table[]; } – Zeilen auf 8 Byte ausgerichtet
	n := *(*uint32)(table)
	rows := unsafe.Slice((*windows.MibIfRow2)(unsafe.Add(table, 8)), n)
	var rx, tx uint64
	for i := range rows {
		r := &rows[i]
		const hardwareInterface = 0x01
		if r.Type == windows.IF_TYPE_SOFTWARE_LOOPBACK || r.OperStatus != windows.IfOperStatusUp || r.InterfaceAndOperStatusFlags&hardwareInterface == 0 {
			continue
		}
		rx += r.InOctets
		tx += r.OutOctets
	}
	return rx, tx, nil
}

func (windowsSource) disk() (uint64, uint64, error) { return 0, 0, errUnsupported }
func (windowsSource) load() ([]float64, error)      { return nil, errUnsupported }
func (windowsSource) processes() (int, error)       { return 0, errUnsupported }

func (windowsSource) uptime() (int64, error) {
	r, _, _ := procGetTickCount64.Call()
	return int64(r / 1000), nil
}

// mounts: feste Laufwerke und verbundene Netzlaufwerke (Quelle = UNC-Pfad, z. B.
// \\u123456.your-storagebox.de\backup). Das Dateisystem lokaler Laufwerke kommt aus
// GetVolumeInformation; bei Netzlaufwerken unterbleibt der Aufruf (kann hängen).
func (windowsSource) mounts() ([]mount, error) {
	buf := make([]uint16, 512)
	n, err := windows.GetLogicalDriveStrings(uint32(len(buf)), &buf[0])
	if err != nil {
		return nil, err
	}
	var out []mount
	for _, d := range strings.Split(windows.UTF16ToString(buf[:n]), "\x00") {
		if d == "" {
			continue
		}
		p, err := windows.UTF16PtrFromString(d)
		if err != nil {
			continue
		}
		switch windows.GetDriveType(p) {
		case windows.DRIVE_FIXED:
			fsName := make([]uint16, 64)
			typ := "ntfs"
			if windows.GetVolumeInformation(p, nil, 0, nil, nil, nil, &fsName[0], uint32(len(fsName))) == nil {
				typ = strings.ToLower(windows.UTF16ToString(fsName))
			}
			out = append(out, mount{point: d, source: d, fsType: typ})
		case windows.DRIVE_REMOTE:
			out = append(out, mount{point: d, source: remoteName(d), fsType: "smb"})
		}
	}
	return out, nil
}

// remoteName: UNC-Pfad eines verbundenen Laufwerks („Z:“ → „\\server\freigabe“).
func remoteName(drive string) string {
	if err := procWNetGetConnection.Find(); err != nil {
		return ""
	}
	local, err := windows.UTF16PtrFromString(strings.TrimRight(drive, `\`))
	if err != nil {
		return ""
	}
	buf := make([]uint16, 1024)
	size := uint32(len(buf))
	if r, _, _ := procWNetGetConnection.Call(uintptr(unsafe.Pointer(local)), uintptr(unsafe.Pointer(&buf[0])), uintptr(unsafe.Pointer(&size))); r != 0 {
		return ""
	}
	return windows.UTF16ToString(buf)
}

func (windowsSource) statfs(path string) (fsUsage, error) {
	p, err := windows.UTF16PtrFromString(path)
	if err != nil {
		return fsUsage{}, err
	}
	var avail, total, free uint64
	if err := windows.GetDiskFreeSpaceEx(p, &avail, &total, &free); err != nil {
		return fsUsage{}, err
	}
	return fsUsage{total: total, used: total - min(free, total)}, nil
}
