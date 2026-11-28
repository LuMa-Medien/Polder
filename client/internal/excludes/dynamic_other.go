//go:build !windows

package excludes

// Dynamic gibt es nur auf Windows (OneDrive-Platzhalter).
func Dynamic(string) []string { return nil }

// SystemDrive gibt es nur auf Windows.
func SystemDrive() string { return "" }
