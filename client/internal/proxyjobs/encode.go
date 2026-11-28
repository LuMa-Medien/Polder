package proxyjobs

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"
)

// limitedWriter behält höchstens n Bytes (die letzten bei tail, sonst die ersten).
type limitedWriter struct {
	mu   sync.Mutex
	w    *strings.Builder
	n    int
	tail bool
	buf  []byte
}

func (l *limitedWriter) Write(p []byte) (int, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.tail {
		l.buf = append(l.buf, p...)
		if len(l.buf) > l.n {
			l.buf = l.buf[len(l.buf)-l.n:]
		}
		return len(p), nil
	}
	if room := l.n - l.w.Len(); room > 0 {
		l.w.Write(p[:min(len(p), room)])
	}
	return len(p), nil
}

func (l *limitedWriter) String() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.tail {
		return string(l.buf)
	}
	return l.w.String()
}

// ParseProgress liest die Ausgabe von „-progress pipe:1“ und meldet die erreichte Zeit (Mikrosekunden).
func ParseProgress(r io.Reader, onTime func(us int64)) error {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 4096), 1<<20)
	for sc.Scan() {
		k, v, ok := strings.Cut(strings.TrimSpace(sc.Text()), "=")
		if !ok {
			continue
		}
		switch k {
		case "out_time_us", "out_time_ms": // beide in Mikrosekunden (out_time_ms ist historisch falsch benannt)
			if us, err := strconv.ParseInt(v, 10, 64); err == nil && us >= 0 && onTime != nil {
				onTime(us)
			}
		}
	}
	return sc.Err()
}

// FFmpegError ist ein fehlgeschlagener ffmpeg-Lauf mit dem Ende der Fehlerausgabe.
type FFmpegError struct {
	Err    error
	Stderr string
}

func (e *FFmpegError) Error() string {
	msg := strings.TrimSpace(e.Stderr)
	if msg == "" {
		return "ffmpeg: " + e.Err.Error()
	}
	lines := strings.Split(msg, "\n")
	if len(lines) > 4 {
		lines = lines[len(lines)-4:]
	}
	return "ffmpeg: " + e.Err.Error() + ": " + strings.Join(lines, " | ")
}

func (e *FFmpegError) Unwrap() error { return e.Err }

// RunFFmpeg führt ffmpeg mit niedriger Priorität aus; onTime bekommt den Fortschritt (Mikrosekunden Ausgabezeit).
// Abbruch über ctx beendet ffmpeg.
func RunFFmpeg(ctx context.Context, ffmpeg string, args []string, onTime func(us int64)) error {
	cmd := exec.CommandContext(ctx, ffmpeg, args...)
	cmd.WaitDelay = 10 * time.Second
	stderr := &limitedWriter{n: 8192, tail: true}
	cmd.Stderr = stderr
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return err
	}
	if err := startLowPriority(cmd); err != nil {
		return fmt.Errorf("ffmpeg starten: %w", err)
	}
	perr := ParseProgress(stdout, onTime)
	_, _ = io.Copy(io.Discard, stdout)
	err = cmd.Wait()
	if ctx.Err() != nil {
		return context.Cause(ctx)
	}
	if err != nil {
		return &FFmpegError{Err: err, Stderr: stderr.String()}
	}
	return perr
}

// ProbeEncoder prüft mit einem kurzen Lauf (Testbild in Zielgröße), ob ein Hardware-Encoder auf diesem Rechner
// tatsächlich funktioniert (Treiber, Grafikkarte, Größe).
func ProbeEncoder(ctx context.Context, ffmpeg string, enc Encoder) error {
	ctx, cancel := context.WithTimeout(ctx, 45*time.Second)
	defer cancel()
	args := []string{"-hide_banner", "-nostdin", "-loglevel", "error", "-f", "lavfi",
		"-i", fmt.Sprintf("testsrc2=size=%dx%d:rate=30:duration=1", EquirectMaxW, EquirectMaxH), "-frames:v", "15"}
	args = append(args, enc.Args...)
	args = append(args, "-b:v", VideoBitrate, "-pix_fmt", "yuv420p", "-f", "null", "-")
	cmd := exec.CommandContext(ctx, ffmpeg, args...)
	hideWindow(cmd)
	cmd.WaitDelay = 5 * time.Second
	var buf strings.Builder
	cmd.Stderr = &limitedWriter{w: &buf, n: 2048}
	if err := cmd.Run(); err != nil {
		return &FFmpegError{Err: err, Stderr: buf.String()}
	}
	return nil
}

// listEncoders liest „ffmpeg -encoders“ (Namen), damit nur vorhandene Hardware-Encoder probiert werden.
func listEncoders(ctx context.Context, ffmpeg string) (map[string]bool, error) {
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, ffmpeg, "-hide_banner", "-encoders")
	hideWindow(cmd)
	out, err := cmd.Output()
	if err != nil {
		return nil, err
	}
	names := map[string]bool{}
	for _, line := range strings.Split(string(out), "\n") {
		f := strings.Fields(line)
		if len(f) >= 2 && len(f[0]) == 6 && f[0][0] == 'V' {
			names[f[1]] = true
		}
	}
	if len(names) == 0 {
		return nil, errors.New("ffmpeg -encoders: keine Encoder gelesen")
	}
	return names, nil
}

// ChooseEncoder wählt den ersten Hardware-Encoder, dessen Probelauf gelingt, sonst libx264.
func ChooseEncoder(ctx context.Context, ffmpeg string, candidates []Encoder) (Encoder, error) {
	names, err := listEncoders(ctx, ffmpeg)
	if err != nil {
		return Encoder{}, err
	}
	if !names[Software.Name] {
		// ohne libx264 nur, wenn ein Hardware-Encoder geht
		for _, c := range candidates {
			if names[c.Name] && ProbeEncoder(ctx, ffmpeg, c) == nil {
				return c, nil
			}
		}
		return Encoder{}, errors.New("ffmpeg ohne libx264 und ohne nutzbaren Hardware-Encoder")
	}
	for _, c := range candidates {
		if names[c.Name] && ProbeEncoder(ctx, ffmpeg, c) == nil {
			return c, nil
		}
	}
	return Software, nil
}
