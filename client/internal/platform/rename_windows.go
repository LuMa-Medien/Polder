package platform

import "golang.org/x/sys/windows"

// RenameNoReplace benennt from in to um, ohne ein vorhandenes to zu ersetzen (dann Fehler mit fs.ErrExist):
// MoveFileEx ohne MOVEFILE_REPLACE_EXISTING.
func RenameNoReplace(from, to string) error {
	f, err := windows.UTF16PtrFromString(from)
	if err != nil {
		return err
	}
	t, err := windows.UTF16PtrFromString(to)
	if err != nil {
		return err
	}
	return windows.MoveFileEx(f, t, 0)
}
