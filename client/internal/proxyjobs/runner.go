package proxyjobs

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"regexp"
	"runtime"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/ratelimit"
)

// Zustände (Status.State).
const (
	StateOff       = "off"       // ausgeschaltet (lokal, im Web, Geräteart, nicht gekoppelt)
	StateWaiting   = "waiting"   // an, wartet (Zeitfenster, Netzteil, Last, Backup, nach Fehler)
	StateIdle      = "idle"      // an, nichts zu tun
	StatePreparing = "preparing" // ffmpeg wird geladen
	StateWorking   = "working"   // Auftrag läuft
	StateError     = "error"     // an, aber nicht arbeitsfähig (ffmpeg fehlt …)
)

// Phasen eines Auftrags (JobStatus.Phase).
const (
	PhaseDownload = "download"
	PhaseEncode   = "encode"
	PhaseUpload   = "upload"
)

// Status ist der Zustand für die lokale Schnittstelle (Desktop-App).
type Status struct {
	Settings    Effective   `json:"settings"`
	State       string      `json:"state"`
	Reason      string      `json:"reason,omitempty"`
	Job         *JobStatus  `json:"job"`
	LastError   string      `json:"lastError,omitempty"`
	LastErrorAt *time.Time  `json:"lastErrorAt,omitempty"`
	LastDone    *DoneStatus `json:"lastDone,omitempty"`
	// DoneCount: seit dem Start des Dienstes erzeugte Abspielversionen.
	DoneCount int        `json:"doneCount"`
	FFmpeg    ToolStatus `json:"ffmpeg"`
}

// JobStatus beschreibt den laufenden Auftrag.
type JobStatus struct {
	JobID     string    `json:"jobId"`
	Name      string    `json:"name"`
	Size      int64     `json:"size"`
	Phase     string    `json:"phase"`
	Percent   float64   `json:"percent"`
	Note      string    `json:"note,omitempty"`
	Encoder   string    `json:"encoder,omitempty"`
	StartedAt time.Time `json:"startedAt"`
}

// DoneStatus ist die zuletzt erzeugte Abspielversion.
type DoneStatus struct {
	Name string    `json:"name"`
	At   time.Time `json:"at"`
}

// ToolStatus beschreibt ffmpeg.
type ToolStatus struct {
	Path    string `json:"path,omitempty"`
	Version string `json:"version,omitempty"`
	Source  string `json:"source,omitempty"`
	Encoder string `json:"encoder,omitempty"`
	Error   string `json:"error,omitempty"`
}

// Runner holt und bearbeitet Aufträge. Felder vor Run setzen.
type Runner struct {
	// API liefert den Client (nil = nicht gekoppelt).
	API func() *api.Client
	// Settings liefert die wirksamen und die lokalen Einstellungen.
	Settings func() (Effective, config.ProxyJobs)
	// Dir: Arbeitsverzeichnis (Cache des Agents); Fetcher lädt ffmpeg (nil = nicht vorgesehen, z. B. macOS/Linux).
	Dir     string
	Fetcher *Fetcher
	Log     *slog.Logger
	OnAC    func() bool
	// Guard: Lastschutz (nil = keiner); Blocked: Grund, gerade nicht zu beginnen (Backup läuft …), "" = frei.
	Guard   func() *loadguard.Guard
	Blocked func() string
	Up      *ratelimit.Limiter
	Down    *ratelimit.Limiter

	// Ersetzbar für Tests (nil = ffmpeg/ffprobe dieses Rechners).
	FindTools     func(ctx context.Context, local config.ProxyJobs) (Tools, error)
	Probe         func(ctx context.Context, t Tools, file string) (Probe, error)
	Encode        func(ctx context.Context, t Tools, args []string, onTime func(us int64)) error
	ChooseEncoder func(ctx context.Context, t Tools, allowHW bool) (Encoder, error)

	// Zeiten (Tests verkürzen sie): Idle ohne Auftrag (15 min), Recheck beim Warten (1 min), LeaseBeat (10 min,
	// Lease 6 h), Monitor: Prüfen während eines Auftrags (30 s), RetryBase: erste Wartezeit nach Fehlern (5 min).
	Idle, Recheck, LeaseBeat, Monitor, RetryBase time.Duration
	Now                                          func() time.Time

	once     sync.Once
	wake     chan struct{}
	recheck  chan struct{}
	mu       sync.Mutex
	st       Status
	backoff  time.Time
	boReason string
	failures int
	versions map[string]string
	encoders map[string]Encoder
	hwBad    map[string]bool
}

