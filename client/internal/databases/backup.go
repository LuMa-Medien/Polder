package databases

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// Result ist das Ergebnis je Datenbank (Lauf-summary.databases).
type Result struct {
	Instance        string   `json:"instance"`
	Database        string   `json:"database"`
	Bytes           int64    `json:"bytes"`
	TablesFull      []string `json:"tablesFull"`
	TablesStructure []string `json:"tablesStructure"`
	Skipped         []string `json:"skipped"`
	Error           *string  `json:"error"`
	// Truncated: Tabellenlisten gekürzt (summary höchstens 64 KB)
	Truncated  bool   `json:"truncated,omitempty"`
	SnapshotID string `json:"snapshotId,omitempty"`
	interval   []string
}

// Backup sichert alle ausgewählten Datenbanken je als eigenen restic-Snapshot.
type Backup struct {
	Exec     Exec
	Detector *Detector
	// TmpDir: temporäre Zugangs- und Auftragsdateien (0700); StateFile: lokale letzte Inhalts-Dumps.
	TmpDir    string
	StateFile string
	// SelfCmd startet den Unterbefehl db-dump (z. B. [/usr/bin/polder-agent, db-dump]).
	SelfCmd []string
	// Restic führt restic backup aus (Optionen mit StdinFromCommand).
	Restic func(ctx context.Context, o restic.BackupOptions) (*restic.BackupResult, error)
	// FlatPaths: restic 0.18.0 – Dateiname ohne Ordner (FlatPath).
	FlatPaths bool
	Host      string
	Now       func() time.Time
	// OnProgress meldet die gerade gesicherte Datenbank.
	OnProgress func(current string)
}

func (b *Backup) now() time.Time {
	if b.Now != nil {
		return b.Now()
	}
	return time.Now()
}

// Run erkennt die Instanzen, liest den Bestand und sichert die ausgewählten Datenbanken. Liefert den Bestand
// (für PUT /agent/databases), die Ergebnisse je Datenbank und Hinweise (Lauf → warning).
func (b *Backup) Run(ctx context.Context, s api.DatabaseSettings, serverLast map[string]time.Time) (api.DbInventory, []Result, []string) {
	start := b.now().UTC()
	instances := b.Detector.Scan(ctx)
	inv := inventory(instances, start)
	local := LoadState(b.StateFile)
	last := MergeLast(serverLast, local)
	var results []Result
	var warnings []string
	for _, in := range instances {
		if !InstanceEnabled(s, in.ID) {
			continue
		}
		if in.Error != "" {
			warnings = append(warnings, fmt.Sprintf("Datenbank-Instanz %s: %s", in.ID, in.Error))
			continue
		}
		for _, db := range in.Databases {
			if ctx.Err() != nil {
				return inv, results, warnings
			}
			if NeverDumped(in.Family, db.Name) {
				continue
			}
			tables := make([]Table, 0, len(db.Tables))
			for _, t := range db.Tables {
				tables = append(tables, Table{Name: t.Name, View: t.Kind == "view"})
			}
			plan := PlanDatabase(s, in.ID, db.Name, tables, last, b.now())
			if !plan.Dump {
				continue
			}
			res := b.dumpDatabase(ctx, in, db.Name, plan)
			if res.Error != nil {
				warnings = append(warnings, fmt.Sprintf("Datenbank %s/%s: %s", in.ID, db.Name, *res.Error))
			} else {
				for _, t := range res.TablesFull {
					local[ContentKey(in.ID, db.Name, t)] = start
				}
			}
			results = append(results, res)
		}
		if ctx.Err() != nil {
			return inv, results, warnings
		}
		res := b.dumpGlobals(ctx, in)
		if res.Error != nil {
			warnings = append(warnings, fmt.Sprintf("Rollen/Benutzer %s: %s", in.ID, *res.Error))
		}
		results = append(results, res)
	}
	if err := SaveState(b.StateFile, pruneState(local, instances)); err != nil {
		warnings = append(warnings, "Zustand der Datenbank-Dumps nicht speicherbar: "+err.Error())
	}
	return inv, results, warnings
}

// Scan liest nur den Bestand (Datenbank-Dumps ausgeschaltet, Befehl db_scan, Start des Agents).
func (b *Backup) Scan(ctx context.Context) api.DbInventory {
	return inventory(b.Detector.Scan(ctx), b.now().UTC())
}

func inventory(instances []*Instance, at time.Time) api.DbInventory {
	inv := api.DbInventory{ScannedAt: at, Instances: []api.DbInstance{}}
	for _, in := range instances {
		inv.Instances = append(inv.Instances, in.Inventory())
	}
	return inv
}

func (b *Backup) dumpDatabase(ctx context.Context, in *Instance, database string, p Plan) Result {
	res := Result{Instance: in.ID, Database: database, TablesFull: nonNil(p.Full), TablesStructure: nonNil(p.Structure),
		Skipped: nonNil(p.Skip), interval: p.Interval}
	path := DumpPath(in.ID, database)
	tag := DumpTag(in.ID, EncodeName(database))
	snap, bytes, err := b.stream(ctx, in, path, tag, in.ID+"/"+database, func(s *Session) Job { return DatabaseJob(in, s, database, p) })
	res.SnapshotID, res.Bytes = snap, bytes
	if err != nil {
		msg := shortError(err)
		res.Error = &msg
		res.TablesFull = []string{}
	}
	return res
}

