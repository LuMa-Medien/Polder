// Package backup führt einen Backup-Lauf durch (Konzept 5.6): Repo sicherstellen, Lauf beim
// Server anmelden, Datenbanken je als eigener Snapshot (Linux, Paket databases), Paketlisten,
// restic backup mit Ausschlüssen, Ergebnis melden.
package backup

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
	"github.com/LuMa-Medien/polder/client/internal/dumps"
	"github.com/LuMa-Medien/polder/client/internal/excludes"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
)

// ErrNoPassword: Der Nutzer hat noch kein Backup-Passwort festgelegt.
var ErrNoPassword = errors.New("Backup-Passwort noch nicht festgelegt – bitte im Web unter Einstellungen festlegen")

// ErrNotConfirmed: geplante Sicherung, obwohl die Backup-Einstellungen im Web noch nicht bestätigt sind (neuer Server).
var ErrNotConfirmed = errors.New("Erste Sicherung wartet auf Bestätigung der Einstellungen im Web " +
	"(Geräte & Backups → Gerät → „Sicherung aktivieren“) – manuell: polder-agent backup")

// Status-Werte eines Laufs (backup_runs.status).
const (
	StatusSuccess   = "success"
	StatusWarning   = "warning"
	StatusError     = "error"
	StatusCancelled = "cancelled"
)

// Runner führt Backups aus.
type Runner struct {
	API        *api.Client
	Restic     *restic.Runner
	Dirs       platform.Dirs
	DeviceID   string
	Token      string
	DeviceName string
	Logger     *slog.Logger
	// Dumper legt die Paketlisten ab (nil = Standard unter Linux).
	Dumper interface {
		Run(ctx context.Context) (*dumps.Result, error)
	}
	// DBExec führt die Datenbank-Programme aus (nil = databases.OSExec); DBRoot ist ein Präfix für
	// Dateipfade der Erkennung (Tests).
	DBExec databases.Exec
	DBRoot string
	// DBSelfCmd startet den Unterbefehl db-dump (nil = diese Programmdatei + „db-dump“).
	DBSelfCmd []string
	// OnDatabases bekommt den Datenbank-Bestand nach dem Lauf (Meldung an den Server).
	OnDatabases func(ctx context.Context, inv api.DbInventory)
	// PlatformName überschreibt die Plattform (Tests); Standard platform.Platform().
	PlatformName string
	// ComputerPaths überschreibt die Sicherungspfade für scope=computer (Tests).
	ComputerPaths func() []string
	// Reload lädt /agent/config neu (Backup-Passwort geändert, restic meldet „wrong password“).
	Reload func(ctx context.Context) (*api.AgentConfig, error)
	// Guard schont den laufenden Betrieb (nil = ohne): kein Start bei knappem Speicherplatz, Abbruch, wenn er
	// während des Laufs knapp wird, und vor jedem restic-Aufruf (je Datenbank, Dateien) warten, solange das
	// System ausgelastet ist.
	Guard *loadguard.Guard
	// Manual: von Hand ausgelöst (polder-agent backup, „Jetzt sichern“) – geht auch vor der Bestätigung der
	// Einstellungen im Web; geplante Läufe lehnt der Server bis dahin ab.
	Manual bool
}

// reloadPassword holt nach „wrong password“ einmal die aktuelle Konfiguration.
func (r *Runner) reloadPassword(ctx context.Context, cfg *api.AgentConfig) bool {
	if r.Reload == nil {
		return false
	}
	fresh, err := r.Reload(ctx)
	if err != nil {
		r.log().Warn("Konfiguration nach falschem Backup-Passwort nicht ladbar", "err", err)
		return false
	}
	r.log().Info("Backup-Passwort passte nicht – Konfiguration neu geladen")
	*cfg = *fresh
	return true
}

// Outcome ist das Ergebnis eines Laufs.
type Outcome struct {
	RunID      string
	Status     string
	SnapshotID string
	Summary    map[string]any
	Error      string
	Warnings   []string
}

func (r *Runner) platformName() string {
	if r.PlatformName != "" {
		return r.PlatformName
	}
	return platform.Platform()
}

func (r *Runner) log() *slog.Logger {
	if r.Logger != nil {
		return r.Logger
	}
	return slog.Default()
}

