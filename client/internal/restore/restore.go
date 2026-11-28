// Package restore stellt Dateien aus restic-Snapshots wieder her (Konzept 5.7) – aus dem
// Repo dieses oder eines anderen eigenen Geräts (Lesen ist für alle Repos des Nutzers erlaubt).
package restore

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path"
	"runtime"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// Service löst Geräte/Snapshots auf und ruft restic auf.
type Service struct {
	API      *api.Client
	Restic   *restic.Runner
	DeviceID string // eigenes Gerät (HTTP-Basic-Benutzer für restic)
	Token    string
	// OwnKind: lokal festgelegte Geräteart (config.DeviceKind); leer = Angabe des Servers.
	OwnKind string
	// GOOS überschreibt runtime.GOOS (Tests).
	GOOS string
}

// Target beschreibt Repo und Gerät einer Wiederherstellung.
type Target struct {
	Repo   restic.Repo
	Device api.Device
}

func (s *Service) goos() string {
	if s.GOOS != "" {
		return s.GOOS
	}
	return runtime.GOOS
}

// ResolveDevice findet das Repo eines Geräts über Name oder ID ("" = dieses Gerät).
func (s *Service) ResolveDevice(ctx context.Context, ref string) (*Target, error) {
	cfg, err := s.API.AgentConfig(ctx)
	if err != nil {
		return nil, err
	}
	if cfg.ResticPassword == nil || *cfg.ResticPassword == "" {
		return nil, errors.New("Backup-Passwort noch nicht festgelegt")
	}
	own := ref == "" || ref == cfg.Device.ID || strings.EqualFold(ref, cfg.Device.Name)
	var dev api.Device
	var url string
	if own {
		dev = cfg.Device
		if cfg.Repo != nil && cfg.Repo.URL != "" {
			url = cfg.Repo.URL
		} else if cfg.Device.Backup != nil && cfg.Device.Backup.RepoID != "" {
			url = s.API.RepoURL(cfg.Device.Backup.RepoID)
		}
	} else {
		devices, err := s.API.Devices(ctx)
		if err != nil {
			return nil, err
		}
		d, err := api.FindAgentDevice(devices, ref)
		if err != nil {
			return nil, err
		}
		ownKind := s.OwnKind
		if ownKind == "" {
			ownKind = cfg.Device.Kind
		}
		if !SourceAllowed(ownKind, d.Kind) {
			return nil, fmt.Errorf("Wiederherstellen aus „%s“ ist von diesem Gerät aus nicht möglich (PCs lesen nur Backups anderer PCs, Server nur ihr eigenes)", d.Name)
		}
		// Detailansicht enthält den aktuellen Backup-Stand
		if full, err := s.API.Device(ctx, d.ID); err == nil {
			d = full
		}
		dev = *d
		if d.Backup != nil && d.Backup.RepoID != "" {
			url = s.API.RepoURL(d.Backup.RepoID)
		}
	}
	if url == "" {
		return nil, fmt.Errorf("Für „%s“ gibt es noch kein Backup", dev.Name)
	}
	return &Target{
		Device: dev,
		Repo:   restic.Repo{URL: url, Username: s.DeviceID, Token: s.Token, Password: *cfg.ResticPassword, ReadOnly: !own},
	}, nil
}

// SourceAllowed meldet, ob ein Gerät der Art ownKind das Backup eines anderen Geräts der Art otherKind
// lesen darf (Vertrag: nur PC → PC; Server lesen nur ihr eigenes Backup).
func SourceAllowed(ownKind, otherKind string) bool {
	return ownKind != "server" && otherKind == "desktop"
}

// Snapshots listet die Snapshots eines Geräts (neueste zuerst).
func (s *Service) Snapshots(ctx context.Context, t *Target) ([]restic.Snapshot, error) {
	snaps, err := s.Restic.Snapshots(ctx, t.Repo)
	if err != nil {
		return nil, err
	}
	for i, j := 0, len(snaps)-1; i < j; i, j = i+1, j-1 {
		snaps[i], snaps[j] = snaps[j], snaps[i]
	}
	return snaps, nil
}

