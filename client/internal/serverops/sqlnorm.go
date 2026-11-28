package serverops

import (
	"regexp"
	"strings"
	"unicode"
	"unicode/utf8"
)

// Normalisieren von SQL-Texten, bevor sie den Server verlassen (Datenbank-Last in den Betriebsdetails): Werte
// dürfen nie gemeldet werden – nur die Form der Abfrage. Ersetzt werden Zeichenketten ('…', bei MySQL auch "…",
// PostgreSQL $tag$…$tag$, E'…', X'…', _utf8mb4'…'), Zahlen (auch 0x…, 1.5e3, .5) und Platzhalter ($1) durch „?“,
// Listen „(?, ?, …)“ bzw. „VALUES (?, ?), (?, ?)“ durch „(?)“. Kommentare (--, #, /* */) entfallen, Leerraum wird
// zusammengefasst, das Ergebnis auf sqlTextMax Zeichen gekürzt. Unvollständige Zeichenketten (abgeschnittener
// Text) gelten bis zum Ende als Wert. Im Zweifel wird eher zu viel ersetzt als zu wenig.
const sqlTextMax = 300

var (
	sqlListRe    = regexp.MustCompile(`\(\s*\?(?:\s*,\s*\?)*\s*\)`)
	sqlRowsRe    = regexp.MustCompile(`\(\?\)(?:\s*,\s*\(\?\))+`)
	sqlRepeatRe  = regexp.MustCompile(`\?(?:\s*,\s*\?)+`)
	sqlInDotsRe  = regexp.MustCompile(`\(\s*\.\.\.\s*\)`)
	sqlSpacingRe = regexp.MustCompile(`\s+`)
)

// normalizeSQL liefert die Form der Abfrage ohne Werte (mysql: MySQL/MariaDB-Syntax, sonst PostgreSQL).
func normalizeSQL(s string, mysql bool) string {
	s = strings.ToValidUTF8(s, "?")
	var b strings.Builder
	b.Grow(min(len(s), 4*sqlTextMax))
	n := len(s)
	prevIdent := func() bool {
		out := b.String()
		if out == "" {
			return false
		}
		r, _ := utf8.DecodeLastRuneInString(out)
		return isIdentRune(r) || r == '$'
	}
	for i := 0; i < n; {
		// genug für die gekürzte Ausgabe (Listen werden danach noch verkürzt)
		if b.Len() > 8*sqlTextMax {
			break
		}
		c := s[i]
		switch {
		case c == '\'':
			i = skipQuoted(s, i, '\'', true)
			b.WriteByte('?')
		case c == '"' && mysql:
			i = skipQuoted(s, i, '"', true)
			b.WriteByte('?')
		case c == '"' || c == '`':
			// Bezeichner (PostgreSQL "…", MySQL `…`) bleiben; nur Verdopplung maskiert
			j := skipQuoted(s, i, c, false)
			b.WriteString(s[i:j])
			i = j
		case c == '-' && i+1 < n && s[i+1] == '-', c == '#' && mysql:
			for i < n && s[i] != '\n' {
				i++
			}
			b.WriteByte(' ')
		case c == '/' && i+1 < n && s[i+1] == '*':
			j := strings.Index(s[i+2:], "*/")
			if j < 0 {
				i = n
			} else {
				i += j + 4
			}
			b.WriteByte(' ')
		case c == '$' && !mysql && !prevIdent():
			if j, ok := dollarQuoted(s, i); ok {
				i = j
				b.WriteByte('?')
				break
			}
			// Platzhalter $1
			j := i + 1
			for j < n && s[j] >= '0' && s[j] <= '9' {
				j++
			}
			if j > i+1 {
				i = j
				b.WriteByte('?')
				break
			}
			b.WriteByte(c)
			i++
		case (c >= '0' && c <= '9' || c == '.' && i+1 < n && s[i+1] >= '0' && s[i+1] <= '9') && !prevIdent():
			j := i
			for j < n {
				d := s[j]
				if d >= '0' && d <= '9' || d >= 'a' && d <= 'z' || d >= 'A' && d <= 'Z' || d == '_' || d == '.' {
					j++
					continue
				}
				// Exponent mit Vorzeichen (1e-5)
				if (d == '+' || d == '-') && j > i && (s[j-1] == 'e' || s[j-1] == 'E') {
					j++
					continue
				}
				break
			}
			i = j
			b.WriteByte('?')
		default:
			r, size := utf8.DecodeRuneInString(s[i:])
			if isIdentRune(r) {
				j := i
				for j < n {
					r2, sz := utf8.DecodeRuneInString(s[j:])
					if !isIdentRune(r2) {
						break
					}
					j += sz
				}
				word := s[i:j]
				// Präfix einer Zeichenkette: X'…', B'…', N'…', E'…', U&'…', _utf8mb4'…'
				if j < n && s[j] == '\'' && (len(word) == 1 && strings.ContainsAny(word, "xXbBnNeE") || word[0] == '_') {
					i = skipQuoted(s, j, '\'', true)
					b.WriteByte('?')
					break
				}
				if j+1 < n && s[j] == '&' && s[j+1] == '\'' && (word == "U" || word == "u") {
					i = skipQuoted(s, j+1, '\'', true)
					b.WriteByte('?')
					break
				}
				b.WriteString(word)
				i = j
				break
			}
			if unicode.IsControl(r) || unicode.IsSpace(r) || r == ' ' || r == ' ' {
				b.WriteByte(' ')
			} else {
				b.WriteRune(r)
			}
			i += size
		}
	}
	out := sqlSpacingRe.ReplaceAllString(b.String(), " ")
	out = sqlListRe.ReplaceAllString(out, "(?)")
	out = sqlInDotsRe.ReplaceAllString(out, "(?)")
	out = sqlRowsRe.ReplaceAllString(out, "(?)")
	out = sqlRepeatRe.ReplaceAllString(out, "?")
	out = strings.TrimSpace(strings.TrimRight(strings.TrimSpace(out), ";"))
	return cleanLabel(out, sqlTextMax)
}

