package platform

// FallbackTrashDir ist der Papierkorb im Sync-Ordner, wenn der des Betriebssystems nicht
// erreichbar ist (anderes Laufwerk, Dienst als SYSTEM …). Er wird nicht synchronisiert.
const FallbackTrashDir = ".polder-papierkorb"

// MoveToTrash verschiebt path in den Papierkorb des Betriebssystems – genauer: des Benutzers,
// dem der Sync-Ordner syncRoot gehört. Geht das nicht, landet die Datei in
// <syncRoot>/.polder-papierkorb/. Liefert den neuen Ort.
func MoveToTrash(path, syncRoot string) (string, error) {
	if dst, err := osTrash(path, syncRoot); err == nil {
		return dst, nil
	}
	return fallbackTrash(path, syncRoot)
}