// PickSnapshot wählt über ID (Präfix, „latest“) oder den letzten Snapshot ≤ at.
func PickSnapshot(snaps []restic.Snapshot, id string, at *time.Time) (*restic.Snapshot, error) {
	asc := append([]restic.Snapshot(nil), snaps...)
	// aufsteigend sortieren (Eingabe kann neueste zuerst sein)
	for i := 1; i < len(asc); i++ {
		for j := i; j > 0 && asc[j].Time.Before(asc[j-1].Time); j-- {
			asc[j], asc[j-1] = asc[j-1], asc[j]
		}
	}
	if len(asc) == 0 {
		return nil, errors.New("Keine Snapshots vorhanden")
	}
	switch {
	case id != "":
		s, ok := restic.FindSnapshot(asc, id)
		if !ok {
			return nil, fmt.Errorf("Snapshot %q nicht gefunden (oder nicht eindeutig)", id)
		}
		return s, nil
	case at != nil:
		s, ok := restic.SnapshotAt(asc, *at)
		if !ok {
			return nil, fmt.Errorf("Kein Snapshot vor %s", at.Local().Format("02.01.2006 15:04"))
		}
		return s, nil
	default:
		return &asc[len(asc)-1], nil
	}
}

// ParseTime liest „YYYY-MM-DD HH:MM“, „YYYY-MM-DD“ (Tagesende) oder RFC 3339 in lokaler Zeit.
func ParseTime(s string) (time.Time, error) {
	s = strings.TrimSpace(s)
	if t, err := time.Parse(time.RFC3339, s); err == nil {
		return t, nil
	}
	for _, layout := range []string{"2006-01-02 15:04:05", "2006-01-02 15:04", "2006-01-02T15:04", "02.01.2006 15:04"} {
		if t, err := time.ParseInLocation(layout, s, time.Local); err == nil {
			return t, nil
		}
	}
	for _, layout := range []string{"2006-01-02", "02.01.2006"} {
		if t, err := time.ParseInLocation(layout, s, time.Local); err == nil {
			return t.Add(24*time.Hour - time.Second), nil
		}
	}
	return time.Time{}, fmt.Errorf("Zeitpunkt %q nicht lesbar (Format „YYYY-MM-DD HH:MM“)", s)
}

// Request beschreibt eine Wiederherstellung.
type Request struct {
	Device     string     `json:"device"`     // Name oder ID ("" = dieses Gerät)
	SnapshotID string     `json:"snapshotId"` // oder
	Time       *time.Time `json:"time"`       // letzter Snapshot ≤ Zeitpunkt
	Paths      []string   `json:"paths"`      // Pfade im Snapshot; leer = alles
	Target     string     `json:"target"`     // Zielordner
	ToOriginal bool       `json:"toOriginal"` // an den ursprünglichen Ort
	Overwrite  string     `json:"overwrite"`  // never | always | if-newer | if-changed
}

// Plan sind die einzelnen restic-restore-Aufrufe einer Wiederherstellung.
type Plan []restic.RestoreOptions

