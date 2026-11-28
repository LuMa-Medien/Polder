package restic

import (
	"context"
	"encoding/json"
	"fmt"
	"sort"
	"strconv"
	"strings"
	"time"
)

// BackupOptions steuern „restic backup“.
type BackupOptions struct {
	Paths             []string
	Host              string
	Tags              []string
	ExcludeFile       string
	IExcludeFile      string // ohne Groß-/Kleinschreibung (Windows)
	ExcludeCaches     bool
	ExcludeIfPresent  []string
	ExcludeLargerThan string // z. B. "500M"
	OneFileSystem     bool
	UseFSSnapshot     bool // Windows VSS
	SkipIfUnchanged   bool
	// StdinFromCommand: Paths ist ein Programm samt Argumenten, dessen Ausgabe als Datei StdinFilename
	// gesichert wird (Datenbank-Dumps; restic ≥ 0.17, Ordner im Namen erst wieder ab 0.18.1).
	StdinFromCommand bool
	StdinFilename    string
}

// BackupStatus ist eine Fortschrittsmeldung von restic backup --json.
type BackupStatus struct {
	SecondsElapsed   int64    `json:"seconds_elapsed"`
	SecondsRemaining int64    `json:"seconds_remaining"`
	PercentDone      float64  `json:"percent_done"`
	TotalFiles       int64    `json:"total_files"`
	FilesDone        int64    `json:"files_done"`
	TotalBytes       int64    `json:"total_bytes"`
	BytesDone        int64    `json:"bytes_done"`
	ErrorCount       int64    `json:"error_count"`
	CurrentFiles     []string `json:"current_files"`
}

// BackupSummary ist die Zusammenfassung am Ende von restic backup --json.
type BackupSummary struct {
	FilesNew            int64     `json:"files_new"`
	FilesChanged        int64     `json:"files_changed"`
	FilesUnmodified     int64     `json:"files_unmodified"`
	DirsNew             int64     `json:"dirs_new"`
	DirsChanged         int64     `json:"dirs_changed"`
	DirsUnmodified      int64     `json:"dirs_unmodified"`
	DataBlobs           int64     `json:"data_blobs"`
	TreeBlobs           int64     `json:"tree_blobs"`
	DataAdded           int64     `json:"data_added"`
	DataAddedPacked     int64     `json:"data_added_packed"`
	TotalFilesProcessed int64     `json:"total_files_processed"`
	TotalBytesProcessed int64     `json:"total_bytes_processed"`
	TotalDuration       float64   `json:"total_duration"`
	BackupStart         time.Time `json:"backup_start"`
	BackupEnd           time.Time `json:"backup_end"`
	SnapshotID          string    `json:"snapshot_id"`
	// vom Agent ergänzt
	ErrorCount int `json:"-"`
}

// BackupError ist eine nicht lesbare Datei während des Backups.
type BackupError struct {
	Item    string
	Message string
}

// BackupResult ist das Ergebnis eines Backups.
type BackupResult struct {
	Summary *BackupSummary
	Errors  []BackupError // höchstens 100
	// Incomplete: Snapshot erstellt, aber einige Dateien fehlen (Exit-Code 3).
	Incomplete bool
}

// BackupArgs baut die Argumente für restic backup (ohne globale Optionen).
func BackupArgs(o BackupOptions) []string {
	args := []string{"backup", "--json"}
	if o.Host != "" {
		args = append(args, "--host", o.Host)
	}
	for _, t := range o.Tags {
		args = append(args, "--tag", t)
	}
	if o.ExcludeFile != "" {
		args = append(args, "--exclude-file", o.ExcludeFile)
	}
	if o.IExcludeFile != "" {
		args = append(args, "--iexclude-file", o.IExcludeFile)
	}
	if o.ExcludeCaches {
		args = append(args, "--exclude-caches")
	}
	for _, f := range o.ExcludeIfPresent {
		args = append(args, "--exclude-if-present", f)
	}
	if o.ExcludeLargerThan != "" {
		args = append(args, "--exclude-larger-than", o.ExcludeLargerThan)
	}
	if o.OneFileSystem {
		args = append(args, "--one-file-system")
	}
	if o.UseFSSnapshot {
		args = append(args, "--use-fs-snapshot")
	}
	if o.SkipIfUnchanged {
		args = append(args, "--skip-if-unchanged")
	}
	if o.StdinFromCommand {
		args = append(args, "--stdin-from-command", "--stdin-filename", o.StdinFilename)
	}
	args = append(args, "--")
	return append(args, o.Paths...)
}