func (r *Runner) init() {
	r.once.Do(func() {
		r.wake = make(chan struct{}, 1)
		r.recheck = make(chan struct{}, 1)
		r.versions, r.encoders, r.hwBad = map[string]string{}, map[string]Encoder{}, map[string]bool{}
		if r.Log == nil {
			r.Log = slog.New(slog.NewTextHandler(io.Discard, nil))
		}
		r.st.State = StateOff
	})
}

func (r *Runner) now() time.Time {
	if r.Now != nil {
		return r.Now()
	}
	return time.Now()
}

func orDur(d, def time.Duration) time.Duration {
	if d > 0 {
		return d
	}
	return def
}

// Wake prüft sofort neu (Einstellungen geändert); ein laufender Auftrag prüft seine Bedingungen ebenfalls sofort.
func (r *Runner) Wake() {
	r.init()
	for _, ch := range []chan struct{}{r.wake, r.recheck} {
		select {
		case ch <- struct{}{}:
		default:
		}
	}
}

// Status liefert eine Kopie des Zustands.
func (r *Runner) Status() Status {
	r.init()
	r.mu.Lock()
	defer r.mu.Unlock()
	st := r.st
	if st.Job != nil {
		j := *st.Job
		st.Job = &j
	}
	if st.LastDone != nil {
		d := *st.LastDone
		st.LastDone = &d
	}
	return st
}

func (r *Runner) update(fn func(st *Status)) {
	r.mu.Lock()
	fn(&r.st)
	r.mu.Unlock()
}

func (r *Runner) setState(state, reason string) {
	r.update(func(st *Status) { st.State, st.Reason = state, reason })
}

func (r *Runner) noteError(msg string) {
	now := r.now().UTC()
	r.update(func(st *Status) { st.LastError, st.LastErrorAt = msg, &now })
}

func (r *Runner) setPhase(phase string, pct float64, note string) {
	r.update(func(st *Status) {
		if st.Job != nil {
			st.Job.Phase, st.Job.Percent, st.Job.Note = phase, max(0, min(100, pct)), note
		}
	})
}

func (r *Runner) setBackoff(d time.Duration, reason string) {
	r.mu.Lock()
	r.backoff, r.boReason = r.now().Add(d), reason
	r.mu.Unlock()
}

func (r *Runner) guard() *loadguard.Guard {
	if r.Guard == nil {
		return nil
	}
	return r.Guard()
}

// Run läuft, bis ctx endet. Beim Start werden Reste eines Absturzes aufgeräumt.
func (r *Runner) Run(ctx context.Context) {
	r.init()
	if err := os.MkdirAll(r.Dir, 0o700); err != nil {
		r.Log.Warn("360°-Abspielversionen: Arbeitsverzeichnis nicht anlegbar", "err", err)
	}
	if err := Cleanup(r.Dir, "", r.now()); err != nil {
		r.Log.Warn("360°-Abspielversionen: Aufräumen unvollständig", "err", err)
	}
	for {
		d := r.Step(ctx)
		if ctx.Err() != nil {
			return
		}
		t := time.NewTimer(max(d, 10*time.Millisecond))
		select {
		case <-ctx.Done():
			t.Stop()
			return
		case <-r.wake:
		case <-t.C:
		}
		t.Stop()
	}
}

