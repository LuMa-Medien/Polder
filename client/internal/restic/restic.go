// Package restic ruft das restic-Programm auf (Backup, Snapshots, ls, Wiederherstellung).
//
// Zugangsdaten (Repository-Passwort, REST-Benutzer/Token) gehen ausschließlich über die
// Umgebung an restic – nie über Argumente und nie ins Log.
package restic

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"
)

// MinVersion ist die kleinste unterstützte restic-Version (--json für restore, --overwrite,
// Exit-Codes 10/11/12, RESTIC_REST_USERNAME/-PASSWORD).
var MinVersion = Version{0, 17, 0}

// Exit-Codes von restic.
const (
	ExitOK            = 0
	ExitFatal         = 1
	ExitIncomplete    = 3 // Snapshot erstellt, aber einige Dateien nicht lesbar
	ExitNoRepository  = 10
	ExitLocked        = 11
	ExitWrongPassword = 12
	ExitInterrupted   = 130
)

// Repo beschreibt ein REST-Repository samt Zugangsdaten.
type Repo struct {
	URL      string // https://cloud…/restic/<repoId>/  (ohne „rest:“)
	Username string // Geräte-ID
	Token    string // Agent-Token (HTTP Basic Passwort)
	Password string // restic-Repository-Passwort (Backup-Passwort des Kontos)
	// ReadOnly: fremdes Repo (anderes Gerät des Kontos). Der Server erlaubt dort nur Lesen – restic darf
	// keine Sperre anlegen (POST /locks → 403), also laufen Lesebefehle mit --no-lock.
	ReadOnly bool
}

// Runner führt restic aus.
type Runner struct {
	Bin      string
	CacheDir string
	Logger   *slog.Logger
	// Bandbreite in KiB/s (0 = unbegrenzt)
	LimitUploadKBps   int
	LimitDownloadKBps int
	// MaxProcs begrenzt die Kerne, die restic nutzt (GOMAXPROCS; 0 = alle). restic verteilt Zerlegen,
	// Komprimieren und Verschlüsseln sonst auf jeden Kern.
	MaxProcs int
	// ExtraEnv wird zusätzlich gesetzt (Tests).
	ExtraEnv []string
	// RunAs startet restic mit den Rechten eines Benutzers statt als root (nur Unix; Wiederherstellung über
	// die lokale Schnittstelle: restic schreibt dann nur, wo der Benutzer der Oberfläche schreiben darf).
	// Ohne Cache (das Cache-Verzeichnis gehört root).
	RunAs *RunAs
}

// RunAs ist ein Unix-Benutzer, unter dem restic läuft.
type RunAs struct {
	UID, GID uint32
	Groups   []uint32
}

// ExitError ist ein restic-Fehler mit Exit-Code und den letzten Fehlermeldungen.
type ExitError struct {
	Code    int
	Message string
}

func (e *ExitError) Error() string {
	msg := e.Message
	if msg == "" {
		msg = "restic beendet mit Code " + strconv.Itoa(e.Code)
	}
	switch e.Code {
	case ExitNoRepository:
		return "Repository existiert nicht: " + msg
	case ExitLocked:
		return "Repository ist gesperrt: " + msg
	case ExitWrongPassword:
		return "Backup-Passwort passt nicht zum Repository: " + msg
	}
	return msg
}

// ExitCode liefert den restic-Exit-Code eines Fehlers (-1, wenn keiner).
func ExitCode(err error) int {
	var e *ExitError
	if errors.As(err, &e) {
		return e.Code
	}
	return -1
}

// Find sucht die restic-Programmdatei: konfigurierter Pfad, sonst neben der Agent-Programmdatei
// (Windows/macOS: vom Installer mitgeliefert), sonst PATH.
func Find(configured, exeDir string) (string, error) {
	if configured != "" {
		if _, err := os.Stat(configured); err != nil {
			return "", fmt.Errorf("restic nicht gefunden unter %s", configured)
		}
		return configured, nil
	}
	name := "restic"
	if runtime.GOOS == "windows" {
		name = "restic.exe"
	}
	if runtime.GOOS != "linux" && exeDir != "" {
		p := filepath.Join(exeDir, name)
		if _, err := os.Stat(p); err == nil {
			return p, nil
		}
	}
	p, err := exec.LookPath(name)
	if err != nil {
		if runtime.GOOS == "linux" {
			return "", errors.New("restic nicht gefunden – bitte installieren: apt install restic")
		}
		return "", errors.New("restic nicht gefunden (gehört neben polder-agent)")
	}
	return p, nil
}

