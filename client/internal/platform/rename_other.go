//go:build !linux && !darwin && !windows

package platform

// RenameNoReplace benennt from in to um, ohne ein vorhandenes to zu ersetzen (dann Fehler mit fs.ErrExist).
func RenameNoReplace(from, to string) error { return linkNoReplace(from, to) }
