package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
	"github.com/LuMa-Medien/polder/client/internal/logging"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/scheduler"
	"github.com/LuMa-Medien/polder/client/internal/service"
	"github.com/LuMa-Medien/polder/client/internal/version"
)

func stateName(s string) string {
	switch s {
	case "idle", "backing_up", "syncing", "restoring", "error", "paused", "starting":
		return tr("state." + s)
	}
	return s
}

func cmdStatus(args []string) error {
	fs := newFlags("status", "status [--json]")
	asJSON := fs.Bool("json", false, tr("status.flagJSON"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	if cl := localClient(ctx); cl != nil {
		var raw json.RawMessage
		if err := cl.Do(ctx, "GET", "/v1/status", nil, &raw); err != nil {
			return err
		}
		if *asJSON {
			_, err := os.Stdout.Write(append(raw, '\n'))
			return err
		}
		var st agent.Status
		if err := json.Unmarshal(raw, &st); err != nil {
			return err
		}
		printStatus(st, true)
		return nil
	}
	// Dienst läuft nicht: Zustand aus den Dateien und direkt vom Server
	st := store()
	c, err := st.Load()
	if err != nil {
		return err
	}
	tok, terr := st.Token()
	s := agent.Status{AgentVersion: version.String(), Platform: platform.Platform(), ServerURL: c.ServerURL,
		DeviceID: c.DeviceID, DeviceName: c.DeviceName, UserEmail: c.UserEmail, Paired: tok != "", State: "idle"}
	if terr != nil {
		s.Error = tr("status.tokenUnreadable")
	}
	if tok != "" {
		cctx, ccancel := context.WithTimeout(ctx, 15*time.Second)
		ac, err := api.New(c.ServerURL, tok).AgentConfig(cctx)
		ccancel()
		switch {
		case err == nil:
			s.Online = true
			s.DeviceName = ac.Device.Name
			s.Backup.AwaitingConfirmation = ac.AwaitingConfirmation()
			s.Backup.Paused = ac.Settings.Paused && !s.Backup.AwaitingConfirmation
			s.Backup.PasswordMissing = ac.ResticPassword == nil || *ac.ResticPassword == ""
			if ss, err := scheduler.NewStore(st.Dirs.Data).Load(); err == nil {
				d := scheduler.DecideConfig(time.Now(), ac, ss, true, 0)
				if !d.NextAt.IsZero() {
					s.Backup.NextDueAt = &d.NextAt
				}
				s.Backup.NextDueReason = d.Reason
			}
		case api.IsUnauthorized(err):
			s.Revoked, s.Paired = true, false
		default:
			s.Error = tr("status.serverUnreachable", "err", err.Error())
		}
	}
	if ss, err := scheduler.NewStore(st.Dirs.Data).Load(); err == nil {
		s.Backup.LastSuccessAt, s.Backup.LastRunAt, s.Backup.LastRunStatus = ss.LastSuccessAt, ss.LastFinishedAt, ss.LastRunStatus
		s.Backup.LastError, s.Backup.LastSnapshotID = ss.LastError, ss.LastSnapshotID
	}
	if bin, err := restic.Find(c.ResticPath, platform.ExecutableDir()); err == nil {
		s.Restic.Path = bin
		if v, err := (&restic.Runner{Bin: bin}).Version(ctx); err == nil {
			s.Restic.Version = v.String()
		} else {
			s.Restic.Error = err.Error()
		}
	} else {
		s.Restic.Error = err.Error()
	}
	if *asJSON {
		return json.NewEncoder(os.Stdout).Encode(s)
	}
	printStatus(s, false)
	return nil
}

func printStatus(s agent.Status, running bool) {
	yes := func(b bool) string {
		if b {
			return tr("status.yes")
		}
		return tr("status.no")
	}
	fmt.Println(tr("status.header", "version", s.AgentVersion, "platform", s.Platform))
	if running {
		fmt.Println(tr("status.serviceRunning"))
	} else {
		fmt.Println(tr("status.serviceStopped"))
	}
	fmt.Println(tr("status.server", "url", s.ServerURL))
	switch {
	case s.Revoked:
		fmt.Println(tr("status.revoked"))
	case !s.Paired:
		fmt.Println(tr("status.unpaired"))
	default:
		fmt.Println(tr("status.paired", "name", s.DeviceName, "email", s.UserEmail))
		fmt.Println(tr("status.online", "value", yes(s.Online)))
	}
	state := tr("status.state", "state", stateName(s.State))
	if s.Message != nil {
		state += " – " + *s.Message
	}
	fmt.Println(state)
	if s.Error != "" {
		fmt.Println(tr("status.hint", "text", s.Error))
	}
	b := s.Backup
	fmt.Println("\n" + tr("status.backup"))
	if b.Running && b.Progress != nil {
		p := b.Progress
		fmt.Println(tr("status.runningSinceProgress", "since", fmtTime(b.StartedAt), "percent", fmtPercent(p.Percent),
			"files", p.FilesDone, "total", p.TotalFiles, "done", human(p.BytesDone), "size", human(p.TotalBytes)))
	} else if b.Running {
		fmt.Println(tr("status.runningSince", "since", fmtTime(b.StartedAt)))
	}
	fmt.Println(tr("status.lastSuccess", "when", fmtTime(b.LastSuccessAt)))
	if b.LastRunStatus != "" {
		fmt.Println(tr("status.lastRun", "when", fmtTime(b.LastRunAt), "status", b.LastRunStatus))
	}
	if b.LastError != "" && b.LastRunStatus != "success" {
		fmt.Println(tr("status.message", "text", strings.ReplaceAll(b.LastError, "\n", "\n           ")))
	}
	switch {
	case b.PasswordMissing:
		fmt.Println(tr("status.passwordMissing"))
	case b.AwaitingConfirmation:
		fmt.Println(tr("status.awaiting1"))
		fmt.Println(tr("status.awaiting2"))
		fmt.Println(tr("status.awaiting3"))
	case b.Paused:
		fmt.Println(tr("status.backupsPaused"))
	default:
		line := tr("status.nextBackup", "when", fmtTime(b.NextDueAt))
		if reason := dueReason(b); reason != "" {
			line += " (" + reason + ")"
		}
		fmt.Println(line)
	}
	if len(s.Sync) > 0 {
		fmt.Println("\n" + tr("status.syncTitle"))
		for _, p := range s.Sync {
			line := tr("status.syncLine", "path", p.LocalPath, "state", stateName(p.State), "when", fmtTime(p.LastSyncAt), "n", p.Tracked)
			if p.Pending > 0 {
				line += tr("status.syncPending", "n", p.Pending)
			}
			if p.LastError != "" {
				line += " – " + p.LastError
			}
			fmt.Println(line)
		}
	}
	fmt.Println()
	if s.Restic.Error != "" {
		fmt.Println(tr("status.restic", "text", s.Restic.Error))
	} else if s.Restic.Path != "" {
		fmt.Println(tr("status.restic", "text", s.Restic.Version+" ("+s.Restic.Path+")"))
	}
}

func cmdSync(args []string) error {
	if len(args) > 0 && args[0] == "add" {
		return syncAdd(args[1:])
	}
	if len(args) > 0 && args[0] == "remove" {
		return syncRemove(args[1:])
	}
	if len(args) == 0 || (args[0] != "status" && args[0] != "now") {
		return errors.New(tr("sync.usage"))
	}
	ctx, cancel := signalContext()
	defer cancel()
	if cl := localClient(ctx); cl != nil {
		if args[0] == "now" {
			if err := cl.Do(ctx, "POST", "/v1/sync/now", nil, nil); err != nil {
				return err
			}
			fmt.Println(tr("sync.triggered"))
			return nil
		}
		var st agent.Status
		if err := cl.Do(ctx, "GET", "/v1/status", nil, &st); err != nil {
			return err
		}
		printSync(st.Sync)
		return nil
	}
	if err := requireRoot(); err != nil {
		return err
	}
	st := store()
	log, closer := quietLogger(st)
	defer closer.Close()
	a := agent.New(st, log)
	if err := a.LoadCredentials(); err != nil {
		return err
	}
	if !a.Paired() {
		return errors.New(tr("cli.notPaired"))
	}
	ac, err := a.FetchConfig(ctx)
	if err != nil {
		return err
	}
	// nur lokal freigegebene Paare (wie der Dienst)
	approved := a.ApprovedSyncFolders(ac.Settings.SyncFolders)
	if args[0] == "status" {
		fmt.Println(tr("sync.serviceStoppedList"))
		for _, f := range approved {
			p := ""
			if f.Paused {
				p = tr("sync.paused")
			}
			fmt.Printf("  %s ↔ %s%s\n", f.LocalPath, f.RemoteFolderID, p)
		}
		if len(approved) == 0 {
			fmt.Println(tr("sync.none"))
		}
		return nil
	}
	c, _ := st.Load()
	s := ac.Settings.Normalized()
	m := filesync.NewManager(ctx, filesync.Options{API: a.Client(), DataDir: st.Dirs.Data, DeviceName: c.DeviceName, Logger: log,
		Protected: []string{st.Dirs.Config, st.Dirs.Log, platform.ExecutableDir()}})
	m.Up.SetKBps(s.UploadLimitKBps)
	m.Down.SetKBps(s.DownloadLimitKBps)
	fmt.Println(tr("sync.runDirect"))
	res, err := filesync.RunOnce(ctx, m, approved)
	printSync(res)
	return err
}

func printSync(list []filesync.PairStatus) {
	if len(list) == 0 {
		fmt.Println(tr("sync.noFolders"))
		return
	}
	for _, p := range list {
		fmt.Println(tr("sync.pairState", "path", p.LocalPath, "state", stateName(p.State), "when", fmtTime(p.LastSyncAt), "n", p.Tracked))
		if p.CurrentFile != "" {
			fmt.Println(tr("sync.current", "file", p.CurrentFile))
		}
		if s := p.LastStats; s != nil && s.Changed() {
			fmt.Println(tr("sync.lastStats", "up", s.Uploaded, "down", s.Downloaded, "del", s.DeletedRemote, "trash", s.TrashedLocal, "conf", s.Conflicts))
		}
		if p.Pending > 0 {
			fmt.Println(tr("sync.pending", "n", p.Pending))
		}
		if p.LastError != "" {
			fmt.Println(tr("sync.error", "text", p.LastError))
		}
	}
}

func cmdInstallService(args []string) error {
	fs := newFlags("install-service", tr("install.helpArg"))
	guiUser := fs.String("gui-user", "", tr("install.flagUser"))
	guiGroup := fs.String("gui-group", "", tr("install.flagGroup"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	if err := requireRoot(); err != nil {
		return err
	}
	st := store()
	if err := st.Dirs.Ensure(); err != nil {
		return err
	}
	c, err := st.Update(func(c *config.Config) error {
		if *guiUser != "" {
			c.LocalAPI.AllowUser = *guiUser
		}
		if *guiGroup != "" {
			c.LocalAPI.AllowGroup = *guiGroup
		}
		return nil
	})
	if err != nil {
		return err
	}
	if !c.LocalAPI.Disabled {
		if _, err := st.EnsureLocalAPIToken(c); err != nil {
			return fmt.Errorf("%s: %w", tr("install.token"), err)
		}
	}
	exe, err := service.Executable()
	if err != nil {
		return err
	}
	// Das Programm läuft danach als root/SYSTEM: es darf nicht an einem für Benutzer beschreibbaren Ort liegen.
	if err := platform.CheckProtectedExecutable(exe); err != nil {
		return errors.New(tr("install.protected", "err", err))
	}
	if err := service.Install(exe); err != nil {
		return err
	}
	switch runtime.GOOS {
	case "linux":
		fmt.Println(tr("install.doneLinux"))
	case "darwin":
		fmt.Println(tr("install.doneDarwin", "path", service.LaunchdPlist))
		fmt.Println(tr("install.hintDarwin"))
	default:
		fmt.Println(tr("install.doneWindows"))
	}
	return nil
}

func cmdUninstallService(args []string) error {
	fs := newFlags("uninstall-service", "uninstall-service")
	if err := fs.Parse(args); err != nil {
		return err
	}
	if err := requireRoot(); err != nil {
		return err
	}
	if err := service.Uninstall(); err != nil {
		return err
	}
	fmt.Println(tr("uninstall.done", "dir", store().Dirs.Config))
	return nil
}

func cmdLogs(args []string) error {
	fs := newFlags("logs", tr("logs.helpArg"))
	n := fs.Int("n", 100, tr("logs.flagN"))
	follow := fs.Bool("f", false, tr("logs.flagF"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	dir := store().Dirs.Log
	lines, err := logging.Tail(dir, *n)
	if err != nil {
		return fmt.Errorf("%s: %w", tr("logs.unreadable", "path", filepath.Join(dir, logging.FileName)), err)
	}
	for _, l := range lines {
		fmt.Println(l)
	}
	if !*follow {
		return nil
	}
	ctx, cancel := signalContext()
	defer cancel()
	path := filepath.Join(dir, logging.FileName)
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer func() { f.Close() }()
	if _, err := f.Seek(0, io.SeekEnd); err != nil {
		return err
	}
	buf := make([]byte, 32*1024)
	for {
		nr, _ := f.Read(buf)
		if nr > 0 {
			_, _ = os.Stdout.Write(buf[:nr])
			continue
		}
		// Rotation: Datei neu öffnen, wenn sie kleiner geworden ist
		if fi, err := os.Stat(path); err == nil {
			if pos, _ := f.Seek(0, io.SeekCurrent); fi.Size() < pos {
				f.Close()
				if f, err = os.Open(path); err != nil {
					return err
				}
			}
		}
		select {
		case <-ctx.Done():
			return nil
		case <-time.After(500 * time.Millisecond):
		}
	}
}

func cmdVersion(args []string) error {
	fs := newFlags("version", "version")
	if err := fs.Parse(args); err != nil {
		return err
	}
	fmt.Printf("polder-agent %s (%s, %s/%s)\n", version.String(), runtime.Version(), runtime.GOOS, runtime.GOARCH)
	c, _ := store().Load()
	resticPath := ""
	if c != nil {
		resticPath = c.ResticPath
	}
	if bin, err := restic.Find(resticPath, platform.ExecutableDir()); err == nil {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		if v, err := (&restic.Runner{Bin: bin}).Version(ctx); err == nil {
			fmt.Println(tr("version.restic", "version", v, "path", bin))
		} else {
			fmt.Printf("restic: %v\n", err)
		}
	} else {
		fmt.Printf("restic: %v\n", err)
	}
	return nil
}
