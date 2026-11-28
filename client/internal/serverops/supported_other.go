//go:build !linux

package serverops

// supported: Windows und macOS melden keine Betriebsdaten (kein systemd, /proc, apt).
const supported = false