// RepoFor baut die restic-Zugangsdaten für ein Repo.
func (r *Runner) RepoFor(url, password string) restic.Repo {
	return restic.Repo{URL: url, Username: r.DeviceID, Token: r.Token, Password: password}
}

// EnsureRepo sorgt dafür, dass das Repo des Geräts existiert und initialisiert ist.
func (r *Runner) EnsureRepo(ctx context.Context, cfg *api.AgentConfig) (restic.Repo, error) {
	if cfg.ResticPassword == nil || *cfg.ResticPassword == "" {
		return restic.Repo{}, ErrNoPassword
	}
	repo := cfg.Repo
	if repo == nil || repo.URL == "" {
		var err error
		repo, err = r.API.EnsureRepo(ctx)
		if err != nil {
			return restic.Repo{}, fmt.Errorf("Repository anlegen: %w", err)
		}
		cfg.Repo = repo
	}
	rr := r.RepoFor(repo.URL, *cfg.ResticPassword)
	if !repo.Initialized {
		exists, err := r.Restic.RepoExists(ctx, rr)
		if err != nil {
			return rr, fmt.Errorf("Repository prüfen: %w", err)
		}
		if !exists {
			r.log().Info("restic-Repository wird initialisiert", "repo", repo.ID)
			if err := r.Restic.Init(ctx, rr); err != nil {
				return rr, fmt.Errorf("restic init: %w", err)
			}
		}
		if err := r.API.RepoInitialized(ctx); err != nil {
			return rr, fmt.Errorf("Initialisierung melden: %w", err)
		}
		repo.Initialized = true
	}
	return rr, nil
}

// Run führt einen vollständigen Lauf durch. onProgress bekommt den Fortschritt (etwa alle 2 s).
// needsUnlock: vorheriger Lauf wurde abgebrochen → verwaiste Sperren entfernen.
func (r *Runner) Run(ctx context.Context, cfg *api.AgentConfig, needsUnlock bool, onProgress func(api.Progress)) Outcome {
	s := cfg.Settings.Normalized()
	if cfg.AwaitingConfirmation() && !r.Manual {
		return Outcome{Status: StatusError, Error: ErrNotConfirmed.Error()}
	}
	repo, err := r.EnsureRepo(ctx, cfg)
	if restic.ExitCode(err) == restic.ExitWrongPassword && r.reloadPassword(ctx, cfg) {
		s = cfg.Settings.Normalized()
		repo, err = r.EnsureRepo(ctx, cfg)
	}
	if err != nil {
		return Outcome{Status: StatusError, Error: err.Error()}
	}
	trigger := api.TriggerSchedule
	if r.Manual {
		trigger = api.TriggerManual
	}
	runID, err := r.API.StartRun(ctx, "backup", trigger)
	if err != nil {
		return Outcome{Status: StatusError, Error: "Lauf anmelden: " + err.Error()}
	}
	gctx, stop := context.WithCancelCause(ctx)
	defer stop(nil)
	if r.Guard != nil {
		r.Guard.Reset()
		go r.Guard.Watch(gctx, stop)
	}
	out := r.run(gctx, cfg, s, repo, needsUnlock, onProgress)
	if cause := context.Cause(gctx); loadguard.IsDiskLow(cause) {
		// vom Guard abgebrochen: ein Fehler (Meldung an den Nutzer), kein Abbruch durch den Nutzer
		out.Status, out.Error = StatusError, cause.Error()
	}
	out.RunID = runID
	upd := api.RunUpdate{Status: out.Status, SnapshotID: out.SnapshotID, Summary: out.Summary}
	if out.Error != "" || len(out.Warnings) > 0 {
		msgs := append([]string{}, out.Warnings...)
		if out.Error != "" {
			msgs = append([]string{out.Error}, msgs...)
		}
		upd.Error = truncate(strings.Join(msgs, "\n"), 4000)
	}
	// Ergebnis auch nach Abbruch melden (eigener Kontext)
	rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
	defer cancel()
	if err := r.API.FinishRun(rctx, runID, upd); err != nil {
		r.log().Warn("Ergebnis des Laufs nicht gemeldet", "err", err)
	}
	return out
}