// Step prüft einmal und bearbeitet ggf. einen Auftrag; liefert die Wartezeit bis zur nächsten Prüfung.
func (r *Runner) Step(ctx context.Context) time.Duration {
	r.init()
	recheck := orDur(r.Recheck, time.Minute)
	eff, local := r.Settings()
	r.update(func(st *Status) { st.Settings = eff })
	now := r.now()
	g := Check(now, eff, r.OnAC)
	if !g.OK {
		state := StateWaiting
		if g.Off {
			state = StateOff
		}
		r.setState(state, g.Reason)
		if !g.NextAt.IsZero() && g.NextAt.Sub(now) < recheck {
			return g.NextAt.Sub(now) + time.Second
		}
		return recheck
	}
	c := r.API()
	if c == nil {
		r.setState(StateOff, "Gerät ist nicht gekoppelt")
		return recheck
	}
	r.mu.Lock()
	until, why := r.backoff, r.boReason
	r.mu.Unlock()
	if now.Before(until) {
		r.setState(StateWaiting, why)
		return min(recheck, until.Sub(now)+time.Second)
	}
	if r.Blocked != nil {
		if why := r.Blocked(); why != "" {
			r.setState(StateWaiting, why)
			return recheck
		}
	}
	if busy, why := r.guard().Busy(); busy {
		r.setState(StateWaiting, "System ausgelastet – "+why)
		return recheck
	}
	tools, err := r.tools(ctx, local)
	if err != nil {
		if ctx.Err() != nil {
			return 0
		}
		r.update(func(st *Status) { st.FFmpeg.Error = err.Error() })
		r.setState(StateError, err.Error())
		r.Log.Warn("360°-Abspielversionen: ffmpeg nicht verfügbar", "err", err)
		r.setBackoff(orDur(r.Idle, 15*time.Minute), err.Error())
		return recheck
	}
	jobs, err := c.ProxyJobs(ctx)
	if err != nil {
		if ctx.Err() != nil {
			return 0
		}
		if e, ok := api.AsError(err); ok && (e.Status == http.StatusNotFound || e.Status == http.StatusForbidden || e.Status == http.StatusMethodNotAllowed) {
			r.setBackoff(time.Hour, "Der Polder-Server bietet diese Funktion (noch) nicht an")
		} else {
			r.setBackoff(r.retryWait(), "Polder-Server nicht erreichbar – neuer Versuch später")
		}
		r.Log.Debug("360°-Abspielversionen: Aufträge nicht abrufbar", "err", err)
		r.setState(StateWaiting, "Aufträge nicht abrufbar: "+err.Error())
		return recheck
	}
	if len(jobs) == 0 {
		r.mu.Lock()
		r.failures = 0
		r.mu.Unlock()
		r.setState(StateIdle, "Keine 360°-Videos zu bearbeiten")
		return orDur(r.Idle, 15*time.Minute)
	}
	return r.runJob(ctx, c, jobs[0], tools, local)
}

// retryWait: wachsende Wartezeit nach vorübergehenden Fehlern (5, 10, 20 … höchstens 60 min).
func (r *Runner) retryWait() time.Duration {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.failures++
	d := orDur(r.RetryBase, 5*time.Minute) << min(r.failures-1, 4)
	return min(d, time.Hour)
}

// tools sucht ffmpeg (bzw. lädt es unter Windows) und liest die Version.
func (r *Runner) tools(ctx context.Context, local config.ProxyJobs) (Tools, error) {
	var t Tools
	var err error
	switch {
	case r.FindTools != nil:
		t, err = r.FindTools(ctx, local)
	default:
		t, err = FindInstalled(local.FFmpegPath)
		if err != nil && local.FFmpegPath == "" && r.Fetcher != nil {
			if t, err = r.Fetcher.Installed(); err != nil {
				r.setState(StatePreparing, "ffmpeg wird geladen (einmalig, rund 110 MB) …")
				r.Log.Info("360°-Abspielversionen: ffmpeg wird geladen", "version", r.Fetcher.Build.Version, "url", r.Fetcher.Build.URL)
				if t, err = r.Fetcher.Ensure(ctx); err != nil {
					err = fmt.Errorf("ffmpeg konnte nicht geladen werden: %w", err)
				} else {
					r.Log.Info("360°-Abspielversionen: ffmpeg geladen und geprüft", "pfad", t.FFmpeg)
				}
			}
		}
	}
	if err != nil {
		return Tools{}, err
	}
	r.mu.Lock()
	v, ok := r.versions[t.FFmpeg]
	r.mu.Unlock()
	if !ok && r.FindTools == nil {
		v, _ = ReadVersion(ctx, t.FFmpeg)
		r.mu.Lock()
		r.versions[t.FFmpeg] = v
		r.mu.Unlock()
	}
	if t.Version == "" {
		t.Version = v
	}
	r.update(func(st *Status) {
		st.FFmpeg.Path, st.FFmpeg.Version, st.FFmpeg.Source, st.FFmpeg.Error = t.FFmpeg, t.Version, t.Source, ""
	})
	return t, nil
}

