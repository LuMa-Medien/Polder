package main

import (
	"fmt"
	"strings"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

// extractLang nimmt --lang=XX bzw. --lang XX aus den Argumenten (an beliebiger Stelle) und liefert die
// übrigen Argumente sowie den Wert.
func extractLang(args []string) (rest []string, lang string) {
	for i := 0; i < len(args); i++ {
		a := args[i]
		switch {
		case strings.HasPrefix(a, "--lang="):
			lang = strings.TrimPrefix(a, "--lang=")
		case a == "--lang" && i+1 < len(args):
			lang = args[i+1]
			i++
		default:
			rest = append(rest, a)
		}
	}
	return rest, lang
}

// setupLanguage stellt die Sprache ein: --lang vor config.json („language“) vor Systemsprache; Standard Englisch.
// Fehler beim Lesen der Konfiguration sind hier unwichtig (der Befehl meldet sie selbst).
func setupLanguage(flagValue string) {
	configured := ""
	if flagValue == "" {
		if c, err := store().Load(); err == nil && c != nil {
			configured = c.Language
		}
	}
	i18n.Set(i18n.Resolve(flagValue, configured))
}

// tr übersetzt einen Schlüssel (siehe internal/i18n).
func tr(key string, kv ...any) string { return i18n.T(key, kv...) }

// fmtPercent formatiert einen Prozentwert mit einer Nachkommastelle (Komma im Deutschen).
func fmtPercent(p float64) string {
	s := fmt.Sprintf("%.1f", p)
	if i18n.Current() == i18n.DE {
		s = strings.ReplaceAll(s, ".", ",")
	}
	return s
}

// dueReason übersetzt die Begründung der nächsten Sicherung aus dem Code der lokalen Schnittstelle
// (leer, wenn der Zeitpunkt selbst genügt).
func dueReason(b agent.BackupStatus) string {
	switch b.NextDueCode {
	case "power", "awaiting", "module", "paused":
		return tr("due." + b.NextDueCode)
	case "load":
		return b.NextDueReason
	}
	return ""
}