func (r *Runner) run(ctx context.Context, cfg *api.AgentConfig, s api.Settings, repo restic.Repo,
	needsUnlock bool, onProgress func(api.Progress)) Outcome {
	out := Outcome{}
	plat := r.platformName()
	if err := r.Guard.CheckDisk(1); err != nil {
		out.Status, out.Error = StatusError, err.Error()
		return out
	}
	if needsUnlock {
		if err := r.Restic.Unlock(ctx, repo); err != nil {
			r.log().Warn("restic unlock fehlgeschlagen", "err", err)
		}
	}

	// Datenbanken (nur Linux): je Datenbank ein eigener Snapshot, Bestand an den Server
	var dbResults []databases.Result
	if plat == "linux" {
		results, warnings, cancelled := r.databases(ctx, cfg, s, repo, onProgress)
		dbResults = results
		out.Warnings = append(out.Warnings, warnings...)
		if cancelled {
			out.Status, out.Error = StatusCancelled, "abgebrochen"
			return out
		}
	}

	// Paketlisten (nur Linux, wenn Datenbank-Dumps eingeschaltet sind – wie bisher)
	var dumpFiles []string
	if s.DatabasesEnabled() && plat == "linux" {
		d := r.Dumper
		if d == nil && runtime.GOOS == "linux" {
			d = &dumps.Dumper{Dir: dumps.DefaultDir}
		}
		if d != nil {
			if onProgress != nil {
				onProgress(api.Progress{CurrentFile: "Paketlisten"})
			}
			res, err := d.Run(ctx)
			if err != nil {
				out.Warnings = append(out.Warnings, "Dumps: "+err.Error())
			} else {
				out.Warnings = append(out.Warnings, res.Warnings...)
				dumpFiles = res.Files
			}
			if ctx.Err() != nil {
				out.Status, out.Error = StatusCancelled, "abgebrochen"
				return out
			}
		}
	}

	paths, missing := r.paths(s, dumpFiles)
	for _, m := range missing {
		out.Warnings = append(out.Warnings, "Pfad nicht vorhanden: "+m)
	}
	if len(paths) == 0 {
		out.Status, out.Error = StatusError, "Keine Ordner zum Sichern ausgewählt"
		return out
	}

	opts := restic.BackupOptions{
		Paths:             paths,
		Host:              r.DeviceName,
		Tags:              []string{"luma"},
		ExcludeCaches:     true,
		ExcludeIfPresent:  []string{".nobackup"},
		ExcludeLargerThan: restic.FormatSize(s.ExcludeLargerThanMB),
		// Linux: Mountpunkte nur als eigene Ziele (lokale Dateisysteme bzw. ausdrücklich gewählte) – wie die
		// Ordnerauswahl sie anzeigt (Netzlaufwerke unter einem gewählten Ordner bleiben außen vor)
		OneFileSystem: plat == "linux",
		UseFSSnapshot: plat == "windows" && platform.IsElevated(),
	}
	exOpts := ExcludeOptions(s, r.Dirs.Data)
	var dynamic []string
	if plat == "windows" && s.Scope == "computer" {
		dynamic = excludes.Dynamic(exOpts.SystemDrive)
	}
	list := excludes.Build(plat, cfg.Defaults.Excludes[plat], s.ExcludePatterns, dynamic, exOpts)
	exFile := filepath.Join(r.Dirs.Data, "excludes.txt")
	if err := excludes.WriteFile(exFile, list); err != nil {
		out.Status, out.Error = StatusError, "Ausschlussliste: "+err.Error()
		return out
	}
	if plat == "windows" {
		opts.IExcludeFile = exFile
	} else {
		opts.ExcludeFile = exFile
	}

	r.log().Info("Backup startet", "pfade", strings.Join(paths, ", "), "ausschluesse", len(list))
	progress := func(st restic.BackupStatus) {
		if onProgress != nil {
			onProgress(ProgressFrom(st))
		}
	}
	r.calm(ctx, onProgress, "")
	res, err := r.Restic.Backup(ctx, repo, opts, progress)
	if restic.ExitCode(err) == restic.ExitWrongPassword && r.reloadPassword(ctx, cfg) &&
		cfg.ResticPassword != nil && *cfg.ResticPassword != repo.Password {
		repo.Password = *cfg.ResticPassword
		res, err = r.Restic.Backup(ctx, repo, opts, progress)
	}
	if res != nil && res.Summary != nil {
		out.SnapshotID = res.Summary.SnapshotID
		out.Summary = res.Summary.SummaryMap()
		if len(dumpFiles) > 0 {
			out.Summary["dumps"] = dumpFiles
		}
	}
	if len(dbResults) > 0 {
		if out.Summary == nil {
			out.Summary = map[string]any{}
		}
		b, _ := json.Marshal(out.Summary)
		out.Summary["databases"] = databases.SummaryEntries(dbResults, maxSummaryBytes-len(b)-64)
	}
	if res != nil {
		for i, e := range res.Errors {
			if i >= 20 {
				out.Warnings = append(out.Warnings, fmt.Sprintf("… und %d weitere nicht lesbare Dateien", len(res.Errors)-20))
				break
			}
			out.Warnings = append(out.Warnings, "nicht gesichert: "+strings.TrimSpace(e.Item+" – "+e.Message))
		}
	}
	switch {
	case err != nil && (ctx.Err() != nil || restic.ExitCode(err) == restic.ExitInterrupted):
		out.Status, out.Error = StatusCancelled, "abgebrochen"
	case err != nil:
		out.Status, out.Error = StatusError, err.Error()
	case res.Incomplete || len(out.Warnings) > 0:
		out.Status = StatusWarning
	default:
		out.Status = StatusSuccess
	}
	return out
}