// encoder wählt einmal je ffmpeg den Encoder (Hardware nur nach erfolgreichem Probelauf).
func (r *Runner) encoder(ctx context.Context, t Tools, local config.ProxyJobs) Encoder {
	allow := local.HardwareEncoderAllowed()
	key := fmt.Sprintf("%s|%v", t.FFmpeg, allow)
	r.mu.Lock()
	enc, ok := r.encoders[key]
	r.mu.Unlock()
	if ok {
		return enc
	}
	var err error
	if r.ChooseEncoder != nil {
		enc, err = r.ChooseEncoder(ctx, t, allow)
	} else {
		var cands []Encoder
		if allow {
			cands = HardwareEncoders(runtime.GOOS)
		}
		enc, err = ChooseEncoder(ctx, t.FFmpeg, cands)
	}
	if err != nil {
		r.Log.Warn("360°-Abspielversionen: Encoder-Auswahl fehlgeschlagen – libx264", "err", err)
		enc = Software
	}
	if ctx.Err() == nil {
		r.mu.Lock()
		r.encoders[key] = enc
		r.mu.Unlock()
	}
	r.Log.Info("360°-Abspielversionen: Encoder", "name", enc.Name)
	return enc
}

// dropHardware merkt sich, dass der Hardware-Encoder bei einem echten Auftrag gescheitert ist (danach libx264).
func (r *Runner) dropHardware(t Tools) {
	r.mu.Lock()
	defer r.mu.Unlock()
	for k := range r.encoders {
		if len(k) > len(t.FFmpeg) && k[:len(t.FFmpeg)] == t.FFmpeg {
			r.encoders[k] = Software
		}
	}
}

// Fehlerarten eines Auftrags.
type stopError struct{ reason string }

func (e *stopError) Error() string { return e.reason }

var errLeaseLost = errors.New("Auftrag ist diesem Gerät nicht mehr zugeteilt")

// permanentError: Wiederholen hilft nicht – als Fehlschlag melden.
type permanentError struct{ err error }

func (e *permanentError) Error() string { return e.err.Error() }
func (e *permanentError) Unwrap() error { return e.err }

func permanent(err error) error {
	if err == nil {
		return nil
	}
	return &permanentError{err: err}
}

// runJob bearbeitet einen Auftrag samt Lease-Heartbeat und Überwachung der Bedingungen.
func (r *Runner) runJob(ctx context.Context, c *api.Client, job api.ProxyJob, tools Tools, local config.ProxyJobs) time.Duration {
	recheck := orDur(r.Recheck, time.Minute)
	if !ValidJobID(job.JobID) {
		r.Log.Warn("360°-Abspielversionen: ungültige Auftragskennung", "jobId", job.JobID)
		r.setBackoff(orDur(r.Idle, 15*time.Minute), "Ungültiger Auftrag vom Server")
		return recheck
	}
	w := Work{Dir: r.Dir, JobID: job.JobID}
	if err := Cleanup(r.Dir, job.JobID, r.now()); err != nil {
		r.Log.Warn("360°-Abspielversionen: Aufräumen unvollständig", "err", err)
	}
	r.Log.Info("360°-Abspielversionen: Auftrag übernommen", "jobId", job.JobID, "name", job.Name, "groesse", job.Size,
		"projection", job.Projection, "layout", job.Layout())
	r.update(func(st *Status) {
		st.State, st.Reason = StateWorking, ""
		st.Job = &JobStatus{JobID: job.JobID, Name: job.Name, Size: job.Size, Phase: PhaseDownload, StartedAt: r.now().UTC()}
	})
	defer r.update(func(st *Status) {
		st.Job = nil
		if st.State == StateWorking {
			st.State = StateWaiting // bis zur nächsten Prüfung
		}
	})
	if err := os.MkdirAll(r.Dir, 0o700); err != nil {
		r.noteError("Arbeitsverzeichnis: " + err.Error())
		r.setBackoff(orDur(r.Idle, 15*time.Minute), "Arbeitsverzeichnis nicht anlegbar")
		return recheck
	}

	jctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	var wg sync.WaitGroup
	wg.Add(2)
	go func() { defer wg.Done(); r.leaseLoop(jctx, c, job.JobID, cancel) }()
	go func() { defer wg.Done(); r.monitor(jctx, cancel) }()
	err := r.process(jctx, c, job, w, tools, local)
	var cause error
	if jctx.Err() != nil {
		cause = context.Cause(jctx)
	}
	cancel(nil)
	wg.Wait()
	return r.finish(ctx, c, job, w, err, cause)
}

