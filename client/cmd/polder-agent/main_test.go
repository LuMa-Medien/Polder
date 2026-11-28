package main

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/fakeserver"
)

// Baut die Programmdatei und prüft Kopplung, Status und Version über die Kommandozeile.
func TestCLIPairStatusVersion(t *testing.T) {
	if testing.Short() {
		t.Skip("baut die Programmdatei")
	}
	dir := t.TempDir()
	exe := filepath.Join(dir, "polder-agent")
	if runtime.GOOS == "windows" {
		exe += ".exe"
	}
	build := exec.Command("go", "build", "-o", exe, ".")
	if out, err := build.CombinedOutput(); err != nil {
		t.Fatalf("Build: %v\n%s", err, out)
	}
	srv := fakeserver.New()
	defer srv.Close()
	home := filepath.Join(dir, "home")
	env := append(os.Environ(), "POLDER_AGENT_HOME="+home, "LC_ALL=en_US.UTF-8")
	run := func(args ...string) (string, error) {
		ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
		defer cancel()
		cmd := exec.CommandContext(ctx, exe, args...)
		cmd.Env = env
		out, err := cmd.CombinedOutput()
		return string(out), err
	}

	out, err := run("version")
	if err != nil || !strings.Contains(out, "polder-agent") {
		t.Fatal(out, err)
	}
	out, _ = run("status")
	if !strings.Contains(out, "Paired:        no") {
		t.Fatal(out)
	}

	go func() {
		// Nutzer bestätigt den Code im Web
		for i := 0; i < 200; i++ {
			srv.Mu.Lock()
			n := len(srv.Pairings)
			srv.Mu.Unlock()
			if n > 0 {
				srv.Approve()
				return
			}
			time.Sleep(50 * time.Millisecond)
		}
	}()
	out, err = run("pair", "--server", srv.URL(), "--name", "CLI-Test", "--no-browser")
	if err != nil || !strings.Contains(out, "Code:  ABCD-") || !strings.Contains(out, "Paired with the account max@example.org") {
		t.Fatalf("pair: %v\n%s", err, out)
	}
	tok, err := os.ReadFile(filepath.Join(home, "config", "token"))
	if err != nil || strings.TrimSpace(string(tok)) != fakeserver.Token {
		t.Fatal("Token nicht gespeichert", err)
	}
	out, _ = run("pair", "--no-browser")
	if !strings.Contains(out, "already paired") {
		t.Fatal(out)
	}
	out, err = run("status")
	if err != nil || !strings.Contains(out, "Paired:        yes") || !strings.Contains(out, "Online:        yes") {
		t.Fatalf("%v\n%s", err, out)
	}
	// neuer Server, Einstellungen im Web noch nicht bestätigt
	srv.Mu.Lock()
	no := false
	srv.BackupConfirmed = &no
	srv.Mu.Unlock()
	out, err = run("status")
	if err != nil || !strings.Contains(out, "The first backup is waiting for the settings to be confirmed in the web app") || strings.Contains(out, "paused") {
		t.Fatalf("%v\n%s", err, out)
	}
	out, err = run("sync", "status")
	if err != nil || !strings.Contains(out, "none") {
		t.Fatalf("%v\n%s", err, out)
	}
	if out, err := run("gibtsnicht"); err == nil || !strings.Contains(out, "Unknown command") {
		t.Fatal(out)
	}
	// Sprache: --lang schlägt Umgebung, Umgebung schlägt Standard
	out, _ = run("--lang=de", "status")
	if !strings.Contains(out, "Erste Sicherung wartet auf Bestätigung") {
		t.Fatalf("--lang=de: %s", out)
	}
	env = append(env, "LC_ALL=de_DE.UTF-8")
	out, _ = run("sync", "status")
	if !strings.Contains(out, "keine") {
		t.Fatalf("LC_ALL=de_DE: %s", out)
	}
	out, _ = run("--lang", "en", "sync", "status")
	if !strings.Contains(out, "none") {
		t.Fatalf("--lang en: %s", out)
	}
	// Konfigurationsfeld „language“ (ohne --lang)
	cfgPath := filepath.Join(home, "config", "config.json")
	raw, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(raw, &cfg); err != nil {
		t.Fatal(err)
	}
	cfg["language"] = "en"
	raw, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, raw, 0o600); err != nil {
		t.Fatal(err)
	}
	out, _ = run("sync", "status")
	if !strings.Contains(out, "none") {
		t.Fatalf("language=en in config.json: %s", out)
	}
}
