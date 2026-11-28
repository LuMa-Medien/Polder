package serverops

import (
	"os"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/metrics"
)

// Datenträger und Dateisysteme (details.system.blocks/filesystems) – nur lesend aus /sys/block, /proc/mdstat und den
// Messwerten des Sampler. Größen: /sys/block/<dev>/size zählt immer in 512-Byte-Einheiten (unabhängig von
// queue/logical_block_size), mdstat in 1-KiB-Blöcken.
const (
	maxBlocks      = 64
	maxFilesystems = 50
	sectorBytes    = 512
)

var (
	// nvme0n1, sda, vda, xvda, mmcblk0, md0, dm-0; alles andere (loop, ram, zram, sr, fd, nbd …) ist kein Datenträger
	blockNameRe  = regexp.MustCompile(`^(nvme[0-9]+n[0-9]+|sd[a-z]{1,3}|vd[a-z]{1,3}|xvd[a-z]{1,3}|mmcblk[0-9]+|md[0-9]+|dm-[0-9]+)$`)
	nvmeCtrlRe   = regexp.MustCompile(`^nvme[0-9]+$`)
	mdBlocksRe   = regexp.MustCompile(`^\s*(\d+) blocks\b`)
	deviceNameRe = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_.+-]*(/[A-Za-z0-9_][A-Za-z0-9_.+-]*){0,3}$`)
	fsTypeRe     = regexp.MustCompile(`^[a-z0-9][a-z0-9._+-]{0,23}$`)
)

// blockKind ordnet einen /sys/block-Namen ein; "" = kein Datenträger.
func blockKind(name, dmUUID string) string {
	switch {
	case !blockNameRe.MatchString(name):
		return ""
	case strings.HasPrefix(name, "nvme"):
		return "nvme"
	case strings.HasPrefix(name, "sd"):
		return "scsi"
	case strings.HasPrefix(name, "vd"), strings.HasPrefix(name, "xvd"):
		return "virtio"
	case strings.HasPrefix(name, "mmcblk"):
		return "mmc"
	case strings.HasPrefix(name, "md"):
		return "raid"
	case strings.HasPrefix(dmUUID, "LVM-"):
		return "lvm"
	case strings.HasPrefix(dmUUID, "CRYPT-"):
		return "crypt"
	default:
		return "dm"
	}
}

// readUint liest eine Zahl aus einer sysfs-Datei.
func readUint(path string) (uint64, bool) {
	n, err := strconv.ParseUint(strings.TrimSpace(readSmall(path, 64)), 10, 64)
	return n, err == nil
}

// collectBlocks liest /sys/block (ohne Partitionen, loop/ram/zram, Wechseldatenträger ohne Medium).
func collectBlocks(root string) []api.BlockDevice {
	entries, err := os.ReadDir(root + "/sys/block")
	if err != nil {
		return []api.BlockDevice{}
	}
	out := []api.BlockDevice{}
	for _, e := range entries {
		name := e.Name()
		dir := root + "/sys/block/" + name
		uuid := strings.TrimSpace(readSmall(dir+"/dm/uuid", 128))
		kind := blockKind(name, uuid)
		if kind == "" {
			continue
		}
		sectors, ok := readUint(dir + "/size")
		if !ok || sectors == 0 {
			continue
		}
		b := api.BlockDevice{Name: name, Kind: kind, SizeBytes: sectors * sectorBytes}
		switch kind {
		case "nvme", "scsi", "mmc", "virtio":
			b.Model = cleanLabel(readSmall(dir+"/device/model", 128), 64)
			if r, ok := readUint(dir + "/queue/rotational"); ok {
				v := r == 1
				b.Rotational = &v
			}
		case "lvm", "crypt", "dm":
			// Name im Device-Mapper (vg-lv), nicht der Kernelname dm-N
			if n := cleanLabel(readSmall(dir+"/dm/name", 128), 64); deviceNameRe.MatchString(n) {
				b.Model = n
			}
		}
		out = append(out, b)
	}
	sort.SliceStable(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	if len(out) > maxBlocks {
		out = out[:maxBlocks]
	}
	return out
}

// physicalBlock: echter Datenträger (nicht RAID/LVM/Verschlüsselung).
func physicalBlock(b api.BlockDevice) bool {
	switch b.Kind {
	case "nvme", "scsi", "virtio", "mmc":
		return true
	}
	return false
}

// blockSizeFor sucht die Größe zu einem smartctl-Gerät (/dev/sda; /dev/nvme0 = Summe der Namensräume nvme0n*).
func blockSizeFor(dev string, blocks []api.BlockDevice) *uint64 {
	name := strings.TrimPrefix(dev, "/dev/")
	ctrl := nvmeCtrlRe.MatchString(name)
	var sum uint64
	found := false
	for _, b := range blocks {
		if physicalBlock(b) && (b.Name == name || (ctrl && strings.HasPrefix(b.Name, name+"n"))) {
			sum += b.SizeBytes
			found = true
		}
	}
	if !found {
		return nil
	}
	return &sum
}

// parseMdSizes: nutzbare Größe je Array aus „<n> blocks“ (1-KiB-Blöcke) in /proc/mdstat.
func parseMdSizes(text string) map[string]uint64 {
	out := map[string]uint64{}
	cur := ""
	for _, line := range strings.Split(text, "\n") {
		if m := mdLineRe.FindStringSubmatch(strings.TrimSpace(line)); m != nil && !strings.HasPrefix(line, " ") {
			cur = m[1]
			continue
		}
		if cur == "" {
			continue
		}
		if m := mdBlocksRe.FindStringSubmatch(line); m != nil {
			if n, err := strconv.ParseUint(m[1], 10, 64); err == nil {
				out[cur] = n * 1024
			}
			cur = ""
		}
	}
	return out
}

// fsDeviceName: Gerät als Name („/dev/“ und „mapper/“ entfernt); Quellen mit Host, Freigabe oder Pfad → "".
func fsDeviceName(source string) string {
	s := strings.TrimPrefix(source, "/dev/")
	s = strings.TrimPrefix(s, "mapper/")
	if strings.ContainsAny(s, ":@\\ ") || len(s) > 64 || !deviceNameRe.MatchString(s) {
		return ""
	}
	return s
}

// filesystemInfos: Tabelle der eingehängten Dateisysteme aus den Messwerten. Netzlaufwerke nur als Typ „network“.
func filesystemInfos(list []api.Filesystem) []api.FsInfo {
	out := []api.FsInfo{}
	for _, f := range list {
		if len(out) >= maxFilesystems || f.Mount == "" || f.TotalBytes == 0 || f.UsedBytes > f.TotalBytes {
			continue
		}
		fi := api.FsInfo{Mount: f.Mount, TotalBytes: f.TotalBytes, UsedBytes: f.UsedBytes}
		if metrics.IsNetworkFs(f.FsType) || f.StorageBox != nil {
			fi.FsType = "network"
		} else {
			t := strings.ToLower(f.FsType)
			if !fsTypeRe.MatchString(t) {
				t = "unknown"
			}
			fi.FsType = t
			fi.Device = fsDeviceName(f.Source)
		}
		out = append(out, fi)
	}
	return out
}
