package filesync

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"unicode/utf8"

	"golang.org/x/text/unicode/norm"

	"github.com/LuMa-Medien/polder/client/internal/excludes"
)

// localEntry ist eine Datei/ein Ordner im lokalen Sync-Ordner.
type localEntry struct {
	Path   string // Schlüssel: relativ, „/“-getrennt, NFC
	OSPath string // tatsächlicher Pfad auf der Platte
	Kind   string // file | folder
	Size   int64
	MTime  int64 // ns
}

// scanResult ist das Ergebnis eines Vollscans.
type scanResult struct {
	Entries map[string]*localEntry
	// Unknown sind Teilbäume, über die nichts entschieden wird: nicht lesbar (sonst sähe ein unlesbarer Ordner
	// wie gelöscht aus), Name nicht übertragbar, Verknüpfungen und vom Sync ausgeschlossene Einträge (außer
	// Beiwerk, siehe junkName). Sie gibt es nur lokal – ein Ordner, der sie enthält, wird nie als Ganzes
	// gelöscht, und aus der Cloud wird nichts an ihre Stelle geschrieben.
	Unknown  []string
	Warnings []string
}

// normKey bringt einen relativen Pfad in die Schlüsselform (NFC, „/“).
func normKey(rel string) string {
	return norm.NFC.String(filepath.ToSlash(rel))
}

// scanLocal liest den Sync-Ordner vollständig (nur stat, kein Lesen der Inhalte).
func scanLocal(root string) (*scanResult, error) {
	fi, err := os.Stat(root)
	if err != nil {
		return nil, err
	}
	if !fi.IsDir() {
		return nil, errors.New("kein Ordner: " + root)
	}
	res := &scanResult{Entries: map[string]*localEntry{}}
	err = filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if p == root {
			if err != nil {
				return err
			}
			return nil
		}
		rel, rerr := filepath.Rel(root, p)
		if rerr != nil {
			return nil
		}
		key := normKey(rel)
		if err != nil {
			res.Unknown = append(res.Unknown, key)
			res.Warnings = append(res.Warnings, "nicht lesbar: "+rel)
			if d != nil && d.IsDir() {
				return fs.SkipDir
			}
			return nil
		}
		name := d.Name()
		if excludes.SyncExcluded(name) {
			if !junkName(name) {
				res.Unknown = append(res.Unknown, key)
			}
			if d.IsDir() {
				return fs.SkipDir
			}
			return nil
		}
		if !utf8.ValidString(name) || !remoteNameOK(name) {
			res.Unknown = append(res.Unknown, key)
			res.Warnings = append(res.Warnings, "Name nicht übertragbar: "+rel)
			if d.IsDir() {
				return fs.SkipDir
			}
			return nil
		}
		t := d.Type()
		switch {
		case t&fs.ModeSymlink != 0:
			res.Unknown = append(res.Unknown, key) // Verknüpfungen werden nicht synchronisiert (und nicht überschrieben)
			return nil
		case d.IsDir():
			info, err := d.Info()
			if err != nil {
				res.Unknown = append(res.Unknown, key)
				return fs.SkipDir
			}
			res.Entries[key] = &localEntry{Path: key, OSPath: p, Kind: "folder", MTime: info.ModTime().UnixNano()}
		case t.IsRegular():
			info, err := d.Info()
			if err != nil {
				res.Unknown = append(res.Unknown, key)
				return nil
			}
			res.Entries[key] = &localEntry{Path: key, OSPath: p, Kind: "file", Size: info.Size(), MTime: info.ModTime().UnixNano()}
		default:
			res.Unknown = append(res.Unknown, key) // Junction, FIFO, Socket, Gerät: nur lokal
		}
		return nil
	})
	return res, err
}

// junkName: vom Sync ausgeschlossenes Beiwerk ohne eigenen Wert (Ordneransichten des Systems, eigene Temp-Dateien
// abgebrochener Downloads). Es darf mit seinem Ordner in den Papierkorb gehen, wenn dieser in der Cloud gelöscht
// wurde. Alle übrigen ausgeschlossenen Einträge (z. B. *.tmp, ~$…) gelten als lokale Daten.
func junkName(name string) bool {
	low := strings.ToLower(name)
	return low == ".ds_store" || low == "thumbs.db" || low == "desktop.ini" ||
		(strings.HasPrefix(name, ".polder-sync-") && strings.HasSuffix(name, ".tmp"))
}

// statLocal liest einen einzelnen Eintrag neu (nil, wenn nicht vorhanden).
func statLocal(key, osPath string) (*localEntry, error) {
	fi, err := os.Lstat(osPath)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	switch {
	case fi.IsDir():
		return &localEntry{Path: key, OSPath: osPath, Kind: "folder", MTime: fi.ModTime().UnixNano()}, nil
	case fi.Mode().IsRegular():
		return &localEntry{Path: key, OSPath: osPath, Kind: "file", Size: fi.Size(), MTime: fi.ModTime().UnixNano()}, nil
	}
	return nil, nil
}

// remoteNameOK prüft, ob der Server den Namen annimmt (keine Steuerzeichen, ≤ 255 Byte).
func remoteNameOK(name string) bool {
	if name == "" || name == "." || name == ".." || len(name) > 255 || strings.ContainsAny(name, `/\`) {
		return false
	}
	for _, r := range name {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	return true
}

// localNameOK prüft, ob ein Name vom Server lokal angelegt werden kann (Windows ist strenger).
func localNameOK(name string) bool {
	if !remoteNameOK(name) {
		return false
	}
	if runtime.GOOS != "windows" {
		return true
	}
	if strings.ContainsAny(name, `<>:"|?*`) || strings.HasSuffix(name, ".") || strings.HasSuffix(name, " ") {
		return false
	}
	base := strings.ToUpper(name)
	if i := strings.IndexByte(base, '.'); i >= 0 {
		base = base[:i]
	}
	switch base {
	case "CON", "PRN", "AUX", "NUL", "COM1", "COM2", "COM3", "COM4", "COM5", "COM6", "COM7", "COM8", "COM9",
		"LPT1", "LPT2", "LPT3", "LPT4", "LPT5", "LPT6", "LPT7", "LPT8", "LPT9":
		return false
	}
	return true
}

// hashFile berechnet den SHA-256 einer Datei im Sync-Ordner.
func (e *Engine) hashFile(path string) (string, int64, error) {
	f, err := e.openRead(path)
	if err != nil {
		return "", 0, err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, f)
	if err != nil {
		return "", 0, err
	}
	return hex.EncodeToString(h.Sum(nil)), n, nil
}

// osPathFor baut den Plattenpfad zu einem Schlüssel.
func osPathFor(root, key string) string {
	return filepath.Join(root, filepath.FromSlash(key))
}

// parentKey liefert den Elternschlüssel ("" = Wurzel).
func parentKey(key string) string {
	if i := strings.LastIndexByte(key, '/'); i >= 0 {
		return key[:i]
	}
	return ""
}

// baseName liefert den letzten Teil eines Schlüssels.
func baseName(key string) string {
	if i := strings.LastIndexByte(key, '/'); i >= 0 {
		return key[i+1:]
	}
	return key
}

// under meldet, ob key gleich prefix ist oder darunter liegt.
func under(key, prefix string) bool {
	return key == prefix || strings.HasPrefix(key, prefix+"/")
}
