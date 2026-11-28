package platform

import (
	"errors"

	"golang.org/x/sys/unix"
)

// RenameNoReplace benennt from in to um, ohne ein vorhandenes to zu ersetzen (dann Fehler mit fs.ErrExist).
// Linux: renameat2(RENAME_NOREPLACE); kann das Dateisystem das nicht, über einen harten Link.
func RenameNoReplace(from, to string) error {
	err := unix.Renameat2(unix.AT_FDCWD, from, unix.AT_FDCWD, to, unix.RENAME_NOREPLACE)
	if errors.Is(err, unix.EINVAL) || errors.Is(err, unix.ENOSYS) || errors.Is(err, unix.EOPNOTSUPP) {
		return linkNoReplace(from, to)
	}
	return err
}
