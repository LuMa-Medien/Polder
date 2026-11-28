package platform

import (
	"os/exec"
	"strings"
)

// OSVersion liefert z. B. „macOS 14.5“.
func OSVersion() string {
	out, err := exec.Command("sw_vers", "-productVersion").Output()
	if err != nil {
		return "macOS"
	}
	return "macOS " + strings.TrimSpace(string(out))
}

// IsDebianLike ist auf macOS immer falsch.
func IsDebianLike() bool { return false }