// BuildPlan übersetzt eine Anfrage in restic-Aufrufe.
//   - Zielordner: ein Aufruf, Pfade als --include (die Ordnerstruktur ab / bleibt erhalten).
//   - Originalort Unix: je Pfad „<snapshot>:<vorhandener Ordner>“ nach diesen Ordner (der nächste lokal vorhandene
//     Elternordner; Pfade mit demselben Ordner in einem Aufruf). restic stellt als root Besitzer und Rechte her –
//     aber nur für das Gewählte und fehlende Ordner auf dem Weg dorthin. Mit Ziel „/“ setzte restic auch Rechte
//     und Zeiten aller vorhandenen Elternordner (/, /etc, /home/max …) auf den Stand des Snapshots und entfernte
//     eine Datei oder Verknüpfung, die dort liegt, wo der Snapshot einen Ordner hat – selbst mit „never“.
//   - Originalort Windows: je Pfad „<snapshot>:<Elternordner>“ nach „C:\…\Elternordner“, da
//     restic Windows-Pfade als /C/… speichert.
//
// restic liest --include als Muster (* ? [ wie bei filepath.Match). Die gewählten Pfade gehen deshalb
// maskiert hinein (includePattern): sonst träfe die Auswahl „Foto [1].jpg“ nicht diese Datei, sondern „Foto 1.jpg“,
// und restic überschriebe am Originalort eine Datei, die niemand gewählt hat.
func BuildPlan(goos string, snapshotID string, req Request) (Plan, error) {
	ow := req.Overwrite
	switch ow {
	case "", "if-changed":
		ow = "if-changed"
	case "never", "always", "if-newer":
	default:
		return nil, fmt.Errorf("Überschreib-Regel %q unbekannt (never, always, if-newer)", ow)
	}
	paths := cleanPaths(req.Paths, goos)
	includes := make([]string, 0, len(paths))
	for _, p := range paths {
		includes = append(includes, includePattern(p, goos))
	}
	if !req.ToOriginal {
		if strings.TrimSpace(req.Target) == "" {
			return nil, errors.New("Zielordner fehlt")
		}
		return Plan{{SnapshotID: snapshotID, Target: req.Target, Includes: includes, Overwrite: ow}}, nil
	}
	if len(paths) == 0 {
		return nil, errors.New("Für die Wiederherstellung am Originalort bitte die Pfade angeben")
	}
	if goos != "windows" {
		var plan Plan
		byDir := map[string]int{}
		for _, p := range paths {
			dir, err := existingParent(p)
			if err != nil {
				return nil, err
			}
			rel := p
			if dir != "/" {
				rel = strings.TrimPrefix(p, dir)
			}
			inc := includePattern(rel, goos)
			if i, ok := byDir[dir]; ok {
				plan[i].Includes = append(plan[i].Includes, inc)
				continue
			}
			byDir[dir] = len(plan)
			plan = append(plan, restic.RestoreOptions{SnapshotID: snapshotID, SubPath: dir, Target: dir,
				Includes: []string{inc}, Overwrite: ow})
		}
		return plan, nil
	}
	var plan Plan
	for _, p := range paths {
		parent, base := path.Split(strings.TrimRight(p, "/"))
		parent = strings.TrimRight(parent, "/")
		target := WindowsPath(parent)
		if target == "" || base == "" {
			return nil, fmt.Errorf("Pfad %q lässt sich keinem Laufwerk zuordnen", p)
		}
		plan = append(plan, restic.RestoreOptions{SnapshotID: snapshotID, SubPath: parent, Target: target,
			Includes: []string{includePattern("/"+base, goos)}, Overwrite: ow})
	}
	return plan, nil
}

// statPath meldet, ob p lokal vorhanden und ein Ordner ist (Verknüpfungen werden verfolgt; Tests überschreiben es).
var statPath = func(p string) (exists, isDir bool) {
	fi, err := os.Stat(p)
	if err != nil {
		return false, false
	}
	return true, fi.IsDir()
}

// existingParent liefert den nächsten lokal vorhandenen Elternordner eines Snapshot-Pfads (Unix, „/“-Pfade). Liegt
// dort eine Datei, wo ein Ordner sein müsste, bricht die Wiederherstellung ab, statt sie restic löschen zu lassen.
func existingParent(p string) (string, error) {
	for d := path.Dir(p); ; d = path.Dir(d) {
		exists, isDir := statPath(d)
		switch {
		case exists && isDir:
			return d, nil
		case exists:
			return "", fmt.Errorf("%s ist hier eine Datei, kein Ordner – bitte in einen anderen Zielordner wiederherstellen", d)
		case d == "/":
			return "/", nil
		}
	}
}

// includePattern macht aus einem Pfad im Snapshot ein --include-Muster, das genau diesen Pfad trifft (wie bei
// restic find; goos: System, auf dem restic läuft – unter Linux/macOS kann „\“ Teil eines Namens sein).
func includePattern(p, goos string) string { return restic.FindPattern(p, goos) }

