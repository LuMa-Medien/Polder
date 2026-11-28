package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"
	"text/tabwriter"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/backup"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/localapi"
	"github.com/LuMa-Medien/polder/client/internal/restic"
	"github.com/LuMa-Medien/polder/client/internal/restore"
)

// cmdBackup startet ein Backup über den laufenden Dienst oder – ohne Dienst – direkt.
func cmdBackup(args []string) error {
	fs := newFlags("backup", "backup [--wait]")
	wait := fs.Bool("wait", false, tr("backup.flagWait"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	if cl := localClient(ctx); cl != nil {
		var before agent.Status
		_ = cl.Do(ctx, "GET", "/v1/status", nil, &before)
		if err := cl.Do(ctx, "POST", "/v1/backup/now", nil, nil); err != nil {
			var le *localapi.Error
			if errors.As(err, &le) && le.Code == "backup_running" {
				fmt.Println(tr("backup.alreadyRunning"))
				if !*wait {
					return nil
				}
			} else {
				return err
			}
		} else {
			fmt.Println(tr("backup.started"))
			if before.Backup.AwaitingConfirmation {
				fmt.Println(tr("backup.notConfirmed"))
			}
		}
		if !*wait {
			return nil
		}
		return waitForBackup(ctx, cl, before.Backup.LastRunAt)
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
	fmt.Println(tr("backup.runDirect"))
	if ac, err := a.FetchConfig(ctx); err == nil && ac.AwaitingConfirmation() {
		fmt.Println(tr("backup.notConfirmed"))
	}
	// wie im Dienst mit niedriger Priorität (restic und Dumps erben sie)
	if err := loadguard.LowerPriority(); err != nil {
		log.Debug("priority not lowered", "err", err)
	}
	last := time.Time{}
	stop := make(chan struct{})
	go func() {
		t := time.NewTicker(2 * time.Second)
		defer t.Stop()
		for {
			select {
			case <-stop:
				return
			case <-t.C:
				if p := a.Status().Backup.Progress; p != nil && time.Since(last) > 2*time.Second {
					last = time.Now()
					printProgress(p)
				}
			}
		}
	}()
	out := a.RunBackup(ctx, true)
	close(stop)
	fmt.Println()
	return printOutcome(out)
}

func printProgress(p *api.Progress) {
	line := "\r" + tr("backup.progress", "percent", fmt.Sprintf("%5s", fmtPercent(p.Percent)), "files", p.FilesDone, "total", p.TotalFiles,
		"done", human(p.BytesDone), "size", human(p.TotalBytes))
	if p.EtaSeconds != nil {
		line += tr("backup.eta", "eta", (time.Duration(*p.EtaSeconds) * time.Second).String())
	}
	fmt.Printf("%-100s", line)
}

func printOutcome(out backup.Outcome) error {
	switch out.Status {
	case backup.StatusSuccess:
		fmt.Println(tr("backup.success", "id", short(out.SnapshotID)))
	case backup.StatusWarning:
		fmt.Println(tr("backup.warnings", "id", short(out.SnapshotID)))
		for _, w := range out.Warnings {
			fmt.Println("  –", w)
		}
	case backup.StatusCancelled:
		return exitError{code: 130, msg: tr("backup.cancelled")}
	default:
		return errors.New(tr("backup.failed", "err", out.Error))
	}
	if s := out.Summary; s != nil {
		fmt.Println(tr("backup.summary", "new", s["filesNew"], "changed", s["filesChanged"], "added", human(toInt(s["dataAdded"]))))
	}
	return nil
}

func toInt(v any) int64 {
	switch x := v.(type) {
	case int64:
		return x
	case float64:
		return int64(x)
	case int:
		return int64(x)
	}
	return 0
}

func short(id string) string {
	if len(id) > 8 {
		return id[:8]
	}
	return id
}

// waitForBackup verfolgt ein Backup des Dienstes bis zum Ende.
func waitForBackup(ctx context.Context, cl *localapi.Client, prevRun *time.Time) error {
	started := false
	for {
		var st agent.Status
		if err := cl.Do(ctx, "GET", "/v1/status", nil, &st); err != nil {
			return err
		}
		b := st.Backup
		if b.Running {
			started = true
			if b.Progress != nil {
				printProgress(b.Progress)
			}
		} else if started || (b.LastRunAt != nil && (prevRun == nil || b.LastRunAt.After(*prevRun))) {
			fmt.Println()
			switch b.LastRunStatus {
			case backup.StatusSuccess:
				fmt.Println(tr("backup.success", "id", short(b.LastSnapshotID)))
				return nil
			case backup.StatusWarning:
				fmt.Println(tr("backup.warningsShort", "id", short(b.LastSnapshotID), "text", b.LastError))
				return nil
			case backup.StatusCancelled:
				return exitError{code: 130, msg: tr("backup.cancelled")}
			default:
				return errors.New(tr("backup.failed", "err", b.LastError))
			}
		}
		select {
		case <-ctx.Done():
			fmt.Println("\n" + tr("backup.waitEnded"))
			return nil
		case <-time.After(2 * time.Second):
		}
	}
}

// restoreService baut den Wiederherstellungsdienst für die Kommandozeile.
func restoreService(ctx context.Context) (*restore.Service, error) {
	if err := requireRoot(); err != nil {
		return nil, err
	}
	st := store()
	log, closer := quietLogger(st)
	_ = closer
	a := agent.New(st, log)
	if err := a.LoadCredentials(); err != nil {
		return nil, err
	}
	if !a.Paired() {
		return nil, errors.New(tr("cli.notPaired"))
	}
	if _, err := a.FetchConfig(ctx); err != nil {
		return nil, fmt.Errorf("%s: %w", tr("restore.server"), err)
	}
	return a.RestoreService(ctx)
}

func cmdSnapshots(args []string) error {
	fs := newFlags("snapshots", tr("snapshots.helpArg"))
	device := fs.String("device", "", tr("flag.device"))
	asJSON := fs.Bool("json", false, tr("flag.json"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	svc, err := restoreService(ctx)
	if err != nil {
		return err
	}
	t, err := svc.ResolveDevice(ctx, *device)
	if err != nil {
		return err
	}
	snaps, err := svc.Snapshots(ctx, t)
	if err != nil {
		return err
	}
	if *asJSON {
		return json.NewEncoder(os.Stdout).Encode(snaps)
	}
	fmt.Println(tr("snapshots.title", "name", t.Device.Name, "n", len(snaps)) + "\n")
	tw := tabwriter.NewWriter(os.Stdout, 0, 2, 2, ' ', 0)
	fmt.Fprintln(tw, tr("snapshots.header"))
	for _, s := range snaps {
		tm := s.Time
		fmt.Fprintf(tw, "%s\t%s\t%s\t%s\n", short(s.ID), fmtTime(&tm), s.Hostname, strings.Join(s.Paths, ", "))
	}
	return tw.Flush()
}

func pickSnapshot(ctx context.Context, svc *restore.Service, t *restore.Target, id, at string) (*restic.Snapshot, error) {
	var tp *time.Time
	if at != "" {
		v, err := restore.ParseTime(at)
		if err != nil {
			return nil, err
		}
		tp = &v
	}
	snaps, err := svc.Restic.Snapshots(ctx, t.Repo)
	if err != nil {
		return nil, err
	}
	return restore.PickSnapshot(snaps, id, tp)
}

func cmdLs(args []string) error {
	fs := newFlags("ls", tr("ls.helpArg"))
	device := fs.String("device", "", tr("flag.device"))
	snap := fs.String("snapshot", "", tr("flag.snapshotLs"))
	at := fs.String("time", "", tr("flag.timeLs"))
	path := fs.String("path", "/", tr("flag.pathLs"))
	asJSON := fs.Bool("json", false, tr("flag.json"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	svc, err := restoreService(ctx)
	if err != nil {
		return err
	}
	t, err := svc.ResolveDevice(ctx, *device)
	if err != nil {
		return err
	}
	s, err := pickSnapshot(ctx, svc, t, *snap, *at)
	if err != nil {
		return err
	}
	nodes, err := svc.Restic.Ls(ctx, t.Repo, s.ID, *path)
	if err != nil {
		return err
	}
	if *asJSON {
		return json.NewEncoder(os.Stdout).Encode(nodes)
	}
	tm := s.Time
	fmt.Println(tr("ls.title", "device", t.Device.Name, "id", short(s.ID), "when", fmtTime(&tm), "path", *path) + "\n")
	tw := tabwriter.NewWriter(os.Stdout, 0, 2, 2, ' ', 0)
	for _, n := range nodes {
		mt := n.MTime
		size := human(n.Size)
		name := n.Name
		if n.Type == "dir" {
			size, name = "", name+"/"
		}
		fmt.Fprintf(tw, "%s\t%s\t%s\n", fmtTime(&mt), size, name)
	}
	return tw.Flush()
}

func cmdRestore(args []string) error {
	fs := newFlags("restore", tr("restore.helpArg"))
	device := fs.String("device", "", tr("flag.device"))
	snap := fs.String("snapshot", "", tr("flag.snapshot"))
	at := fs.String("time", "", tr("flag.time"))
	var paths multiFlag
	fs.Var(&paths, "path", tr("flag.pathRestore"))
	target := fs.String("target", "", tr("flag.target"))
	overwrite := fs.String("overwrite", "if-newer", tr("flag.overwrite"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	if *target == "" {
		return errors.New(tr("restore.targetMissing"))
	}
	switch *overwrite {
	case "never", "always", "if-newer", "if-changed":
	default:
		return errors.New(tr("restore.overwriteInvalid"))
	}
	ctx, cancel := signalContext()
	defer cancel()
	svc, err := restoreService(ctx)
	if err != nil {
		return err
	}
	t, err := svc.ResolveDevice(ctx, *device)
	if err != nil {
		return err
	}
	s, err := pickSnapshot(ctx, svc, t, *snap, *at)
	if err != nil {
		return err
	}
	req := restore.Request{Device: *device, SnapshotID: s.ID, Paths: paths, Target: *target, Overwrite: *overwrite}
	if *target == "/" {
		req.ToOriginal, req.Target = true, ""
	}
	tm := s.Time
	fmt.Println(tr("restore.start", "device", t.Device.Name, "id", short(s.ID), "when", fmtTime(&tm), "target", *target))
	res, err := svc.RunSnapshot(ctx, t, *s, req, func(p restore.Progress) {
		fmt.Printf("\r%s%20s", tr("restore.progress", "percent", fmt.Sprintf("%5s", fmtPercent(p.PercentDone*100)), "files", p.FilesRestored+p.FilesSkipped,
			"total", p.TotalFiles, "done", human(p.BytesRestored+p.BytesSkipped), "size", human(p.TotalBytes)), "")
	})
	fmt.Println()
	if err != nil {
		if ctx.Err() != nil {
			return exitError{code: 130, msg: tr("cli.aborted")}
		}
		return err
	}
	if res.Last != nil {
		fmt.Println(tr("restore.done", "restored", res.Last.FilesRestored, "skipped", res.Last.FilesSkipped, "size", human(res.Last.BytesRestored)))
	}
	for _, e := range res.Errors {
		fmt.Println(tr("restore.itemError", "item", e.Item, "msg", e.Message))
	}
	if len(res.Errors) > 0 {
		return exitError{code: 3, msg: tr("restore.someFailed")}
	}
	return nil
}
