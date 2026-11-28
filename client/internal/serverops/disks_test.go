package serverops

import (
	"context"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// blockFixture legt /sys/block/<name> mit size, Modell usw. unter dem Test-Root an.
func blockFixture(t *testing.T, root, name string, files map[string]string) {
	t.Helper()
	for rel, text := range files {
		p := filepath.Join(root, "sys/block", name, rel)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(text), 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

func TestCollectBlocks(t *testing.T) {
	root := t.TempDir()
	blockFixture(t, root, "nvme0n1", map[string]string{"size": "1953525168\n", "device/model": "Samsung SSD 980 PRO 1TB      \n", "queue/rotational": "0\n"})
	blockFixture(t, root, "sda", map[string]string{"size": "7814037168\n", "device/model": "ST4000VN006\n", "queue/rotational": "1\n"})
	blockFixture(t, root, "vda", map[string]string{"size": "104857600\n"})
	blockFixture(t, root, "md2", map[string]string{"size": "1930934912\n"})
	blockFixture(t, root, "dm-0", map[string]string{"size": "209715200\n", "dm/uuid": "LVM-abc\n", "dm/name": "vg0-root\n"})
	blockFixture(t, root, "dm-1", map[string]string{"size": "100\n", "dm/uuid": "CRYPT-LUKS2-x\n", "dm/name": "cryptdata\n"})
	blockFixture(t, root, "loop0", map[string]string{"size": "1000\n"})
	blockFixture(t, root, "ram0", map[string]string{"size": "65536\n"})
	blockFixture(t, root, "zram0", map[string]string{"size": "8388608\n"})
	blockFixture(t, root, "sr0", map[string]string{"size": "2097151\n"})
	blockFixture(t, root, "sdb", map[string]string{"size": "0\n"}) // leerer Kartenleser

	got := collectBlocks(root)
	want := map[string]struct {
		kind string
		size uint64
	}{
		"dm-0": {"lvm", 209715200 * 512}, "dm-1": {"crypt", 100 * 512}, "md2": {"raid", 1930934912 * 512},
		"nvme0n1": {"nvme", 1953525168 * 512}, "sda": {"scsi", 7814037168 * 512}, "vda": {"virtio", 104857600 * 512},
	}
	if len(got) != len(want) {
		t.Fatalf("%+v", got)
	}
	byName := map[string]api.BlockDevice{}
	for _, b := range got {
		byName[b.Name] = b
		w, ok := want[b.Name]
		if !ok || b.Kind != w.kind || b.SizeBytes != w.size {
			t.Errorf("%+v", b)
		}
	}
	if m := byName["nvme0n1"]; m.Model != "Samsung SSD 980 PRO 1TB" || m.Rotational == nil || *m.Rotational {
		t.Errorf("nvme: %+v", m)
	}
	if m := byName["sda"]; m.Rotational == nil || !*m.Rotational {
		t.Errorf("sda: %+v", m)
	}
	if byName["dm-0"].Model != "vg0-root" {
		t.Errorf("dm: %+v", byName["dm-0"])
	}
	if len(collectBlocks(t.TempDir())) != 0 {
		t.Error("ohne /sys/block")
	}
}

func TestBlockSizeFor(t *testing.T) {
	blocks := []api.BlockDevice{{Name: "nvme0n1", Kind: "nvme", SizeBytes: 100}, {Name: "nvme0n2", Kind: "nvme", SizeBytes: 50},
		{Name: "nvme1n1", Kind: "nvme", SizeBytes: 7}, {Name: "sda", Kind: "scsi", SizeBytes: 9}, {Name: "md0", Kind: "raid", SizeBytes: 3}}
	for dev, want := range map[string]uint64{"/dev/nvme0": 150, "/dev/nvme1": 7, "/dev/nvme0n1": 100, "/dev/sda": 9} {
		if g := blockSizeFor(dev, blocks); g == nil || *g != want {
			t.Errorf("%s: %v", dev, g)
		}
	}
	if blockSizeFor("/dev/md0", blocks) != nil || blockSizeFor("/dev/sdz", blocks) != nil {
		t.Error("RAID ist nicht physisch, unbekannt bleibt nil")
	}
}

func TestParseMdSizes(t *testing.T) {
	s := parseMdSizes(mdstatText)
	if s["md2"] != 965467456*1024 || s["md1"] != 1046528*1024 || s["md0"] != 3906764800*1024 || s["md3"] != 976630464*1024 || len(s) != 4 {
		t.Fatalf("%v", s)
	}
}

func TestFilesystemInfos(t *testing.T) {
	box := &api.StorageBoxIdent{Host: "u1.your-storagebox.de", Account: "u1"}
	got := filesystemInfos([]api.Filesystem{
		{Mount: "/", FsType: "ext4", Source: "/dev/mapper/vg0-root", TotalBytes: 100, UsedBytes: 40},
		{Mount: "/boot", FsType: "ext4", Source: "/dev/nvme0n1p1", TotalBytes: 10, UsedBytes: 1},
		{Mount: "/srv/nas", FsType: "nfs4", Source: "10.0.0.5:/export/secret", TotalBytes: 1000, UsedBytes: 500},
		{Mount: "/mnt/smb", FsType: "cifs", Source: "//fileserver/share", TotalBytes: 1000, UsedBytes: 5},
		{Mount: "/mnt/box", FsType: "fuse.sshfs", Source: "sshfs-user-host:", TotalBytes: 1000, UsedBytes: 5, StorageBox: box},
		{Mount: "/tank", FsType: "zfs", Source: "tank/data", TotalBytes: 500, UsedBytes: 1},
		{Mount: "/x", FsType: "ext4", Source: "/dev/sda1", TotalBytes: 0, UsedBytes: 0},
		{Mount: "/y", FsType: "ext4", Source: "/dev/sda2", TotalBytes: 5, UsedBytes: 9},
	})
	want := []api.FsInfo{
		{Mount: "/", FsType: "ext4", Device: "vg0-root", TotalBytes: 100, UsedBytes: 40},
		{Mount: "/boot", FsType: "ext4", Device: "nvme0n1p1", TotalBytes: 10, UsedBytes: 1},
		{Mount: "/srv/nas", FsType: "network", TotalBytes: 1000, UsedBytes: 500},
		{Mount: "/mnt/smb", FsType: "network", TotalBytes: 1000, UsedBytes: 5},
		{Mount: "/mnt/box", FsType: "network", TotalBytes: 1000, UsedBytes: 5},
		{Mount: "/tank", FsType: "zfs", Device: "tank/data", TotalBytes: 500, UsedBytes: 1},
	}
	if len(got) != len(want) {
		t.Fatalf("%+v", got)
	}
	for i := range want {
		if got[i] != want[i] {
			t.Errorf("%d: %+v != %+v", i, got[i], want[i])
		}
	}
	// ein lokaler Typ mit Host in der Quelle: weder Host noch Freigabe erscheinen
	odd := filesystemInfos([]api.Filesystem{{Mount: "/m", FsType: "ext4", Source: "host:/pfad", TotalBytes: 2, UsedBytes: 1}})
	if odd[0].Device != "" {
		t.Errorf("%+v", odd)
	}
}

func TestTickSystemSizes(t *testing.T) {
	root := t.TempDir()
	write(t, root+"/proc/mdstat", mdstatText)
	blockFixture(t, root, "sda", map[string]string{"size": "1000\n"})
	blockFixture(t, root, "md0", map[string]string{"size": "7\n"})
	blockFixture(t, root, "md9", map[string]string{"size": "8\n"})
	c := &Collector{Root: root, now: func() time.Time { return time.Date(2026, 11, 8, 12, 0, 0, 0, time.UTC) },
		Filesystems: func() []api.Filesystem {
			return []api.Filesystem{{Mount: "/", FsType: "ext4", Source: "/dev/sda1", TotalBytes: 10, UsedBytes: 4}}
		}}
	c.TickSystem(context.Background())
	h := c.system
	if h == nil || len(h.Blocks) != 3 || len(h.Filesystems) != 1 || h.Filesystems[0].Device != "sda1" {
		t.Fatalf("%+v", h)
	}
	for _, r := range h.Raid {
		if r.SizeBytes == nil {
			t.Errorf("%s ohne Größe", r.Name)
		} else if r.Name == "md0" && *r.SizeBytes != 3906764800*1024 {
			t.Errorf("md0: mdstat vor sysfs: %d", *r.SizeBytes)
		}
	}
}
