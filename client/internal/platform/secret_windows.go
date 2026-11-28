package platform

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"unsafe"

	"golang.org/x/sys/windows"
)

// restrictFile setzt eine geschützte DACL (keine Vererbung): SYSTEM und Administratoren
// Vollzugriff, optional ein Benutzer nur Lesen. readers.Group wird auf Windows ignoriert.
func restrictFile(path string, readers Readers) error {
	sddl := "D:P(A;;FA;;;SY)(A;;FA;;;BA)"
	if !IsElevated() {
		// Entwicklung/Betrieb ohne Administratorrechte: der eigene Benutzer behält Zugriff
		if u, err := windows.GetCurrentProcessToken().GetTokenUser(); err == nil {
			sddl += "(A;;FA;;;" + u.User.Sid.String() + ")"
		}
	}
	if readers.AllUsers {
		sddl += "(A;;FR;;;BU)"
	}
	if readers.User != "" {
		sid, err := lookupSID(readers.User)
		if err != nil {
			return err
		}
		sddl += "(A;;FR;;;" + sid + ")"
	}
	sd, err := windows.SecurityDescriptorFromString(sddl)
	if err != nil {
		return err
	}
	dacl, _, err := sd.DACL()
	if err != nil {
		return err
	}
	return windows.SetNamedSecurityInfo(path, windows.SE_FILE_OBJECT,
		windows.DACL_SECURITY_INFORMATION|windows.PROTECTED_DACL_SECURITY_INFORMATION,
		nil, nil, dacl, nil)
}

func lookupSID(name string) (string, error) {
	if strings.HasPrefix(strings.ToUpper(name), "S-1-") {
		if _, err := windows.StringToSid(name); err != nil {
			return "", fmt.Errorf("ungültige SID %q: %w", name, err)
		}
		return name, nil
	}
	sid, _, _, err := windows.LookupSID("", name)
	if err != nil {
		return "", fmt.Errorf("Benutzer %q unbekannt: %w", name, err)
	}
	return sid.String(), nil
}

func replaceFile(from, to string) error {
	// os.Rename nutzt MoveFileEx mit MOVEFILE_REPLACE_EXISTING; die DACL der Quelle bleibt erhalten.
	return os.Rename(from, to)
}

// trustedInstallerSID ist NT SERVICE\TrustedInstaller.
const trustedInstallerSID = "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464"

func trustedSID(s *windows.SID) bool {
	return s != nil && (s.IsWellKnown(windows.WinLocalSystemSid) || s.IsWellKnown(windows.WinBuiltinAdministratorsSid) ||
		s.String() == trustedInstallerSID)
}

// Rechte, mit denen sich der Inhalt oder die Rechte einer Datei ändern lassen.
const writeRights = windows.FILE_WRITE_DATA | windows.FILE_APPEND_DATA | windows.FILE_WRITE_EA |
	windows.WRITE_DAC | windows.WRITE_OWNER | windows.DELETE | windows.GENERIC_WRITE | windows.GENERIC_ALL

// checkProtected: Besitzer SYSTEM/Administratoren/TrustedInstaller, keine Verknüpfung, kein
// Schreibrecht für andere Konten. readers wird auf Windows nicht gebraucht (Leser haben nur FR).
func checkProtected(path string, _ Readers) error {
	fi, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !fi.Mode().IsRegular() {
		return fmt.Errorf("%s ist keine reguläre Datei", path)
	}
	return checkACL(path)
}

// checkACL: Besitzer SYSTEM/Administratoren/TrustedInstaller und kein Schreibrecht für andere Konten.
func checkACL(path string) error {
	sd, err := windows.GetNamedSecurityInfo(path, windows.SE_FILE_OBJECT,
		windows.OWNER_SECURITY_INFORMATION|windows.DACL_SECURITY_INFORMATION)
	if err != nil {
		return err
	}
	owner, _, err := sd.Owner()
	if err != nil || !trustedSID(owner) {
		return fmt.Errorf("%s gehört nicht SYSTEM/Administratoren", path)
	}
	dacl, _, err := sd.DACL()
	if err != nil || dacl == nil {
		return fmt.Errorf("%s hat keine Zugriffsliste", path)
	}
	for i := uint16(0); i < dacl.AceCount; i++ {
		var ace *windows.ACCESS_ALLOWED_ACE
		if err := windows.GetAce(dacl, uint32(i), &ace); err != nil {
			return err
		}
		if ace.Header.AceType != windows.ACCESS_ALLOWED_ACE_TYPE || ace.Header.AceFlags&windows.INHERIT_ONLY_ACE != 0 {
			continue
		}
		sid := (*windows.SID)(unsafe.Pointer(&ace.SidStart))
		if !trustedSID(sid) && ace.Mask&writeRights != 0 {
			return fmt.Errorf("%s ist für %s schreibbar", path, sid.String())
		}
	}
	return nil
}

