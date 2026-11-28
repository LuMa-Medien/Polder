package agentapi

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"time"
)

// Status ist der für Infobereich und Zustandslogik nötige Teil von GET /v1/status. Die Webansicht
// bekommt die vollständige Antwort unverändert (Reply.Data).
type Status struct {
	AgentVersion string `json:"agentVersion"`
	Platform     string `json:"platform"`
	Paired       bool   `json:"paired"`
	Revoked      bool   `json:"revoked"`
	ServerURL    string `json:"serverUrl"`
	DeviceName   string `json:"deviceName"`
	UserEmail    string `json:"userEmail"`
	Online       bool   `json:"online"`
	State        string `json:"state"` // idle | backing_up | syncing | restoring | error
	Message      string `json:"message"`
	// MessageCode: dieselbe Meldung als Code + Parameter (die Oberfläche übersetzt sie)
	MessageCode *struct {
		Code string            `json:"code"`
		Args map[string]string `json:"args"`
	} `json:"messageCode"`
	Error  string `json:"error"`
	Backup struct {
		Running         bool       `json:"running"`
		Manual          bool       `json:"manual"`
		Progress        *Progress  `json:"progress"`
		LastSuccessAt   *time.Time `json:"lastSuccessAt"`
		LastRunStatus   string     `json:"lastRunStatus"`
		NextDueAt       *time.Time `json:"nextDueAt"`
		NextDueReason   string     `json:"nextDueReason"`
		Paused          bool       `json:"paused"`
		PasswordMissing bool       `json:"passwordMissing"`
	} `json:"backup"`
	Sync     []SyncStatus    `json:"sync"`
	Restores []RestoreStatus `json:"restores"`
	Restic   struct {
		Path    string `json:"path"`
		Version string `json:"version"`
		Error   string `json:"error"`
	} `json:"restic"`
	BackupUnlocked      bool       `json:"backupUnlocked"`
	BackupUnlockedUntil *time.Time `json:"backupUnlockedUntil"`
	// ProxyJobs: 360°-Videos vorbereiten (vom PC erzeugte Abspielversionen; ältere Dienste: leer)
	ProxyJobs struct {
		State  string `json:"state"` // off | waiting | idle | preparing | working | error
		Reason string `json:"reason"`
		Job    *struct {
			Name    string  `json:"name"`
			Phase   string  `json:"phase"` // download | encode | upload
			Percent float64 `json:"percent"`
		} `json:"job"`
		LastError string `json:"lastError"`
	} `json:"proxyJobs"`
}

// RestoreStatus ist der für die Zustandslogik nötige Teil eines Wiederherstellungs-Jobs.
type RestoreStatus struct {
	State    string `json:"state"` // running | success | warning | error | cancelled
	Progress *struct {
		Percent float64 `json:"percent"`
	} `json:"progress"`
}

// Progress ist der Fortschritt eines Backups.
type Progress struct {
	Percent     float64 `json:"percent"`
	FilesDone   int64   `json:"filesDone"`
	TotalFiles  int64   `json:"totalFiles"`
	BytesDone   int64   `json:"bytesDone"`
	TotalBytes  int64   `json:"totalBytes"`
	CurrentFile string  `json:"currentFile"`
	ETASeconds  float64 `json:"etaSeconds"`
}

// SyncStatus ist der Zustand eines Sync-Paars (nur die Felder, die die Zustandslogik braucht).
type SyncStatus struct {
	ID        string `json:"id"`
	LocalPath string `json:"localPath"`
	State     string `json:"state"` // starting | idle | syncing | paused | error
	LastError string `json:"lastError"`
}

// RestoreRunning meldet, ob eine Wiederherstellung läuft.
func (s *Status) RestoreRunning() bool {
	for _, r := range s.Restores {
		if r.State == "running" {
			return true
		}
	}
	return false
}

// FetchStatus ruft GET /v1/status ab. Der Rückgabewert raw ist die unveränderte Antwort.
func (c *Client) FetchStatus(ctx context.Context) (*Status, json.RawMessage, error) {
	rep, err := c.Do(ctx, http.MethodGet, "/v1/status", nil)
	if err != nil {
		return nil, nil, err
	}
	if !rep.OK() {
		return nil, nil, errors.New(rep.Message)
	}
	var st Status
	if err := json.Unmarshal(rep.Data, &st); err != nil {
		return nil, nil, err
	}
	return &st, rep.Data, nil
}

// BackupNow stößt eine sofortige Sicherung an (POST /v1/backup/now).
func (c *Client) BackupNow(ctx context.Context) (*Reply, error) {
	return c.Do(ctx, http.MethodPost, "/v1/backup/now", nil)
}
