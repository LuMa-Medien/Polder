package excludes

import "testing"

// Festlegung des Webs (docs/API.md, Ordnerauswahl): ein Einschluss hebt eine eingebaute Ausnahme nur
// im Ausnahme-Ordner selbst oder darunter auf, nicht von oberhalb; ein Ausschluss schlägt jeden Einschluss.
func TestWebSelectionRules(t *testing.T) {
	excluded := func(inc, exc []string, p string) bool {
		ok, _ := NewMatcher(Build("linux", nil, nil, nil, Options{IncludePaths: inc, ExcludePaths: exc}), false).Match(p)
		return ok
	}
	if !excluded([]string{"/var"}, nil, "/var/cache/apt") || excluded([]string{"/var"}, nil, "/var/log") {
		t.Fatal(`["/var"] darf /var/cache nicht sichern`)
	}
	if excluded([]string{"/var", "/var/cache"}, nil, "/var/cache/apt") {
		t.Fatal(`["/var", "/var/cache"] sichert /var/cache`)
	}
	if !excluded([]string{"/var/cache/apt"}, []string{"/var/cache"}, "/var/cache/apt/x") {
		t.Fatal("Ausschluss schlägt Einschluss darunter")
	}
	if !excluded([]string{"/home"}, []string{"/home/max/Videos"}, "/home/max/Videos/a") ||
		excluded([]string{"/home"}, []string{"/home/max/Videos"}, "/home/max/Bilder") {
		t.Fatal("Ausschluss unter Einschluss")
	}
	// Windows ohne Groß-/Kleinschreibung
	w := NewMatcher(Build("windows", nil, nil, nil, Options{SystemDrive: "C:", IncludePaths: []string{`C:\Windows`}, ExcludePaths: []string{`C:\Windows\Temp`}}), true)
	if ok, _ := w.Match(`c:\windows\system32`); ok {
		t.Fatal("ausdrücklich gewählt")
	}
	if ok, _ := w.Match(`C:\WINDOWS\TEMP\x`); !ok {
		t.Fatal("Ausschluss ohne Groß-/Kleinschreibung")
	}
}
