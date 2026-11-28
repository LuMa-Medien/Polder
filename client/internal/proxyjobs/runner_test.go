package proxyjobs

import (
	"bytes"
	"context"
	"crypto/rand"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

// harness: Runner gegen den Fake-Server, ffmpeg/ffprobe ersetzt (Dateien werden nur kopiert).
type harness struct {
	t   *testing.T
	srv *fakeserver.Server
	r   *Runner

	mu     sync.Mutex
	server *api.ProxyJobSettings
	local  config.ProxyJobs
	onAC   bool
	// encode: ersetzt ffmpeg (nil = Ausgabe schreiben und fertig)
	encode   func(ctx context.Context, args []string, onTime func(int64)) error
	encoded  [][]string
	original []byte
}

func newHarness(t *testing.T) *harness {
	t.Helper()
	srv := fakeserver.New()
	t.Cleanup(srv.Close)
	srv.ChunkSize = 64 << 10
	h := &harness{t: t, srv: srv, server: &api.ProxyJobSettings{Enabled: true}, onAC: true}
	c := api.New(srv.URL(), fakeserver.Token)
	h.r = &Runner{
		API:      func() *api.Client { return c },
		Settings: h.settings,
		Dir:      filepath.Join(t.TempDir(), "proxy-cache"),
		OnAC:     func() bool { h.mu.Lock(); defer h.mu.Unlock(); return h.onAC },
		FindTools: func(context.Context, config.ProxyJobs) (Tools, error) {
			return Tools{FFmpeg: "ffmpeg", FFprobe: "ffprobe", Source: "test"}, nil
		},
		ChooseEncoder: func(context.Context, Tools, bool) (Encoder, error) { return Software, nil },
		// Lastschutz ohne Messung des Testrechners (Platz reicht, keine Last)
		Guard: func() *loadguard.Guard {
			return &loadguard.Guard{
				SampleFn: func() (loadguard.Sample, error) { return loadguard.Sample{}, nil },
				DiskFn:   func(string) (loadguard.Disk, error) { return loadguard.Disk{Total: 1 << 40, Free: 1 << 39}, nil },
			}
		},
		Probe:  h.probe,
		Encode: h.doEncode,
		Idle:   50 * time.Millisecond, Recheck: 20 * time.Millisecond, LeaseBeat: 5 * time.Millisecond,
		Monitor: 5 * time.Millisecond, RetryBase: 20 * time.Millisecond,
	}
	if err := os.MkdirAll(h.r.Dir, 0o700); err != nil {
		t.Fatal(err)
	}
	return h
}

func (h *harness) settings() (Effective, config.ProxyJobs) {
	h.mu.Lock()
	defer h.mu.Unlock()
	var srv *api.ProxyJobSettings
	if h.server != nil {
		s := *h.server
		srv = &s
	}
	return Combine(config.KindDesktop, h.local, srv), h.local
}

func (h *harness) probe(_ context.Context, _ Tools, file string) (Probe, error) {
	b, err := os.ReadFile(file)
	if err != nil {
		return Probe{}, err
	}
	if strings.HasSuffix(file, outSuffix) {
		p := Probe{Streams: []Stream{{Index: 0, CodecType: "video", CodecName: "h264", Width: 128, Height: 64}, {Index: 1, CodecType: "audio", CodecName: "aac"}}}
		p.Format.Duration = "2.0"
		return p, nil
	}
	if h.original != nil && !bytes.Equal(b, h.original) {
		h.t.Errorf("Original falsch geladen (%d Bytes)", len(b))
	}
	p := twoTrackProbe(64, 64)
	p.Format.Duration = "2.0"
	return p, nil
}

func (h *harness) doEncode(ctx context.Context, _ Tools, args []string, onTime func(int64)) error {
	h.mu.Lock()
	h.encoded = append(h.encoded, args)
	fn := h.encode
	h.mu.Unlock()
	if fn != nil {
		if err := fn(ctx, args, onTime); err != nil {
			return err
		}
	}
	onTime(1_000_000)
	return os.WriteFile(args[len(args)-1], append([]byte("abspielversion:"), h.original[:100]...), 0o600)
}

func randomBytes(n int) []byte {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return b
}

func (h *harness) addJob(target string) *fakeserver.ProxyJob {
	h.original = randomBytes(300 << 10)
	return h.srv.AddProxyJob(target, "VID_20260501_100000_00_001.insv", "dual_fisheye",
		map[string]any{"layout": "two_tracks", "fovDeg": 190.0}, h.original)
}

func (h *harness) job(j *fakeserver.ProxyJob) fakeserver.ProxyJob {
	h.srv.Mu.Lock()
	defer h.srv.Mu.Unlock()
	return *j
}

func (h *harness) files() []string { return names(h.t, h.r.Dir) }

func (h *harness) requests(prefix string) int {
	h.srv.Mu.Lock()
	defer h.srv.Mu.Unlock()
	n := 0
	for _, r := range h.srv.RequestLog {
		if strings.HasPrefix(r, prefix) {
			n++
		}
	}
	return n
}

func TestJobSuccessUploadsPlayback(t *testing.T) {
	for _, target := range []string{"file", "media"} {
		t.Run(target, func(t *testing.T) {
			h := newHarness(t)
			// langsames Umrechnen: Lease-Heartbeats laufen nebenher
			h.encode = func(ctx context.Context, _ []string, _ func(int64)) error { return sleep(ctx, 60*time.Millisecond) }
			j := h.addJob(target)
			h.r.Step(context.Background())
			got := h.job(j)
			if got.State != "done" || got.Releases != 0 || got.Fails != 0 {
				t.Fatalf("Auftrag: %+v %+v", got, h.r.Status())
			}
			if got.Heartbeats == 0 {
				t.Error("keine Lease-Heartbeats")
			}
			m := got.Result
			pp, _ := m["projectionParams"].(map[string]any)
			if m["width"] != 128.0 || m["height"] != 64.0 || m["videoCodec"] != "h264" || m["durationMs"] != 2000.0 ||
				m["projection"] != "dual_fisheye" || pp["layout"] != "side_by_side" || pp["fovDeg"] != 190.0 {
				t.Fatalf("Upload-Angaben: %v", m)
			}
			if m["sha256"] != sha(got.ResultData) || int(m["size"].(float64)) != len(got.ResultData) || !bytes.HasPrefix(got.ResultData, []byte("abspielversion:")) {
				t.Fatalf("Upload-Daten: %v (%d Bytes)", m, len(got.ResultData))
			}
			if f := h.files(); len(f) != 0 {
				t.Fatalf("Arbeitsdateien übrig: %v", f)
			}
			st := h.r.Status()
			if st.DoneCount != 1 || st.LastDone == nil || st.LastDone.Name != j.Name || st.Job != nil || st.FFmpeg.Encoder != "libx264" {
				t.Fatalf("Status: %+v", st)
			}
			// nächster Durchlauf: nichts mehr zu tun
			h.r.Step(context.Background())
			if st := h.r.Status(); st.State != StateIdle {
				t.Fatalf("danach: %+v", st)
			}
		})
	}
}

func TestJobFailureIsReported(t *testing.T) {
	h := newHarness(t)
	h.encode = func(context.Context, []string, func(int64)) error {
		return &FFmpegError{Err: errors.New("exit status 1"), Stderr: "Invalid data found when processing input"}
	}
	j := h.addJob("file")
	h.r.Step(context.Background())
	got := h.job(j)
	if got.Fails != 1 || got.State != "open" || len(got.Errors) != 1 || !strings.Contains(got.Errors[0], "Invalid data found") {
		t.Fatalf("Fehlschlag: %+v", got)
	}
	if st := h.r.Status(); !strings.Contains(st.LastError, "Invalid data") || st.LastErrorAt == nil {
		t.Fatalf("Status: %+v", st)
	}
	if f := h.files(); len(f) != 0 {
		t.Fatalf("Arbeitsdateien übrig: %v", f)
	}
	// nach drei Fehlschlägen bietet der Server den Auftrag nicht mehr an
	h.r.Step(context.Background())
	h.r.Step(context.Background())
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "failed" || got.Fails != 3 {
		t.Fatalf("nach drei Fehlschlägen: %+v", got)
	}
}

func TestHardwareEncoderFallsBackToSoftware(t *testing.T) {
	h := newHarness(t)
	nvenc := HardwareEncoders("windows")[0]
	h.r.ChooseEncoder = func(context.Context, Tools, bool) (Encoder, error) { return nvenc, nil }
	h.encode = func(_ context.Context, args []string, _ func(int64)) error {
		if argAfter(args, "-c:v") == "h264_nvenc" {
			return &FFmpegError{Err: errors.New("exit status 1"), Stderr: "OpenEncodeSessionEx failed"}
		}
		return nil
	}
	j := h.addJob("file")
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "done" || len(h.encoded) != 2 {
		t.Fatalf("%+v, %d Läufe", got, len(h.encoded))
	}
	if argAfter(h.encoded[1], "-c:v") != "libx264" || h.r.Status().FFmpeg.Encoder != "libx264" {
		t.Fatalf("zweiter Lauf: %v", h.encoded[1])
	}
}

func TestSwitchOffCancelsAndReleases(t *testing.T) {
	h := newHarness(t)
	started := make(chan struct{})
	h.encode = func(ctx context.Context, _ []string, _ func(int64)) error {
		close(started)
		<-ctx.Done()
		return context.Cause(ctx)
	}
	j := h.addJob("file")
	done := make(chan struct{})
	go func() { h.r.Step(context.Background()); close(done) }()
	<-started
	if st := h.r.Status(); st.State != StateWorking || st.Job == nil || st.Job.Phase != PhaseEncode {
		t.Fatalf("während des Umrechnens: %+v", st)
	}
	h.mu.Lock()
	h.local.Enabled = bp(false)
	h.mu.Unlock()
	h.r.Wake()
	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("Auftrag nicht abgebrochen")
	}
	if got := h.job(j); got.State != "open" || got.Releases != 1 || got.Fails != 0 {
		t.Fatalf("nicht freigegeben: %+v", got)
	}
	// angefangener Download bleibt für später, die Ausgabe nicht
	if f := h.files(); len(f) != 2 || !strings.HasSuffix(f[0], origSuffix) || !strings.HasSuffix(f[1], metaSuffix) {
		t.Fatalf("Arbeitsdateien: %v", f)
	}
	before := h.requests("GET /api/v1/devices/self/proxy-jobs")
	h.r.Step(context.Background())
	st := h.r.Status()
	if st.State != StateOff || st.Reason != "Auf diesem PC ausgeschaltet" || h.requests("GET /api/v1/devices/self/proxy-jobs") != before {
		t.Fatalf("lokal aus: %+v", st)
	}

	// wieder an: setzt den Download fort (Range) und wird fertig
	h.mu.Lock()
	h.local.Enabled = nil
	h.encode = nil
	h.mu.Unlock()
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "done" {
		t.Fatalf("wieder an: %+v", got)
	}
	h.srv.Mu.Lock()
	reqs := append([]string(nil), h.srv.OriginalRequests...)
	h.srv.Mu.Unlock()
	if len(reqs) != 1 {
		t.Fatalf("Original erneut geladen: %v", reqs)
	}
}