// Backup führt restic backup --json aus. onStatus bekommt den Fortschritt (etwa alle 2 s).
func (r *Runner) Backup(ctx context.Context, repo Repo, o BackupOptions, onStatus func(BackupStatus)) (*BackupResult, error) {
	res := &BackupResult{}
	ec := &errorCollector{onError: func(item, msg string) {
		if len(res.Errors) < 100 {
			res.Errors = append(res.Errors, BackupError{Item: item, Message: msg})
		}
	}}
	err := r.run(ctx, repo, func(line []byte) {
		var head struct {
			MessageType string `json:"message_type"`
		}
		if json.Unmarshal(line, &head) != nil {
			return
		}
		switch head.MessageType {
		case "status":
			var st BackupStatus
			if json.Unmarshal(line, &st) == nil && onStatus != nil {
				onStatus(st)
			}
		case "summary":
			var s BackupSummary
			if json.Unmarshal(line, &s) == nil {
				res.Summary = &s
			}
		case "error":
			ec.add(string(line))
		}
	}, ec, BackupArgs(o)...)
	ec.mu.Lock()
	n := ec.jsonErrs
	ec.mu.Unlock()
	if res.Summary != nil {
		res.Summary.ErrorCount = n
	}
	if err != nil && ExitCode(err) == ExitIncomplete && res.Summary != nil {
		res.Incomplete = true
		return res, nil
	}
	if err == nil && res.Summary == nil {
		return res, fmt.Errorf("restic backup ohne Zusammenfassung beendet")
	}
	return res, err
}

// SummaryMap wandelt die Zusammenfassung in camelCase für PATCH /agent/runs/{id}.
func (s *BackupSummary) SummaryMap() map[string]any {
	if s == nil {
		return nil
	}
	return map[string]any{
		"filesNew": s.FilesNew, "filesChanged": s.FilesChanged, "filesUnmodified": s.FilesUnmodified,
		"dirsNew": s.DirsNew, "dirsChanged": s.DirsChanged, "dirsUnmodified": s.DirsUnmodified,
		"dataBlobs": s.DataBlobs, "treeBlobs": s.TreeBlobs, "dataAdded": s.DataAdded,
		"dataAddedPacked": s.DataAddedPacked, "totalFilesProcessed": s.TotalFilesProcessed,
		"totalBytesProcessed": s.TotalBytesProcessed, "totalDuration": s.TotalDuration,
		"backupStart": s.BackupStart, "backupEnd": s.BackupEnd, "errorCount": s.ErrorCount,
	}
}

// Snapshot laut restic snapshots --json.
type Snapshot struct {
	ID       string    `json:"id"`
	ShortID  string    `json:"short_id"`
	Time     time.Time `json:"time"`
	Hostname string    `json:"hostname"`
	Paths    []string  `json:"paths"`
	Tags     []string  `json:"tags"`
	Summary  *struct {
		FilesNew            int64 `json:"files_new"`
		FilesChanged        int64 `json:"files_changed"`
		DataAdded           int64 `json:"data_added"`
		TotalFilesProcessed int64 `json:"total_files_processed"`
		TotalBytesProcessed int64 `json:"total_bytes_processed"`
	} `json:"summary,omitempty"`
}

// Snapshots listet alle Snapshots (älteste zuerst, wie restic).
func (r *Runner) Snapshots(ctx context.Context, repo Repo) ([]Snapshot, error) {
	out, err := r.output(ctx, repo, "snapshots", "--json", "--no-lock")
	if err != nil {
		return nil, err
	}
	var snaps []Snapshot
	if err := json.Unmarshal(out, &snaps); err != nil {
		return nil, fmt.Errorf("restic snapshots: Ausgabe nicht lesbar: %w", err)
	}
	sort.SliceStable(snaps, func(i, j int) bool { return snaps[i].Time.Before(snaps[j].Time) })
	return snaps, nil
}

// SnapshotAt liefert den letzten Snapshot mit Zeitpunkt ≤ t (Snapshots aufsteigend sortiert).
func SnapshotAt(snaps []Snapshot, t time.Time) (*Snapshot, bool) {
	var best *Snapshot
	for i := range snaps {
		if !snaps[i].Time.After(t) {
			if best == nil || snaps[i].Time.After(best.Time) {
				best = &snaps[i]
			}
		}
	}
	return best, best != nil
}

// FindSnapshot sucht über ID oder Kurz-ID (Präfix).
func FindSnapshot(snaps []Snapshot, id string) (*Snapshot, bool) {
	if id == "latest" && len(snaps) > 0 {
		return &snaps[len(snaps)-1], true
	}
	var found *Snapshot
	for i := range snaps {
		if strings.HasPrefix(snaps[i].ID, id) {
			if found != nil {
				return nil, false // mehrdeutig
			}
			found = &snaps[i]
		}
	}
	return found, found != nil
}

