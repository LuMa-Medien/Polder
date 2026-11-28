// polder-agent – Backup, Wiederherstellung und Datei-Sync für Polder.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/config"
	"github.com/LuMa-Medien/polder/client/internal/i18n"
	"github.com/LuMa-Medien/polder/client/internal/localapi"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// usage liefert den Hilfetext in der eingestellten Sprache (Befehle und Optionen bleiben englisch).
func usage() string { return i18n.T("cli.usage") }

func main() {
	argv, langFlag := extractLang(os.Args[1:])
	setupLanguage(langFlag)
	if len(argv) < 1 {
		fmt.Fprint(os.Stderr, usage())
		os.Exit(2)
	}
	cmd, args := argv[0], argv[1:]
	var err error
	switch cmd {
	case "pair":
		err = cmdPair(args)
	case "run":
		err = cmdRun(args)
	case "status":
		err = cmdStatus(args)
	case "backup":
		err = cmdBackup(args)
	case "snapshots":
		err = cmdSnapshots(args)
	case "ls":
		err = cmdLs(args)
	case "restore":
		err = cmdRestore(args)
	case "sync":
		err = cmdSync(args)
	case "kind":
		err = cmdKind(args)
	case "install-service":
		err = cmdInstallService(args)
	case "uninstall-service":
		err = cmdUninstallService(args)
	case "logs":
		err = cmdLogs(args)
	case "db-dump":
		err = cmdDBDump(args)
	case "db-scan":
		err = cmdDBScan(args)
	case "version", "--version", "-v":
		err = cmdVersion(args)
	case "help", "--help", "-h":
		fmt.Print(usage())
	default:
		fmt.Fprintf(os.Stderr, "%s\n\n%s", i18n.T("cli.unknownCommand", "cmd", cmd), usage())
		os.Exit(2)
	}
	if err != nil {
		var ee exitError
		if errors.As(err, &ee) {
			if ee.msg != "" {
				fmt.Fprintln(os.Stderr, ee.msg)
			}
			os.Exit(ee.code)
		}
		if errors.Is(err, flag.ErrHelp) {
			os.Exit(0)
		}
		fmt.Fprintln(os.Stderr, i18n.T("cli.errorPrefix"), err)
		os.Exit(1)
	}
}

// exitError beendet mit einem bestimmten Code.
type exitError struct {
	code int
	msg  string
}

func (e exitError) Error() string { return e.msg }

// newFlags erzeugt einen FlagSet mit übersetzter Hilfe.
func newFlags(name, help string) *flag.FlagSet {
	fs := flag.NewFlagSet(name, flag.ContinueOnError)
	fs.Usage = func() {
		fmt.Fprintf(fs.Output(), "%s\n\n", i18n.T("cli.usageLine", "help", help))
		fs.PrintDefaults()
	}
	return fs
}

// multiFlag erlaubt mehrfache Angaben (--path a --path b).
type multiFlag []string

func (m *multiFlag) String() string     { return strings.Join(*m, ",") }
func (m *multiFlag) Set(v string) error { *m = append(*m, v); return nil }

func store() *config.Store { return config.NewStore(platform.DefaultDirs()) }

// signalContext endet bei Strg+C/SIGTERM.
func signalContext() (context.Context, context.CancelFunc) {
	return signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
}

// quietLogger protokolliert nur in die Datei (Kommandozeile zeigt eigene Ausgaben).
func quietLogger(st *config.Store) (*slog.Logger, io.Closer) {
	if err := os.MkdirAll(st.Dirs.Log, 0o750); err != nil {
		return slog.New(slog.NewTextHandler(io.Discard, nil)), io.NopCloser(nil)
	}
	return loggingSetup(st.Dirs.Log, false, true)
}

// localClient liefert einen Client für den laufenden Dienst (nil, wenn nicht erreichbar).
func localClient(ctx context.Context) *localapi.Client {
	st := store()
	c, err := st.Load()
	if err != nil || c.LocalAPI.Disabled {
		return nil
	}
	tok, err := st.ReadLocalAPIToken()
	if err != nil || tok == "" {
		return nil
	}
	cl := localapi.NewClient(c.LocalAPI.Addr, tok)
	cl.HTTP.Timeout = 5 * time.Second
	var out map[string]any
	if err := cl.Do(ctx, "GET", "/v1/status", nil, &out); err != nil {
		return nil
	}
	cl.HTTP.Timeout = 2 * time.Minute
	return cl
}

// requireRoot prüft Administratorrechte (Token und Konfiguration sind geschützt).
func requireRoot() error {
	if os.Getenv(platform.EnvHome) != "" || platform.IsElevated() {
		return nil
	}
	return errors.New(i18n.T("cli.needRoot"))
}

func human(n int64) string {
	const unit = 1024
	if n < unit {
		return fmt.Sprintf("%d B", n)
	}
	div, exp := int64(unit), 0
	for m := n / unit; m >= unit; m /= unit {
		div *= unit
		exp++
	}
	v := fmt.Sprintf("%.1f %ciB", float64(n)/float64(div), "KMGTPE"[exp])
	if i18n.Current() == i18n.DE {
		v = strings.ReplaceAll(v, ".", ",")
	}
	return v
}

func fmtTime(t *time.Time) string {
	if t == nil || t.IsZero() {
		return "–"
	}
	if i18n.Current() == i18n.DE {
		return t.Local().Format("02.01.2006 15:04")
	}
	return t.Local().Format("2006-01-02 15:04")
}