// Version ist eine restic-Version.
type Version [3]int

func (v Version) String() string { return fmt.Sprintf("%d.%d.%d", v[0], v[1], v[2]) }

// Less vergleicht Versionen.
func (v Version) Less(o Version) bool {
	for i := 0; i < 3; i++ {
		if v[i] != o[i] {
			return v[i] < o[i]
		}
	}
	return false
}

var versionRe = regexp.MustCompile(`restic (\d+)\.(\d+)\.(\d+)`)

// ParseVersion liest „restic 0.18.0 compiled with go1.24 on linux/amd64“.
func ParseVersion(out string) (Version, error) {
	m := versionRe.FindStringSubmatch(out)
	if m == nil {
		return Version{}, fmt.Errorf("unbekannte restic-Version: %q", strings.TrimSpace(out))
	}
	var v Version
	for i := 0; i < 3; i++ {
		v[i], _ = strconv.Atoi(m[i+1])
	}
	return v, nil
}

// Version fragt die Version ab und prüft die Mindestversion.
func (r *Runner) Version(ctx context.Context) (Version, error) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, r.Bin, "version")
	cmd.Env = append(os.Environ(), r.ExtraEnv...)
	prepareCmd(cmd, nil)
	out, err := cmd.Output()
	if err != nil {
		return Version{}, fmt.Errorf("restic version: %w", err)
	}
	v, err := ParseVersion(string(out))
	if err != nil {
		return v, err
	}
	if v.Less(MinVersion) {
		return v, fmt.Errorf("restic %s ist zu alt (mindestens %s nötig)", v, MinVersion)
	}
	return v, nil
}

// Env baut die Umgebung für restic: vorhandene Umgebung ohne RESTIC_*-Variablen plus Repo-Daten.
func (r *Runner) Env(repo Repo) []string {
	var env []string
	for _, e := range os.Environ() {
		if strings.HasPrefix(strings.ToUpper(e), "RESTIC_") {
			continue
		}
		env = append(env, e)
	}
	env = append(env,
		"RESTIC_REPOSITORY=rest:"+repo.URL,
		"RESTIC_REST_USERNAME="+repo.Username,
		"RESTIC_REST_PASSWORD="+repo.Token,
		"RESTIC_PASSWORD="+repo.Password,
		"RESTIC_PROGRESS_FPS=0.5", // Fortschritt alle 2 s
	)
	if r.CacheDir != "" && r.RunAs == nil {
		env = append(env, "RESTIC_CACHE_DIR="+r.CacheDir)
	}
	if r.MaxProcs > 0 {
		// später gesetzte Werte gelten (eine geerbte Angabe wird überschrieben)
		env = append(env, "GOMAXPROCS="+strconv.Itoa(r.MaxProcs))
	}
	return append(env, r.ExtraEnv...)
}

func (r *Runner) globalArgs() []string {
	var a []string
	if r.RunAs != nil {
		a = append(a, "--no-cache")
	}
	if r.LimitUploadKBps > 0 {
		a = append(a, "--limit-upload", strconv.Itoa(r.LimitUploadKBps))
	}
	if r.LimitDownloadKBps > 0 {
		a = append(a, "--limit-download", strconv.Itoa(r.LimitDownloadKBps))
	}
	return a
}

// command erstellt den Prozess. Abbruch über ctx: erst sanft (SIGINT, restic räumt Locks auf),
// nach 30 s hart.
func (r *Runner) command(ctx context.Context, repo Repo, args ...string) *exec.Cmd {
	full := append(r.globalArgs(), args...)
	cmd := exec.CommandContext(ctx, r.Bin, full...)
	cmd.Env = r.Env(repo)
	cmd.Cancel = func() error { return interrupt(cmd.Process) }
	cmd.WaitDelay = 30 * time.Second
	prepareCmd(cmd, r.RunAs)
	if r.Logger != nil {
		// Nur Argumente loggen – Zugangsdaten stehen ausschließlich in der Umgebung.
		r.Logger.Debug("restic", "args", strings.Join(full, " "))
	}
	return cmd
}

