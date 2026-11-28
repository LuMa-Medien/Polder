package restic

import (
	"context"
	"encoding/json"
	"fmt"
	"regexp"
	"runtime"
	"strings"
	"time"
)

// FileMatch ist der Stand einer Datei in einem Snapshot (restic find --json).
type FileMatch struct {
	SnapshotID string
	Path       string
	Size       int64
	MTime      time.Time
}

var snapshotIDPattern = regexp.MustCompile(`^[0-9a-f]{64}$`)

// FindPattern macht aus einem Pfad im Snapshot ein Muster für restic find, das genau diesen Pfad trifft:
// Platzhalter (* ? [) stehen als Zeichenklasse ([*], [?], [[]). Maßgeblich ist das Betriebssystem der Quelle
// (des gesicherten Geräts, sourceOS = device.platform bzw. GOOS): Stammt der Snapshot von Linux/macOS, kann ein
// Backslash Teil eines Dateinamens sein und steht dann ebenfalls als Klasse ([\\]); Windows-Snapshots enthalten
// keinen (Pfade wie /C/Users/…).
func FindPattern(p, sourceOS string) string {
	pairs := []string{"*", "[*]", "?", "[?]", "[", "[[]"}
	if sourceOS != "windows" {
		pairs = append(pairs, `\`, `[\\]`)
	}
	return strings.NewReplacer(pairs...).Replace(p)
}

// FindFile sucht genau die Datei path (absoluter Snapshot-Pfad wie /C/Users/…) in allen Snapshots eines Geräts mit
// dem Betriebssystem sourceOS: ein Aufruf „restic find --json --no-lock <Muster>“; restic liest dabei nur die Ordner
// entlang des Pfads. Ergebnis: Snapshot-ID → Stand (nur Einträge vom Typ „file“ mit genau diesem Pfad).
func (r *Runner) FindFile(ctx context.Context, repo Repo, path, sourceOS string) (map[string]FileMatch, error) {
	if runtimeGOOS == "windows" && strings.Contains(path, `\`) {
		// restic unter Windows liest „\“ im Muster immer als Trennzeichen: ein Dateiname mit Backslash (von
		// Linux/macOS) lässt sich von hier aus nicht suchen
		return map[string]FileMatch{}, nil
	}
	out, err := r.output(ctx, repo, "find", "--json", "--no-lock", FindPattern(path, sourceOS))
	if err != nil {
		return nil, err
	}
	return parseFind(out, path)
}

// runtimeGOOS: Betriebssystem, auf dem restic läuft (Tests).
var runtimeGOOS = runtime.GOOS

// findGroup ist ein Eintrag der Ausgabe von restic find --json (je Snapshot mit Treffern).
type findGroup struct {
	Snapshot string `json:"snapshot"`
	Matches  []struct {
		Path  string    `json:"path"`
		Type  string    `json:"type"`
		Size  int64     `json:"size"`
		MTime time.Time `json:"mtime"`
	} `json:"matches"`
}

func parseFind(out []byte, path string) (map[string]FileMatch, error) {
	hits := map[string]FileMatch{}
	// restic schreibt ein JSON-Array (eine Zeile); jede Zeile mit einem Array wird gelesen
	for _, line := range strings.Split(string(out), "\n") {
		line = strings.TrimSpace(line)
		if line == "" || line[0] != '[' {
			continue
		}
		var groups []findGroup
		if err := json.Unmarshal([]byte(line), &groups); err != nil {
			return nil, fmt.Errorf("restic find: Ausgabe nicht lesbar: %w", err)
		}
		for _, g := range groups {
			if !snapshotIDPattern.MatchString(g.Snapshot) {
				continue
			}
			for _, m := range g.Matches {
				if m.Path == path && m.Type == "file" {
					hits[g.Snapshot] = FileMatch{SnapshotID: g.Snapshot, Path: m.Path, Size: max(m.Size, 0), MTime: m.MTime}
				}
			}
		}
	}
	return hits, nil
}
