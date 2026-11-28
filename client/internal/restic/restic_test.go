package restic

import (
	"context"
	"fmt"
	"os"
	"os/signal"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

// TestMain: Mit FAKE_RESTIC gesetzt verhält sich die Test-Binärdatei wie restic.
func TestMain(m *testing.M) {
	if sc := os.Getenv("FAKE_RESTIC"); sc != "" {
		os.Exit(fakeRestic(sc, os.Args[1:]))
	}
	os.Exit(m.Run())
}

func fakeRestic(scenario string, args []string) int {
	if log := os.Getenv("FAKE_RESTIC_LOG"); log != "" {
		f, _ := os.OpenFile(log, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o600)
		fmt.Fprintf(f, "ARGS %s\nENV repo=%s user=%s pw=%t tok=%t\n", strings.Join(args, " "),
			os.Getenv("RESTIC_REPOSITORY"), os.Getenv("RESTIC_REST_USERNAME"),
			os.Getenv("RESTIC_PASSWORD") != "", os.Getenv("RESTIC_REST_PASSWORD") != "")
		f.Close()
	}
	// globale Optionen überspringen
	for len(args) > 0 && strings.HasPrefix(args[0], "--limit") {
		args = args[2:]
	}
	if len(args) == 0 {
		return 1
	}
	switch args[0] {
	case "version":
		if scenario == "old" {
			fmt.Println("restic 0.16.4 compiled with go1.22 on linux/amd64")
		} else {
			fmt.Println("restic 0.18.0 compiled with go1.24.7 on linux/amd64")
		}
	case "cat":
		if scenario == "norepo" {
			fmt.Fprintln(os.Stderr, `{"message_type":"exit_error","code":10,"message":"Fatal: repository does not exist"}`)
			return 10
		}
		fmt.Println(`{"version":2}`)
	case "init":
		fmt.Println("created restic repository")
	case "backup":
		fmt.Println(`{"message_type":"status","percent_done":0.5,"total_files":10,"files_done":5,"total_bytes":1000,"bytes_done":500,"seconds_remaining":3,"current_files":["/a/b"]}`)
		switch scenario {
		case "wrongpw":
			fmt.Fprintln(os.Stderr, "Fatal: wrong password or no key found")
			return 12
		case "slow":
			c := make(chan os.Signal, 1)
			signal.Notify(c, os.Interrupt)
			select {
			case <-c:
				fmt.Fprintln(os.Stderr, "signal interrupt received, cleaning up")
				return 130
			case <-time.After(30 * time.Second):
				return 1
			}
		case "incomplete":
			fmt.Fprintln(os.Stderr, `{"message_type":"error","error":{"message":"permission denied"},"during":"archival","item":"/geheim"}`)
		}
		fmt.Println(`{"message_type":"summary","files_new":3,"files_changed":1,"files_unmodified":6,"data_added":1234,"total_files_processed":10,"total_bytes_processed":1000,"snapshot_id":"abcdef1234567890"}`)
		if scenario == "incomplete" {
			fmt.Fprintln(os.Stderr, "Warning: at least one source file could not be read")
			return 3
		}
	case "snapshots":
		fmt.Println(`[{"time":"2026-10-02T10:00:00Z","hostname":"pc","paths":["/"],"tags":["polder"],"id":"bbbb000000000000","short_id":"bbbb0000"},` +
			`{"time":"2026-10-01T10:00:00Z","hostname":"pc","paths":["/"],"id":"aaaa000000000000","short_id":"aaaa0000"}]`)
	case "ls":
		fmt.Println(`{"time":"2026-10-01T10:00:00Z","id":"aaaa","message_type":"snapshot","struct_type":"snapshot"}`)
		fmt.Println(`{"name":"etc","type":"dir","path":"/etc","mtime":"2026-10-01T10:00:00Z","message_type":"node","struct_type":"node"}`)
		fmt.Println(`{"name":"hosts","type":"file","path":"/etc/hosts","size":12,"mtime":"2026-10-01T10:00:00Z","message_type":"node","struct_type":"node"}`)
		fmt.Println(`{"name":"apt","type":"dir","path":"/etc/apt","mtime":"2026-10-01T10:00:00Z","message_type":"node","struct_type":"node"}`)
	case "restore":
		fmt.Println(`{"message_type":"status","percent_done":0.5,"total_files":2,"files_restored":1,"total_bytes":20,"bytes_restored":10}`)
		fmt.Println(`{"message_type":"summary","total_files":2,"files_restored":2,"total_bytes":20,"bytes_restored":20}`)
	case "find":
		fmt.Println(`[{"matches":[{"path":"/C/a [1].txt","type":"file","size":7,"mtime":"2026-10-02T12:00:00+02:00"}],"hits":1,"snapshot":"` + strings.Repeat("b", 64) + `"},` +
			`{"matches":[{"path":"/C/a [1].txt","type":"dir","size":0,"mtime":"2026-10-01T10:00:00Z"},{"path":"/C/x/C/a [1].txt","type":"file","size":1,"mtime":"2026-10-01T10:00:00Z"}],"hits":2,"snapshot":"` + strings.Repeat("a", 64) + `"}]`)
	case "unlock":
	default:
		fmt.Fprintln(os.Stderr, "unbekannt:", args[0])
		return 1
	}
	return 0
}

func fakeRunner(t *testing.T, scenario string) (*Runner, string) {
	t.Helper()
	log := filepath.Join(t.TempDir(), "log")
	exe, err := os.Executable()
	if err != nil {
		t.Fatal(err)
	}
	return &Runner{Bin: exe, ExtraEnv: []string{"FAKE_RESTIC=" + scenario, "FAKE_RESTIC_LOG=" + log}}, log
}

var repo = Repo{URL: "https://cloud.example/restic/r1/", Username: "dev1", Token: "lmc_geheim", Password: "sehr-geheim"}

func TestVersionCheck(t *testing.T) {
	r, _ := fakeRunner(t, "ok")
	v, err := r.Version(context.Background())
	if err != nil || v != (Version{0, 18, 0}) {
		t.Fatal(v, err)
	}
	r, _ = fakeRunner(t, "old")
	if _, err := r.Version(context.Background()); err == nil || !strings.Contains(err.Error(), "zu alt") {
		t.Fatal("alte Version nicht erkannt", err)
	}
}

func TestBackupArgsEnvAndProgress(t *testing.T) {
	r, log := fakeRunner(t, "ok")
	r.LimitUploadKBps = 2048
	var st []BackupStatus
	res, err := r.Backup(context.Background(), repo, BackupOptions{
		Paths: []string{"/", "/home"}, Host: "Server 1", Tags: []string{"luma"}, ExcludeFile: "/x/ex.txt",
		ExcludeCaches: true, ExcludeIfPresent: []string{".nobackup"}, ExcludeLargerThan: "500M", OneFileSystem: true,
	}, func(s BackupStatus) { st = append(st, s) })
	if err != nil {
		t.Fatal(err)
	}
	if res.Summary == nil || res.Summary.SnapshotID != "abcdef1234567890" || res.Summary.FilesNew != 3 {
		t.Fatalf("%+v", res.Summary)
	}
	if len(st) != 1 || st[0].FilesDone != 5 || st[0].CurrentFiles[0] != "/a/b" {
		t.Fatalf("Fortschritt %+v", st)
	}
	b, _ := os.ReadFile(log)
	out := string(b)
	for _, want := range []string{
		"ARGS --limit-upload 2048 backup --json --host Server 1 --tag luma --exclude-file /x/ex.txt --exclude-caches --exclude-if-present .nobackup --exclude-larger-than 500M --one-file-system -- / /home",
		"ENV repo=rest:https://cloud.example/restic/r1/ user=dev1 pw=true tok=true",
	} {
		if !strings.Contains(out, want) {
			t.Fatalf("fehlt: %q in\n%s", want, out)
		}
	}
	if strings.Contains(out, "sehr-geheim") || strings.Contains(out, "lmc_geheim") {
		t.Fatal("Zugangsdaten in den Argumenten")
	}
	m := res.Summary.SummaryMap()
	if m["filesNew"] != int64(3) || m["dataAdded"] != int64(1234) {
		t.Fatalf("%v", m)
	}
}

func TestBackupIncompleteIsWarning(t *testing.T) {
	r, _ := fakeRunner(t, "incomplete")
	res, err := r.Backup(context.Background(), repo, BackupOptions{Paths: []string{"/"}}, nil)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Incomplete || len(res.Errors) != 1 || res.Errors[0].Item != "/geheim" || res.Summary.ErrorCount != 1 {
		t.Fatalf("%+v", res)
	}
}

func TestExitCodes(t *testing.T) {
	r, _ := fakeRunner(t, "wrongpw")
	_, err := r.Backup(context.Background(), repo, BackupOptions{Paths: []string{"/"}}, nil)
	if ExitCode(err) != ExitWrongPassword || !strings.Contains(err.Error(), "Backup-Passwort") {
		t.Fatal(err)
	}
	r, _ = fakeRunner(t, "norepo")
	ok, err := r.RepoExists(context.Background(), repo)
	if err != nil || ok {
		t.Fatal(ok, err)
	}
	r, _ = fakeRunner(t, "ok")
	ok, err = r.RepoExists(context.Background(), repo)
	if err != nil || !ok {
		t.Fatal(ok, err)
	}
}

func TestBackupCancel(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("SIGINT nur unter Unix")
	}
	r, _ := fakeRunner(t, "slow")
	ctx, cancel := context.WithCancel(context.Background())
	go func() { time.Sleep(500 * time.Millisecond); cancel() }()
	start := time.Now()
	_, err := r.Backup(ctx, repo, BackupOptions{Paths: []string{"/"}}, nil)
	if ExitCode(err) != ExitInterrupted {
		t.Fatal(err)
	}
	if time.Since(start) > 10*time.Second {
		t.Fatal("Abbruch zu langsam")
	}
}

