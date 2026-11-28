//go:build linux

package serverops

import (
	"os"
	"syscall"
)

// openFile öffnet nur lesend und ohne zu blockieren: Eine untergeschobene FIFO (Protokoll- oder Zertifikatspfad
// in einem fremd beschreibbaren Verzeichnis) hält die Messung nicht an; der Aufrufer prüft danach per Stat, dass
// es eine reguläre Datei ist.
func openFile(path string) (*os.File, error) {
	return os.OpenFile(path, os.O_RDONLY|syscall.O_NONBLOCK, 0)
}
