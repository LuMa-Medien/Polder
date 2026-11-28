package platform

import (
	"fmt"

	"golang.org/x/sys/windows"
)

// OSVersion liefert z. B. „Windows 11 (Build 22631)“.
func OSVersion() string {
	v := windows.RtlGetVersion()
	name := fmt.Sprintf("Windows %d.%d", v.MajorVersion, v.MinorVersion)
	if v.MajorVersion == 10 {
		name = "Windows 10"
		if v.BuildNumber >= 22000 {
			name = "Windows 11"
		}
	}
	return fmt.Sprintf("%s (Build %d)", name, v.BuildNumber)
}

// IsDebianLike ist auf Windows immer falsch.
func IsDebianLike() bool { return false }
