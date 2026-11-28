package platform

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// CheckTrustedDir prüft, dass p ein absoluter, vorhandener Ordner ist und dass der Weg dorthin über
// keine Verknüpfung führt, die ein unprivilegierter Benutzer angelegt haben kann. Läuft der Agent als
// root/SYSTEM, würde er einer solchen Verknüpfung sonst folgen und außerhalb des gedachten Ordners
// lesen, schreiben oder löschen. Erlaubt sind (Unix) Verknüpfungen, die root gehören – ihr Ziel wird
// ebenso geprüft; auf Windows ist keine Verknüpfung (Symlink, Junction) im Pfad erlaubt.
func CheckTrustedDir(p string) error {
	if p == "" || !filepath.IsAbs(p) {
		return errors.New("kein absoluter Pfad: " + p)
	}
	if IsElevated() {
		if err := checkTrustedChain(filepath.Clean(p)); err != nil {
			return err
		}
	}
	fi, err := os.Stat(p)
	if err != nil {
		return err
	}
	if !fi.IsDir() {
		return errors.New("kein Ordner: " + p)
	}
	return nil
}

func checkTrustedChain(path string) error {
	sep := string(filepath.Separator)
	for hops := 0; hops <= 40; hops++ {
		vol := filepath.VolumeName(path)
		comps := strings.Split(strings.Trim(path[len(vol):], `/\`), sep)
		cur := vol + sep
		next := ""
		for i, c := range comps {
			if c == "" {
				continue
			}
			cur = filepath.Join(cur, c)
			fi, err := os.Lstat(cur)
			if err != nil {
				return err
			}
			if fi.IsDir() {
				continue
			}
			if fi.Mode()&os.ModeSymlink == 0 || !symlinkTrusted(fi) {
				return fmt.Errorf("%s ist eine Verknüpfung oder kein Ordner – aus Sicherheitsgründen nicht erlaubt", cur)
			}
			t, err := os.Readlink(cur)
			if err != nil {
				return err
			}
			if !filepath.IsAbs(t) {
				t = filepath.Join(filepath.Dir(cur), t)
			}
			next = filepath.Join(append([]string{t}, comps[i+1:]...)...)
			break
		}
		if next == "" {
			return nil
		}
		path = filepath.Clean(next)
	}
	return errors.New("zu viele Verknüpfungen: " + path)
}
