//go:build !linux

package serverops

import "os"

// openFile öffnet nur lesend (Betriebsdaten werden nur unter Linux gesammelt; hier nur für Tests und Builds).
func openFile(path string) (*os.File, error) {
	return os.Open(path)
}
