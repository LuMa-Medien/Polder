package proxyjobs

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
)

// Integrationstest mit echtem ffmpeg (nur, wenn ffmpeg und ffprobe hier vorhanden sind): winziges MP4 mit zwei
// Videospuren und Ton wie ein Insta360-Original (two_tracks), vollständiger Auftrag gegen den Fake-Server.
func TestFFmpegTwoTracksEndToEnd(t *testing.T) {
	tools, err := FindInstalled("")
	if err != nil {
		t.Skip("ffmpeg/ffprobe nicht vorhanden:", err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
	defer cancel()
	enc, err := listEncoders(ctx, tools.FFmpeg)
	if err != nil || !enc["libx264"] {
		t.Skip("ffmpeg ohne libx264")
	}
	dir := t.TempDir()
	src := filepath.Join(dir, "VID_20260501_100000_00_001.insv")
	gen := exec.CommandContext(ctx, tools.FFmpeg, "-hide_banner", "-loglevel", "error",
		"-f", "lavfi", "-i", "testsrc=size=96x96:rate=25:duration=1",
		"-f", "lavfi", "-i", "testsrc2=size=96x96:rate=25:duration=1",
		"-f", "lavfi", "-i", "sine=frequency=440:duration=1",
		"-map", "0:v", "-map", "1:v", "-map", "2:a", "-c:v", "libx264", "-preset", "ultrafast", "-c:a", "aac", "-f", "mp4", src)
	if out, err := gen.CombinedOutput(); err != nil {
		t.Skipf("Testvideo nicht erzeugbar: %v %s", err, out)
	}
	pr, err := RunProbe(ctx, tools.FFprobe, src)
	if err != nil || len(pr.Video()) != 2 || !pr.HasAudio() {
		t.Fatalf("Quelle: %+v %v", pr, err)
	}

	// Hardware-Encoder: ohne Grafikkarte scheitert der Probelauf → libx264
	if e, err := ChooseEncoder(ctx, tools.FFmpeg, []Encoder{{Name: "h264_nvenc", Args: []string{"-c:v", "h264_nvenc"}}}); err != nil || (e.Name != "libx264" && e.Name != "h264_nvenc") {
		t.Fatalf("Encoder: %+v %v", e, err)
	}

	content, err := os.ReadFile(src)
	if err != nil {
		t.Fatal(err)
	}
	srv := fakeserver.New()
	defer srv.Close()
	j := srv.AddProxyJob("file", filepath.Base(src), "dual_fisheye", map[string]any{"layout": "two_tracks", "fovDeg": 190.0}, content)
	c := api.New(srv.URL(), fakeserver.Token)
	local := config.ProxyJobs{HardwareEncoder: bp(false)}
	r := &Runner{
		API: func() *api.Client { return c },
		Settings: func() (Effective, config.ProxyJobs) {
			return Combine(config.KindDesktop, local, &api.ProxyJobSettings{Enabled: true}), local
		},
		Dir: filepath.Join(dir, "cache"),
		Guard: func() *loadguard.Guard {
			return &loadguard.Guard{SampleFn: func() (loadguard.Sample, error) { return loadguard.Sample{}, nil },
				DiskFn: func(string) (loadguard.Disk, error) { return loadguard.Disk{Total: 1 << 40, Free: 1 << 39}, nil }}
		},
	}
	r.Step(ctx)
	srv.Mu.Lock()
	state, res, data := j.State, j.Result, append([]byte(nil), j.ResultData...)
	srv.Mu.Unlock()
	if state != "done" {
		t.Fatalf("Auftrag %s: %+v", state, r.Status())
	}
	out := filepath.Join(dir, "out.mp4")
	if err := os.WriteFile(out, data, 0o600); err != nil {
		t.Fatal(err)
	}
	op, err := RunProbe(ctx, tools.FFprobe, out)
	if err != nil {
		t.Fatal(err)
	}
	v := op.Video()
	if len(v) != 1 || v[0].CodecName != "h264" || v[0].Width != 192 || v[0].Height != 96 || !op.HasAudio() {
		t.Fatalf("Ergebnis: %+v", op)
	}
	pp, _ := res["projectionParams"].(map[string]any)
	if res["width"] != 192.0 || res["height"] != 96.0 || pp["layout"] != "side_by_side" || res["durationMs"].(float64) < 900 {
		t.Fatalf("Angaben: %v", res)
	}
	if st := r.Status(); st.FFmpeg.Version == "" || st.FFmpeg.Encoder != "libx264" || st.DoneCount != 1 {
		t.Fatalf("Status: %+v", st)
	}
	if ents, _ := os.ReadDir(r.Dir); len(ents) != 0 {
		t.Fatalf("Arbeitsdateien übrig: %d", len(ents))
	}
}
