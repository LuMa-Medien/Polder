package i18n

import (
	"context"
	"os"
	"os/exec"
	"time"
)

// SystemLang: LC_ALL/LC_MESSAGES/LANG, sonst die bevorzugte Sprache des Benutzers
// (defaults read -g AppleLanguages, nur lesend).
func SystemLang() (Lang, bool) {
	if l, ok := FromEnv(os.Getenv); ok {
		return l, true
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, "defaults", "read", "-g", "AppleLanguages").Output()
	if err != nil {
		return Default, false
	}
	return ParseAppleLanguages(string(out))
}
