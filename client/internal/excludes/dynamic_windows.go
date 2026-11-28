package excludes

import (
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
)

const (
	fileAttributeOffline            = 0x00001000
	fileAttributeRecallOnOpen       = 0x00040000
	fileAttributeRecallOnDataAccess = 0x00400000
	maxDynamic                      = 20000
)

// Dynamic sucht OneDrive-Platzhalter („nur online verfügbar“) in den OneDrive-Ordnern aller
// Benutzer und liefert sie als Ausschlüsse. Lesen der Attribute lädt nichts herunter; restic
// würde die Dateien dagegen beim Sichern abrufen.
func Dynamic(systemDrive string) []string {
	if systemDrive == "" {
		systemDrive = "C:"
	}
	users, _ := filepath.Glob(filepath.Join(systemDrive+`\`, "Users", "*", "OneDrive*"))
	var out []string
	for _, root := range users {
		_ = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
			if err != nil {
				if d != nil && d.IsDir() {
					return fs.SkipDir
				}
				return nil
			}
			if len(out) >= maxDynamic {
				return fs.SkipAll
			}
			info, err := d.Info()
			if err != nil {
				return nil
			}
			attr, ok := info.Sys().(*syscall.Win32FileAttributeData)
			if !ok {
				return nil
			}
			if attr.FileAttributes&(fileAttributeOffline|fileAttributeRecallOnOpen|fileAttributeRecallOnDataAccess) != 0 {
				out = append(out, escapePattern(p))
				if d.IsDir() {
					return fs.SkipDir
				}
			}
			return nil
		})
	}
	return out
}

// escapePattern ersetzt Zeichen mit Sonderbedeutung durch „?“ (unter Windows gibt es in
// filepath.Match kein Escape-Zeichen).
func escapePattern(p string) string {
	return strings.Map(func(r rune) rune {
		switch r {
		case '[', ']', '*', '?':
			return '?'
		}
		return r
	}, p)
}

// SystemDrive liefert %SystemDrive% (z. B. „C:“).
func SystemDrive() string {
	if s := os.Getenv("SystemDrive"); s != "" {
		return s
	}
	return "C:"
}