// finish wertet das Ergebnis aus: freigeben, als Fehlschlag melden oder fertig.
func (r *Runner) finish(ctx context.Context, c *api.Client, job api.ProxyJob, w Work, err, cause error) time.Duration {
	recheck := orDur(r.Recheck, time.Minute)
	bg := func() (context.Context, context.CancelFunc) {
		return context.WithTimeout(context.WithoutCancel(ctx), 15*time.Second)
	}
	release := func(why string) {
		rctx, cancel := bg()
		defer cancel()
		if rerr := c.ProxyJobRelease(rctx, job.JobID); rerr != nil && !api.IsNotFound(rerr) {
			r.Log.Warn("360°-Abspielversionen: Freigeben fehlgeschlagen (Lease läuft ab)", "jobId", job.JobID, "err", rerr)
		}
		r.Log.Info("360°-Abspielversionen: Auftrag freigegeben", "jobId", job.JobID, "grund", why)
	}
	var stop *stopError
	var space *SpaceError
	var perm *permanentError
	switch {
	case err == nil:
		_ = w.Remove()
		at := r.now().UTC()
		r.mu.Lock()
		r.failures = 0
		r.mu.Unlock()
		r.update(func(st *Status) { st.DoneCount++; st.LastDone = &DoneStatus{Name: job.Name, At: at} })
		r.Log.Info("360°-Abspielversionen: Abspielversion hochgeladen", "jobId", job.JobID, "name", job.Name)
		return 0
	case ctx.Err() != nil:
		// Dienst wird beendet: freigeben, angefangenen Download behalten
		w.RemoveOutput()
		release("Dienst wird beendet")
		return 0
	case errors.As(cause, &stop):
		w.RemoveOutput()
		release(stop.reason)
		return 0
	case errors.Is(cause, errLeaseLost):
		_ = w.Remove()
		r.Log.Warn("360°-Abspielversionen: Auftrag abgebrochen", "jobId", job.JobID, "grund", errLeaseLost)
		return recheck
	case errors.As(err, &space) || errors.As(cause, &space) || loadguard.IsDiskLow(cause) || loadguard.IsDiskLow(err):
		_ = w.Remove()
		msg := err.Error()
		if cause != nil && loadguard.IsDiskLow(cause) {
			msg = cause.Error()
		}
		release(msg)
		r.noteError(msg)
		r.setBackoff(time.Hour, "Zu wenig Speicherplatz – neuer Versuch in einer Stunde")
		return recheck
	case api.IsStatus(err, http.StatusInsufficientStorage):
		_ = w.Remove()
		release("Speicher im Konto voll")
		r.noteError("Speicher in Polder voll: " + err.Error())
		r.setBackoff(6*time.Hour, "Speicher in Polder voll – neuer Versuch später")
		return recheck
	case errors.As(err, &perm) || isClientError(err):
		_ = w.Remove()
		msg := cutMsg(err.Error(), 1000)
		fctx, cancel := bg()
		if ferr := c.ProxyJobFail(fctx, job.JobID, msg); ferr != nil && !api.IsNotFound(ferr) {
			r.Log.Warn("360°-Abspielversionen: Fehlschlag nicht gemeldet", "jobId", job.JobID, "err", ferr)
		}
		cancel()
		r.noteError(job.Name + ": " + msg)
		r.Log.Error("360°-Abspielversionen: Auftrag fehlgeschlagen", "jobId", job.JobID, "name", job.Name, "fehler", msg)
		return recheck
	default:
		// vorübergehend (Netz, Server, lokale Datei): freigeben, Download behalten, später erneut
		w.RemoveOutput()
		release(err.Error())
		r.noteError(job.Name + ": " + cutMsg(err.Error(), 1000))
		r.setBackoff(r.retryWait(), "Vorübergehender Fehler – neuer Versuch später")
		return recheck
	}
}

// isClientError: Antwort 4xx des Servers außer Zeitüberschreitung, Rate-Limit und vollem Speicher.
func isClientError(err error) bool {
	e, ok := api.AsError(err)
	return ok && e.Status >= 400 && e.Status < 500 && e.Status != http.StatusRequestTimeout && e.Status != http.StatusTooManyRequests
}

func cutMsg(s string, n int) string {
	r := []rune(s)
	if len(r) <= n {
		return s
	}
	return string(r[:n-1]) + "…"
}

// leaseLoop verlängert die Lease; kennt der Server den Auftrag nicht mehr (404/409/410), wird abgebrochen.
func (r *Runner) leaseLoop(ctx context.Context, c *api.Client, jobID string, cancel context.CancelCauseFunc) {
	t := time.NewTicker(orDur(r.LeaseBeat, 10*time.Minute))
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			err := c.ProxyJobHeartbeat(ctx, jobID)
			if ctx.Err() != nil {
				return
			}
			if api.IsNotFound(err) || api.IsStatus(err, http.StatusConflict) || api.IsStatus(err, http.StatusGone) {
				cancel(errLeaseLost)
				return
			}
			if err != nil {
				r.Log.Debug("360°-Abspielversionen: Lease nicht verlängert", "err", err)
			}
		}
	}
}

