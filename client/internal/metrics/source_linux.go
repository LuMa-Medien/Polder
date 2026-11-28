package metrics

import "golang.org/x/sys/unix"

func platformSource() source { return procFS{root: "/proc", statfsFn: statfs} }

// statfs misst ein Dateisystem (wie df: Blöcke × Fragmentgröße).
func statfs(path string) (fsUsage, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(path, &st); err != nil {
		return fsUsage{}, err
	}
	bs := uint64(st.Frsize)
	if bs == 0 {
		bs = uint64(st.Bsize)
	}
	u := fsUsage{total: st.Blocks * bs, used: (st.Blocks - min(st.Bfree, st.Blocks)) * bs}
	if st.Files > 0 {
		u.inodesTotal, u.inodesUsed, u.inodesOK = st.Files, st.Files-min(st.Ffree, st.Files), true
	}
	return u, nil
}