func TestSnapshotsLsRestore(t *testing.T) {
	r, log := fakeRunner(t, "ok")
	snaps, err := r.Snapshots(context.Background(), repo)
	if err != nil || len(snaps) != 2 || snaps[0].ID != "aaaa000000000000" {
		t.Fatalf("%v %+v", err, snaps)
	}
	at := time.Date(2026, 10, 1, 23, 0, 0, 0, time.UTC)
	if s, ok := SnapshotAt(snaps, at); !ok || s.ID != "aaaa000000000000" {
		t.Fatal(s)
	}
	if _, ok := SnapshotAt(snaps, at.Add(-48*time.Hour)); ok {
		t.Fatal("vor dem ersten Snapshot")
	}
	if s, ok := FindSnapshot(snaps, "bbbb"); !ok || s.ID != "bbbb000000000000" {
		t.Fatal(s)
	}
	if s, ok := FindSnapshot(snaps, "latest"); !ok || s.ID != "bbbb000000000000" {
		t.Fatal(s)
	}
	nodes, err := r.Ls(context.Background(), repo, "aaaa", "/etc")
	if err != nil || len(nodes) != 2 || nodes[0].Name != "apt" || nodes[1].Name != "hosts" || nodes[1].Size != 12 {
		t.Fatalf("%v %+v", err, nodes)
	}
	var last RestoreStatus
	st, _, err := r.Restore(context.Background(), repo, RestoreOptions{SnapshotID: "aaaa", Target: "/tmp/x",
		Includes: []string{"/etc/hosts"}, Overwrite: "if-newer"}, func(s RestoreStatus) { last = s })
	if err != nil || st.FilesRestored != 2 || last.PercentDone != 1 {
		t.Fatalf("%v %+v", err, st)
	}
	b, _ := os.ReadFile(log)
	if !strings.Contains(string(b), "ARGS restore --json --target /tmp/x --overwrite if-newer --include /etc/hosts aaaa") {
		t.Fatalf("%s", b)
	}
}

