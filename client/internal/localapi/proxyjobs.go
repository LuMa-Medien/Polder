package localapi

import (
	"bytes"
	"encoding/json"
	"net/http"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
)

// proxyJobsSettings ändert die lokalen Einstellungen der 360°-Abspielversionen (POST /v1/proxy-jobs/settings).
// Je Feld: fehlt = unverändert, null = wieder wie im Web, Wert = lokal festlegen. Felder: enabled (bool),
// window ({ "from", "to" }; beide leer = jederzeit), onlyOnAC (bool), hardwareEncoder (bool). Den Pfad zu ffmpeg
// gibt es hier bewusst nicht – der Dienst würde das Programm mit seinen Rechten starten (nur config.json).
func (s *Server) proxyJobsSettings(w http.ResponseWriter, r *http.Request) error {
	var body map[string]json.RawMessage
	if err := decode(r, &body); err != nil {
		return err
	}
	for k := range body {
		switch k {
		case "enabled", "window", "onlyOnAC", "hardwareEncoder":
		default:
			return errf(422, "validation_failed", "Unbekanntes Feld "+k)
		}
	}
	isNull := func(raw json.RawMessage) bool { return bytes.Equal(bytes.TrimSpace(raw), []byte("null")) }
	boolField := func(name string, dst **bool) error {
		raw, ok := body[name]
		if !ok {
			return nil
		}
		if isNull(raw) {
			*dst = nil
			return nil
		}
		var v bool
		if err := json.Unmarshal(raw, &v); err != nil {
			return errf(422, "validation_failed", name+" must be true or false")
		}
		*dst = &v
		return nil
	}
	view, err := s.Agent.UpdateProxyJobs(func(p *config.ProxyJobs) error {
		if err := boolField("enabled", &p.Enabled); err != nil {
			return err
		}
		if err := boolField("onlyOnAC", &p.OnlyOnAC); err != nil {
			return err
		}
		if err := boolField("hardwareEncoder", &p.HardwareEncoder); err != nil {
			return err
		}
		if raw, ok := body["window"]; ok {
			if isNull(raw) {
				p.Window = nil
				return nil
			}
			var win config.TimeWindow
			if err := json.Unmarshal(raw, &win); err != nil {
				return errf(422, "validation_failed", "window invalid")
			}
			if (win.From == "") != (win.To == "") {
				return errf(422, "validation_failed", "The time window needs a start and an end")
			}
			if _, err := scheduler.ParseWindow(&api.Window{From: win.From, To: win.To}); err != nil {
				return errf(422, "validation_failed", err.Error())
			}
			p.Window = &win
		}
		return nil
	})
	if err != nil {
		return err
	}
	writeJSON(w, 200, view)
	return nil
}
