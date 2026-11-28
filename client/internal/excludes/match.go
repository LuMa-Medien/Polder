package excludes

import (
	"path"
	"strings"
	"unicode"
)

// Matcher wertet Ausschlussmuster so aus wie restic (internal/filter, Stand 0.18): Muster und
// Pfad werden in Bestandteile zerlegt; ein Muster trifft, wenn es auf eine zusammenhängende
// Folge von Bestandteilen passt (absolute Muster nur ab der Wurzel). Damit trifft ein Muster
// auch alles unterhalb eines getroffenen Ordners. „**“ steht für beliebig viele Ordner, „!“
// nimmt zuvor ausgeschlossene Pfade wieder auf (Reihenfolge zählt). Unter Windows gilt „\“ als
// Trenner und Groß-/Kleinschreibung zählt nicht (wie --iexclude-file).
type Matcher struct {
	pats    []mpattern
	windows bool
}

type mpattern struct {
	orig  string
	parts []mpart
	neg   bool
}

type mpart struct {
	pat    string // "/" = Wurzel absoluter Muster, "" = „**“
	simple bool
}

// NewMatcher bereitet die Muster vor (leere Muster und Kommentare entfallen wie in der
// Ausschlussdatei; Wiederholungen bleiben, sie zählen nach „!“-Mustern).
func NewMatcher(patterns []string, windows bool) *Matcher {
	m := &Matcher{windows: windows}
	for _, p := range patterns {
		p = strings.TrimSpace(p)
		if p == "" || strings.HasPrefix(p, "#") || strings.ContainsAny(p, "\r\n") {
			continue
		}
		m.pats = append(m.pats, m.prepare(p))
	}
	return m
}

func (m *Matcher) prepare(p string) mpattern {
	mp := mpattern{orig: p}
	if strings.HasPrefix(p, "!") {
		mp.neg = true
		p = p[1:]
	}
	for _, part := range m.split(p) {
		simple := !strings.ContainsAny(part, `\[]*?`)
		if part == "**" {
			part = ""
		}
		mp.parts = append(mp.parts, mpart{pat: part, simple: simple})
	}
	return mp
}

// split zerlegt einen (bereinigten) Pfad; bei absoluten Pfaden ist der erste Bestandteil „/“.
func (m *Matcher) split(p string) []string {
	if m.windows {
		p = strings.ToLower(strings.ReplaceAll(p, `\`, "/"))
	}
	p = path.Clean(p)
	parts := strings.Split(p, "/")
	if parts[0] == "" {
		parts[0] = "/"
	}
	return parts
}

// Match meldet, ob p ausgeschlossen ist, und das (letzte) Muster, das ihn ausschließt.
func (m *Matcher) Match(p string) (bool, string) {
	if p == "" || len(m.pats) == 0 {
		return false, ""
	}
	strs := m.split(p)
	matched, by := false, ""
	for _, pat := range m.pats {
		if !matchParts(pat.parts, strs) {
			continue
		}
		if pat.neg {
			matched, by = false, ""
		} else {
			matched, by = true, pat.orig
		}
	}
	return matched, by
}

// MatchOne prüft ein einzelnes (nicht negiertes) Muster.
func MatchOne(pattern, p string, windows bool) bool {
	m := &Matcher{windows: windows}
	if strings.HasPrefix(pattern, "!") || strings.TrimSpace(pattern) == "" {
		return false
	}
	return matchParts(m.prepare(pattern).parts, m.split(p))
}

func matchParts(parts []mpart, strs []string) bool {
	for pos, item := range parts {
		if item.pat != "" {
			continue
		}
		// „**“ schrittweise in einzelne „*“ auflösen (wie restic)
		for i := 0; i <= len(strs)-len(parts)+1; i++ {
			np := append([]mpart{}, parts[:pos]...)
			for j := 0; j < i; j++ {
				np = append(np, mpart{pat: "*"})
			}
			np = append(np, parts[pos+1:]...)
			if matchParts(np, strs) {
				return true
			}
		}
		return false
	}
	if len(parts) == 0 {
		return len(strs) == 0
	}
	if len(parts) > len(strs) {
		return false
	}
	minOff, maxOff := 0, len(strs)-len(parts)
	if parts[0].pat == "/" {
		maxOff = 0
	} else if strs[0] == "/" {
		minOff = 1
	}
outer:
	for off := maxOff; off >= minOff; off-- {
		for i := len(parts) - 1; i >= 0; i-- {
			ok := false
			if parts[i].simple {
				ok = parts[i].pat == strs[off+i]
			} else {
				ok, _ = path.Match(parts[i].pat, strs[off+i])
			}
			if !ok {
				continue outer
			}
		}
		return true
	}
	return false
}

// Literal macht aus einem Ordnerpfad ein restic-Muster, das genau diesen Ordner samt Inhalt trifft:
// Platzhalterzeichen werden maskiert (Windows kennt kein Escape-Zeichen → „?“), Leerzeichen am
// Ende (restic kürzt Zeilen der Ausschlussdatei) werden zu „?“.
func Literal(p string, windows bool) string {
	var b strings.Builder
	for _, r := range p {
		switch r {
		case '*', '?', '[', ']':
			if windows {
				b.WriteRune('?')
			} else {
				b.WriteRune('\\')
				b.WriteRune(r)
			}
		case '\\':
			if windows {
				b.WriteRune(r)
			} else {
				b.WriteString(`\\`)
			}
		default:
			b.WriteRune(r)
		}
	}
	s := b.String()
	trimmed := strings.TrimRightFunc(s, unicode.IsSpace)
	return trimmed + strings.Repeat("?", len([]rune(s))-len([]rune(trimmed)))
}

// escapeForFile schützt „$“ vor der Ersetzung von Umgebungsvariablen, die restic beim Lesen der
// Ausschlussdatei vornimmt („$Recycle.Bin“ würde sonst zu „.Bin“): „$“ vor einem Namen wird zur
// Zeichenklasse „[$]“ (gilt für restic 0.17 und 0.18; innerhalb einer Klasse bleibt es stehen).
func escapeForFile(p string, windows bool) string {
	if !strings.Contains(p, "$") {
		return p
	}
	var b strings.Builder
	inClass := false
	rs := []rune(p)
	for i := 0; i < len(rs); i++ {
		r := rs[i]
		switch {
		case r == '\\' && !windows && i+2 < len(rs) && rs[i+1] == '$' && !inClass && expandsAfterDollar(rs[i+2]):
			b.WriteString("[$]") // „\$“ = „$“, aber restic ersetzt vor dem Auswerten der Escapes
			i++
			continue
		case r == '\\' && !windows && i+1 < len(rs):
			b.WriteRune(r)
			b.WriteRune(rs[i+1])
			i++
			continue
		case r == '[' && !inClass:
			inClass = true
		case r == ']' && inClass:
			inClass = false
		case r == '$' && !inClass && i+1 < len(rs) && expandsAfterDollar(rs[i+1]):
			b.WriteString("[$]")
			continue
		}
		b.WriteRune(r)
	}
	return b.String()
}

// expandsAfterDollar: Zeichen, nach denen os.Expand „$“ als Variable liest.
func expandsAfterDollar(r rune) bool {
	return r == '{' || r == '_' || r < 128 && (unicode.IsLetter(r) || unicode.IsDigit(r)) ||
		strings.ContainsRune("*#$@!?-", r)
}