// errorCollector sammelt Fehlermeldungen von stderr (Text und JSON).
type errorCollector struct {
	mu       sync.Mutex
	lines    []string
	jsonErrs int
	onError  func(item, msg string)
}

func (c *errorCollector) add(line string) {
	line = strings.TrimSpace(line)
	if line == "" {
		return
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	if strings.HasPrefix(line, "{") {
		var m struct {
			MessageType string `json:"message_type"`
			Error       struct {
				Message string `json:"message"`
			} `json:"error"`
			Message string `json:"message"`
			Item    string `json:"item"`
		}
		if json.Unmarshal([]byte(line), &m) == nil {
			switch m.MessageType {
			case "error":
				c.jsonErrs++
				if c.onError != nil {
					c.onError(m.Item, m.Error.Message)
				}
				line = strings.TrimSpace(m.Item + ": " + m.Error.Message)
			case "exit_error":
				line = m.Message
			}
		}
	}
	c.lines = append(c.lines, line)
	if len(c.lines) > 50 {
		c.lines = c.lines[len(c.lines)-50:]
	}
}

func (c *errorCollector) message() string {
	c.mu.Lock()
	defer c.mu.Unlock()
	// Die letzten Zeilen genügen; restic schreibt das Wesentliche ans Ende.
	l := c.lines
	if len(l) > 5 {
		l = l[len(l)-5:]
	}
	return strings.Join(l, "\n")
}

// run führt restic aus; jede stdout-Zeile geht an onLine.
func (r *Runner) run(ctx context.Context, repo Repo, onLine func([]byte), ec *errorCollector, args ...string) error {
	cmd := r.command(ctx, repo, args...)
	if ec == nil {
		ec = &errorCollector{}
	}
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return err
	}
	stderr, err := cmd.StderrPipe()
	if err != nil {
		return err
	}
	if err := cmd.Start(); err != nil {
		return fmt.Errorf("restic starten: %w", err)
	}
	var wg sync.WaitGroup
	wg.Add(1)
	go func() {
		defer wg.Done()
		sc := bufio.NewScanner(stderr)
		sc.Buffer(make([]byte, 64*1024), 4*1024*1024)
		for sc.Scan() {
			ec.add(sc.Text())
		}
		_, _ = io.Copy(io.Discard, stderr)
	}()
	sc := bufio.NewScanner(stdout)
	sc.Buffer(make([]byte, 64*1024), 16*1024*1024)
	for sc.Scan() {
		if onLine != nil {
			onLine(sc.Bytes())
		}
	}
	_, _ = io.Copy(io.Discard, stdout)
	wg.Wait()
	err = cmd.Wait()
	if err == nil {
		return nil
	}
	if ctx.Err() != nil {
		return &ExitError{Code: ExitInterrupted, Message: "abgebrochen"}
	}
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		return &ExitError{Code: ee.ExitCode(), Message: ec.message()}
	}
	return err
}

// output führt restic aus und liefert stdout komplett.
func (r *Runner) output(ctx context.Context, repo Repo, args ...string) ([]byte, error) {
	var buf bytes.Buffer
	err := r.run(ctx, repo, func(b []byte) { buf.Write(b); buf.WriteByte('\n') }, nil, args...)
	return buf.Bytes(), err
}

// RepoExists prüft mit „restic cat config“, ob das Repository initialisiert ist.
func (r *Runner) RepoExists(ctx context.Context, repo Repo) (bool, error) {
	_, err := r.output(ctx, repo, "cat", "config", "--no-lock")
	if err == nil {
		return true, nil
	}
	if ExitCode(err) == ExitNoRepository {
		return false, nil
	}
	var ee *ExitError
	if errors.As(err, &ee) {
		low := strings.ToLower(ee.Message)
		if strings.Contains(low, "is there a repository") || strings.Contains(low, "does not exist") ||
			strings.Contains(low, "repository does not exist") {
			return false, nil
		}
	}
	return false, err
}

// Init legt das Repository an.
func (r *Runner) Init(ctx context.Context, repo Repo) error {
	_, err := r.output(ctx, repo, "init")
	return err
}

// Unlock entfernt veraltete Sperren (nach einem abgebrochenen Lauf).
func (r *Runner) Unlock(ctx context.Context, repo Repo) error {
	_, err := r.output(ctx, repo, "unlock")
	return err
}
