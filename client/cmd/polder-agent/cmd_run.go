package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"unicode/utf8"

	"github.com/LuMa-Medien/polder/client/internal/agent"
	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/databases"
	"github.com/LuMa-Medien/polder/client/internal/loadguard"
	"github.com/LuMa-Medien/polder/client/internal/localapi"
	"github.com/LuMa-Medien/polder/client/internal/logging"
	"github.com/LuMa-Medien/polder/client/internal/pairing"
	"github.com/LuMa-Medien/polder/client/internal/platform"
	"github.com/LuMa-Medien/polder/client/internal/service"
)

func loggingSetup(dir string, debug, quiet bool) (*slog.Logger, io.Closer) {
	return logging.Setup(dir, debug, quiet)
}

// cmdPair koppelt das Gerät.
func cmdPair(args []string) error {
	fs := newFlags("pair", tr("pair.helpArg"))
	server := fs.String("server", "", tr("pair.flagServer"))
	name := fs.String("name", "", tr("pair.flagName"))
	kind := fs.String("kind", "", tr("pair.flagKind"))
	force := fs.Bool("force", false, tr("pair.flagForce"))
	noBrowser := fs.Bool("no-browser", false, tr("pair.flagNoBrowser"))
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
	c, err := st.EnsureSaved()
	if err != nil {
		return err
	}
	tok, _ := st.Token()
	if tok != "" && !*force {
		ac, err := api.New(c.ServerURL, tok).AgentConfig(context.Background())
		switch {
		case err == nil:
			fmt.Println(tr("pair.already", "name", ac.Device.Name, "url", c.ServerURL, "email", c.UserEmail))
			fmt.Println(tr("pair.againHint"))
			return nil
		case api.IsUnauthorized(err):
			fmt.Println(tr("pair.tokenInvalid"))
		default:
			fmt.Println(tr("pair.serverDown", "err", err))
		}
	}
	serverURL := c.ServerURL
	if *server != "" {
		if serverURL, err = config.NormalizeServerURL(*server); err != nil {
			return err
		}
	}
	if serverURL == "" {
		return config.ErrNoServer
	}
	if *kind != "" && *kind != "desktop" && *kind != "server" {
		return errors.New(tr("pair.kindInvalid"))
	}
	ctx, cancel := signalContext()
	defer cancel()
	client := api.New(serverURL, "")
	req := pairing.Request(c, *name, *kind)
	start, err := client.Pair(ctx, req)
	if err != nil {
		return fmt.Errorf("%s: %w", tr("pair.failed", "url", serverURL), err)
	}
	fmt.Println()
	fmt.Println(tr("pair.title"))
	fmt.Println("  " + strings.Repeat("─", utf8.RuneCountInString(strings.TrimSpace(tr("pair.title")))))
	link, linkOK := pairing.SafeLink(serverURL, start.URL)
	fmt.Println(tr("pair.code", "code", pairing.Printable(start.Code)))
	if linkOK {
		fmt.Println(tr("pair.link", "link", link))
	}
	fmt.Println(tr("pair.validUntil", "time", start.ExpiresAt.Local().Format("15:04")) + "\n")
	fmt.Println(tr("pair.confirmHint"))
	if platform.HasDesktop() && !*noBrowser && linkOK {
		if u := pairing.BrowserURL(link); platform.OpenURL(u) == nil {
			if u != link {
				fmt.Println(tr("pair.openedPage"))
			} else {
				fmt.Println(tr("pair.openedLink"))
			}
		}
	}
	fmt.Println("\n" + tr("pair.waiting"))
	res, err := pairing.Wait(ctx, client, start)
	if err != nil {
		if errors.Is(err, context.Canceled) {
			return exitError{code: 130, msg: tr("cli.aborted")}
		}
		return err
	}
	if err := pairing.Save(st, serverURL, req.Name, req.Kind, res); err != nil {
		return fmt.Errorf("%s: %w", tr("pair.saveToken"), err)
	}
	who := ""
	if res.User != nil {
		who = tr("pair.withAccount", "email", res.User.Email)
	}
	fmt.Println("\n" + tr("pair.done", "who", pairing.Printable(who), "name", req.Name, "kind", kindName(req.Kind)))
	if req.Kind == config.KindServer {
		// Polder startet bei neuen Servern keine Sicherung mit Standardeinstellungen (Kundenverkehr, große Daten)
		fmt.Println(tr("pair.serverNote1"))
		fmt.Println(tr("pair.serverNote2"))
	}
	if service.Running() {
		fmt.Println(tr("pair.serviceTakesOver"))
	} else {
		fmt.Println(tr("pair.installHint"))
	}
	return nil
}

