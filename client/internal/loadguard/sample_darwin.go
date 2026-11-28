package loadguard

import (
	"errors"

	"golang.org/x/sys/unix"
)

// ReadSample: auf macOS ohne Load- und Speicherprüfung (Desktop; launchd startet den Dienst im Hintergrund).
func ReadSample() (Sample, error) { return Sample{}, errors.New("auf macOS nicht gemessen") }

// ReadDisk misst ein Dateisystem (frei = für Nicht-root verfügbar).
func ReadDisk(path string) (Disk, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(path, &st); err != nil {
		return Disk{}, err
	}
	bs := uint64(st.Bsize)
	return Disk{Total: st.Blocks * bs, Free: st.Bavail * bs}, nil
}
