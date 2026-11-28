package proxyjobs

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"os/exec"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Zielwerte laut Vertrag.
const (
	// TwoTracksWidth: Breite des Bildes aus beiden Linsen nebeneinander (höchstens Quellbreite × 2).
	TwoTracksWidth = 2880
	// EquirectMaxW/H: equirektangulare Abspielversion höchstens 3840 × 1920.
	EquirectMaxW, EquirectMaxH = 3840, 1920
	// VideoBitrate ~12 Mbit/s (Spitze 16), AudioBitrate 128 kbit/s.
	VideoBitrate = "12M"
	VideoMaxrate = "16M"
	VideoBufsize = "24M"
	AudioBitrate = "128k"
)

// Stream ist eine Spur laut ffprobe.
type Stream struct {
	Index     int    `json:"index"`
	CodecType string `json:"codec_type"`
	CodecName string `json:"codec_name"`
	Width     int    `json:"width"`
	Height    int    `json:"height"`
	FrameRate string `json:"avg_frame_rate"`
}

// Probe ist das Ergebnis von ffprobe.
type Probe struct {
	Streams []Stream `json:"streams"`
	Format  struct {
		Duration string `json:"duration"`
	} `json:"format"`
}

// Video liefert die Videospuren (ohne Vorschaubilder: Spuren ohne Maße entfallen).
func (p Probe) Video() []Stream {
	var out []Stream
	for _, s := range p.Streams {
		if s.CodecType == "video" && s.Width > 0 && s.Height > 0 && s.CodecName != "mjpeg" && s.CodecName != "png" {
			out = append(out, s)
		}
	}
	return out
}

// HasAudio meldet eine Tonspur.
func (p Probe) HasAudio() bool {
	for _, s := range p.Streams {
		if s.CodecType == "audio" {
			return true
		}
	}
	return false
}

// DurationMs liefert die Dauer (0 = unbekannt).
func (p Probe) DurationMs() int64 {
	f, err := strconv.ParseFloat(strings.TrimSpace(p.Format.Duration), 64)
	if err != nil || f <= 0 || math.IsInf(f, 0) {
		return 0
	}
	return int64(f * 1000)
}

// fps liest „30000/1001“ (0 = unbekannt).
func fps(s string) float64 {
	a, b, ok := strings.Cut(s, "/")
	n, err1 := strconv.ParseFloat(a, 64)
	if !ok {
		if err1 != nil {
			return 0
		}
		return n
	}
	d, err2 := strconv.ParseFloat(b, 64)
	if err1 != nil || err2 != nil || d == 0 {
		return 0
	}
	return n / d
}

// RunProbe ruft ffprobe auf (JSON, Zeitlimit 2 min).
func RunProbe(ctx context.Context, ffprobe, file string) (Probe, error) {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	cmd := exec.CommandContext(ctx, ffprobe, "-v", "error", "-show_entries",
		"stream=index,codec_type,codec_name,width,height,avg_frame_rate:format=duration", "-of", "json", "--", file)
	hideWindow(cmd)
	var stderr strings.Builder
	cmd.Stderr = &limitedWriter{w: &stderr, n: 4096}
	out, err := cmd.Output()
	if err != nil {
		return Probe{}, fmt.Errorf("ffprobe: %w %s", err, strings.TrimSpace(stderr.String()))
	}
	var p Probe
	if err := json.Unmarshal(out, &p); err != nil {
		return Probe{}, fmt.Errorf("ffprobe: Ausgabe nicht lesbar: %w", err)
	}
	return p, nil
}

// Encoder ist ein H.264-Encoder mit seinen Argumenten.
type Encoder struct {
	Name string
	Args []string
}

// Software ist der Standard: libx264, veryfast.
var Software = Encoder{Name: "libx264", Args: []string{"-c:v", "libx264", "-preset", "veryfast", "-profile:v", "high"}}

// HardwareEncoders liefert die Kandidaten dieser Plattform in Reihenfolge der Vorliebe.
func HardwareEncoders(goos string) []Encoder {
	nvenc := Encoder{Name: "h264_nvenc", Args: []string{"-c:v", "h264_nvenc", "-preset", "p5", "-profile:v", "high"}}
	qsv := Encoder{Name: "h264_qsv", Args: []string{"-c:v", "h264_qsv", "-preset", "medium", "-profile:v", "high"}}
	amf := Encoder{Name: "h264_amf", Args: []string{"-c:v", "h264_amf", "-quality", "balanced", "-profile:v", "high"}}
	vt := Encoder{Name: "h264_videotoolbox", Args: []string{"-c:v", "h264_videotoolbox", "-profile:v", "high"}}
	switch goos {
	case "windows":
		return []Encoder{nvenc, qsv, amf}
	case "darwin":
		return []Encoder{vt}
	case "linux":
		return []Encoder{nvenc}
	}
	return nil
}