// maxSummaryBytes: Grenze des Servers für summary (64 KB) mit etwas Abstand.
const maxSummaryBytes = 60000

// databases sichert die Datenbanken (Erkennung, Regeln, je Datenbank ein Snapshot) und meldet den Bestand.
// Ausgeschaltet wird nur der Bestand gemeldet. cancelled: Lauf wurde abgebrochen.
func (r *Runner) databases(ctx context.Context, cfg *api.AgentConfig, s api.Settings, repo restic.Repo,
	onProgress func(api.Progress)) (results []databases.Result, warnings []string, cancelled bool) {
	b := r.DatabaseBackup(cfg)
	current := ""
	b.Restic = func(ctx context.Context, o restic.BackupOptions) (*restic.BackupResult, error) {
		// Dumps nacheinander, jeder erst, wenn das System nicht ausgelastet ist
		r.calm(ctx, onProgress, current)
		return r.Restic.Backup(ctx, repo, o, nil)
	}
	if v, err := r.Restic.Version(ctx); err == nil && v == (restic.Version{0, 18, 0}) {
		// restic 0.18.0 speichert --stdin-filename nicht mit Ordnern (#5324): Ausweichname
		b.FlatPaths = true
	}
	b.OnProgress = func(cur string) {
		current = cur
		if onProgress != nil {
			onProgress(api.Progress{CurrentFile: cur})
		}
	}
	dbs := s.DatabaseConfig()
	var inv api.DbInventory
	if dbs.Enabled {
		inv, results, warnings = b.Run(ctx, dbs, cfg.LastContentDump)
		if b.FlatPaths && len(results) > 0 {
			warnings = append(warnings, "restic 0.18.0: Datenbank-Dumps unter Ausweichnamen gespeichert – bitte restic ≥ 0.18.1 installieren (install.sh erneut ausführen)")
		}
	} else if r.OnDatabases != nil {
		inv = b.Scan(ctx)
	}
	if ctx.Err() != nil {
		return results, warnings, true
	}
	if r.OnDatabases != nil {
		r.OnDatabases(ctx, inv)
	}
	return results, warnings, false
}

// calm wartet vor einem restic-Aufruf, solange das System ausgelastet ist (Guard, höchstens das Budget des
// Laufs), und meldet das im Fortschritt; danach wieder resume (leer: keine Meldung).
func (r *Runner) calm(ctx context.Context, onProgress func(api.Progress), resume string) {
	waited := false
	_ = r.Guard.Calm(ctx, func(reason string) {
		waited = true
		r.log().Info("Backup wartet auf geringere Last", "grund", reason)
		if onProgress != nil {
			onProgress(api.Progress{CurrentFile: "Wartet auf geringere Last: " + reason})
		}
	})
	if waited && resume != "" && onProgress != nil {
		onProgress(api.Progress{CurrentFile: resume})
	}
}

