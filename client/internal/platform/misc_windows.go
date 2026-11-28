package platform

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/sys/windows"
)

// IsElevated: läuft der Prozess mit Administratorrechten (bzw. als Dienst)?
func IsElevated() bool {
	return windows.GetCurrentProcessToken().IsElevated()
}

// IsLocalSystem: läuft der Prozess als LocalSystem (Dienst)?
func IsLocalSystem() bool {
	u, err := windows.GetCurrentProcessToken().GetTokenUser()
	if err != nil {
		return false
	}
	return u.User.Sid.IsWellKnown(windows.WinLocalSystemSid)
}

// OpenURL öffnet einen Link im Standardbrowser.
func OpenURL(url string) error {
	cmd := exec.Command("rundll32", "url.dll,FileProtocolHandler", url)
	if err := cmd.Start(); err != nil {
		return err
	}
	go func() { _ = cmd.Wait() }()
	return nil
}

// FixedDrives liefert alle lokalen festen Laufwerke, z. B. ["C:\\", "D:\\"].
func FixedDrives() []string {
	mask, err := windows.GetLogicalDrives()
	if err != nil {
		return []string{`C:\`}
	}
	var out []string
	for i := 0; i < 26; i++ {
		if mask&(1<<uint(i)) == 0 {
			continue
		}
		root := string(rune('A'+i)) + `:\`
		p, err := windows.UTF16PtrFromString(root)
		if err != nil {
			continue
		}
		if windows.GetDriveType(p) == windows.DRIVE_FIXED {
			out = append(out, root)
		}
	}
	if len(out) == 0 {
		out = []string{`C:\`}
	}
	return out
}

// Owner: auf Windows erben neue Dateien die ACLs des Ordners – nichts zu tun.
type Owner struct{ Valid bool }

// OwnerOf liefert auf Windows einen leeren Besitzer.
func OwnerOf(string) Owner { return Owner{} }

// Apply ist auf Windows ohne Wirkung.
func (Owner) Apply(string) error { return nil }

// ApplyFile ist auf Windows ohne Wirkung.
func (Owner) ApplyFile(*os.File) error { return nil }

// MayRead: auf Windows legen nur Benutzer mit Schreibrecht auf das Ziel harte Links an.
func (Owner) MayRead(os.FileInfo) bool { return true }

// OwnsDir: auf Windows prüft CheckFolderOwner den Sync-Ordner; neue Dateien erben dessen ACLs.
func (Owner) OwnsDir(os.FileInfo) bool { return true }

// SetFileTimes setzt Zugriffs- und Änderungszeit einer geöffneten Datei.
func SetFileTimes(f *os.File, t time.Time) error {
	ft := windows.NsecToFiletime(t.UnixNano())
	return windows.SetFileTime(windows.Handle(f.Fd()), nil, &ft, &ft)
}

// symlinkTrusted: auf Windows ist keine Verknüpfung im Pfad eines Sync-Ordners erlaubt.
func symlinkTrusted(os.FileInfo) bool { return false }

// SameDevice vergleicht die Laufwerksbuchstaben bzw. Volumes.
func SameDevice(a, b string) bool {
	va, err1 := volumeOf(a)
	vb, err2 := volumeOf(b)
	return err1 == nil && err2 == nil && va == vb
}

// IsMountPoint meldet, ob path die Wurzel eines Volumes ist (Laufwerk oder in einen Ordner eingebundenes Volume).
func IsMountPoint(path string) (bool, error) {
	v, err := volumeOf(path)
	if err != nil {
		return false, err
	}
	return strings.EqualFold(strings.TrimRight(v, `\`), strings.TrimRight(filepath.Clean(path), `\`)), nil
}

func volumeOf(path string) (string, error) {
	p, err := windows.UTF16PtrFromString(path)
	if err != nil {
		return "", err
	}
	buf := make([]uint16, windows.MAX_PATH+1)
	if err := windows.GetVolumePathName(p, &buf[0], uint32(len(buf))); err != nil {
		return "", err
	}
	return windows.UTF16ToString(buf), nil
}