// skipQuoted überspringt eine Zeichenkette bzw. einen Bezeichner ab s[i] == q (Verdopplung maskiert, bei
// Zeichenketten auch Backslash; ohne Ende bis zum Textende) und liefert den Index dahinter.
func skipQuoted(s string, i int, q byte, backslash bool) int {
	n := len(s)
	for j := i + 1; j < n; j++ {
		switch s[j] {
		case '\\':
			if backslash {
				j++
			}
		case q:
			if j+1 < n && s[j+1] == q {
				j++
				continue
			}
			return j + 1
		}
	}
	return n
}

// dollarQuoted: PostgreSQL $tag$…$tag$ ab s[i] == '$'; ok = es ist eine (ggf. unvollständige) Zeichenkette.
func dollarQuoted(s string, i int) (int, bool) {
	j := i + 1
	for j < len(s) && (s[j] == '_' || s[j] >= 'a' && s[j] <= 'z' || s[j] >= 'A' && s[j] <= 'Z' || j > i+1 && s[j] >= '0' && s[j] <= '9') {
		j++
	}
	if j >= len(s) || s[j] != '$' {
		return 0, false
	}
	tag := s[i : j+1]
	k := strings.Index(s[j+1:], tag)
	if k < 0 {
		return len(s), true
	}
	return j + 1 + k + len(tag), true
}

func isIdentRune(r rune) bool {
	return r == '_' || r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r > 0x7f && (unicode.IsLetter(r) || unicode.IsDigit(r))
}

// truncateRunes kürzt auf höchstens max Zeichen (mit „…“).
func truncateRunes(s string, max int) string {
	if utf8.RuneCountInString(s) <= max {
		return s
	}
	r := []rune(s)
	return strings.TrimSpace(string(r[:max-1])) + "…"
}

// cleanLabel: kurzer Name (Datenbank, Benutzer, Zustand) als einzeilige, gültige Zeichenkette.
func cleanLabel(s string, max int) string {
	s = strings.ToValidUTF8(s, "")
	s = strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || r == ' ' || r == ' ' {
			return ' '
		}
		return r
	}, s)
	return truncateRunes(strings.TrimSpace(sqlSpacingRe.ReplaceAllString(s, " ")), max)
}