// DatabaseBackup baut die Datenbank-Sicherung mit den Zugangsdaten aus der Konfiguration.
func (r *Runner) DatabaseBackup(cfg *api.AgentConfig) *databases.Backup {
	ex := r.DBExec
	if ex == nil {
		ex = databases.OSExec{}
	}
	self := r.DBSelfCmd
	if self == nil {
		exe, err := os.Executable()
		if err != nil {
			exe = "polder-agent"
		}
		self = []string{exe, "db-dump"}
	}
	tmp := filepath.Join(r.Dirs.Data, "db-tmp")
	return &databases.Backup{
		Exec:      ex,
		Detector:  &databases.Detector{Exec: ex, Root: r.DBRoot, TmpDir: tmp, Manual: cfg.DbCredentials},
		TmpDir:    tmp,
		StateFile: filepath.Join(r.Dirs.Data, "db-content.json"),
		SelfCmd:   self,
		Host:      r.DeviceName,
	}
}

// ExcludeOptions sind die Optionen für die Ausschlussliste (Backup und Ordnerauswahl).
func ExcludeOptions(s api.Settings, dataDir string) excludes.Options {
	return excludes.Options{
		DatabaseDumps: s.DatabasesEnabled(),
		SystemDrive:   excludes.SystemDrive(),
		AgentDirs:     []string{filepath.Join(dataDir, "restic-cache"), filepath.Join(dataDir, "db-tmp")},
		IncludePaths:  s.IncludePaths,
		ExcludePaths:  s.ExcludePaths,
	}
}

// ProgressFrom wandelt den restic-Fortschritt in das API-Format.
func ProgressFrom(st restic.BackupStatus) api.Progress {
	p := api.Progress{
		Percent:    st.PercentDone * 100,
		FilesDone:  st.FilesDone,
		TotalFiles: st.TotalFiles,
		BytesDone:  st.BytesDone,
		TotalBytes: st.TotalBytes,
	}
	if len(st.CurrentFiles) > 0 {
		p.CurrentFile = st.CurrentFiles[0]
	}
	if st.SecondsRemaining > 0 {
		eta := st.SecondsRemaining
		p.EtaSeconds = &eta
	}
	return p
}

// paths bestimmt die Sicherungspfade. scope=computer: alles (je Plattform) plus includePaths (auch
// außerhalb der Wurzeln); scope=folders: nur includePaths (plus Dump-Verzeichnis, falls Dumps
// erstellt wurden). Pfade in oder unter excludePaths entfallen (würden ohnehin ausgeschlossen).
func (r *Runner) paths(s api.Settings, dumpFiles []string) (paths, missing []string) {
	windows := r.platformName() == "windows"
	var cand []string
	if s.Scope == "computer" {
		if r.ComputerPaths != nil {
			cand = r.ComputerPaths()
		} else {
			cand = ComputerPaths(r.platformName())
		}
	}
	cand = append(cand, s.IncludePaths...)
	if s.Scope != "computer" && r.platformName() == "linux" {
		// --one-file-system: lokale Dateisysteme unterhalb gewählter Ordner als eigene Ziele
		roots := r.ComputerPaths
		if roots == nil {
			roots = func() []string { return ComputerPaths("linux") }
		}
		for _, m := range roots() {
			for _, inc := range s.IncludePaths {
				if m != inc && underAny(m, []string{inc}, false) {
					cand = append(cand, m)
					break
				}
			}
		}
	}
	if s.Scope != "computer" && len(dumpFiles) > 0 {
		cand = append(cand, filepath.Dir(dumpFiles[0]))
	}
	seen := map[string]bool{}
	for _, p := range cand {
		p = strings.TrimSpace(p)
		if p == "" || seen[p] {
			continue
		}
		seen[p] = true
		// Pfade vom Server: nur lokale absolute Pfade (keine UNC-/Netzpfade, an denen sich der Dienst als
		// Computerkonto anmelden würde, keine relativen)
		goos := "linux"
		if windows {
			goos = "windows"
		}
		if !platform.IsLocalAbs(goos, p) {
			missing = append(missing, p+" (kein lokaler absoluter Pfad – ignoriert)")
			continue
		}
		if underAny(p, s.ExcludePaths, windows) {
			continue
		}
		if _, err := os.Stat(p); err != nil {
			missing = append(missing, p)
			continue
		}
		paths = append(paths, p)
	}
	return paths, missing
}

