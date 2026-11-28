package platform

import (
	"errors"

	"golang.org/x/sys/unix"
)

// RenameNoReplace benennt from in to um, ohne ein vorhandenes to zu ersetzen (dann Fehler mit fs.ErrExist).
// macOS: renamex_np(RENAME_EXCL); kann das Dateisystem das nicht, über einen harten Link.
func RenameNoReplace(from, to string) error {
	err := unix.RenamexNp(from, to, unix.RENAME_EXCL)
	if errors.Is(err, unix.ENOTSUP) || errors.Is(err, unix.EINVAL) {
		return linkNoReplace(from, to)
	}
	return err
}