func TestRestoreArgsSubPath(t *testing.T) {
	got := strings.Join(RestoreArgs(RestoreOptions{SnapshotID: "s1", SubPath: "/C/Users/Max", Target: `C:\Users\Max`,
		Includes: []string{"/Docs"}, Overwrite: "never"}), " ")
	want := `restore --json --target C:\Users\Max --overwrite never --include /Docs s1:/C/Users/Max`
	if got != want {
		t.Fatalf("%s\n%s", got, want)
	}
}

func TestParseVersion(t *testing.T) {
	v, err := ParseVersion("restic 0.17.3 compiled with go1.23.2 on windows/amd64\n")
	if err != nil || v != (Version{0, 17, 3}) || v.Less(MinVersion) {
		t.Fatal(v, err)
	}
	if _, err := ParseVersion("kaputt"); err == nil {
		t.Fatal("Fehler erwartet")
	}
}

func TestEnvDropsForeignResticVars(t *testing.T) {
	t.Setenv("RESTIC_PASSWORD_FILE", "/etc/fremd")
	env := (&Runner{CacheDir: "/c"}).Env(repo)
	j := strings.Join(env, "\n")
	if strings.Contains(j, "RESTIC_PASSWORD_FILE") || !strings.Contains(j, "RESTIC_CACHE_DIR=/c") {
		t.Fatal(j)
	}
}