func TestShutdownReleases(t *testing.T) {
	h := newHarness(t)
	started := make(chan struct{})
	h.encode = func(ctx context.Context, _ []string, _ func(int64)) error {
		close(started)
		<-ctx.Done()
		return context.Cause(ctx)
	}
	j := h.addJob("media")
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { h.r.Run(ctx); close(done) }()
	<-started
	cancel()
	<-done
	if got := h.job(j); got.State != "open" || got.Releases != 1 {
		t.Fatalf("beim Beenden nicht freigegeben: %+v", got)
	}
}

func TestWindowEndAndPowerStopJob(t *testing.T) {
	h := newHarness(t)
	h.server.OnlyOnAC = bp(true)
	started := make(chan struct{}, 1)
	h.encode = func(ctx context.Context, _ []string, _ func(int64)) error {
		started <- struct{}{}
		<-ctx.Done()
		return context.Cause(ctx)
	}
	j := h.addJob("file")
	done := make(chan struct{})
	go func() { h.r.Step(context.Background()); close(done) }()
	<-started
	h.mu.Lock()
	h.onAC = false // Netzteil gezogen
	h.mu.Unlock()
	<-done
	if got := h.job(j); got.Releases != 1 || got.State != "open" {
		t.Fatalf("%+v", got)
	}
	h.r.Step(context.Background())
	if st := h.r.Status(); st.State != StateWaiting || st.Reason != "wartet auf das Netzteil" {
		t.Fatalf("%+v", st)
	}
	// Zeitfenster, das gerade nicht gilt
	h.mu.Lock()
	h.onAC = true
	now := time.Now()
	from := now.Add(2 * time.Hour).Format("15:04")
	to := now.Add(3 * time.Hour).Format("15:04")
	h.local.Window = &config.TimeWindow{From: from, To: to}
	h.mu.Unlock()
	h.r.Step(context.Background())
	if st := h.r.Status(); st.State != StateWaiting || !strings.Contains(st.Reason, "Zeitfenster") || !st.Settings.WindowLocal {
		t.Fatalf("Fenster: %+v", st)
	}
}

