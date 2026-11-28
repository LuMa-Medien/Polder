package i18n

import (
	"regexp"
	"strings"
)

var appleItem = regexp.MustCompile(`"([^"]+)"|^\s*([A-Za-z][A-Za-z_-]*),?\s*$`)

// ParseAppleLanguages nimmt die erste unterstützte Sprache aus der Ausgabe von
// „defaults read -g AppleLanguages“, z. B. ("de-DE", "en-US").
func ParseAppleLanguages(out string) (Lang, bool) {
	for _, line := range strings.Split(out, "\n") {
		m := appleItem.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		v := m[1]
		if v == "" {
			v = m[2]
		}
		if l, ok := Normalize(v); ok {
			return l, true
		}
	}
	return Default, false
}
