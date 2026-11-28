package restore

import (
	"context"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/config"
)

// Job-Zustände.
const (
	JobRunning   = "running"
	JobSuccess   = "success"
	JobWarning   = "warning"
	JobError     = "error"
	JobCancelled = "cancelled"
)

// JobView ist der nach außen sichtbare Stand eines Jobs (lokale Schnittstelle).
type JobView struct {
	ID         string       `json:"id"`
	State      string       `json:"state"`
	Request    Request      `json:"request"`
	SnapshotID string       `json:"snapshotId,omitempty"`
	Progress   *JobProgress `json:"progress"`
	StartedAt  time.Time    `json:"startedAt"`
	FinishedAt *time.Time   `json:"finishedAt"`
	Error      string       `json:"error,omitempty"`
	Errors     []string     `json:"errors,omitempty"`
}

// JobProgress ist der Fortschritt einer Wiederherstellung (percent 0…100).
type JobProgress struct {
	Percent        float64 `json:"percent"`
	SecondsElapsed int64   `json:"secondsElapsed"`
	TotalFiles     int64   `json:"totalFiles"`
	FilesRestored  int64   `json:"filesRestored"`
	FilesSkipped   int64   `json:"filesSkipped"`
	TotalBytes     int64   `json:"totalBytes"`
	BytesRestored  int64   `json:"bytesRestored"`
	BytesSkipped   int64   `json:"bytesSkipped"`
}

func toJobProgress(p Progress) *JobProgress {
	return &JobProgress{Percent: p.PercentDone * 100, SecondsElapsed: p.SecondsElapsed, TotalFiles: p.TotalFiles,
		FilesRestored: p.FilesRestored, FilesSkipped: p.FilesSkipped, TotalBytes: p.TotalBytes,
		BytesRestored: p.BytesRestored, BytesSkipped: p.BytesSkipped}
}

type job struct {
	view   JobView
	cancel context.CancelFunc
	svc    *Service
}

// Manager verwaltet laufende und beendete Wiederherstellungen (höchstens 20 beendete).
type Manager struct {
	OnChange func() // optional: Zustand geändert (für Heartbeat-Status)

	mu   sync.Mutex
	jobs map[string]*job
}

// NewManager erzeugt einen Manager.
func NewManager() *Manager { return &Manager{jobs: map[string]*job{}} }

// Start beginnt eine Wiederherstellung im Hintergrund.
func (m *Manager) Start(parent context.Context, svc *Service, req Request) JobView {
	ctx, cancel := context.WithCancel(parent)
	j := &job{view: JobView{ID: config.NewUUID(), State: JobRunning, Request: req, StartedAt: time.Now().UTC()}, cancel: cancel, svc: svc}
	m.mu.Lock()
	m.jobs[j.view.ID] = j
	m.trimLocked()
	v := j.view
	m.mu.Unlock()
	m.changed()
	go m.run(ctx, j)
	return v
}

func (m *Manager) run(ctx context.Context, j *job) {
	defer j.cancel()
	res, err := j.svc.Run(ctx, j.view.Request, func(p Progress) {
		m.mu.Lock()
		j.view.Progress = toJobProgress(p)
		m.mu.Unlock()
	})
	m.mu.Lock()
	now := time.Now().UTC()
	j.view.FinishedAt = &now
	if res != nil {
		j.view.SnapshotID = res.Snapshot.ID
		if res.Last != nil {
			j.view.Progress = toJobProgress(*res.Last)
		}
		for _, e := range res.Errors {
			j.view.Errors = append(j.view.Errors, strings.TrimSpace(e.Item+": "+e.Message))
		}
	}
	switch {
	case err != nil && ctx.Err() != nil:
		j.view.State, j.view.Error = JobCancelled, "abgebrochen"
	case err != nil:
		j.view.State, j.view.Error = JobError, err.Error()
	case len(j.view.Errors) > 0:
		j.view.State = JobWarning
	default:
		j.view.State = JobSuccess
	}
	m.mu.Unlock()
	m.changed()
}

func (m *Manager) changed() {
	if m.OnChange != nil {
		m.OnChange()
	}
}

func (m *Manager) trimLocked() {
	var done []*job
	for _, j := range m.jobs {
		if j.view.State != JobRunning {
			done = append(done, j)
		}
	}
	if len(done) <= 20 {
		return
	}
	sort.Slice(done, func(a, b int) bool { return done[a].view.StartedAt.Before(done[b].view.StartedAt) })
	for _, j := range done[:len(done)-20] {
		delete(m.jobs, j.view.ID)
	}
}

// Get liefert einen Job.
func (m *Manager) Get(id string) (JobView, bool) {
	m.mu.Lock()
	defer m.mu.Unlock()
	j, ok := m.jobs[id]
	if !ok {
		return JobView{}, false
	}
	return copyView(j.view), true
}

// List liefert alle Jobs (neueste zuerst).
func (m *Manager) List() []JobView {
	m.mu.Lock()
	defer m.mu.Unlock()
	out := make([]JobView, 0, len(m.jobs))
	for _, j := range m.jobs {
		out = append(out, copyView(j.view))
	}
	sort.Slice(out, func(a, b int) bool { return out[a].StartedAt.After(out[b].StartedAt) })
	return out
}

// Running meldet, ob gerade eine Wiederherstellung läuft, und liefert ggf. deren Fortschritt.
func (m *Manager) Running() (bool, *JobProgress) {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, j := range m.jobs {
		if j.view.State == JobRunning {
			if j.view.Progress != nil {
				p := *j.view.Progress
				return true, &p
			}
			return true, nil
		}
	}
	return false, nil
}

// Cancel bricht einen Job ab (false, wenn unbekannt).
func (m *Manager) Cancel(id string) bool {
	m.mu.Lock()
	j, ok := m.jobs[id]
	m.mu.Unlock()
	if !ok {
		return false
	}
	j.cancel()
	return true
}

// CancelAll bricht alle laufenden Jobs ab.
func (m *Manager) CancelAll() {
	m.mu.Lock()
	defer m.mu.Unlock()
	for _, j := range m.jobs {
		if j.view.State == JobRunning {
			j.cancel()
		}
	}
}

func copyView(v JobView) JobView {
	if v.Progress != nil {
		p := *v.Progress
		v.Progress = &p
	}
	v.Errors = append([]string(nil), v.Errors...)
	return v
}