func TestDownloadResumes(t *testing.T) {
	h := newHarness(t)
	j := h.addJob("file")
	h.srv.Mu.Lock()
	h.srv.DownloadCut = 100_000
	h.srv.Mu.Unlock()
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "done" {
		t.Fatalf("%+v", got)
	}
	h.srv.Mu.Lock()
	reqs := append([]string(nil), h.srv.OriginalRequests...)
	h.srv.Mu.Unlock()
	if len(reqs) != 2 || reqs[0] != "" || reqs[1] != "bytes=100000-" {
		t.Fatalf("Abrufe: %v", reqs)
	}
}

func TestResumeAfterRestartAndBadPartial(t *testing.T) {
	for _, bad := range []bool{false, true} {
		h := newHarness(t)
		j := h.addJob("file")
		w := Work{Dir: h.r.Dir, JobID: j.JobID}
		part := append([]byte(nil), h.original[:5000]...)
		if bad {
			part[10] ^= 0xff // fehlerhafter Stand: Prüfsumme passt nicht → einmal neu laden
		}
		if err := os.WriteFile(w.Orig(), part, 0o600); err != nil {
			t.Fatal(err)
		}
		vid := ""
		h.srv.Mu.Lock()
		job := h.srv.ProxyJobsList[0]
		if job.VersionID != nil {
			vid = *job.VersionID
		}
		h.srv.Mu.Unlock()
		path := (api.ProxyJob{Target: "file", ID: j.ID, VersionID: &vid}).OriginalPath()
		if err := w.saveMeta(origMeta{JobID: j.JobID, Path: path, Size: int64(len(h.original)), ETag: sha(h.original)}); err != nil {
			t.Fatal(err)
		}
		// Neustart des Dienstes: Run räumt auf, behält aber den angefangenen Download
		if err := Cleanup(h.r.Dir, "", time.Now()); err != nil {
			t.Fatal(err)
		}
		h.r.Step(context.Background())
		if got := h.job(j); got.State != "done" {
			t.Fatalf("bad=%v: %+v", bad, got)
		}
		h.srv.Mu.Lock()
		reqs := append([]string(nil), h.srv.OriginalRequests...)
		h.srv.Mu.Unlock()
		want := []string{"bytes=5000-"}
		if bad {
			want = append(want, "")
		}
		if strings.Join(reqs, ",") != strings.Join(want, ",") {
			t.Fatalf("bad=%v: Abrufe %v", bad, reqs)
		}
	}
}

