package agent

import (
	"context"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/backup"
	"github.com/LuMa-Medien/polder/client/internal/browse"
	"github.com/LuMa-Medien/polder/client/internal/excludes"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

const (
	// maxBrowse: gleichzeitige Anfragen der Ordnerauswahl (weitere warten auf den nächsten Heartbeat)
	maxBrowse = 4
	// browseTimeout begrenzt eine Anfrage (Server: Anfragen verfallen nach 2 min)
	browseTimeout = 90 * time.Second
	// browseRemember: so lange gelten erledigte Anfragen als erledigt (doppelte Zustellung)
	browseRemember = 5 * time.Minute
	// browsePerMinute: höchstens so viele Anfragen je Minute (ein Klick im Web = eine Anfrage). Begrenzt,
	// wie schnell ein übernommener Server die Ordnernamen des Geräts abgrasen kann; weitere bleiben beim
	// Server offen und kommen mit einem späteren Heartbeat wieder.
	browsePerMinute = 120
)

// startBrowse beantwortet neue Anfragen der Ordnerauswahl im Hintergrund. Laufende oder
// erledigte Anfragen werden übersprungen; sind alle Plätze belegt (z. B. hängende Netzlaufwerke),
// bleibt die Anfrage beim Server offen und kommt mit dem nächsten Heartbeat wieder.
func (a *Agent) startBrowse(ctx context.Context, c *api.Client, reqs []api.BrowseRequest) {
	now := time.Now()
	a.mu.Lock()
	for id, t := range a.browseDone {
		if now.Sub(t) > browseRemember {
			delete(a.browseDone, id)
		}
	}
	var todo []api.BrowseRequest
	for _, r := range reqs {
		if r.ID == "" || a.browseRunning[r.ID] {
			continue
		}
		if _, done := a.browseDone[r.ID]; done {
			continue
		}
		if !a.browseAllowed(now) {
			break
		}
		select {
		case a.browseSlots <- struct{}{}:
		default:
			continue
		}
		a.browseStarts = append(a.browseStarts, now)
		a.browseRunning[r.ID] = true
		todo = append(todo, r)
	}
	a.mu.Unlock()
	if len(todo) == 0 {
		return
	}
	opts := a.browseOptions()
	for _, r := range todo {
		go a.answerBrowse(ctx, c, r, opts)
	}
}

// browseAllowed: noch Platz im Minutenfenster? (a.mu gehalten)
func (a *Agent) browseAllowed(now time.Time) bool {
	keep := a.browseStarts[:0]
	for _, t := range a.browseStarts {
		if now.Sub(t) < time.Minute {
			keep = append(keep, t)
		}
	}
	a.browseStarts = keep
	return len(a.browseStarts) < browsePerMinute
}

func (a *Agent) answerBrowse(ctx context.Context, c *api.Client, r api.BrowseRequest, opts browse.Options) {
	done := false
	defer func() {
		a.mu.Lock()
		delete(a.browseRunning, r.ID)
		if done {
			a.browseDone[r.ID] = time.Now()
		}
		a.mu.Unlock()
		<-a.browseSlots
	}()
	lctx, cancel := context.WithTimeout(ctx, browseTimeout)
	defer cancel()
	res := browse.List(lctx, r.Path, opts)
	if res.Error != nil {
		a.Log.Debug("Ordnerauswahl", "pfad", r.Path, "fehler", *res.Error)
	}
	err := c.BrowseAnswer(lctx, r.ID, res)
	if api.IsStatus(err, 422) {
		// sollte nicht vorkommen (Einträge werden vorher geprüft) – dann wenigstens den Fehler melden
		a.Log.Warn("Antwort der Ordnerauswahl abgelehnt", "pfad", r.Path, "err", err)
		msg := "Invalid response from the device"
		err = c.BrowseAnswer(lctx, r.ID, api.BrowseResult{Error: &msg})
	}
	switch {
	case err == nil, api.IsNotFound(err), api.IsStatus(err, 422):
		done = true // beantwortet, verfallen oder nicht darstellbar
	default:
		a.Log.Debug("Antwort der Ordnerauswahl nicht gesendet", "err", err)
	}
}

// browseOptions beschreibt das Gerät für die Ordnerauswahl: gleiche eingebaute Ausschlüsse und
// gleiche Sicherungswurzeln wie das Backup.
func (a *Agent) browseOptions() browse.Options {
	if a.BrowseOptions != nil {
		return a.BrowseOptions()
	}
	plat := platform.Platform()
	var s api.Settings
	var defaults []string
	if ac := a.AgentConfig(); ac != nil {
		s = ac.Settings.Normalized()
		defaults = ac.Defaults.Excludes[plat]
	}
	ex := backup.ExcludeOptions(s, a.Dirs.Data)
	o := browse.Options{
		Platform: plat,
		Excludes: append(excludes.Defaults(plat, defaults, ex), ex.AgentDirs...),
		Roots:    backup.ComputerPaths(plat),
	}
	switch plat {
	case "windows":
		o.Drives = platform.FixedDrives
	case "linux":
		o.Mounts = browse.LinuxMounts()
	}
	return o
}
