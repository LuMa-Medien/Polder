package metrics

import (
	"regexp"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

var (
	// Host u123456(-subN).your-storagebox.de in CIFS //host/share, \\host\share (Windows),
	// NFS host:/pfad, davfs https://host/…, SSHFS user@host:…
	storageBoxHost = regexp.MustCompile(`(?i)(?:^|[^a-z0-9-])(u[0-9]{1,10})(-sub[0-9]{1,6})?\.your-storagebox\.de(?:$|[^a-z0-9-])`)
	// SSHFS über einen Alias-Host: Benutzer uXXXX(-subN)@…
	storageBoxUser = regexp.MustCompile(`(?i)^(u[0-9]{1,10})(-sub[0-9]{1,6})?@`)
)

// DetectStorageBox erkennt eine Hetzner Storage Box an der Mount-Quelle; nil = keine.
// Kennung laut Vertrag: host (wie in der Quelle, kleingeschrieben), account (uXXXX),
// subAccount (uXXXX-subN oder nil).
func DetectStorageBox(source, fsType string) *api.StorageBoxIdent {
	if m := storageBoxHost.FindStringSubmatch(source); m != nil {
		return ident(m[1], m[2])
	}
	t := strings.ToLower(fsType)
	if t == "fuse.sshfs" || t == "sshfs" {
		if m := storageBoxUser.FindStringSubmatch(source); m != nil {
			return ident(m[1], m[2])
		}
	}
	return nil
}

func ident(account, sub string) *api.StorageBoxIdent {
	account = strings.ToLower(account)
	id := &api.StorageBoxIdent{Account: account, Host: account + ".your-storagebox.de"}
	if sub != "" {
		s := account + strings.ToLower(sub)
		id.SubAccount = &s
		id.Host = s + ".your-storagebox.de"
	}
	return id
}

// Dateisystemtypen (Linux): echte Datenträger und Netzlaufwerke; alles andere (tmpfs, overlay,
// proc, squashfs, autofs …) fehlt in der Liste.
var (
	localFsTypes = map[string]bool{
		"ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true, "zfs": true, "f2fs": true,
		"jfs": true, "reiserfs": true, "vfat": true, "exfat": true, "ntfs": true, "ntfs3": true,
		"fuseblk": true, "hfsplus": true, "bcachefs": true,
	}
	networkFsTypes = map[string]bool{
		"cifs": true, "smb3": true, "smbfs": true, "nfs": true, "nfs4": true, "fuse.sshfs": true, "sshfs": true,
		"davfs": true, "fuse.davfs2": true, "fuse.rclone": true, "glusterfs": true, "ceph": true, "fuse.s3fs": true,
	}
	// Bereiche des Systems, die keine Nutzdaten enthalten (z. B. Bind-Mounts von Containern)
	skipMountPrefixes = []string{"/proc", "/sys", "/dev", "/run", "/snap", "/var/lib/docker", "/var/lib/containers"}
)

// wantMount: Kommt der Mount in die Dateisystem-Liste?
func wantMount(point, source, fsType string) bool {
	for _, p := range skipMountPrefixes {
		if point == p || strings.HasPrefix(point, p+"/") {
			return false
		}
	}
	t := strings.ToLower(fsType)
	if localFsTypes[t] || networkFsTypes[t] {
		return true
	}
	// davfs2 (neuere Versionen) bzw. andere FUSE-Dateisysteme nur, wenn sie eine Storage Box sind
	return strings.HasPrefix(t, "fuse") && DetectStorageBox(source, fsType) != nil
}

// IsNetworkFs: Netzlaufwerk (CIFS, NFS, SSHFS, WebDAV …) bzw. FUSE-Dateisystem einer Storage Box.
func IsNetworkFs(fsType string) bool {
	t := strings.ToLower(fsType)
	return networkFsTypes[t] || (strings.HasPrefix(t, "fuse.") && !localFsTypes[t])
}