// Schonung: restic nutzt höchstens MaxProcs Kerne (eine geerbte Angabe wird überschrieben), Kompression
// bleibt beim Standard „auto“ (RESTIC_COMPRESSION aus der Umgebung gilt nicht, kein --compression).
func TestEnvLimitsCPUs(t *testing.T) {
	t.Setenv("GOMAXPROCS", "64")
	t.Setenv("RESTIC_COMPRESSION", "max")
	env := (&Runner{MaxProcs: 1}).Env(repo)
	last := ""
	for _, e := range env {
		if strings.HasPrefix(e, "GOMAXPROCS=") {
			last = e
		}
		if strings.HasPrefix(e, "RESTIC_COMPRESSION=") {
			t.Fatal(e)
		}
	}
	if last != "GOMAXPROCS=1" {
		t.Fatal(last)
	}
	if args := strings.Join(BackupArgs(BackupOptions{Paths: []string{"/"}}), " "); strings.Contains(args, "--compression") {
		t.Fatal(args)
	}
	if j := strings.Join((&Runner{}).Env(repo), "\n"); strings.Contains(j, "GOMAXPROCS=1") {
		t.Fatal("ohne MaxProcs nichts setzen")
	}
}

// Fremde Repositories (anderes Gerät des Kontos) sind für den Agent nur lesbar: restic darf dort keine
// Sperre anlegen (POST /locks → 403), sonst scheitert „Wiederherstellen vom alten PC“ mit
// „unable to create lock in backend“. Eigene Repositories behalten die Sperre (schützt vor prune).
func TestRestoreFremdesRepoOhneSperre(t *testing.T) {
	r, log := fakeRunner(t, "ok")
	ro := repo
	ro.ReadOnly = true
	if _, _, err := r.Restore(context.Background(), ro, RestoreOptions{SnapshotID: "aaaa", Target: "/tmp/x"}, nil); err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(log)
	if !strings.Contains(string(b), "ARGS restore --no-lock --json --target /tmp/x aaaa") {
		t.Fatalf("fremdes Repo ohne --no-lock: %s", b)
	}
	r2, log2 := fakeRunner(t, "ok")
	if _, _, err := r2.Restore(context.Background(), repo, RestoreOptions{SnapshotID: "aaaa", Target: "/tmp/x"}, nil); err != nil {
		t.Fatal(err)
	}
	b, _ = os.ReadFile(log2)
	if strings.Contains(string(b), "--no-lock") {
		t.Fatalf("eigenes Repo darf Sperre setzen: %s", b)
	}
}