// cmdRun führt den Dienst aus (Vordergrund, systemd, launchd oder Windows-Dienst).
func cmdRun(args []string) error {
	fs := newFlags("run", "run [--service]")
	_ = fs.Bool("service", false, tr("run.flagService"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	if service.IsWindowsService() {
		return service.RunWindowsService(func(stop <-chan struct{}) error {
			ctx, cancel := context.WithCancel(context.Background())
			go func() { <-stop; cancel() }()
			return runAgent(ctx, true)
		})
	}
	ctx, cancel := signalContext()
	defer cancel()
	return runAgent(ctx, false)
}

func runAgent(ctx context.Context, quiet bool) error {
	st := store()
	if err := st.Dirs.Ensure(); err != nil {
		return errors.New(tr("run.dirs", "dir", st.Dirs.Config, "err", err))
	}
	c, err := st.EnsureSaved()
	if err != nil {
		return err
	}
	log, closer := logging.Setup(st.Dirs.Log, c.Debug, quiet)
	defer closer.Close()
	if os.Getenv("INVOCATION_ID") == "" {
		// Windows-Dienst, launchd, Vordergrund: Priorität selbst senken (Kindprozesse erben sie); unter
		// systemd gilt die Unit (Nice, IOSchedulingClass – auch eigene Werte per Drop-in)
		if err := loadguard.LowerPriority(); err != nil {
			log.Debug("priority not lowered", "err", err)
		}
	}
	a := agent.New(st, log)

	if !c.LocalAPI.Disabled {
		tok, err := st.EnsureLocalAPIToken(c)
		if err != nil {
			log.Error("local API token not writable", "err", err)
			return err
		}
		// Läuft schon ein Agent, ist der Port belegt → nicht doppelt sichern.
		ln, err := net.Listen("tcp", c.LocalAPI.Addr)
		if err != nil {
			if errors.Is(err, syscall.EADDRINUSE) || strings.Contains(err.Error(), "address already in use") ||
				strings.Contains(err.Error(), "Only one usage") {
				return errors.New(tr("run.alreadyRunning", "addr", c.LocalAPI.Addr))
			}
			return err
		}
		ln.Close()
		srv := localapi.New(a, tok, log)
		go func() {
			for {
				err := srv.ListenAndServe(ctx, c.LocalAPI.Addr)
				if ctx.Err() != nil {
					return
				}
				log.Error("local API stopped - restarting in 10 s", "err", err)
				select {
				case <-ctx.Done():
					return
				case <-time.After(10 * time.Second):
				}
			}
		}()
	}
	// Zugangsdateien eines abgebrochenen Datenbank-Dumps (laufende Dumps sind jünger)
	databases.CleanTmp(filepath.Join(st.Dirs.Data, "db-tmp"), time.Hour)
	_, _ = st.Token() // prüft auch die Rechte der Token-Datei
	for _, q := range st.Quarantined() {
		log.Error("unprotected file in the configuration directory set aside", "file", q)
	}
	err = a.Run(ctx)
	if err != nil {
		log.Error("agent stopped with an error", "err", err)
	}
	_ = os.Stdout.Sync()
	return err
}
