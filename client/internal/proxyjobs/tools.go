package proxyjobs

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"time"
)

// ErrNoFFmpeg: ffmpeg ist nicht vorhanden (und lässt sich auf dieser Plattform nicht laden).
var ErrNoFFmpeg = errors.New("ffmpeg fehlt – bitte installieren (z. B. macOS: brew install ffmpeg, Linux: Paket „ffmpeg“) " +
	"oder in config.json unter proxyJobs.ffmpegPath angeben")

// Tools sind die gefundenen Programme.
type Tools struct {
	FFmpeg  string `json:"ffmpeg"`
	FFprobe string `json:"ffprobe"`
	// Source: configured | path | download
	Source  string `json:"source"`
	Version string `json:"version,omitempty"`
}

func exeName(n string) string {
	if runtime.GOOS == "windows" {
		return n + ".exe"
	}
	return n
}

// extraDirs: Orte, die im PATH eines Dienstes oft fehlen (launchd/systemd haben einen kurzen PATH).
func extraDirs() []string {
	switch runtime.GOOS {
	case "darwin":
		return []string{"/opt/homebrew/bin", "/usr/local/bin", "/opt/local/bin"}
	case "linux":
		return []string{"/usr/bin", "/usr/local/bin", "/snap/bin"}
	}
	return nil
}

// isFile meldet eine vorhandene, reguläre Datei.
func isFile(p string) bool {
	fi, err := os.Stat(p)
	return err == nil && fi.Mode().IsRegular()
}

// FindInstalled sucht ffmpeg und ffprobe: zuerst den konfigurierten Pfad (ffprobe daneben), dann den PATH und
// übliche Orte. Ein heruntergeladenes ffmpeg (Windows) sucht Fetcher.
func FindInstalled(configured string) (Tools, error) {
	if configured != "" {
		if !filepath.IsAbs(configured) || !isFile(configured) {
			return Tools{}, fmt.Errorf("proxyJobs.ffmpegPath %q ist keine vorhandene Datei (absoluter Pfad nötig)", configured)
		}
		probe := filepath.Join(filepath.Dir(configured), exeName("ffprobe"))
		if !isFile(probe) {
			return Tools{}, fmt.Errorf("ffprobe fehlt neben %s", configured)
		}
		return Tools{FFmpeg: configured, FFprobe: probe, Source: "configured"}, nil
	}
	if ff, err := exec.LookPath(exeName("ffmpeg")); err == nil && filepath.IsAbs(ff) {
		if fp, err := exec.LookPath(exeName("ffprobe")); err == nil && filepath.IsAbs(fp) {
			return Tools{FFmpeg: ff, FFprobe: fp, Source: "path"}, nil
		}
	}
	for _, d := range extraDirs() {
		ff, fp := filepath.Join(d, exeName("ffmpeg")), filepath.Join(d, exeName("ffprobe"))
		if isFile(ff) && isFile(fp) {
			return Tools{FFmpeg: ff, FFprobe: fp, Source: "path"}, nil
		}
	}
	return Tools{}, ErrNoFFmpeg
}

// ReadVersion liest die erste Zeile von „ffmpeg -version“ („ffmpeg version 8.1.2-…“).
func ReadVersion(ctx context.Context, ffmpeg string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, ffmpeg, "-hide_banner", "-version")
	hideWindow(cmd)
	out, err := cmd.Output()
	if err != nil {
		return "", fmt.Errorf("%s -version: %w", ffmpeg, err)
	}
	first, _, _ := strings.Cut(string(out), "\n")
	v := strings.TrimSpace(strings.TrimPrefix(strings.TrimSpace(first), "ffmpeg version "))
	if f := strings.Fields(v); len(f) > 0 {
		v = f[0]
	}
	return v, nil
}
