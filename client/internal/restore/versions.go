package restore

import (
	"context"
	"errors"
	"slices"
	"strings"
	"time"
	"unicode"

	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// ErrNoVersions: Die Datei kommt in keinem Datei-Snapshot vor (oder es gibt noch keinen).
var ErrNoVersions = errors.New("Datei in keinem Stand gefunden")

// MaxVersions begrenzt die Antwort (neueste zuerst), wie der Server.
const MaxVersions = 1000

// dbTag kennzeichnet Snapshots mit Datenbank-Dumps (zählen für Dateiversionen nicht).
const dbTag = "luma-db"

// Version ist ein Stand einer Datei über aufeinanderfolgende Snapshots (docs/API.md „Versionen einer Datei“).
type Version struct {
	SnapshotID      string    `json:"snapshotId"`
	Time            time.Time `json:"time"`
	FirstSnapshotID string    `json:"firstSnapshotId"`
	From            time.Time `json:"from"`
	Until           time.Time `json:"until"`
	SnapshotCount   int       `json:"snapshotCount"`
	MTime           time.Time `json:"mtime"`
	Size            int64     `json:"size"`
	Current         bool      `json:"current"`
}

// VersionList ist die Antwort von GET /v1/devices/{id}/versions (gleiche Felder wie beim Server).
type VersionList struct {
	Path               string     `json:"path"`
	LatestSnapshotID   string     `json:"latestSnapshotId"`
	LatestSnapshotTime time.Time  `json:"latestSnapshotTime"`
	SnapshotsSearched  int        `json:"snapshotsSearched"`
	DeletedInLatest    bool       `json:"deletedInLatest"`
	DeletedSince       *time.Time `json:"deletedSince"`
	Truncated          bool       `json:"truncated"`
	Versions           []Version  `json:"versions"`
}

// NormalizePath prüft einen Pfad im Snapshot wie der Server: absolut, ohne „.“/„..“, ohne Steuerzeichen,
// höchstens 4096 Zeichen; doppelte und abschließende „/“ entfallen.
func NormalizePath(p string) (string, bool) {
	if p == "" || p[0] != '/' || len(p) > 4096 || strings.ContainsFunc(p, unicode.IsControl) {
		return "", false
	}
	var parts []string
	for _, s := range strings.Split(p, "/") {
		switch s {
		case "":
			continue
		case ".", "..":
			return "", false
		}
		parts = append(parts, s)
	}
	return "/" + strings.Join(parts, "/"), true
}

func second(t time.Time) time.Time { return t.UTC().Truncate(time.Second) }

// GroupVersions bildet die Versionen: aufeinanderfolgende Datei-Snapshots mit gleicher Änderungszeit (als
// Zeitpunkt) und Größe sind eine Version; fehlt die Datei dazwischen, beginnt danach eine neue. snaps in
// beliebiger Reihenfolge, nur Datei-Snapshots.
func GroupVersions(path string, snaps []restic.Snapshot, hits map[string]restic.FileMatch) VersionList {
	asc := slices.Clone(snaps)
	slices.SortStableFunc(asc, func(a, b restic.Snapshot) int { return a.Time.Compare(b.Time) })
	type span struct {
		first, last, count int
		mtime              time.Time
		size               int64
	}
	var spans []span
	prev := -2
	for i, s := range asc {
		h, ok := hits[s.ID]
		if !ok {
			continue
		}
		n := len(spans)
		if n > 0 && prev == i-1 && spans[n-1].mtime.Equal(h.MTime) && spans[n-1].size == h.Size {
			spans[n-1].last = i
			spans[n-1].count++
		} else {
			spans = append(spans, span{first: i, last: i, count: 1, mtime: h.MTime, size: h.Size})
		}
		prev = i
	}
	out := VersionList{Path: path, SnapshotsSearched: len(asc), Versions: []Version{}}
	if len(asc) == 0 {
		return out
	}
	latest := len(asc) - 1
	out.LatestSnapshotID = asc[latest].ID
	out.LatestSnapshotTime = second(asc[latest].Time)
	if n := len(spans); n > 0 && spans[n-1].last != latest {
		out.DeletedInLatest = true
		t := second(asc[spans[n-1].last+1].Time)
		out.DeletedSince = &t
	}
	for i := len(spans) - 1; i >= 0; i-- {
		sp := spans[i]
		if len(out.Versions) == MaxVersions {
			out.Truncated = true
			break
		}
		out.Versions = append(out.Versions, Version{
			SnapshotID: asc[sp.last].ID, Time: second(asc[sp.last].Time),
			FirstSnapshotID: asc[sp.first].ID, From: second(asc[sp.first].Time), Until: second(asc[sp.last].Time),
			SnapshotCount: sp.count, MTime: second(sp.mtime), Size: sp.size, Current: sp.last == latest,
		})
	}
	return out
}

// FileVersions liefert die Versionen einer Datei (path normalisiert, nicht „/“) über alle Datei-Snapshots des Ziels.
func (s *Service) FileVersions(ctx context.Context, t *Target, path string) (*VersionList, error) {
	all, err := s.Restic.Snapshots(ctx, t.Repo)
	if err != nil {
		return nil, err
	}
	var files []restic.Snapshot
	for _, sn := range all {
		if !slices.Contains(sn.Tags, dbTag) {
			files = append(files, sn)
		}
	}
	if len(files) == 0 {
		return nil, ErrNoVersions
	}
	hits, err := s.Restic.FindFile(ctx, t.Repo, path, t.Device.Platform)
	if err != nil {
		return nil, err
	}
	list := GroupVersions(path, files, hits)
	if len(list.Versions) == 0 {
		return nil, ErrNoVersions
	}
	return &list, nil
}