// monitor bricht ab, sobald die Bedingungen nicht mehr erfüllt sind (Schalter, Zeitfenster, Netzteil) oder der
// Platz knapp wird.
func (r *Runner) monitor(ctx context.Context, cancel context.CancelCauseFunc) {
	t := time.NewTicker(orDur(r.Monitor, 30*time.Second))
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		case <-r.recheck:
		}
		eff, _ := r.Settings()
		r.update(func(st *Status) { st.Settings = eff })
		if g := Check(r.now(), eff, r.OnAC); !g.OK {
			cancel(&stopError{reason: g.Reason})
			return
		}
		if err := r.guard().CheckDisk(0.5); err != nil {
			cancel(err)
			return
		}
	}
}

// process: Platz prüfen, Original laden, umrechnen, prüfen, hochladen.
func (r *Runner) process(ctx context.Context, c *api.Client, job api.ProxyJob, w Work, tools Tools, local config.ProxyJobs) error {
	if job.Size <= 0 {
		return permanent(errors.New("Auftrag ohne Dateigröße"))
	}
	var have int64
	if m, ok := w.loadMeta(); ok && m.Path == job.OriginalPath() && m.Size == job.Size {
		if fi, err := os.Stat(w.Orig()); err == nil {
			have = fi.Size()
		}
	}
	var dur int64
	if job.DurationMs != nil {
		dur = *job.DurationMs
	}
	lim := loadguard.Limits{MinFreeDiskMB: -1} // ohne Lastschutz: nur Original und Abspielversion
	var diskFn func(string) (loadguard.Disk, error)
	if g := r.guard(); g != nil {
		lim, diskFn = g.Limits, g.DiskFn
	}
	if err := CheckSpace(r.Dir, NeedBytes(job.Size, have, dur), lim, diskFn); err != nil {
		return err
	}
	if err := r.download(ctx, c, job, w); err != nil {
		return err
	}
	// Lastschutz wie bei Backups: vor dem Umrechnen auf ruhigeres System warten (höchstens 30 min, danach mit
	// niedrigster Priorität trotzdem)
	if g := r.guard(); g != nil {
		g.Reset()
		if err := g.Calm(ctx, func(reason string) { r.setPhase(PhaseEncode, 0, "wartet: "+reason) }); err != nil {
			return context.Cause(ctx)
		}
	}
	src, err := r.probe(ctx, tools, w.Orig())
	if err != nil {
		return ctxOr(ctx, permanent(err))
	}
	if d := src.DurationMs(); d > 0 {
		dur = d
	}
	enc := r.encoder(ctx, tools, local)
	plan, err := BuildPlan(job, src, enc, w.Orig(), w.Out())
	if err != nil {
		return permanent(err)
	}
	r.update(func(st *Status) {
		st.FFmpeg.Encoder = enc.Name
		if st.Job != nil {
			st.Job.Encoder = enc.Name
		}
	})
	r.setPhase(PhaseEncode, 0, "")
	err = r.encode(ctx, tools, plan.Args, dur)
	if err != nil && ctx.Err() == nil && enc.Name != Software.Name {
		r.Log.Warn("360°-Abspielversionen: Hardware-Encoder gescheitert – nochmals mit libx264", "encoder", enc.Name, "err", err)
		r.dropHardware(tools)
		if plan, err = BuildPlan(job, src, Software, w.Orig(), w.Out()); err != nil {
			return permanent(err)
		}
		r.update(func(st *Status) {
			st.FFmpeg.Encoder = Software.Name
			if st.Job != nil {
				st.Job.Encoder = Software.Name
			}
		})
		r.setPhase(PhaseEncode, 0, "")
		err = r.encode(ctx, tools, plan.Args, dur)
	}
	if err != nil {
		return ctxOr(ctx, permanent(err))
	}
	out, err := r.probe(ctx, tools, w.Out())
	if err != nil {
		return ctxOr(ctx, permanent(fmt.Errorf("Abspielversion nicht lesbar: %w", err)))
	}
	ov := out.Video()
	if len(ov) != 1 || ov[0].CodecName != "h264" {
		return permanent(errors.New("Abspielversion ohne H.264-Videospur"))
	}
	sum, size, err := hashFile(w.Out())
	if err != nil {
		return err
	}
	odur := out.DurationMs()
	if odur <= 0 {
		odur = dur
	}
	req := api.ProxyUploadRequest{SHA256: sum, Size: size, Width: ov[0].Width, Height: ov[0].Height, VideoCodec: "h264",
		DurationMs: odur, Projection: plan.Projection, ProjectionParams: plan.ProjectionParams}
	r.setPhase(PhaseUpload, 0, "")
	return r.upload(ctx, c, job.JobID, req, w.Out())
}

