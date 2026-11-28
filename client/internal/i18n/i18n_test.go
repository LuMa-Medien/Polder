package i18n

import (
	"reflect"
	"strings"
	"testing"
)

// Beide Kataloge haben dieselben Schlüssel und dieselben Platzhalter.
func TestCatalogsMatch(t *testing.T) {
	if len(en) == 0 || len(de) == 0 {
		t.Fatal("Katalog leer")
	}
	for k, e := range en {
		d, ok := de[k]
		if !ok {
			t.Errorf("Schlüssel %q fehlt in de", k)
			continue
		}
		if !reflect.DeepEqual(Placeholders(e), Placeholders(d)) {
			t.Errorf("Platzhalter von %q unterscheiden sich: en %v, de %v", k, Placeholders(e), Placeholders(d))
		}
		if strings.TrimSpace(e) == "" || strings.TrimSpace(d) == "" {
			t.Errorf("Text von %q ist leer", k)
		}
	}
	for k := range de {
		if _, ok := en[k]; !ok {
			t.Errorf("Schlüssel %q fehlt in en", k)
		}
	}
}

// Mehrzahlformen gibt es immer paarweise.
func TestPluralFormsComplete(t *testing.T) {
	for _, l := range Supported {
		for _, k := range Keys(l) {
			if base, ok := strings.CutSuffix(k, ".one"); ok && Text(l, base+".other") == "" {
				t.Errorf("%s: %q ohne .other", l, base)
			}
			if base, ok := strings.CutSuffix(k, ".other"); ok && Text(l, base+".one") == "" {
				t.Errorf("%s: %q ohne .one", l, base)
			}
		}
	}
}

func TestNormalize(t *testing.T) {
	for in, want := range map[string]Lang{
		"de": DE, "de_DE.UTF-8": DE, "de-AT": DE, "DE": DE, "German": DE, " deutsch ": DE,
		"en": EN, "en_US.UTF-8": EN, "en-GB": EN, "English": EN,
	} {
		if got, ok := Normalize(in); !ok || got != want {
			t.Errorf("Normalize(%q) = %v, %v", in, got, ok)
		}
	}
	for _, in := range []string{"", "fr", "fr_FR.UTF-8", "system", "C", "POSIX", "deu"} {
		if got, ok := Normalize(in); ok || got != Default {
			t.Errorf("Normalize(%q) = %v, %v – erwartet Standard ohne ok", in, got, ok)
		}
	}
}

func envOf(m map[string]string) func(string) string { return func(k string) string { return m[k] } }

func TestFromEnv(t *testing.T) {
	cases := []struct {
		name string
		env  map[string]string
		want Lang
		ok   bool
	}{
		{"LANG de", map[string]string{"LANG": "de_DE.UTF-8"}, DE, true},
		{"LC_ALL schlägt LANG", map[string]string{"LC_ALL": "en_US.UTF-8", "LANG": "de_DE.UTF-8"}, EN, true},
		{"LC_MESSAGES schlägt LANG", map[string]string{"LC_MESSAGES": "de_AT", "LANG": "en_US"}, DE, true},
		{"LC_ALL=C wird übersprungen", map[string]string{"LC_ALL": "C", "LANG": "de_DE.UTF-8"}, DE, true},
		{"C.UTF-8 ist nicht gesetzt", map[string]string{"LANG": "C.UTF-8"}, EN, false},
		{"POSIX", map[string]string{"LANG": "POSIX"}, EN, false},
		{"nicht unterstützt → Standard", map[string]string{"LANG": "fr_FR.UTF-8"}, EN, false},
		{"LANGUAGE-Liste", map[string]string{"LANGUAGE": "fr:de:en"}, DE, true},
		{"leer", map[string]string{}, EN, false},
	}
	for _, c := range cases {
		got, ok := FromEnv(envOf(c.env))
		if got != c.want || ok != c.ok {
			t.Errorf("%s: %v, %v – erwartet %v, %v", c.name, got, ok, c.want, c.ok)
		}
	}
}