// Node ist ein Eintrag aus restic ls --json.
type Node struct {
	Name        string    `json:"name"`
	Type        string    `json:"type"` // dir | file | symlink | …
	Path        string    `json:"path"`
	Size        int64     `json:"size"`
	Mode        uint32    `json:"mode"`
	Permissions string    `json:"permissions,omitempty"`
	MTime       time.Time `json:"mtime"`
	UID         uint32    `json:"uid"`
	GID         uint32    `json:"gid"`
}

// Ls listet den Inhalt eines Ordners im Snapshot (nicht rekursiv). Der Ordner selbst wird
// weggelassen.
func (r *Runner) Ls(ctx context.Context, repo Repo, snapshotID, dir string) ([]Node, error) {
	if dir == "" {
		dir = "/"
	}
	var nodes []Node
	clean := strings.TrimRight(dir, "/")
	err := r.run(ctx, repo, func(line []byte) {
		var n struct {
			Node
			MessageType string `json:"message_type"`
			StructType  string `json:"struct_type"`
		}
		if json.Unmarshal(line, &n) != nil {
			return
		}
		if n.MessageType != "node" && n.StructType != "node" {
			return
		}
		if strings.TrimRight(n.Path, "/") == clean && clean != "" {
			return // der Ordner selbst
		}
		nodes = append(nodes, n.Node)
	}, nil, "ls", "--json", "--no-lock", snapshotID, dir)
	if err != nil {
		return nil, err
	}
	sort.SliceStable(nodes, func(i, j int) bool {
		if (nodes[i].Type == "dir") != (nodes[j].Type == "dir") {
			return nodes[i].Type == "dir"
		}
		return strings.ToLower(nodes[i].Name) < strings.ToLower(nodes[j].Name)
	})
	return nodes, nil
}

// RestoreOptions steuern „restic restore“.
type RestoreOptions struct {
	SnapshotID string
	// SubPath: nur dieser Teil des Snapshots, sein Inhalt landet direkt in Target
	// („<snapshot>:<subpath>“). Leer = ganzer Snapshot mit vollem Pfad.
	SubPath   string
	Target    string
	Includes  []string // Pfade im Snapshot (bzw. relativ zu SubPath, mit führendem /)
	Overwrite string   // always | if-changed | if-newer | never
}

// RestoreStatus ist eine Fortschrittsmeldung von restic restore --json.
type RestoreStatus struct {
	SecondsElapsed int64   `json:"seconds_elapsed"`
	PercentDone    float64 `json:"percent_done"`
	TotalFiles     int64   `json:"total_files"`
	FilesRestored  int64   `json:"files_restored"`
	FilesSkipped   int64   `json:"files_skipped"`
	TotalBytes     int64   `json:"total_bytes"`
	BytesRestored  int64   `json:"bytes_restored"`
	BytesSkipped   int64   `json:"bytes_skipped"`
}

// RestoreArgs baut die Argumente für restic restore.
func RestoreArgs(o RestoreOptions) []string {
	snap := o.SnapshotID
	if o.SubPath != "" && o.SubPath != "/" {
		snap += ":" + o.SubPath
	}
	args := []string{"restore", "--json", "--target", o.Target}
	if o.Overwrite != "" {
		args = append(args, "--overwrite", o.Overwrite)
	}
	for _, inc := range o.Includes {
		if inc == "" || inc == "/" {
			continue
		}
		args = append(args, "--include", inc)
	}
	return append(args, snap)
}

// restoreCmdArgs ergänzt --no-lock bei fremden (nur lesbaren) Repositories.
func restoreCmdArgs(repo Repo, o RestoreOptions) []string {
	args := RestoreArgs(o)
	if repo.ReadOnly {
		args = append([]string{args[0], "--no-lock"}, args[1:]...)
	}
	return args
}

// Restore führt restic restore --json aus.
func (r *Runner) Restore(ctx context.Context, repo Repo, o RestoreOptions, onStatus func(RestoreStatus)) (*RestoreStatus, []BackupError, error) {
	var last *RestoreStatus
	var errs []BackupError
	ec := &errorCollector{onError: func(item, msg string) {
		if len(errs) < 100 {
			errs = append(errs, BackupError{Item: item, Message: msg})
		}
	}}
	err := r.run(ctx, repo, func(line []byte) {
		var head struct {
			MessageType string `json:"message_type"`
		}
		if json.Unmarshal(line, &head) != nil {
			return
		}
		switch head.MessageType {
		case "status", "summary":
			var st RestoreStatus
			if json.Unmarshal(line, &st) == nil {
				if head.MessageType == "summary" {
					st.PercentDone = 1
				}
				last = &st
				if onStatus != nil {
					onStatus(st)
				}
			}
		case "error":
			ec.add(string(line))
		}
	}, ec, restoreCmdArgs(repo, o)...)
	return last, errs, err
}

// FormatSize für --exclude-larger-than (MB → „500M“).
func FormatSize(mb int) string {
	if mb <= 0 {
		return ""
	}
	return strconv.Itoa(mb) + "M"
}
