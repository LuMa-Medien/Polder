package monitor

import (
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/desktop/internal/agentapi"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
)

func TestSummarizeEnglishAndGerman(t *testing.T) {
	defer i18n.Set(i18n.DE)
	now := time.Date(2026, 10, 16, 12, 0, 0, 0, time.UTC)
	st := &agentapi.Status{Paired: true, Online: true, State: "error", Message: "english fallback"}
	st.MessageCode = &struct {
		Code string            `json:"code"`
		Args map[string]string `json:"args"`
	}{Code: "passwordMissing"}

	i18n.Set(i18n.EN)
	s := Summarize(st, nil, now)
	if s.Title != "Error" || s.Detail != "Backup password missing - please set it in the web app" {
		t.Fatalf("en: %+v", s)
	}
	if got := Summarize(&agentapi.Status{}, nil, now).Title; got != "Not paired" {
		t.Fatal(got)
	}
	if Duration(7500) != "2 h 5 min" || Relative(now.Add(-3*time.Hour), now) != "3 h ago" {
		t.Fatal(Duration(7500), Relative(now.Add(-3*time.Hour), now))
	}

	i18n.Set(i18n.DE)
	s = Summarize(st, nil, now)
	if s.Title != "Fehler" || s.Detail != "Backup-Passwort fehlt – bitte im Web festlegen" {
		t.Fatalf("de: %+v", s)
	}
	if Duration(7500) != "2 Std. 5 Min." || Relative(now.Add(-3*24*time.Hour), now) != "vor 3 Tagen" {
		t.Fatal(Duration(7500))
	}
}