func (b *Backup) dumpGlobals(ctx context.Context, in *Instance) Result {
	res := Result{Instance: in.ID, Database: GlobalsName, TablesFull: []string{}, TablesStructure: []string{}, Skipped: []string{}}
	snap, bytes, err := b.stream(ctx, in, GlobalsPath(in.ID), DumpTag(in.ID, GlobalsName), in.ID+" (Rollen/Benutzer)",
		func(s *Session) Job { return GlobalsJob(in, s) })
	res.SnapshotID, res.Bytes = snap, bytes
	if err != nil {
		msg := shortError(err)
		res.Error = &msg
	}
	return res
}

// stream legt Zugangs- und Auftragsdatei an, startet restic mit dem Unterbefehl db-dump und räumt danach auf.
func (b *Backup) stream(ctx context.Context, in *Instance, path, tag, label string, build func(*Session) Job) (string, int64, error) {
	if b.OnProgress != nil {
		b.OnProgress("Datenbank " + label)
	}
	sess, err := NewSession(in.Conn, b.TmpDir)
	if err != nil {
		return "", 0, err
	}
	defer sess.Close()
	jobFile, err := WriteJob(b.TmpDir, build(sess))
	if err != nil {
		return "", 0, err
	}
	defer os.Remove(jobFile)
	if b.FlatPaths {
		path = FlatPath(path)
	}
	opts := restic.BackupOptions{
		Host:             b.Host,
		Tags:             []string{Tag, tag},
		StdinFromCommand: true,
		StdinFilename:    path,
		Paths:            append(append([]string(nil), b.SelfCmd...), jobFile),
	}
	r, err := b.Restic(ctx, opts)
	if err != nil {
		return "", 0, err
	}
	if r == nil || r.Summary == nil {
		return "", 0, errors.New("restic ohne Zusammenfassung")
	}
	return r.Summary.SnapshotID, r.Summary.TotalBytesProcessed, nil
}

func nonNil(l []string) []string {
	if l == nil {
		return []string{}
	}
	return l
}

// --- Lauf-Zusammenfassung ----------------------------------------------------------------

// SummaryEntries liefert summary.databases; ist das JSON größer als maxBytes, werden die Tabellenlisten
// gekürzt (erst nur-Struktur/übersprungen, dann Tabellen ohne Intervall, zuletzt alle) und truncated gesetzt.
// Tabellen mit Intervall bleiben am längsten erhalten: aus ihnen merkt sich der Server lastContentDump.
func SummaryEntries(results []Result, maxBytes int) []Result {
	out := append([]Result(nil), results...)
	size := func() int { b, _ := json.Marshal(out); return len(b) }
	for stage := 0; stage < 3 && size() > maxBytes; stage++ {
		idx := make([]int, len(out))
		for i := range idx {
			idx[i] = i
		}
		sort.SliceStable(idx, func(a, c int) bool {
			return len(out[idx[a]].TablesFull)+len(out[idx[a]].TablesStructure)+len(out[idx[a]].Skipped) >
				len(out[idx[c]].TablesFull)+len(out[idx[c]].TablesStructure)+len(out[idx[c]].Skipped)
		})
		for _, i := range idx {
			if size() <= maxBytes {
				break
			}
			r := &out[i]
			switch {
			case stage == 0 && len(r.TablesStructure)+len(r.Skipped) > 0:
				r.TablesStructure, r.Skipped = []string{}, []string{}
			case stage == 1 && len(r.TablesFull) > len(r.interval):
				r.TablesFull = nonNil(r.interval)
			case stage == 2 && len(r.TablesFull) > 0:
				r.TablesFull = []string{}
			default:
				continue
			}
			r.Truncated = true
		}
	}
	return out
}

// --- Lokaler Zustand ---------------------------------------------------------------------

// LoadState liest die lokal gemerkten letzten Inhalts-Dumps (fehlt die Datei: leer).
func LoadState(path string) map[string]time.Time {
	m := map[string]time.Time{}
	if path == "" {
		return m
	}
	b, err := os.ReadFile(path)
	if err == nil {
		_ = json.Unmarshal(b, &m)
	}
	return m
}

// SaveState schreibt den Zustand atomar (0600).
func SaveState(path string, m map[string]time.Time) error {
	if path == "" {
		return nil
	}
	b, err := json.Marshal(m)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// MergeLast führt Server- und lokalen Stand zusammen (jeweils der jüngere Zeitpunkt).
func MergeLast(server, local map[string]time.Time) map[string]time.Time {
	out := make(map[string]time.Time, len(server)+len(local))
	for k, v := range server {
		out[k] = v
	}
	for k, v := range local {
		if v.After(out[k]) {
			out[k] = v
		}
	}
	return out
}

// pruneState behält nur Einträge von Instanzen, die (mit lesbarem Bestand) noch existieren, und deren
// Datenbanken; Instanzen mit Fehler bleiben unverändert.
func pruneState(m map[string]time.Time, instances []*Instance) map[string]time.Time {
	known := map[string]bool{}
	failed := map[string]bool{}
	for _, in := range instances {
		if in.Error != "" {
			failed[in.ID] = true
			continue
		}
		for _, db := range in.Databases {
			known[in.ID+"/"+db.Name] = true
		}
	}
	out := map[string]time.Time{}
	for k, v := range m {
		inst, rest, _ := strings.Cut(k, "/")
		db := rest
		if i := strings.LastIndex(rest, "/"); i >= 0 {
			db = rest[:i]
		}
		if failed[inst] || known[inst+"/"+db] {
			out[k] = v
		}
	}
	return out
}