func TestUploadWaitsForStorage(t *testing.T) {
	h := newHarness(t)
	j := h.addJob("file")
	h.srv.Mu.Lock()
	h.srv.ProxyUploadUnavailable = 1
	h.srv.Mu.Unlock()
	start := time.Now()
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "done" {
		t.Fatalf("%+v", got)
	}
	if time.Since(start) < 900*time.Millisecond {
		t.Fatal("Retry-After nicht abgewartet")
	}
}

func TestNotEnoughSpaceReleases(t *testing.T) {
	h := newHarness(t)
	h.r.Guard = func() *loadguard.Guard {
		return &loadguard.Guard{Limits: loadguard.Limits{MinFreeDiskMB: 1, MaxLoadPerCPU: -1, MinFreeMemPercent: -1},
			DiskFn: func(string) (loadguard.Disk, error) { return loadguard.Disk{Total: 1 << 40, Free: 100 << 10}, nil }}
	}
	j := h.addJob("file")
	h.r.Step(context.Background())
	if got := h.job(j); got.State != "open" || got.Releases != 1 || got.Fails != 0 {
		t.Fatalf("%+v", got)
	}
	st := h.r.Status()
	if !strings.Contains(st.LastError, "Speicherplatz") {
		t.Fatalf("%+v", st)
	}
	h.r.Step(context.Background())
	if st := h.r.Status(); st.State != StateWaiting || !strings.Contains(st.Reason, "Speicherplatz") {
		t.Fatalf("danach: %+v", st)
	}
	if len(h.files()) != 0 {
		t.Fatalf("%v", h.files())
	}
}

