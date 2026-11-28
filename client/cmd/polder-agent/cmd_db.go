package main

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"

	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// cmdDBDump ist der interne Unterbefehl, den restic für Datenbank-Dumps startet
// (restic backup --stdin-from-command polder-agent db-dump <Auftrag>): Er führt die Dump-Programme laut
// Auftrag nacheinander aus und schreibt ihre Ausgabe als einen Strom nach stdout.
func cmdDBDump(args []string) error {
	if len(args) != 1 {
		return exitError{code: 2, msg: tr("db.usage")}
	}
	ctx, cancel := signalContext()
	defer cancel()
	if err := databases.RunJob(ctx, databases.OSExec{}, args[0], os.Stdout); err != nil {
		if ctx.Err() != nil {
			return exitError{code: 130, msg: tr("db.cancelled")}
		}
		return exitError{code: 1, msg: tr("db.failed", "err", err.Error())}
	}
	return nil
}

// cmdDBScan erkennt die Datenbank-Instanzen dieses Rechners und zeigt den Bestand (nur lesend; ohne die im
// Web hinterlegten Zugangsdaten – die nutzt der Dienst).
func cmdDBScan(args []string) error {
	fs := newFlags("db-scan", "db-scan [--json]")
	asJSON := fs.Bool("json", false, tr("db.flagJSON"))
	if err := fs.Parse(args); err != nil {
		return err
	}
	if err := requireRoot(); err != nil {
		return err
	}
	ctx, cancel := signalContext()
	defer cancel()
	st := store()
	det := &databases.Detector{Exec: databases.OSExec{}, TmpDir: filepath.Join(st.Dirs.Data, "db-tmp")}
	inv := (&databases.Backup{Detector: det}).Scan(ctx)
	if *asJSON {
		enc := json.NewEncoder(os.Stdout)
		enc.SetIndent("", "  ")
		return enc.Encode(inv)
	}
	if len(inv.Instances) == 0 {
		fmt.Println(tr("db.none"))
		return nil
	}
	for _, in := range inv.Instances {
		ver := ""
		if in.Version != nil {
			ver = " " + *in.Version
		}
		fmt.Println(tr("db.instance", "id", in.ID, "engine", in.Engine, "version", ver, "source", in.CredentialSource))
		if in.Error != nil {
			fmt.Println(tr("db.error", "text", *in.Error))
		}
		for _, db := range in.Databases {
			size := int64(0)
			if db.SizeBytes != nil {
				size = *db.SizeBytes
			}
			sys := ""
			if db.System {
				sys = tr("db.system")
			}
			fmt.Printf("  %-30s %10s  %d %s%s\n", db.Name, human(size), len(db.Tables), tr("db.tables"), sys)
		}
	}
	return nil
}
