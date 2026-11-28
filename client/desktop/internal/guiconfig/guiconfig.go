// Package guiconfig speichert die Einstellungen der Desktop-Oberfläche pro Benutzer (gui.json im
// Benutzer-Konfigurationsordner). Bisher: die Sprache (system | en | de). Der Dienst hat eine eigene Konfiguration.
package guiconfig

import (
	"encoding/json"
	"os"
	"path/filepath"

	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

// Systemsprache als Auswahl.
const LanguageSystem = "system"

// Config ist der Inhalt von gui.json.
type Config struct {
	// Language: system (Standard) | en | de
	Language string `json:"language,omitempty"`
}

// Path ist die Datei der Einstellungen (leer, wenn es keinen Benutzer-Konfigurationsordner gibt).
func Path() string {
	dir, err := os.UserConfigDir()
	if err != nil || dir == "" {
		return ""
	}
	return filepath.Join(dir, "Polder", "gui.json")
}

// Load liest die Einstellungen; fehlende oder kaputte Datei ergibt die Standardwerte.
func Load(path string) Config {
	c := Config{Language: LanguageSystem}
	if path == "" {
		return c
	}
	if b, err := os.ReadFile(path); err == nil {
		_ = json.Unmarshal(b, &c)
	}
	c.Language = NormalizePreference(c.Language)
	return c
}

// Save schreibt die Einstellungen.
func Save(path string, c Config) error {
	if path == "" {
		return os.ErrNotExist
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// NormalizePreference macht aus einer Eingabe „system“, „en“ oder „de“ (unbekannt → „system“).
func NormalizePreference(s string) string {
	if l, ok := i18n.Normalize(s); ok {
		return string(l)
	}
	return LanguageSystem
}

// Effective ist die wirksame Sprache zur Auswahl: gewählte Sprache, sonst Systemsprache, sonst Englisch.
func Effective(pref string) i18n.Lang {
	if pref == LanguageSystem {
		pref = ""
	}
	return i18n.Resolve(pref, "")
}
