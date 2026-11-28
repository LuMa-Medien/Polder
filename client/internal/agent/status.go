package agent

import (
	"errors"
	"os"
	"os/user"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
	"github.com/LuMa-Medien/polder/client/internal/pairing"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/proxyjobs"
	"github.com/LuMa-Medien/polder/client/internal/restore"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

// Status ist der Gesamtzustand für die lokale Schnittstelle (GET /v1/status).
type Status struct {
	AgentVersion    string                `json:"agentVersion"`
	Platform        string                `json:"platform"`
	Paired          bool                  `json:"paired"`
	Revoked         bool                  `json:"revoked"`
	ServerURL       string                `json:"serverUrl"`
	DeviceID        string                `json:"deviceId,omitempty"`
	DeviceName      string                `json:"deviceName,omitempty"`
	DeviceKind      string                `json:"deviceKind,omitempty"` // desktop | server (lokal festgelegt, config.DeviceKind)
	UserEmail       string                `json:"userEmail,omitempty"`
	Online          bool                  `json:"online"`
	LastContact     *time.Time            `json:"lastContactAt"`
	State           string                `json:"state"`       // idle | backing_up | syncing | restoring | error
	Message         *string               `json:"message"`     // englischer Text (so geht er auch an den Server)
	MessageCode     *StatusNote           `json:"messageCode"` // dieselbe Meldung als Code + Parameter, die Oberflächen übersetzen sie
	Error           string                `json:"error,omitempty"`
	Backup          BackupStatus          `json:"backup"`
	Sync            []filesync.PairStatus `json:"sync"`
	Restores        []restore.JobView     `json:"restores"`
	Restic          ResticStatus          `json:"restic"`
	Pairing         pairing.SessionView   `json:"pairing"`
	SettingsVersion int                   `json:"settingsVersion"`
	// Modules: aktive Module der Instanz laut Server (backup, dashboard, photos, drive); ohne Angabe alle. Die
	// Desktop-App blendet Backup- und Sync-Bereiche damit aus.
	Modules []string `json:"modules"`
	// ProxyJobs: Erzeugung der 360°-Abspielversionen (Zustand, laufender Auftrag, Fehler)
	ProxyJobs proxyjobs.Status `json:"proxyJobs"`
}

// BackupStatus ist der Backup-Teil des Zustands.
type BackupStatus struct {
	Running         bool          `json:"running"`
	Manual          bool          `json:"manual"`
	StartedAt       *time.Time    `json:"startedAt"`
	Progress        *api.Progress `json:"progress"`
	LastSuccessAt   *time.Time    `json:"lastSuccessAt"`
	LastRunAt       *time.Time    `json:"lastRunAt"`
	LastRunStatus   string        `json:"lastRunStatus,omitempty"`
	LastError       string        `json:"lastError,omitempty"`
	LastSnapshotID  string        `json:"lastSnapshotId,omitempty"`
	Failures        int           `json:"failures"`
	NextDueAt       *time.Time    `json:"nextDueAt"`
	NextDueReason   string        `json:"nextDueReason,omitempty"` // englischer Text; die Oberflächen übersetzen NextDueCode
	NextDueCode     string        `json:"nextDueCode,omitempty"`   // paused | next | power | awaiting | module | load
	Paused          bool          `json:"paused"`
	PasswordMissing bool          `json:"passwordMissing"`
	// AwaitingConfirmation: Backup-Einstellungen im Web noch nicht bestätigt – keine geplanten Backups (manuell geht).
	AwaitingConfirmation bool `json:"awaitingConfirmation"`
}

// ResticStatus beschreibt das restic-Programm.
type ResticStatus struct {
	Path    string `json:"path,omitempty"`
	Version string `json:"version,omitempty"`
	Error   string `json:"error,omitempty"`
}

// Status liefert den aktuellen Gesamtzustand.
func (a *Agent) Status() Status {
	st := Status{AgentVersion: version.String(), Platform: platform.Platform()}
	rep, note := a.reportStatusNote()
	st.State, st.Message, st.MessageCode = rep.State, rep.Message, note
	a.mu.Lock()
	if a.cfg != nil {
		st.ServerURL, st.DeviceID, st.DeviceName, st.UserEmail = a.cfg.ServerURL, a.cfg.DeviceID, a.cfg.DeviceName, a.cfg.UserEmail
	}
	st.Paired = a.token != "" && !a.revoked
	st.Revoked = a.revoked
	st.Online, st.LastContact, st.Error = a.online, a.lastContact, a.lastError
	st.Restic = ResticStatus{Path: a.resticBin, Version: a.resticVersion, Error: a.resticErr}
	st.Backup.Running, st.Backup.Manual, st.Backup.StartedAt = a.backupRunning, a.backupManual && a.backupRunning, a.backupStarted
	if !a.backupRunning {
		st.Backup.StartedAt = nil
	}
	if a.backupProgress != nil {
		p := *a.backupProgress
		st.Backup.Progress = &p
	}
	dec := a.decision
	ac := a.agentCfg
	a.mu.Unlock()
	if ac != nil {
		st.SettingsVersion = ac.SettingsVersion
		// Während der Einrichtung liefert der Server „pausiert“ (für ältere Agents) – das ist keine Pause des Nutzers
		st.Backup.AwaitingConfirmation = ac.AwaitingConfirmation()
		st.Backup.Paused = ac.Settings.Paused && !st.Backup.AwaitingConfirmation
		st.Backup.PasswordMissing = ac.ResticPassword == nil || *ac.ResticPassword == ""
	}
	if s, err := a.sched.Load(); err == nil {
		st.Backup.LastSuccessAt, st.Backup.LastRunAt = s.LastSuccessAt, s.LastFinishedAt
		st.Backup.LastRunStatus, st.Backup.LastError = s.LastRunStatus, s.LastError
		st.Backup.LastSnapshotID, st.Backup.Failures = s.LastSnapshotID, s.Failures
	}
	if !dec.NextAt.IsZero() {
		t := dec.NextAt.UTC()
		st.Backup.NextDueAt = &t
	}
	st.Backup.NextDueReason, st.Backup.NextDueCode = dec.Reason, dec.Code
	st.Sync = a.SyncStatus()
	if st.Sync == nil {
		st.Sync = []filesync.PairStatus{}
	}
	if a.restores != nil {
		st.Restores = a.restores.List()
	} else {
		st.Restores = []restore.JobView{}
	}
	st.Pairing = a.pair.View()
	st.Modules = a.Modules()
	st.DeviceKind = a.DeviceKind()
	if a.proxy != nil {
		st.ProxyJobs = a.proxy.Status()
		st.ProxyJobs.Settings, _ = a.proxySettings()
	}
	return st
}

func osSep() rune { return filepath.Separator }

func platformGOOS() string { return runtime.GOOS }

// protectedDirs: Verzeichnisse des Agents, die kein Sync-Ordner sein und in keinem liegen dürfen.
func (a *Agent) protectedDirs() []string {
	return []string{a.Dirs.Config, a.Dirs.Data, a.Dirs.Log, platform.ExecutableDir()}
}

// checkLocalSyncPath prüft einen lokalen Sync-Ordner der lokalen Schnittstelle: absolut, vorhanden,
// kein Systemordner (filesync.CheckLocalPath), keine Verknüpfung eines Benutzers im Pfad, und – wenn
// die Oberfläche einem bestimmten Benutzer/einer Gruppe freigegeben ist – im Besitz dieses Benutzers:
// sonst könnte der Benutzer der Oberfläche Ordner anderer Benutzer in sein Konto synchronisieren.
func (a *Agent) checkLocalSyncPath(p string) error {
	if p == "" || !filepath.IsAbs(p) {
		return errors.New("local folder must be an absolute path")
	}
	fi, err := os.Stat(p)
	if err != nil || !fi.IsDir() {
		return errors.New("local folder does not exist")
	}
	clean := filepath.Clean(p)
	if filepath.Dir(clean) == clean {
		return errors.New("a whole drive cannot be synced")
	}
	if err := filesync.CheckLocalPath(p, a.protectedDirs()...); err != nil {
		return err
	}
	if err := platform.CheckTrustedDir(p); err != nil {
		return err
	}
	a.mu.Lock()
	var readers platform.Readers
	if a.cfg != nil {
		readers = platform.Readers{User: a.cfg.LocalAPI.AllowUser, Group: a.cfg.LocalAPI.AllowGroup}
	}
	a.mu.Unlock()
	if readers.User != "" {
		// Benutzerordner außerhalb von /home bzw. C:\Users (Regeln wie dort)
		if u, err := user.Lookup(readers.User); err == nil {
			if err := filesync.CheckHomePath(p, u.HomeDir); err != nil {
				return err
			}
		}
	}
	return platform.CheckFolderOwner(p, readers)
}

func normPath(p string) string {
	p = filepath.Clean(p)
	if runtime.GOOS == "windows" || runtime.GOOS == "darwin" {
		p = strings.ToLower(p)
	}
	return p
}

func samePath(a, b string) bool { return normPath(a) == normPath(b) }

// pathInside: liegt a innerhalb von b?
func pathInside(a, b string) bool {
	na, nb := normPath(a), normPath(b)
	return strings.HasPrefix(na, strings.TrimRight(nb, string(filepath.Separator))+string(filepath.Separator))
}