// ctxOr liefert die Ursache eines Abbruchs statt des Folgefehlers.
func ctxOr(ctx context.Context, err error) error {
	if ctx.Err() != nil {
		return context.Cause(ctx)
	}
	return err
}

func (r *Runner) probe(ctx context.Context, t Tools, file string) (Probe, error) {
	if r.Probe != nil {
		return r.Probe(ctx, t, file)
	}
	return RunProbe(ctx, t.FFprobe, file)
}

func (r *Runner) encode(ctx context.Context, t Tools, args []string, durMs int64) error {
	onTime := func(us int64) {
		if durMs > 0 {
			r.setPhase(PhaseEncode, float64(us)/10/float64(durMs), "")
		}
	}
	if r.Encode != nil {
		return r.Encode(ctx, t, args, onTime)
	}
	return RunFFmpeg(ctx, t.FFmpeg, args, onTime)
}

// sleep wartet d oder bis ctx endet.
func sleep(ctx context.Context, d time.Duration) error {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return context.Cause(ctx)
	case <-t.C:
		return nil
	}
}

// retryAfter: Wartezeit vor dem nächsten Versuch – Retry-After des Servers (503 storage_unavailable, 429), sonst
// 1, 2, 4 … Sekunden; höchstens limit.
func retryAfter(err error, attempt int, limit time.Duration) time.Duration {
	if e, ok := api.AsError(err); ok && e.RetryAfter > 0 {
		return min(e.RetryAfter, limit)
	}
	return min(time.Duration(1<<min(attempt, 6))*time.Second, limit)
}

var hexRe = regexp.MustCompile(`^[0-9a-f]{64}$`)

// download lädt das Original fortsetzbar (Range ab dem vorhandenen Stand, If-Range = ETag) und prüft es gegen
// die Größe des Auftrags und – liefert der Server die SHA-256 als ETag – die Prüfsumme.
func (r *Runner) download(ctx context.Context, c *api.Client, job api.ProxyJob, w Work) error {
	path := job.OriginalPath()
	for fresh := false; ; fresh = true {
		m, ok := w.loadMeta()
		if !ok || m.Path != path || m.Size != job.Size || fresh {
			_ = os.Remove(w.Orig())
			m = origMeta{JobID: job.JobID, Path: path, Size: job.Size}
		}
		if err := w.saveMeta(m); err != nil {
			return err
		}
		resumed, err := r.fetchOriginal(ctx, c, job, w, &m)
		if err != nil {
			return err
		}
		r.setPhase(PhaseDownload, 100, "wird geprüft")
		if !hexRe.MatchString(m.ETag) {
			return nil
		}
		sum, _, err := hashFile(w.Orig())
		if err != nil {
			return err
		}
		if sum == m.ETag {
			return nil
		}
		_ = w.Remove()
		if !resumed || fresh {
			return permanent(fmt.Errorf("Prüfsumme des Originals stimmt nicht (%s statt %s)", sum, m.ETag))
		}
		r.Log.Warn("360°-Abspielversionen: fortgesetzter Download fehlerhaft – lade neu", "jobId", job.JobID)
	}
}