// underAny meldet, ob p einer der Ordner ist oder darunter liegt (Windows ohne Groß-/Kleinschreibung).
func underAny(p string, dirs []string, windows bool) bool {
	norm := func(s string) string {
		s = strings.TrimSpace(s)
		if windows {
			s = strings.ToLower(strings.ReplaceAll(s, "/", `\`))
			if len(s) > 3 {
				s = strings.TrimRight(s, `\`)
			}
			return s
		}
		if len(s) > 1 {
			s = strings.TrimRight(s, "/")
		}
		return s
	}
	sep := "/"
	if windows {
		sep = `\`
	}
	p = norm(p)
	for _, d := range dirs {
		d = norm(d)
		if d == "" {
			continue
		}
		if p == d || strings.HasPrefix(p, strings.TrimSuffix(d, sep)+sep) {
			return true
		}
	}
	return false
}

// ComputerPaths liefert die Pfade für scope=computer.
//   - Windows: alle lokalen festen Laufwerke
//   - macOS: /Users, /Applications, /Library, /private/etc, /usr/local, /opt (Systemdateien unter
//     /System und das schreibgeschützte System-Volume bleiben außen vor)
//   - Linux: / und alle weiteren lokalen Dateisysteme (--one-file-system je Dateisystem)
func ComputerPaths(plat string) []string {
	switch plat {
	case "windows":
		return platform.FixedDrives()
	case "macos":
		return []string{"/Users", "/Applications", "/Library", "/private/etc", "/usr/local", "/opt"}
	default:
		b, err := os.ReadFile("/proc/self/mounts")
		if err != nil {
			return []string{"/"}
		}
		return LinuxMounts(string(b))
	}
}

// Lokale Dateisysteme, die gesichert werden (Netzwerk-, Pseudo- und Container-Dateisysteme nicht).
var localFS = map[string]bool{
	"ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true, "zfs": true, "f2fs": true,
	"reiserfs": true, "jfs": true, "bcachefs": true, "nilfs2": true,
}

// Mountpunkte unterhalb dieser Pfade werden nicht gesichert (Konzept 5.4).
var skipMountPrefixes = []string{"/proc", "/sys", "/dev", "/run", "/tmp", "/var/tmp", "/mnt", "/media",
	"/boot", "/snap", "/var/lib/docker", "/var/lib/containers", "/var/lib/postgresql", "/var/lib/mysql"}

// LinuxMounts wertet /proc/self/mounts aus: „/“ plus alle weiteren lokalen Dateisysteme.
func LinuxMounts(mounts string) []string {
	out := []string{"/"}
	seen := map[string]bool{"/": true}
	for _, line := range strings.Split(mounts, "\n") {
		f := strings.Fields(line)
		if len(f) < 3 {
			continue
		}
		mp, fstype := unescapeMount(f[1]), f[2]
		if !localFS[fstype] || seen[mp] {
			continue
		}
		skip := false
		for _, p := range skipMountPrefixes {
			if mp == p || strings.HasPrefix(mp, p+"/") {
				skip = true
				break
			}
		}
		if skip {
			continue
		}
		seen[mp] = true
		out = append(out, mp)
	}
	return out
}

// unescapeMount dekodiert Oktal-Escapes in /proc/self/mounts (z. B. \040 für Leerzeichen).
func unescapeMount(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+3 < len(s) && isOct(s[i+1]) && isOct(s[i+2]) && isOct(s[i+3]) {
			b.WriteByte((s[i+1]-'0')<<6 | (s[i+2]-'0')<<3 | (s[i+3] - '0'))
			i += 3
			continue
		}
		b.WriteByte(s[i])
	}
	return b.String()
}

func isOct(c byte) bool { return c >= '0' && c <= '7' }

// truncate kürzt auf höchstens n Zeichen (Runen, der Server zählt Zeichen).
func truncate(s string, n int) string {
	r := []rune(s)
	if len(r) <= n {
		return s
	}
	return string(r[:n-1]) + "…"
}