func TestResolveOrder(t *testing.T) {
	t.Setenv("LC_ALL", "de_DE.UTF-8")
	t.Setenv("LC_MESSAGES", "")
	t.Setenv("LANG", "")
	t.Setenv("LANGUAGE", "")
	if l, ok := SystemLang(); !ok || l != DE {
		t.Skip("Systemsprache nicht über die Umgebung bestimmbar (Plattform)")
	}
	for _, c := range []struct {
		explicit, configured string
		want                 Lang
	}{
		{"", "", DE},       // System
		{"system", "", DE}, // „system“ überspringt
		{"en", "", EN},     // Option schlägt System
		{"en", "de", EN},   // Option schlägt Konfiguration
		{"", "en", EN},     // Konfiguration schlägt System
		{"xx", "en", EN},   // unbekannte Option wird übersprungen
		{"", "xx", DE},     // unbekannte Konfiguration auch
	} {
		if got := Resolve(c.explicit, c.configured); got != c.want {
			t.Errorf("Resolve(%q, %q) = %v, erwartet %v", c.explicit, c.configured, got, c.want)
		}
	}
	t.Setenv("LC_ALL", "fr_FR.UTF-8")
	if got := Resolve("", ""); got != EN {
		t.Errorf("nicht unterstützte Systemsprache: %v, erwartet Standard Englisch", got)
	}
}

func TestParseAppleLanguages(t *testing.T) {
	out := "(\n    \"de-DE\",\n    \"en-US\"\n)\n"
	if l, ok := ParseAppleLanguages(out); !ok || l != DE {
		t.Errorf("%v %v", l, ok)
	}
	if l, ok := ParseAppleLanguages("(\n    \"fr-FR\",\n    \"en-GB\"\n)"); !ok || l != EN {
		t.Errorf("fr, en: %v %v", l, ok)
	}
	if l, ok := ParseAppleLanguages("(\n    de\n)"); !ok || l != DE {
		t.Errorf("ohne Anführungszeichen: %v %v", l, ok)
	}
	if _, ok := ParseAppleLanguages("(\n    \"ja-JP\"\n)"); ok {
		t.Error("ja sollte nicht unterstützt sein")
	}
}

func TestTranslateAndFallback(t *testing.T) {
	defer Set(Default)
	add(en, map[string]string{"test.hello": "Hello {name}, you have {n} items", "test.onlyEn": "only English",
		"test.file.one": "{n} file", "test.file.other": "{n} files"})
	add(de, map[string]string{"test.hello": "Hallo {name}, du hast {n} Einträge",
		"test.file.one": "{n} Datei", "test.file.other": "{n} Dateien"})
	defer func() {
		for _, k := range []string{"test.hello", "test.onlyEn", "test.file.one", "test.file.other"} {
			delete(en, k)
			delete(de, k)
		}
	}()

	Set(EN)
	if got := T("test.hello", "name", "Max", "n", 3); got != "Hello Max, you have 3 items" {
		t.Error(got)
	}
	Set(DE)
	if got := T("test.hello", "name", "Max", "n", 3); got != "Hallo Max, du hast 3 Einträge" {
		t.Error(got)
	}
	if got := T("test.onlyEn"); got != "only English" { // Rückfall auf Englisch
		t.Error(got)
	}
	if got := T("test.missing"); got != "test.missing" { // unbekannt → Schlüssel
		t.Error(got)
	}
	if got := T("test.hello", "name", "X"); !strings.Contains(got, "{n}") { // fehlender Parameter bleibt sichtbar
		t.Error(got)
	}
	if Tn("test.file", 1) != "1 Datei" || Tn("test.file", 0) != "0 Dateien" || Tn("test.file", 2) != "2 Dateien" {
		t.Error(Tn("test.file", 1), Tn("test.file", 0), Tn("test.file", 2))
	}
	if TnL(EN, "test.file", 1) != "1 file" || TnL(EN, "test.file", 5) != "5 files" {
		t.Error(TnL(EN, "test.file", 1), TnL(EN, "test.file", 5))
	}
	Set("xx") // unbekannt → Standard
	if Current() != EN {
		t.Error(Current())
	}
}
