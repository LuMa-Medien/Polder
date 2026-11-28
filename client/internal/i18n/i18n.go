// Package i18n ist die kleine, schlüsselbasierte Übersetzung des Agents (Englisch und Deutsch).
//
// Texte stehen in en.go und de.go (Schlüssel → Text mit Platzhaltern {name}); Englisch ist Standard und
// Rückfall. Mehrzahl: Schlüssel „x.one“ und „x.other“ (Tn). Die Sprache bestimmt Resolve: Option
// (--lang), Konfigurationsfeld „language“, Systemsprache (LC_ALL, LC_MESSAGES, LANG, Windows/macOS-Einstellung).
package i18n

import (
	"fmt"
	"sort"
	"strings"
	"sync/atomic"
)

// Lang ist ein Sprachcode.
type Lang string

// Unterstützte Sprachen.
const (
	EN Lang = "en"
	DE Lang = "de"
)

// Default ist Standard und Rückfall.
const Default = EN

// Supported listet die Sprachen in Anzeigereihenfolge.
var Supported = []Lang{EN, DE}

var (
	en       = map[string]string{}
	de       = map[string]string{}
	catalogs = map[Lang]map[string]string{EN: en, DE: de}
)

// add trägt Texte in einen Katalog ein (die Dateien <bereich>_en.go / <bereich>_de.go).
func add(cat map[string]string, texts map[string]string) {
	for k, v := range texts {
		cat[k] = v
	}
}

var current atomic.Value // Lang

func init() { current.Store(Default) }

// Normalize wandelt Angaben wie „de_DE.UTF-8“, „de-AT“ oder „English“ in eine unterstützte Sprache;
// ok ist false, wenn die Angabe leer oder keine unterstützte Sprache ist.
func Normalize(s string) (Lang, bool) {
	s = strings.ToLower(strings.TrimSpace(s))
	if i := strings.IndexAny(s, ".@"); i >= 0 {
		s = s[:i]
	}
	switch {
	case s == "en" || strings.HasPrefix(s, "en_") || strings.HasPrefix(s, "en-") || s == "english":
		return EN, true
	case s == "de" || strings.HasPrefix(s, "de_") || strings.HasPrefix(s, "de-") || s == "deutsch" || s == "german":
		return DE, true
	}
	return Default, false
}

// FromEnv wählt die Sprache aus Umgebungswerten in der Reihenfolge von LC_ALL, LC_MESSAGES, LANG (POSIX);
// LANGUAGE (Liste, durch „:“ getrennt) wird danach beachtet. „C“ und „POSIX“ gelten als nicht gesetzt.
// getenv ist os.Getenv (für Tests austauschbar).
func FromEnv(getenv func(string) string) (Lang, bool) {
	for _, k := range []string{"LC_ALL", "LC_MESSAGES", "LANG"} {
		v := strings.TrimSpace(getenv(k))
		if v == "" || v == "C" || v == "POSIX" || strings.HasPrefix(v, "C.") {
			continue
		}
		if l, ok := Normalize(v); ok {
			return l, true
		}
		return Default, false // gesetzt, aber nicht unterstützt (z. B. fr_FR) → Standard
	}
	for _, v := range strings.Split(getenv("LANGUAGE"), ":") {
		if l, ok := Normalize(v); ok {
			return l, true
		}
	}
	return Default, false
}

// Resolve bestimmt die Sprache: explicit (Option, Auswahl) vor configured (Konfiguration) vor
// Systemsprache; „system“ bzw. leer überspringt eine Stufe. Unbekannte Angaben werden übersprungen.
func Resolve(explicit, configured string) Lang {
	for _, s := range []string{explicit, configured} {
		if l, ok := Normalize(s); ok {
			return l
		}
	}
	if l, ok := SystemLang(); ok {
		return l
	}
	return Default
}

// Set stellt die Sprache des Prozesses ein.
func Set(l Lang) {
	if _, ok := catalogs[l]; !ok {
		l = Default
	}
	current.Store(l)
}

// Current ist die eingestellte Sprache.
func Current() Lang { return current.Load().(Lang) }

// T übersetzt einen Schlüssel in der eingestellten Sprache. Platzhalter {name} werden aus den Paaren
// „name“, Wert ersetzt. Fehlt der Schlüssel, gilt der englische Text, sonst der Schlüssel selbst.
func T(key string, kv ...any) string { return TL(Current(), key, kv...) }

// TL wie T für eine bestimmte Sprache.
func TL(l Lang, key string, kv ...any) string {
	s, ok := catalogs[l][key]
	if !ok {
		if s, ok = catalogs[Default][key]; !ok {
			return key
		}
	}
	return expand(s, kv)
}

// Tn wählt je nach Anzahl „key.one“ (n == 1) oder „key.other“; {n} steht automatisch zur Verfügung.
func Tn(key string, n int, kv ...any) string { return TnL(Current(), key, n, kv...) }

// TnL wie Tn für eine bestimmte Sprache.
func TnL(l Lang, key string, n int, kv ...any) string {
	form := "other"
	if n == 1 {
		form = "one"
	}
	return TL(l, key+"."+form, append([]any{"n", n}, kv...)...)
}

func expand(s string, kv []any) string {
	if len(kv) < 2 || !strings.Contains(s, "{") {
		return s
	}
	args := make([]string, 0, len(kv))
	for i := 0; i+1 < len(kv); i += 2 {
		args = append(args, "{"+fmt.Sprint(kv[i])+"}", fmt.Sprint(kv[i+1]))
	}
	return strings.NewReplacer(args...).Replace(s)
}

// Keys liefert die Schlüssel einer Sprache (sortiert, für Tests).
func Keys(l Lang) []string {
	out := make([]string, 0, len(catalogs[l]))
	for k := range catalogs[l] {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// Placeholders liefert die Platzhalter {name} eines Textes (sortiert, für Tests).
func Placeholders(s string) []string {
	var out []string
	for {
		i := strings.IndexByte(s, '{')
		if i < 0 {
			break
		}
		j := strings.IndexByte(s[i:], '}')
		if j < 0 {
			break
		}
		out = append(out, s[i+1:i+j])
		s = s[i+j+1:]
	}
	sort.Strings(out)
	return out
}

// Text liefert den Rohtext eines Schlüssels (leer, wenn es ihn nicht gibt).
func Text(l Lang, key string) string { return catalogs[l][key] }