// Plan ist der fertige ffmpeg-Aufruf samt Angaben für den Upload.
type Plan struct {
	Mode             string // two_tracks | side_by_side | equirectangular
	Args             []string
	Width, Height    int
	Projection       string
	ProjectionParams map[string]any
}

// ErrUnsupported: Auftrag passt nicht zu dem, was der Agent erzeugen kann (wird als Fehlschlag gemeldet).
var ErrUnsupported = errors.New("Darstellung wird nicht unterstützt")

func even(v float64) int {
	n := int(v)
	if n%2 == 1 {
		n--
	}
	return max(n, 2)
}

// BuildPlan baut den ffmpeg-Aufruf für job aus dem Original in (Ergebnis nach out, MP4).
//   - dual_fisheye/two_tracks: beide Spuren auf je die halbe Zielbreite verkleinern und nebeneinander (Spur 1 links,
//     Spur 0 = vordere Linse rechts, wie die Vorschauen des Servers) → side_by_side, Breite 2880 bzw. ≤ 2 × Spurbreite.
//   - dual_fisheye/side_by_side (Codec, den Browser nicht abspielen): Breite ≤ 2880.
//   - equirectangular: ≤ 3840 × 1920, Seitenverhältnis bleibt.
//
// Immer H.264 High (yuv420p), ~12 Mbit/s, AAC 128 kbit/s Stereo (erste Tonspur, falls vorhanden), +faststart.
// Projektion und Parameter (Drehung, Sichtfeld) bleiben bis auf das Layout unverändert.
func BuildPlan(job api.ProxyJob, src Probe, enc Encoder, in, out string) (Plan, error) {
	video := src.Video()
	if len(video) == 0 {
		return Plan{}, errors.New("Original enthält keine Videospur")
	}
	params := api.MarshalProxyParams(job.ProjectionParams)
	p := Plan{Projection: job.Projection, ProjectionParams: params}
	var filter string
	v0 := video[0]
	switch {
	case job.Projection == "dual_fisheye" && job.Layout() == "two_tracks":
		if len(video) < 2 {
			return Plan{}, errors.New("Original hat nur eine Videospur (two_tracks erwartet zwei)")
		}
		v1 := video[1]
		w, h := min(v0.Width, v1.Width), min(v0.Height, v1.Height)
		half := even(float64(min(TwoTracksWidth, 2*w)) / 2)
		hh := even(float64(half) * float64(h) / float64(w))
		p.Mode, p.Width, p.Height = "two_tracks", 2*half, hh
		params["layout"] = "side_by_side"
		filter = fmt.Sprintf("[0:%d]scale=%d:%d,setsar=1[l];[0:%d]scale=%d:%d,setsar=1[r];[l][r]hstack=inputs=2,format=yuv420p[v]",
			v1.Index, half, hh, v0.Index, half, hh)
	case job.Projection == "dual_fisheye" && (job.Layout() == "side_by_side" || job.Layout() == ""):
		w := even(float64(min(TwoTracksWidth, v0.Width)))
		h := even(float64(w) * float64(v0.Height) / float64(v0.Width))
		p.Mode, p.Width, p.Height = "side_by_side", w, h
		params["layout"] = "side_by_side"
		filter = fmt.Sprintf("[0:%d]scale=%d:%d,setsar=1,format=yuv420p[v]", v0.Index, w, h)
	case job.Projection == "equirectangular":
		f := math.Min(1, math.Min(float64(EquirectMaxW)/float64(v0.Width), float64(EquirectMaxH)/float64(v0.Height)))
		w, h := even(float64(v0.Width)*f), even(float64(v0.Height)*f)
		p.Mode, p.Width, p.Height = "equirectangular", w, h
		filter = fmt.Sprintf("[0:%d]scale=%d:%d,setsar=1,format=yuv420p[v]", v0.Index, w, h)
	default:
		return Plan{}, fmt.Errorf("%w: %s/%s", ErrUnsupported, job.Projection, job.Layout())
	}
	args := []string{"-hide_banner", "-nostdin", "-nostats", "-loglevel", "error", "-progress", "pipe:1",
		"-y", "-i", in, "-filter_complex", filter, "-map", "[v]"}
	if src.HasAudio() {
		args = append(args, "-map", "0:a:0", "-c:a", "aac", "-b:a", AudioBitrate, "-ac", "2")
	} else {
		args = append(args, "-an")
	}
	args = append(args, enc.Args...)
	args = append(args, "-b:v", VideoBitrate, "-maxrate", VideoMaxrate, "-bufsize", VideoBufsize, "-pix_fmt", "yuv420p")
	if r := fps(v0.FrameRate); r > 0 && r < 241 {
		args = append(args, "-g", strconv.Itoa(max(1, int(math.Round(2*r))))) // Schlüsselbild alle 2 s (Springen)
	}
	args = append(args, "-map_metadata", "0", "-map_chapters", "-1", "-dn", "-sn",
		"-movflags", "+faststart", "-f", "mp4", out)
	p.Args = args
	return p, nil
}
