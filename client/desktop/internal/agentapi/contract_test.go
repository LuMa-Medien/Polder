package agentapi

import (
	"encoding/json"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
	"github.com/LuMa-Medien/polder/client/internal/proxyjobs"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

// Vertragstest: Die Felder, die die Oberfläche aus GET /v1/status liest, müssen zu dem passen, was der
// echte Dienst (client/internal/agent) ausliefert. Ändert jemand dort einen JSON-Namen, schlägt das hier an.
func TestStatusMatchesAgentStatus(t *testing.T) {
	now := time.Date(2026, 10, 16, 12, 0, 0, 0, time.UTC)
	eta := int64(125)
	msg := "Hinweis"
	until := now.Add(10 * time.Minute)

	src := agent.Status{
		AgentVersion: "v1.2.3", Platform: "windows", Paired: true, Revoked: false, ServerURL: "https://cloud.example.org",
		DeviceName: "Arbeits-PC", UserEmail: "max@example.org", Online: true, State: "backing_up", Message: &msg, Error: "e",
		Backup: agent.BackupStatus{
			Running: true, Manual: true, Progress: &api.Progress{Percent: 42.5, FilesDone: 10, TotalFiles: 20, BytesDone: 100, TotalBytes: 200, CurrentFile: "a.txt", EtaSeconds: &eta},
			LastSuccessAt: &now, LastRunStatus: "warning", NextDueAt: &now, NextDueReason: "wartet", Paused: true, PasswordMissing: true,
		},
		Sync:     []filesync.PairStatus{{ID: "p1", LocalPath: `C:\x`, State: "error", LastError: "fehlt"}},
		Restores: []restore.JobView{{ID: "r1", State: "running", Progress: &restore.JobProgress{Percent: 7}}},
		Restic:   agent.ResticStatus{Path: "restic.exe", Version: "0.18.1", Error: "alt"},
		ProxyJobs: proxyjobs.Status{State: "working", Reason: "r", LastError: "kaputt",
			Job: &proxyjobs.JobStatus{Name: "VID_1.insv", Phase: proxyjobs.PhaseEncode, Percent: 12.5}},
	}
	// wie localapi.statusView: Status + Entsperrung
	raw, err := json.Marshal(struct {
		agent.Status
		BackupUnlocked      bool       `json:"backupUnlocked"`
		BackupUnlockedUntil *time.Time `json:"backupUnlockedUntil"`
	}{src, true, &until})
	if err != nil {
		t.Fatal(err)
	}
	var got Status
	if err := json.Unmarshal(raw, &got); err != nil {
		t.Fatal(err)
	}

	b := got.Backup
	switch {
	case got.AgentVersion != "v1.2.3", got.Platform != "windows", !got.Paired, got.ServerURL != "https://cloud.example.org",
		got.DeviceName != "Arbeits-PC", got.UserEmail != "max@example.org", !got.Online, got.State != "backing_up",
		got.Message != "Hinweis", got.Error != "e":
		t.Fatalf("Kopf: %+v", got)
	case !b.Running, !b.Manual, b.Progress == nil, b.Progress.Percent != 42.5, b.Progress.ETASeconds != 125, b.Progress.CurrentFile != "a.txt",
		b.Progress.FilesDone != 10, b.Progress.TotalFiles != 20, b.Progress.BytesDone != 100, b.Progress.TotalBytes != 200:
		t.Fatalf("Backup/Fortschritt: %+v", b)
	case b.LastSuccessAt == nil, b.LastRunStatus != "warning", b.NextDueAt == nil, b.NextDueReason != "wartet", !b.Paused, !b.PasswordMissing:
		t.Fatalf("Backup: %+v", b)
	case len(got.Sync) != 1, got.Sync[0].ID != "p1", got.Sync[0].State != "error", got.Sync[0].LastError != "fehlt", got.Sync[0].LocalPath != `C:\x`:
		t.Fatalf("Sync: %+v", got.Sync)
	case len(got.Restores) != 1, got.Restores[0].State != "running", got.Restores[0].Progress == nil, got.Restores[0].Progress.Percent != 7, !got.RestoreRunning():
		t.Fatalf("Restores: %+v", got.Restores)
	case got.Restic.Version != "0.18.1", got.Restic.Error != "alt", got.Restic.Path != "restic.exe":
		t.Fatalf("restic: %+v", got.Restic)
	case !got.BackupUnlocked, got.BackupUnlockedUntil == nil:
		t.Fatalf("Entsperrung: %+v", got)
	case got.ProxyJobs.State != "working", got.ProxyJobs.Reason != "r", got.ProxyJobs.LastError != "kaputt", got.ProxyJobs.Job == nil,
		got.ProxyJobs.Job.Name != "VID_1.insv", got.ProxyJobs.Job.Phase != "encode", got.ProxyJobs.Job.Percent != 12.5:
		t.Fatalf("360°-Videos: %+v", got.ProxyJobs)
	}

	// ruhiger Zustand: null-Werte (Message, Progress, Zeiten) dürfen nichts kaputt machen
	raw, _ = json.Marshal(agent.Status{Paired: true, State: "idle", Sync: []filesync.PairStatus{}, Restores: []restore.JobView{}})
	var idle Status
	if err := json.Unmarshal(raw, &idle); err != nil {
		t.Fatalf("idle: %v (%s)", err, raw)
	}
	if idle.Message != "" || idle.Backup.Progress != nil || idle.Backup.LastSuccessAt != nil || idle.RestoreRunning() {
		t.Fatalf("idle: %+v", idle)
	}
}
