package main

import (
	"context"
	"errors"
	"fmt"
	"path/filepath"
	"runtime"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/filesync"
)

func goos() string { return runtime.GOOS }

func kindName(kind string) string {
	if kind == config.KindServer {
		return tr("kind.server")
	}
	return tr("kind.pc")
}

// cmdKind zeigt bzw. ändert die lokal festgelegte Geräteart. Sie bestimmt, ob es Sync-Ordner gibt; die
// Angabe des Servers zählt dafür nicht (ein übernommener Server soll sie nicht umstellen können).
func cmdKind(args []string) error {
	fs := newFlags("kind", tr("kind.helpArg"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	st := store()
	if fs.NArg() == 0 {
		c, err := st.Load()
		if err != nil {
			return err
		}
		kind := c.DeviceKind
		note := ""
		if kind == "" {
			kind, note = config.DeriveKind(goos(), c, filesync.HasState(st.Dirs.Data)), tr("kind.derived")
		}
		fmt.Println(tr("kind.show", "kind", kind, "name", kindName(kind), "note", note))
		return nil
	}
	kind := fs.Arg(0)
	if kind != config.KindDesktop && kind != config.KindServer {
		return errors.New(tr("kind.usage"))
	}
	if err := requireRoot(); err != nil {
		return err
	}
	if _, err := st.Update(func(c *config.Config) error { c.DeviceKind = kind; return nil }); err != nil {
		return err
	}
	fmt.Println(tr("kind.set", "kind", kind, "name", kindName(kind)))
	if kind == config.KindServer {
		fmt.Println(tr("kind.serverNote"))
		return nil
	}
	// PC: Polder stellt ein Gerät nicht selbst von Server auf PC um (ein PC darf die Backups anderer PCs
	// lesen) – dafür das Gerät neu koppeln (gleiches Gerät, Freigabe im Web mit dem Backup-Passwort).
	switch serverKind(st) {
	case config.KindServer:
		fmt.Println(tr("kind.stillServer1"))
		fmt.Println(tr("kind.stillServer2"))
		fmt.Println(tr("kind.stillServer3"))
	case config.KindDesktop:
		fmt.Println(tr("kind.desktopHint"))
	default:
		fmt.Println(tr("kind.unknownHint1"))
		fmt.Println(tr("kind.unknownHint2"))
	}
	return nil
}

// serverKind fragt die Geräteart beim Polder-Server ab ("" = nicht gekoppelt bzw. nicht erreichbar).
func serverKind(st *config.Store) string {
	c, err := st.Load()
	if err != nil {
		return ""
	}
	tok, _ := st.Token()
	if tok == "" {
		return ""
	}
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	defer cancel()
	ac, err := api.New(c.ServerURL, tok).AgentConfig(ctx)
	if err != nil {
		return ""
	}
	return ac.Device.Kind
}

// syncAdd legt ein Sync-Paar an (lokale Freigabe + Eintrag beim Server): über den laufenden Dienst bzw.
// direkt (root).
func syncAdd(args []string) error {
	if len(args) != 2 {
		return errors.New(tr("sync.addUsage"))
	}
	local, err := filepath.Abs(args[0])
	if err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	var f api.SyncFolder
	if cl := localClient(ctx); cl != nil {
		if err := cl.Do(ctx, "POST", "/v1/sync/folders", map[string]string{"localPath": local, "remotePath": args[1]}, &f); err != nil {
			return err
		}
	} else {
		a, closer, err := directAgent()
		if err != nil {
			return err
		}
		defer closer()
		nf, err := a.AddSyncFolder(ctx, local, "", args[1])
		if err != nil {
			return err
		}
		f = *nf
	}
	fmt.Println(tr("sync.added", "local", f.LocalPath, "remote", args[1], "id", f.ID))
	return nil
}

// syncRemove entfernt ein Sync-Paar (Dateien bleiben lokal und in der Cloud).
func syncRemove(args []string) error {
	if len(args) != 1 {
		return errors.New(tr("sync.removeUsage"))
	}
	ctx, cancel := signalContext()
	defer cancel()
	if cl := localClient(ctx); cl != nil {
		if err := cl.Do(ctx, "DELETE", "/v1/sync/folders/"+args[0], nil, nil); err != nil {
			return err
		}
	} else {
		a, closer, err := directAgent()
		if err != nil {
			return err
		}
		defer closer()
		if err := a.RemoveSyncFolder(ctx, args[0]); err != nil {
			return err
		}
	}
	fmt.Println(tr("sync.removed"))
	return nil
}

// directAgent: Agent ohne laufenden Dienst (root).
func directAgent() (*agent.Agent, func(), error) {
	if err := requireRoot(); err != nil {
		return nil, nil, err
	}
	st := store()
	log, closer := quietLogger(st)
	a := agent.New(st, log)
	if err := a.LoadCredentials(); err != nil {
		closer.Close()
		return nil, nil, err
	}
	if !a.Paired() {
		closer.Close()
		return nil, nil, errors.New(tr("cli.notPaired"))
	}
	return a, func() { closer.Close() }, nil
}
