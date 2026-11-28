package platform

import (
	"bufio"
	"os"
	"strings"
)

// OSVersion liefert z. B. „Debian GNU/Linux 13 (trixie)“ aus /etc/os-release.
func OSVersion() string {
	f, err := os.Open("/etc/os-release")
	if err != nil {
		return "Linux"
	}
	defer f.Close()
	vals := map[string]string{}
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		k, v, ok := strings.Cut(sc.Text(), "=")
		if !ok {
			continue
		}
		vals[k] = strings.Trim(v, `"'`)
	}
	if v := vals["PRETTY_NAME"]; v != "" {
		return v
	}
	if v := vals["NAME"]; v != "" {
		return strings.TrimSpace(v + " " + vals["VERSION"])
	}
	return "Linux"
}

// IsDebianLike meldet Debian/Ubuntu und Ableger (Paketlisten über dpkg).
func IsDebianLike() bool {
	_, err := os.Stat("/var/lib/dpkg/status")
	return err == nil
}