// fetchOriginal lädt bis zur vollen Größe; liefert, ob an einen vorhandenen Stand angeknüpft wurde.
func (r *Runner) fetchOriginal(ctx context.Context, c *api.Client, job api.ProxyJob, w Work, m *origMeta) (bool, error) {
	f, err := os.OpenFile(w.Orig(), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return false, err
	}
	defer f.Close()
	resumedAny := false
	for attempt := 0; ; attempt++ {
		fi, err := f.Stat()
		if err != nil {
			return false, err
		}
		have := fi.Size()
		if attempt == 0 && have > 0 && m.ETag != "" {
			resumedAny = true // knüpft an einen früheren Stand an (wird bei 200 statt 206 zurückgesetzt)
		}
		if have > job.Size {
			if err := f.Truncate(0); err != nil {
				return false, err
			}
			have = 0
		}
		if have == job.Size && m.ETag != "" {
			return resumedAny, nil
		}
		if have > 0 && m.ETag == "" {
			// ohne ETag kein sicheres Fortsetzen
			if err := f.Truncate(0); err != nil {
				return false, err
			}
			have = 0
		}
		pos := have
		_, err = c.DownloadRange(ctx, job.OriginalPath(), have, m.ETag, func(info api.RangeInfo) (io.Writer, error) {
			if info.Total >= 0 && info.Total != job.Size {
				return nil, permanent(fmt.Errorf("Original hat %d statt %d Bytes", info.Total, job.Size))
			}
			if !info.Resumed {
				pos, resumedAny = 0, false
				if err := f.Truncate(0); err != nil {
					return nil, err
				}
			}
			if info.ETag != m.ETag {
				m.ETag = info.ETag
				if err := w.saveMeta(*m); err != nil {
					return nil, err
				}
			}
			if _, err := f.Seek(pos, io.SeekStart); err != nil {
				return nil, err
			}
			return &progressWriter{w: f, done: pos, total: job.Size, fn: func(p float64) { r.setPhase(PhaseDownload, p, "") }}, nil
		}, r.Down)
		if err == nil {
			fi, serr := f.Stat()
			if serr != nil {
				return false, serr
			}
			if fi.Size() == job.Size {
				return resumedAny, nil
			}
			err = fmt.Errorf("Download unvollständig (%d von %d Bytes)", fi.Size(), job.Size)
		}
		var perm *permanentError
		switch {
		case ctx.Err() != nil:
			return false, context.Cause(ctx)
		case errors.As(err, &perm), isClientError(err):
			return false, err
		case attempt >= 8:
			return false, err
		}
		r.Log.Debug("360°-Abspielversionen: Download unterbrochen – setze fort", "err", err)
		if err := sleep(ctx, retryAfter(err, attempt, 5*time.Minute)); err != nil {
			return false, err
		}
	}
}

// progressWriter meldet den Fortschritt in Prozent (höchstens je 0,1 %).
type progressWriter struct {
	w           io.Writer
	done, total int64
	last        float64
	fn          func(float64)
}

func (p *progressWriter) Write(b []byte) (int, error) {
	n, err := p.w.Write(b)
	p.done += int64(n)
	if p.total > 0 {
		if pct := float64(p.done) * 100 / float64(p.total); pct-p.last >= 0.1 || pct >= 100 {
			p.last = pct
			p.fn(pct)
		}
	}
	return n, err
}

// upload lädt die Abspielversion hoch (Stücke fortsetzbar; 503/429 mit Retry-After abwarten).
func (r *Runner) upload(ctx context.Context, c *api.Client, jobID string, req api.ProxyUploadRequest, file string) error {
	f, err := os.Open(file)
	if err != nil {
		return err
	}
	defer f.Close()
	var st *api.UploadStart
	for attempt := 0; ; attempt++ {
		st, err = c.StartProxyUpload(ctx, jobID, req)
		if err == nil {
			break
		}
		if ctx.Err() != nil || !retryable(err) || attempt >= 5 {
			return ctxOr(ctx, err)
		}
		if err := sleep(ctx, retryAfter(err, attempt+2, 5*time.Minute)); err != nil {
			return err
		}
	}
	progress := func(done int64) {
		if req.Size > 0 {
			r.setPhase(PhaseUpload, float64(done)*100/float64(req.Size), "")
		}
	}
	if err := c.SendChunks(ctx, st.UploadID, st.Offset, st.ChunkSize, req.Size, f, r.Up, progress); err != nil {
		return ctxOr(ctx, err)
	}
	for attempt := 0; ; attempt++ {
		err := c.CompleteUpload(ctx, st.UploadID)
		if err == nil {
			return nil
		}
		if api.IsCode(err, "hash_mismatch") {
			return permanent(err)
		}
		if ctx.Err() != nil || !retryable(err) || attempt >= 5 {
			return ctxOr(ctx, err)
		}
		if err := sleep(ctx, retryAfter(err, attempt+2, 5*time.Minute)); err != nil {
			return err
		}
	}
}

// retryable: Server vorübergehend nicht bereit (5xx, 429) oder Netzwerkfehler.
func retryable(err error) bool {
	if e, ok := api.AsError(err); ok {
		return e.Status >= 500 && e.Status != http.StatusInsufficientStorage || e.Status == http.StatusTooManyRequests
	}
	return api.IsTemporary(err)
}
