package i18n

import (
	"os"

	"golang.org/x/sys/windows"
)

// SystemLang: Umgebungsvariablen (z. B. Git-Bash), sonst die Anzeigesprache des Benutzers
// (GetUserDefaultUILanguage; die Hauptsprache steht in den unteren 10 Bit: 0x07 = Deutsch, 0x09 = Englisch).
func SystemLang() (Lang, bool) {
	if l, ok := FromEnv(os.Getenv); ok {
		return l, true
	}
	r, _, _ := windows.NewLazySystemDLL("kernel32.dll").NewProc("GetUserDefaultUILanguage").Call()
	switch r & 0x3ff {
	case 0x07:
		return DE, true
	case 0x09:
		return EN, true
	}
	return Default, false
}