func TestLoadGuardDefersStart(t *testing.T) {
	h := newHarness(t)
	h.r.Guard = func() *loadguard.Guard {
		return &loadguard.Guard{SampleFn: func() (loadguard.Sample, error) {
			return loadguard.Sample{Load1: 9, Load5: 9, LoadOK: true, CPUs: 2}, nil
		}}
	}
	h.addJob("file")
	h.r.Step(context.Background())
	if st := h.r.Status(); st.State != StateWaiting || !strings.Contains(st.Reason, "ausgelastet") {
		t.Fatalf("%+v", st)
	}
	if h.requests("GET /api/v1/devices/self/proxy-jobs") != 0 {
		t.Fatal("trotz Last Auftrag geholt")
	}
	h.r.Blocked = func() string { return "Sicherung läuft" }
	h.r.Guard = nil
	h.r.Step(context.Background())
	if st := h.r.Status(); st.Reason != "Sicherung läuft" {
		t.Fatalf("%+v", st)
	}
}

func TestLeaseLostAbandonsJob(t *testing.T) {
	h := newHarness(t)
	var j *fakeserver.ProxyJob
	h.encode = func(ctx context.Context, _ []string, _ func(int64)) error {
		h.srv.Mu.Lock()
		j.State = "open" // Server hat die Lease verfallen lassen
		h.srv.Mu.Unlock()
		<-ctx.Done()
		return context.Cause(ctx)
	}
	j = h.addJob("file")
	h.r.Step(context.Background())
	if got := h.job(j); got.Releases != 0 || got.Fails != 0 {
		t.Fatalf("%+v", got)
	}
	if len(h.files()) != 0 {
		t.Fatalf("%v", h.files())
	}
}

func TestServerWithoutFeatureAndOffline(t *testing.T) {
	h := newHarness(t)
	h.srv.ProxyJobsMissing = true
	h.r.Step(context.Background())
	h.r.Step(context.Background())
	if st := h.r.Status(); st.State != StateWaiting || !strings.Contains(st.Reason, "nicht an") {
		t.Fatalf("%+v", st)
	}
	if n := h.requests("GET /api/v1/devices/self/proxy-jobs"); n != 1 {
		t.Fatalf("%d Abrufe trotz Wartezeit", n)
	}
	h2 := newHarness(t)
	h2.mu.Lock()
	h2.server = &api.ProxyJobSettings{}
	h2.mu.Unlock()
	h2.r.Step(context.Background())
	if st := h2.r.Status(); st.State != StateOff || st.Reason != "Im Web für dieses Gerät ausgeschaltet" {
		t.Fatalf("%+v", st)
	}
	h2.r.API = func() *api.Client { return nil }
	h2.mu.Lock()
	h2.server.Enabled = true
	h2.mu.Unlock()
	h2.r.Step(context.Background())
	if st := h2.r.Status(); st.State != StateOff || !strings.Contains(st.Reason, "nicht gekoppelt") {
		t.Fatalf("%+v", st)
	}
}

func TestMissingFFmpeg(t *testing.T) {
	h := newHarness(t)
	h.r.FindTools = func(context.Context, config.ProxyJobs) (Tools, error) { return Tools{}, ErrNoFFmpeg }
	j := h.addJob("file")
	h.r.Step(context.Background())
	st := h.r.Status()
	if st.State != StateError || !strings.Contains(st.Reason, "ffmpeg fehlt") || st.FFmpeg.Error == "" {
		t.Fatalf("%+v", st)
	}
	if got := h.job(j); got.State != "open" {
		t.Fatalf("Auftrag ohne ffmpeg geholt: %+v", got)
	}
}
