package pairing

import (
	"net/url"
	"runtime"
	"strings"
	"unicode"
)

// SafeLink prüft eine vom Server gelieferte Adresse (Kopplungslink), bevor der Agent sie im Browser
// öffnet: nur https (http nur bei einem Server auf diesem Rechner) und nur Host und Port des Servers, mit
// dem gekoppelt wird. „polder-agent pair“ läuft als root – ein fremdes Schema (file:, smb:, ms-…:) an
// xdg-open bzw. url.dll übergeben könnte Programme starten.
func SafeLink(serverURL, raw string) (string, bool) {
	srv, err1 := url.Parse(serverURL)
	u, err2 := url.Parse(strings.TrimSpace(raw))
	if err1 != nil || err2 != nil || u.User != nil || u.Opaque != "" {
		return "", false
	}
	if !strings.EqualFold(u.Scheme, srv.Scheme) || !strings.EqualFold(u.Host, srv.Host) {
		return "", false
	}
	if u.Scheme != "https" && u.Scheme != "http" {
		return "", false
	}
	return u.String(), true
}

// Printable entfernt Steuerzeichen aus Text vom Server, bevor er im Terminal steht (keine
// Escape-Sequenzen).
func Printable(s string) string {
	return strings.Map(func(r rune) rune {
		if unicode.IsControl(r) {
			return -1
		}
		return r
	}, s)
}

// BrowserURL liefert die Adresse, die im Browser geöffnet wird. Unter Linux/macOS ohne den
// Kopplungscode: der Browser bekommt die Adresse als Programmargument, und die Argumente fremder
// Prozesse kann dort jeder lokale Benutzer lesen (ps, /proc/*/cmdline). Wer den Code zuerst in seinem
// eigenen Konto bestätigt, bekäme das Gerät – samt Backups des ganzen Rechners. Der Code steht im
// Terminal bzw. in der Oberfläche und wird im Web eingegeben.
func BrowserURL(raw string) string {
	return browserURL(runtime.GOOS, raw)
}

func browserURL(goos, raw string) string {
	if goos == "windows" {
		return raw // Befehlszeilen fremder Prozesse sind dort für normale Benutzer nicht lesbar
	}
	u, err := url.Parse(raw)
	if err != nil {
		return raw
	}
	u.RawQuery = dropCode(u.RawQuery)
	if path, q, ok := strings.Cut(u.Fragment, "?"); ok {
		if q = dropCode(q); q != "" {
			u.Fragment = path + "?" + q
		} else {
			u.Fragment = path
		}
		u.RawFragment = ""
	}
	return u.String()
}

func dropCode(q string) string {
	if q == "" {
		return ""
	}
	v, err := url.ParseQuery(q)
	if err != nil {
		return ""
	}
	v.Del("code")
	return v.Encode()
}