// cleanPaths vereinheitlicht die gewählten Pfade (führendes „/“, ohne „/“ am Ende). „\“ gilt nur unter Windows
// als Trennzeichen; unter Linux/macOS ist es ein Zeichen des Namens.
func cleanPaths(in []string, goos string) []string {
	var out []string
	for _, p := range in {
		if goos == "windows" {
			p = strings.ReplaceAll(p, `\`, "/")
		}
		p = strings.TrimSpace(p)
		if p == "" {
			continue
		}
		if !strings.HasPrefix(p, "/") {
			p = "/" + p
		}
		if p != "/" {
			p = strings.TrimRight(p, "/")
		}
		if p == "/" {
			return nil // alles
		}
		out = append(out, p)
	}
	return out
}

// WindowsPath wandelt einen restic-Pfad „/C/Users/Max“ in „C:\Users\Max“ ("" wenn kein Laufwerk).
func WindowsPath(p string) string {
	parts := strings.Split(strings.Trim(p, "/"), "/")
	if len(parts) == 0 || len(parts[0]) != 1 {
		return ""
	}
	drive := strings.ToUpper(parts[0]) + `:\`
	return drive + strings.Join(parts[1:], `\`)
}

// Progress einer Wiederherstellung.
type Progress = restic.RestoreStatus

// Result einer Wiederherstellung.
type Result struct {
	Snapshot restic.Snapshot
	Last     *restic.RestoreStatus
	Errors   []restic.BackupError
}

// Run führt eine Wiederherstellung aus.
func (s *Service) Run(ctx context.Context, req Request, onProgress func(Progress)) (*Result, error) {
	t, err := s.ResolveDevice(ctx, req.Device)
	if err != nil {
		return nil, err
	}
	snaps, err := s.Restic.Snapshots(ctx, t.Repo)
	if restic.ExitCode(err) == restic.ExitWrongPassword {
		// Passwort wurde eben geändert: Konfiguration einmal neu laden
		if t, err = s.ResolveDevice(ctx, req.Device); err != nil {
			return nil, err
		}
		snaps, err = s.Restic.Snapshots(ctx, t.Repo)
	}
	if err != nil {
		return nil, err
	}
	snap, err := PickSnapshot(snaps, req.SnapshotID, req.Time)
	if err != nil {
		return nil, err
	}
	return s.RunSnapshot(ctx, t, *snap, req, onProgress)
}

// RunSnapshot stellt aus einem bestimmten Snapshot wieder her.
func (s *Service) RunSnapshot(ctx context.Context, t *Target, snap restic.Snapshot, req Request, onProgress func(Progress)) (*Result, error) {
	plan, err := BuildPlan(s.goos(), snap.ID, req)
	if err != nil {
		return nil, err
	}
	res := &Result{Snapshot: snap}
	var agg Progress
	for i, step := range plan {
		base := agg
		last, errs, err := s.Restic.Restore(ctx, t.Repo, step, func(st restic.RestoreStatus) {
			if onProgress == nil {
				return
			}
			p := st
			p.TotalFiles += base.TotalFiles
			p.FilesRestored += base.FilesRestored
			p.FilesSkipped += base.FilesSkipped
			p.TotalBytes += base.TotalBytes
			p.BytesRestored += base.BytesRestored
			p.BytesSkipped += base.BytesSkipped
			p.PercentDone = (float64(i) + st.PercentDone) / float64(len(plan))
			onProgress(p)
		})
		res.Errors = append(res.Errors, errs...)
		if last != nil {
			agg.TotalFiles += last.TotalFiles
			agg.FilesRestored += last.FilesRestored
			agg.FilesSkipped += last.FilesSkipped
			agg.TotalBytes += last.TotalBytes
			agg.BytesRestored += last.BytesRestored
			agg.BytesSkipped += last.BytesSkipped
		}
		if err != nil {
			res.Last = &agg
			return res, err
		}
	}
	agg.PercentDone = 1
	res.Last = &agg
	return res, nil
}
