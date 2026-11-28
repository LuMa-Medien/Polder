package platform

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"
	"unsafe"

	"golang.org/x/sys/windows"
)

var procSHFileOperationW = windows.NewLazySystemDLL("shell32.dll").NewProc("SHFileOperationW")

const (
	foDelete          = 0x0003
	fofSilent         = 0x0004
	fofNoConfirmation = 0x0010
	fofAllowUndo      = 0x0040
	fofNoErrorUI      = 0x0400
)

// shFileOpStruct entspricht SHFILEOPSTRUCTW.
type shFileOpStruct struct {
	hwnd                  uintptr
	wFunc                 uint32
	pFrom                 *uint16
	pTo                   *uint16
	fFlags                uint16
	fAnyOperationsAborted int32
	hNameMappings         uintptr
	lpszProgressTitle     *uint16
}

// osTrash verschiebt über die Shell in den Papierkorb. Als Dienst (LocalSystem) landete die
// Datei im Papierkorb des SYSTEM-Kontos, den der Benutzer nicht sieht – dann gilt der
// Ersatz-Papierkorb im Sync-Ordner.
func osTrash(path, _ string) (string, error) {
	if IsLocalSystem() {
		return "", errors.New("Dienst als LocalSystem")
	}
	abs, err := filepath.Abs(path)
	if err != nil {
		return "", err
	}
	// pFrom ist eine doppelt nullterminierte Liste.
	from, err := windows.UTF16FromString(abs)
	if err != nil {
		return "", err
	}
	from = append(from, 0)
	op := shFileOpStruct{
		wFunc:  foDelete,
		pFrom:  &from[0],
		fFlags: fofAllowUndo | fofNoConfirmation | fofSilent | fofNoErrorUI,
	}
	r, _, _ := procSHFileOperationW.Call(uintptr(unsafe.Pointer(&op)))
	if r != 0 || op.fAnyOperationsAborted != 0 {
		return "", errors.New("SHFileOperation fehlgeschlagen")
	}
	if _, err := os.Lstat(abs); err == nil {
		return "", errors.New("Datei noch vorhanden")
	}
	return "Papierkorb", nil
}

// fallbackTrash: <syncRoot>/.polder-papierkorb. Der Ordner muss ein echter Ordner sein (keine Junction
// oder Verknüpfung, die der Benutzer angelegt haben kann).
func fallbackTrash(path, syncRoot string) (string, error) {
	dir := filepath.Join(syncRoot, FallbackTrashDir)
	if err := os.Mkdir(dir, 0o700); err != nil && !os.IsExist(err) {
		return "", err
	}
	if fi, err := os.Lstat(dir); err != nil || !fi.IsDir() {
		return "", errors.New(dir + " ist kein Ordner (Verknüpfung?)")
	}
	base := time.Now().Format("2006-01-02 15-04-05") + " " + filepath.Base(path)
	for i := 1; ; i++ {
		name := base
		if i > 1 {
			name = fmt.Sprintf("%s (%d)", base, i)
		}
		dst := filepath.Join(dir, name)
		if _, err := os.Lstat(dst); err == nil {
			continue
		}
		if err := os.Rename(path, dst); err != nil {
			return "", err
		}
		return dst, nil
	}
}
