//go:build !windows && !darwin

package i18n

import "os"

// SystemLang liest die Systemsprache aus den Umgebungsvariablen.
func SystemLang() (Lang, bool) { return FromEnv(os.Getenv) }
