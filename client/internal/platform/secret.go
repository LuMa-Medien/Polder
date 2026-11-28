package platform

import (
	"crypto/rand"
	"encoding/hex"
	"os"
	"path/filepath"
)

// Readers sind zusätzliche Leser einer geschützten Datei neben root/SYSTEM/Administratoren.
// Gebraucht für localapi.token, das die Desktop-Oberfläche des angemeldeten Benutzers lesen muss.
type Readers struct {
	User  string // Unix: Benutzername; Windows: Kontoname („PC\Max“) oder SID („S-1-5-21-…“)
	Group string // nur Unix: Gruppenname (z. B. „admin“ auf macOS, „polder-agent“ auf Linux)
	// AllUsers: alle Benutzer dürfen lesen (config.json), schreiben weiterhin nur root/Administratoren.
	AllUsers bool
}

// WriteSecretFile schreibt eine Datei, die nur root/SYSTEM/Administratoren (und ggf. readers)
// lesen dürfen. Die Rechte werden gesetzt, bevor der Inhalt geschrieben wird; die Datei ersetzt
// eine vorhandene atomar.
func WriteSecretFile(path string, data []byte, readers Readers) error {
	dir := filepath.Dir(path)
	var rnd [6]byte
	_, _ = rand.Read(rnd[:])
	tmp := filepath.Join(dir, "."+filepath.Base(path)+"."+hex.EncodeToString(rnd[:])+".tmp")
	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	ok := false
	defer func() {
		if !ok {
			f.Close()
			os.Remove(tmp)
		}
	}()
	if err := restrictFile(tmp, readers); err != nil {
		return err
	}
	if _, err := f.Write(data); err != nil {
		return err
	}
	if err := f.Sync(); err != nil {
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := replaceFile(tmp, path); err != nil {
		return err
	}
	ok = true
	return nil
}

// CheckProtectedFile prüft (nur als root/SYSTEM/Administrator), dass eine vorhandene Datei des
// Konfigurationsverzeichnisses keine Verknüpfung ist und nur root/SYSTEM/Administratoren (bzw. unter Unix
// zusätzlich readers.User als Besitzer) sie ändern können. Sonst könnte ein Benutzer z. B. resticPath
// in config.json setzen oder ein eigenes Token unterschieben und so Code als root/SYSTEM ausführen.
func CheckProtectedFile(path string, readers Readers) error {
	if !IsElevated() {
		return nil
	}
	return checkProtected(path, readers)
}

// SecureFile setzt die Rechte einer vorhandenen Datei neu (z. B. nach Änderung der Leser).
func SecureFile(path string, readers Readers) error {
	return restrictFile(path, readers)
}
