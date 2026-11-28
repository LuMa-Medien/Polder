package filesync

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// Der Agent läuft als root/SYSTEM, der Sync-Ordner gehört einem Benutzer. Jeder Zugriff auf die Platte
// geht deshalb über e.fsys (os.Root: kein Pfad verlässt den Sync-Ordner) bzw. wird vorher mit guard
// geprüft: Sync-Ordner unverändert (keine Verknüpfung des Benutzers im Pfad, derselbe Ordner wie beim
// Öffnen) und alle Elternordner innerhalb echte Ordner (keine Symlinks/Junctions).

var errOutside = errors.New("Pfad liegt außerhalb des Sync-Ordners")

// openFS prüft den Sync-Ordner und öffnet ihn für den Durchlauf.
func (e *Engine) openFS() error {
	if err := CheckLocalPath(e.cfg.LocalPath, e.cfg.Protected...); err != nil {
		return err
	}
	if err := checkSyncRoot(e.cfg.LocalPath); err != nil {
		return err
	}
	r, err := os.OpenRoot(e.cfg.LocalPath)
	if err != nil {
		return ErrLocalMissing
	}
	e.fsys = r
	return nil
}

func (e *Engine) closeFS() {
	if e.fsys != nil {
		_ = e.fsys.Close()
		e.fsys = nil
	}
}

// guard liefert den Pfad relativ zum Sync-Ordner, wenn osPath gefahrlos verändert werden darf. Unter Unix
// müssen dafür außerdem alle Ordner auf dem Weg dem Besitzer des Sync-Ordners gehören (Owner.OwnsDir):
// der Agent schreibt als root nur dort, wo der Besitzer selbst schreiben dürfte.
func (e *Engine) guard(osPath string) (string, error) { return e.guardPath(osPath, true) }

// guardRead wie guard, aber nur zum Lesen (ohne Besitzerprüfung der Ordner; Dateien prüft openRead).
func (e *Engine) guardRead(osPath string) (string, error) { return e.guardPath(osPath, false) }

func (e *Engine) guardPath(osPath string, write bool) (string, error) {
	if e.fsys == nil {
		return "", ErrLocalMissing
	}
	rel, err := filepath.Rel(e.cfg.LocalPath, osPath)
	if err != nil || !filepath.IsLocal(rel) {
		return "", errOutside
	}
	if err := checkSyncRoot(e.cfg.LocalPath); err != nil {
		return "", err
	}
	want, err1 := e.fsys.Stat(".")
	got, err2 := os.Stat(e.cfg.LocalPath)
	if err1 != nil || err2 != nil || !os.SameFile(want, got) {
		return "", fmt.Errorf("%w: Ordner wurde ausgetauscht", ErrLocalMissing)
	}
	if write && !e.owner.OwnsDir(want) {
		return "", fmt.Errorf("%w: Sync-Ordner gehört nicht mehr seinem Besitzer", ErrLocalMissing)
	}
	if dir := filepath.Dir(rel); dir != "." {
		cur := ""
		for _, c := range strings.Split(dir, string(filepath.Separator)) {
			cur = filepath.Join(cur, c)
			fi, err := e.fsys.Lstat(cur)
			if err != nil {
				return "", err
			}
			if !fi.IsDir() {
				return "", fmt.Errorf("%s ist eine Verknüpfung oder kein Ordner", filepath.ToSlash(cur))
			}
			if write && !e.owner.OwnsDir(fi) {
				return "", fmt.Errorf("%s gehört nicht dem Besitzer des Sync-Ordners", filepath.ToSlash(cur))
			}
		}
	}
	return rel, nil
}

func checkSyncRoot(p string) error {
	if err := platform.CheckTrustedDir(p); err != nil {
		if errors.Is(err, fs.ErrNotExist) {
			return ErrLocalMissing
		}
		return fmt.Errorf("%w: %v", ErrLocalMissing, err)
	}
	return nil
}

// openRead öffnet eine reguläre Datei im Sync-Ordner zum Lesen (keine Verknüpfung, kein fremder
// harter Link).
func (e *Engine) openRead(osPath string) (*os.File, error) {
	rel, err := e.guardRead(osPath)
	if err != nil {
		return nil, err
	}
	f, err := e.fsys.Open(rel)
	if err != nil {
		return nil, err
	}
	fi, err1 := f.Stat()
	lfi, err2 := e.fsys.Lstat(rel)
	if err1 != nil || err2 != nil || !fi.Mode().IsRegular() || !os.SameFile(fi, lfi) || !e.owner.MayRead(fi) {
		f.Close()
		return nil, errors.New("keine reguläre Datei des Benutzers: " + filepath.ToSlash(rel))
	}
	return f, nil
}

// rename benennt innerhalb des Sync-Ordners um (beide Pfade geprüft).
func (e *Engine) rename(from, to string) error {
	if _, err := e.guard(from); err != nil {
		return err
	}
	if _, err := e.guard(to); err != nil {
		return err
	}
	return os.Rename(from, to)
}

// renameNew benennt innerhalb des Sync-Ordners um, ersetzt aber nie einen Eintrag, der inzwischen unter dem
// Zielnamen entstanden ist (z. B. eine Datei, die der Benutzer gerade dort gespeichert hat).
func (e *Engine) renameNew(from, to string) error {
	if _, err := e.guard(from); err != nil {
		return err
	}
	if _, err := e.guard(to); err != nil {
		return err
	}
	return platform.RenameNoReplace(from, to)
}
