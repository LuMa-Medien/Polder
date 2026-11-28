package metrics

import (
	"encoding/binary"
	"strings"
	"time"

	"golang.org/x/sys/unix"
)

// macOS ohne CGO: Werte über sysctl und getfsstat, CPU-Zeiten über host_statistics (mach_darwin.go).
// Netzwerkzähler gibt es ohne Routing-Sockets nicht – sie fehlen (Teilmenge).
type darwinSource struct{}

func platformSource() source { return darwinSource{} }

// cpu: Ticks aller Kerne (HOST_CPU_LOAD_INFO); gesamt = user + system + idle + nice.
func (darwinSource) cpu() (uint64, uint64, int, error) {
	t, ok := hostCPUTicks()
	if !ok {
		return 0, 0, 0, errUnsupported
	}
	cores, err := unix.SysctlUint32("hw.logicalcpu")
	if err != nil || cores == 0 {
		cores = 1
	}
	total := uint64(t[0]) + uint64(t[1]) + uint64(t[2]) + uint64(t[3])
	return total, uint64(t[2]), int(cores), nil
}

func (darwinSource) network() (uint64, uint64, error) { return 0, 0, errUnsupported }
func (darwinSource) disk() (uint64, uint64, error)    { return 0, 0, errUnsupported }
func (darwinSource) processes() (int, error)          { return 0, errUnsupported }

// memory: hw.memsize; belegt wie „Benutzter Speicher“ in der Aktivitätsanzeige: gesamt − verfügbar, verfügbar =
// freie Seiten (enthalten die spekulativen) + Datei-Cache (pageable external) + löschbare Seiten (purgeable).
// macOS füllt freien Speicher mit Datei-Cache – nur die freien Seiten zu zählen ergäbe dauerhaft ~99 %.
// Auslagerung aus vm.swapusage.
func (darwinSource) memory() (memInfo, error) {
	total, err := unix.SysctlUint64("hw.memsize")
	if err != nil || total == 0 {
		return memInfo{}, errUnsupported
	}
	page, err := unix.SysctlUint32("vm.pagesize")
	if err != nil {
		return memInfo{}, err
	}
	free, err := unix.SysctlUint32("vm.page_free_count")
	if err != nil {
		return memInfo{}, err
	}
	avail := uint64(free)
	if ext, err := unix.SysctlUint32("vm.page_pageable_external_count"); err == nil {
		avail += uint64(ext)
	} else if spec, err := unix.SysctlUint32("vm.page_speculative_count"); err == nil {
		avail += uint64(spec) // ältere Systeme ohne Zähler für den Datei-Cache
	}
	if purge, err := unix.SysctlUint32("vm.page_purgeable_count"); err == nil {
		avail += uint64(purge)
	}
	avail *= uint64(page)
	m := memInfo{total: total, used: total - min(avail, total)}
	// struct xsw_usage { u_int64_t xsu_total, xsu_avail, xsu_used; … }
	if b, err := unix.SysctlRaw("vm.swapusage"); err == nil && len(b) >= 24 {
		m.swapTotal = binary.LittleEndian.Uint64(b[0:8])
		m.swapUsed = binary.LittleEndian.Uint64(b[16:24])
		m.swapOK = m.swapUsed <= m.swapTotal
	}
	return m, nil
}

// load: vm.loadavg = struct loadavg { fixpt_t ldavg[3]; long fscale; }.
func (darwinSource) load() ([]float64, error) {
	b, err := unix.SysctlRaw("vm.loadavg")
	if err != nil || len(b) < 24 {
		return nil, errUnsupported
	}
	scale := float64(binary.LittleEndian.Uint64(b[16:24]))
	if scale <= 0 {
		return nil, errUnsupported
	}
	out := make([]float64, 3)
	for i := range out {
		out[i] = float64(binary.LittleEndian.Uint32(b[i*4:i*4+4])) / scale
	}
	return out, nil
}

func (darwinSource) uptime() (int64, error) {
	tv, err := unix.SysctlTimeval("kern.boottime")
	if err != nil {
		return 0, err
	}
	return int64(time.Since(time.Unix(tv.Unix())).Seconds()), nil
}

var (
	darwinLocal   = map[string]bool{"apfs": true, "hfs": true, "exfat": true, "msdos": true, "ntfs": true}
	darwinNetwork = map[string]bool{"smbfs": true, "nfs": true, "afpfs": true, "webdav": true, "macfuse": true, "osxfuse": true}
)

// mounts: getfsstat mit MNT_NOWAIT (zwischengespeicherte Werte, blockiert nicht bei Netzlaufwerken);
// ohne die Hilfsvolumes von macOS (/System/Volumes/…).
func (darwinSource) mounts() ([]mount, error) {
	n, err := unix.Getfsstat(nil, unix.MNT_NOWAIT)
	if err != nil {
		return nil, err
	}
	buf := make([]unix.Statfs_t, n)
	if n, err = unix.Getfsstat(buf, unix.MNT_NOWAIT); err != nil {
		return nil, err
	}
	var out []mount
	for _, st := range buf[:n] {
		point := unix.ByteSliceToString(st.Mntonname[:])
		src := unix.ByteSliceToString(st.Mntfromname[:])
		typ := unix.ByteSliceToString(st.Fstypename[:])
		if strings.HasPrefix(point, "/System/Volumes/") || point == "/private/var/vm" {
			continue
		}
		if darwinLocal[typ] || darwinNetwork[typ] || (strings.HasPrefix(typ, "fuse") && DetectStorageBox(src, "fuse.sshfs") != nil) {
			if (typ == "macfuse" || typ == "osxfuse") && strings.Contains(src, "@") {
				typ = "fuse.sshfs" // SSHFS über macFUSE: Quelle „user@host:…“
			}
			out = append(out, mount{point: point, source: src, fsType: typ})
		}
	}
	return sortMounts(out), nil
}

func (darwinSource) statfs(path string) (fsUsage, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(path, &st); err != nil {
		return fsUsage{}, err
	}
	bs := uint64(st.Bsize)
	u := fsUsage{total: st.Blocks * bs, used: (st.Blocks - min(st.Bfree, st.Blocks)) * bs}
	if st.Files > 0 {
		u.inodesTotal, u.inodesUsed, u.inodesOK = st.Files, st.Files-min(st.Ffree, st.Files), true
	}
	return u, nil
}
