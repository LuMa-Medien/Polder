package guiconfig

import (
	"os"
	"path/filepath"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

func TestSaveLoadRoundTrip(t *testing.T) {
	p := filepath.Join(t.TempDir(), "sub", "gui.json")
	if c := Load(p); c.Language != LanguageSystem {
		t.Fatalf("Standard: %q", c.Language)
	}
	if err := Save(p, Config{Language: "de"}); err != nil {
		t.Fatal(err)
	}
	if c := Load(p); c.Language != "de" {
		t.Fatalf("de erwartet: %q", c.Language)
	}
	if err := os.WriteFile(p, []byte("{kaputt"), 0o600); err != nil {
		t.Fatal(err)
	}
	if c := Load(p); c.Language != LanguageSystem {
		t.Fatalf("kaputte Datei: %q", c.Language)
	}
	if c := Load(""); c.Language != LanguageSystem {
		t.Fatal(c)
	}
}

func TestNormalizePreference(t *testing.T) {
	for in, want := range map[string]string{"en": "en", "de": "de", "DE": "de", "de-AT": "de", "system": "system", "": "system", "fr": "system"} {
		if got := NormalizePreference(in); got != want {
			t.Errorf("%q → %q, erwartet %q", in, got, want)
		}
	}
}

// Auswahl schlägt Systemsprache; „system“ folgt der Systemsprache, sonst Englisch.
func TestEffective(t *testing.T) {
	t.Setenv("LC_ALL", "de_DE.UTF-8")
	t.Setenv("LC_MESSAGES", "")
	t.Setenv("LANG", "")
	t.Setenv("LANGUAGE", "")
	if _, ok := i18n.SystemLang(); !ok {
		t.Skip("Systemsprache nicht über die Umgebung bestimmbar")
	}
	if Effective("en") != i18n.EN || Effective("de") != i18n.DE {
		t.Fatal("Auswahl wird nicht beachtet")
	}
	if Effective(LanguageSystem) != i18n.DE {
		t.Fatal("system sollte der Systemsprache (de) folgen")
	}
	t.Setenv("LC_ALL", "fr_FR.UTF-8")
	if Effective(LanguageSystem) != i18n.EN {
		t.Fatal("nicht unterstützte Systemsprache → Englisch")
	}
}
