package main

import (
	"log"
	"os"
	"path/filepath"
)

// maxGUILog: darüber wird die Protokolldatei der Oberfläche beim Start rotiert.
const maxGUILog = 1 << 20

// guiLogPath ist die Protokolldatei der Oberfläche (pro Benutzer; der Dienst hat sein eigenes Protokoll).
func guiLogPath() string {
	dir, err := os.UserCacheDir()
	if err != nil || dir == "" {
		dir = os.TempDir()
	}
	return filepath.Join(dir, "Polder", "oberflaeche.log")
}

// initGUILog schreibt das Standardlog in eine Datei (bei Windows hat die Oberfläche keine Konsole).
func initGUILog() (closeFn func()) {
	path := guiLogPath()
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return func() {}
	}
	if st, err := os.Stat(path); err == nil && st.Size() > maxGUILog {
		_ = os.Rename(path, path+".alt")
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err != nil {
		return func() {}
	}
	log.SetOutput(f)
	log.SetFlags(log.LstdFlags)
	return func() { _ = f.Close() }
}
