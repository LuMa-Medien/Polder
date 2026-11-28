package proxyjobs

import (
	"errors"
	"slices"
	"strings"
	"testing"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

func argAfter(args []string, flag string) string {
	for i, a := range args {
		if a == flag && i+1 < len(args) {
			return args[i+1]
		}
	}
	return ""
}

func twoTrackProbe(w, h int) Probe {
	p := Probe{Streams: []Stream{
		{Index: 0, CodecType: "video", CodecName: "hevc", Width: w, Height: h, FrameRate: "30000/1001"},
		{Index: 1, CodecType: "video", CodecName: "hevc", Width: w, Height: h, FrameRate: "30000/1001"},
		{Index: 2, CodecType: "audio", CodecName: "aac"},
		{Index: 3, CodecType: "data"},
	}}
	p.Format.Duration = "12.5"
	return p
}

func TestBuildPlanTwoTracks(t *testing.T) {
	job := api.ProxyJob{Projection: "dual_fisheye", ProjectionParams: map[string]any{"layout": "two_tracks", "fovDeg": 190.0, "rollDeg": 180.0}}
	p, err := BuildPlan(job, twoTrackProbe(3840, 3840), Software, "/c/in.orig", "/c/out.mp4")
	if err != nil {
		t.Fatal(err)
	}
	if p.Width != 2880 || p.Height != 1440 || p.Mode != "two_tracks" || p.Projection != "dual_fisheye" {
		t.Fatalf("Maße: %+v", p)
	}
	if p.ProjectionParams["layout"] != "side_by_side" || p.ProjectionParams["fovDeg"] != 190.0 || p.ProjectionParams["rollDeg"] != 180.0 {
		t.Fatalf("Parameter: %v", p.ProjectionParams)
	}
	if job.ProjectionParams["layout"] != "two_tracks" {
		t.Fatal("Auftrag verändert")
	}
	fc := argAfter(p.Args, "-filter_complex")
	// Spur 1 links, Spur 0 (vordere Linse) rechts – wie die Vorschauen des Servers
	if fc != "[0:1]scale=1440:1440,setsar=1[l];[0:0]scale=1440:1440,setsar=1[r];[l][r]hstack=inputs=2,format=yuv420p[v]" {
		t.Fatalf("Filter: %s", fc)
	}
	want := map[string]string{"-i": "/c/in.orig", "-c:v": "libx264", "-preset": "veryfast", "-profile:v": "high", "-b:v": "12M",
		"-c:a": "aac", "-b:a": "128k", "-movflags": "+faststart", "-progress": "pipe:1", "-g": "60", "-f": "mp4", "-pix_fmt": "yuv420p"}
	for k, v := range want {
		if got := argAfter(p.Args, k); got != v {
			t.Errorf("%s = %q, erwartet %q (%v)", k, got, v, p.Args)
		}
	}
	if p.Args[len(p.Args)-1] != "/c/out.mp4" || !slices.Contains(p.Args, "0:a:0") {
		t.Fatalf("Ausgabe/Ton: %v", p.Args)
	}

	// kleine Spuren: höchstens doppelte Spurbreite
	p, err = BuildPlan(job, twoTrackProbe(1000, 1000), Software, "in", "out")
	if err != nil || p.Width != 2000 || p.Height != 1000 {
		t.Fatalf("klein: %+v %v", p, err)
	}
	// ohne Ton
	pr := twoTrackProbe(64, 64)
	pr.Streams = pr.Streams[:2]
	p, _ = BuildPlan(job, pr, Software, "in", "out")
	if !slices.Contains(p.Args, "-an") || slices.Contains(p.Args, "0:a:0") || p.Width != 128 || p.Height != 64 {
		t.Fatalf("ohne Ton: %+v", p)
	}
	// nur eine Spur
	pr.Streams = pr.Streams[:1]
	if _, err := BuildPlan(job, pr, Software, "in", "out"); err == nil {
		t.Fatal("eine Spur bei two_tracks angenommen")
	}
}

func TestBuildPlanEquirectAndSideBySide(t *testing.T) {
	eq := api.ProxyJob{Projection: "equirectangular", ProjectionParams: map[string]any{"yawDeg": 10.0}}
	p, err := BuildPlan(eq, Probe{Streams: []Stream{{Index: 0, CodecType: "video", CodecName: "hevc", Width: 7680, Height: 3840}}}, Software, "in", "out")
	if err != nil || p.Width != 3840 || p.Height != 1920 || p.ProjectionParams["yawDeg"] != 10.0 || p.ProjectionParams["layout"] != nil {
		t.Fatalf("8K: %+v %v", p, err)
	}
	if fc := argAfter(p.Args, "-filter_complex"); fc != "[0:0]scale=3840:1920,setsar=1,format=yuv420p[v]" {
		t.Fatalf("Filter: %s", fc)
	}
	if !slices.Contains(p.Args, "-an") || argAfter(p.Args, "-g") != "" {
		t.Fatalf("ohne Ton/Bildrate: %v", p.Args)
	}
	// Teilpanorama (nicht 2:1): Seitenverhältnis bleibt, Höhe begrenzt
	p, _ = BuildPlan(eq, Probe{Streams: []Stream{{Index: 1, CodecType: "video", CodecName: "hevc", Width: 6000, Height: 3600}}}, Software, "in", "out")
	if p.Width != 3200 || p.Height != 1920 {
		t.Fatalf("Teilpanorama: %+v", p)
	}
	// kleiner als das Ziel: nicht vergrößern
	p, _ = BuildPlan(eq, Probe{Streams: []Stream{{Index: 0, CodecType: "video", CodecName: "hevc", Width: 2000, Height: 1001}}}, Software, "in", "out")
	if p.Width != 2000 || p.Height != 1000 {
		t.Fatalf("klein: %+v", p)
	}

	sbs := api.ProxyJob{Projection: "dual_fisheye", ProjectionParams: map[string]any{"layout": "side_by_side"}}
	p, err = BuildPlan(sbs, Probe{Streams: []Stream{{Index: 0, CodecType: "video", CodecName: "hevc", Width: 5760, Height: 2880}}}, Software, "in", "out")
	if err != nil || p.Width != 2880 || p.Height != 1440 || p.ProjectionParams["layout"] != "side_by_side" {
		t.Fatalf("side_by_side: %+v %v", p, err)
	}

	if _, err := BuildPlan(api.ProxyJob{Projection: "cubemap"}, twoTrackProbe(64, 64), Software, "in", "out"); !errors.Is(err, ErrUnsupported) {
		t.Fatalf("unbekannt: %v", err)
	}
	// Vorschaubild-Spur (mjpeg) zählt nicht als Video
	_, err = BuildPlan(eq, Probe{Streams: []Stream{{Index: 0, CodecType: "video", CodecName: "mjpeg", Width: 320, Height: 160}}}, Software, "in", "out")
	if err == nil {
		t.Fatal("nur Vorschaubild angenommen")
	}
}

func TestBuildPlanHardwareEncoder(t *testing.T) {
	encs := HardwareEncoders("windows")
	if len(encs) != 3 || encs[0].Name != "h264_nvenc" || encs[1].Name != "h264_qsv" || encs[2].Name != "h264_amf" {
		t.Fatalf("Windows: %+v", encs)
	}
	if mac := HardwareEncoders("darwin"); len(mac) != 1 || mac[0].Name != "h264_videotoolbox" {
		t.Fatalf("macOS: %+v", mac)
	}
	job := api.ProxyJob{Projection: "dual_fisheye", ProjectionParams: map[string]any{"layout": "two_tracks"}}
	p, err := BuildPlan(job, twoTrackProbe(3840, 3840), encs[0], "in", "out")
	if err != nil {
		t.Fatal(err)
	}
	if argAfter(p.Args, "-c:v") != "h264_nvenc" || argAfter(p.Args, "-b:v") != "12M" || slices.Contains(p.Args, "veryfast") {
		t.Fatalf("nvenc: %v", p.Args)
	}
}

func TestParseProgress(t *testing.T) {
	in := "frame=10\nout_time_us=1500000\nout_time_ms=2000000\nout_time=00:00:02.000000\nprogress=continue\nout_time_us=N/A\nprogress=end\n"
	var got []int64
	if err := ParseProgress(strings.NewReader(in), func(us int64) { got = append(got, us) }); err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(got, []int64{1500000, 2000000}) {
		t.Fatalf("%v", got)
	}
	if d := (Probe{Format: struct {
		Duration string `json:"duration"`
	}{Duration: "61.25"}}).DurationMs(); d != 61250 {
		t.Fatalf("Dauer %d", d)
	}
	if fps("30000/1001") < 29.9 || fps("25") != 25 || fps("0/0") != 0 {
		t.Fatal("fps")
	}
}

func TestFFmpegErrorShowsTail(t *testing.T) {
	e := &FFmpegError{Err: errors.New("exit status 1"), Stderr: "a\nb\nc\nd\ne\nUnknown encoder 'h264_nvenc'\n"}
	if s := e.Error(); !strings.Contains(s, "Unknown encoder") || strings.Contains(s, "a |") {
		t.Fatal(s)
	}
}