// RestrictConfigDir: Besitzer Administratoren, geschützte DACL (vererbt) – SYSTEM und Administratoren
// Vollzugriff, Benutzer nur Lesen. Unter %ProgramData% dürfen sonst alle Benutzer Dateien anlegen
// (z. B. config.json, token oder Temp-Dateien unterschieben).
func RestrictConfigDir(path string) error {
	sd, err := windows.SecurityDescriptorFromString("O:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;0x1200a9;;;BU)")
	if err != nil {
		return err
	}
	owner, _, err := sd.Owner()
	if err != nil {
		return err
	}
	dacl, _, err := sd.DACL()
	if err != nil {
		return err
	}
	return windows.SetNamedSecurityInfo(path, windows.SE_FILE_OBJECT,
		windows.OWNER_SECURITY_INFORMATION|windows.DACL_SECURITY_INFORMATION|windows.PROTECTED_DACL_SECURITY_INFORMATION,
		owner, nil, dacl, nil)
}

// RestrictDir beschränkt ein Verzeichnis (mit Vererbung) auf SYSTEM und Administratoren.
// Gebraucht für Daten und Logs unter %ProgramData% (dort dürfen sonst alle Benutzer lesen).
func RestrictDir(path string) error {
	sd, err := windows.SecurityDescriptorFromString("O:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)")
	if err != nil {
		return err
	}
	owner, _, err := sd.Owner()
	if err != nil {
		return err
	}
	dacl, _, err := sd.DACL()
	if err != nil {
		return err
	}
	return windows.SetNamedSecurityInfo(path, windows.SE_FILE_OBJECT,
		windows.OWNER_SECURITY_INFORMATION|windows.DACL_SECURITY_INFORMATION|windows.PROTECTED_DACL_SECURITY_INFORMATION,
		owner, nil, dacl, nil)
}

// CheckFolderOwner prüft (nur als SYSTEM/Administrator), dass ein Ordner dem Benutzer readers.User
// gehört. Ohne Benutzer gibt es keine Einschränkung (dann können nur Administratoren die lokale
// Schnittstelle nutzen).
func CheckFolderOwner(path string, readers Readers) error {
	if !IsElevated() || readers.User == "" {
		return nil
	}
	want, err := lookupSID(readers.User)
	if err != nil {
		return err
	}
	sd, err := windows.GetNamedSecurityInfo(path, windows.SE_FILE_OBJECT, windows.OWNER_SECURITY_INFORMATION)
	if err != nil {
		return err
	}
	owner, _, err := sd.Owner()
	if err != nil || owner == nil || !strings.EqualFold(owner.String(), want) {
		return fmt.Errorf("%s gehört nicht dem Benutzer der Oberfläche", path)
	}
	return nil
}

// LookupUserIDs gibt es nur unter Unix.
func LookupUserIDs(name string) (uid, gid uint32, groups []uint32, err error) {
	return 0, 0, nil, fmt.Errorf("Programme mit den Rechten von %q starten: unter Windows nicht möglich", name)
}

// OwnerName gibt es nur unter Unix.
func OwnerName(string) string { return "" }

// CheckProtectedExecutable prüft, dass eine Programmdatei, die als SYSTEM-Dienst laufen soll, und ihr
// Ordner nur von SYSTEM/Administratoren geändert werden können.
func CheckProtectedExecutable(exe string) error {
	if err := checkProtected(exe, Readers{}); err != nil {
		return err
	}
	return checkACL(filepath.Dir(exe))
}
