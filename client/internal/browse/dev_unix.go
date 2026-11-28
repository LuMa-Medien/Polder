//go:build !windows

package browse

import (
	"io/fs"
	"syscall"
)

// deviceID liefert das Gerät (Dateisystem) eines Eintrags.
func deviceID(fi fs.FileInfo) (uint64, bool) {
	st, ok := fi.Sys().(*syscall.Stat_t)
	if !ok {
		return 0, false
	}
	return uint64(st.Dev), true // darwin: int32, linux: uint64
}
