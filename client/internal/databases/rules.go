// Package databases sichert MySQL-, MariaDB- und PostgreSQL-Datenbanken (docs/API.md „Datenbanken“):
// Instanzen und Zugangsdaten erkennen, Bestand lesen (Information-Schema/pg_catalog), je Datenbank einen
// Dump als Strom an restic geben (restic backup --stdin-from-command polder-agent db-dump …).
//
// Grundsatz [E]: Der Agent liest Datenbanken nur. Erlaubt sind SELECT/SHOW auf Information-Schema bzw.
// pg_catalog in nur lesenden Transaktionen und die Dump-Programme im Konsistenz-Modus (mysqldump
// --single-transaction ohne Sperren und ohne FLUSH, pg_dump/pg_dumpall). Keine schreibenden Optionen,
// keine Hilfstabellen, kein SET GLOBAL, keine Wiederherstellung. Passwörter nie in Argumenten oder Logs.
package databases

import (
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Modi einer Tabelle bzw. Datenbank.
const (
	ModeFull      = "full"
	ModeStructure = "structure"
	ModeSkip      = "skip"
)

// dbTolerance: Eine Datenbank mit Intervall D bekommt Inhalt, wenn ihr letzter Inhalts-Dump mindestens
// D Tage minus diese Toleranz zurückliegt (Läufe beginnen nicht auf die Minute gleich).
const dbTolerance = 12 * time.Hour

// Plan ist das Ergebnis der Regelauflösung für eine Datenbank in diesem Lauf.
type Plan struct {
	Dump      bool     // überhaupt dumpen?
	Full      []string // Tabellen mit Struktur und Inhalt
	Structure []string // nur Struktur (Regel structure, Sichten, Intervall noch nicht erreicht)
	Skip      []string // gar nicht
	// Interval: Tabellen mit Intervall (Datenbank- oder Tabellenregel), die in diesem Lauf Inhalt bekommen
	Interval []string
}

// Table ist eine Tabelle aus dem Bestand (für die Planung genügen Name und Art).
type Table struct {
	Name string
	View bool
}

// ContentKey ist der Schlüssel in lastContentDump: „<instance>/<database>/<table>“.
func ContentKey(instance, database, table string) string {
	return instance + "/" + database + "/" + table
}

// InstanceEnabled: Dumps eingeschaltet und die Instanz nicht abgeschaltet (ohne Eintrag: eingeschaltet).
func InstanceEnabled(s api.DatabaseSettings, instance string) bool {
	if !s.Enabled {
		return false
	}
	if c, ok := s.Instances[instance]; ok && !c.Enabled {
		return false
	}
	return true
}

func findRule(s api.DatabaseSettings, instance, database string, table *string) *api.DatabaseRule {
	for i := range s.Rules {
		r := &s.Rules[i]
		if r.Instance != instance || r.Database != database {
			continue
		}
		if (table == nil && r.Table == nil) || (table != nil && r.Table != nil && *r.Table == *table) {
			return r
		}
	}
	return nil
}

func validMode(m string) bool { return m == ModeFull || m == ModeStructure || m == ModeSkip }

// DatabaseMode liefert den wirksamen Modus einer Datenbank und ihr Inhalts-Intervall D in Tagen
// (Datenbankregel → defaultMode; D = contentEveryDays der Datenbankregel bei full, sonst 1).
func DatabaseMode(s api.DatabaseSettings, instance, database string) (mode string, d int) {
	mode, d = s.DefaultMode, 1
	if !validMode(mode) {
		mode = ModeFull
	}
	if r := findRule(s, instance, database, nil); r != nil && validMode(r.Mode) {
		mode = r.Mode
		if r.Mode == ModeFull && r.ContentEveryDays != nil && *r.ContentEveryDays > 1 {
			d = *r.ContentEveryDays
		}
	}
	return mode, d
}

// PlanDatabase löst die Regeln für alle Tabellen einer Datenbank auf (docs/API.md „Datenbanken“):
//   - Modus je Tabelle: Tabellenregel → Datenbankregel → defaultMode; Sichten haben keinen Inhalt.
//   - Die Datenbank bekommt Inhalt, wenn D = 1 ist oder ihr letzter Inhalts-Dump (jüngster aller ihrer
//     Tabellen) mindestens D Tage (minus 12 h Toleranz) zurückliegt bzw. es noch keinen gibt.
//   - Tabellen ohne eigene Regel folgen der Datenbank. Eine Tabellenregel full ohne Intervall bekommt Inhalt
//     bei jedem Inhalts-Dump der Datenbank, mit Intervall T zusätzlich nur, wenn ihr letzter Inhalts-Dump
//     mindestens T − D/2 Tage zurückliegt. Ist die Datenbank selbst nicht full, gilt für Tabellenregeln D = 1.
//
// last enthält die letzten Inhalts-Dumps (Server und lokal zusammengeführt).
func PlanDatabase(s api.DatabaseSettings, instance, database string, tables []Table, last map[string]time.Time, now time.Time) Plan {
	dbMode, d := DatabaseMode(s, instance, database)
	dbContent := d == 1
	if !dbContent {
		var newest time.Time
		for _, t := range tables {
			if ts, ok := last[ContentKey(instance, database, t.Name)]; ok && ts.After(newest) {
				newest = ts
			}
		}
		dbContent = newest.IsZero() || now.Sub(newest) >= time.Duration(d)*24*time.Hour-dbTolerance
	}
	var p Plan
	for _, t := range tables {
		name := t.Name
		rule := findRule(s, instance, database, &name)
		mode := dbMode
		if rule != nil && validMode(rule.Mode) {
			mode = rule.Mode
		}
		if mode == ModeSkip {
			p.Skip = append(p.Skip, name)
			continue
		}
		if mode == ModeStructure || t.View {
			p.Structure = append(p.Structure, name)
			continue
		}
		content := dbContent
		interval := d > 1
		if rule != nil {
			dt := d
			if dbMode != ModeFull {
				dt, content = 1, true
			}
			if rule.ContentEveryDays != nil && *rule.ContentEveryDays > 1 {
				interval = true
				if ts, ok := last[ContentKey(instance, database, name)]; ok && content {
					min := time.Duration(*rule.ContentEveryDays)*24*time.Hour - time.Duration(dt)*12*time.Hour
					content = now.Sub(ts) >= min
				}
			}
		}
		if content {
			p.Full = append(p.Full, name)
			if interval {
				p.Interval = append(p.Interval, name)
			}
		} else {
			p.Structure = append(p.Structure, name)
		}
	}
	p.Dump = dbMode != ModeSkip || len(p.Full)+len(p.Structure) > 0
	return p
}
