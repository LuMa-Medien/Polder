package platform

import "strings"

// IsLocalAbs meldet, ob p ein absoluter Pfad auf einem lokalen Laufwerk ist – so, wie ihn der Server liefern
// darf (Ordnerauswahl, includePaths, excludePaths). goos wie runtime.GOOS.
//   - Windows: nur „X:\…“ bzw. „X:/…“. Keine UNC-Pfade (\\host\share): der Dienst (LocalSystem) würde sich
//     mit dem Computerkonto bei einem fremden Rechner anmelden (NTLM-Weiterleitung); keine Gerätepfade
//     (\\?\, \\.\) und kein weiterer Doppelpunkt (alternative Datenströme).
//   - sonst: nur „/…“.
//
// Nie mit NUL-Zeichen.
func IsLocalAbs(goos, p string) bool {
	if p == "" || strings.ContainsRune(p, 0) {
		return false
	}
	if goos != "windows" {
		return strings.HasPrefix(p, "/")
	}
	if len(p) < 3 || p[1] != ':' || (p[2] != '\\' && p[2] != '/') {
		return false
	}
	c := p[0] | 0x20
	if c < 'a' || c > 'z' {
		return false
	}
	return !strings.Contains(p[2:], ":")
}
