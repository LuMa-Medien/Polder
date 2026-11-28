package databases

import (
	"fmt"
	"strings"
)

// Tag aller Datenbank-Snapshots; GlobalsName ist die Datei mit Rollen/Benutzern einer Instanz.
const (
	Tag         = "luma-db"
	GlobalsName = "_globals"
)

// EncodeName kodiert einen Datenbanknamen für Snapshot-Pfad und Tag: „%“, „/“, „\“, „,“ (Tag-Trenner von
// restic), Steuerzeichen und ein führendes „_“ oder „.“ als %XX. So bleibt der Pfad eine einzelne Datei,
// „_globals“ eindeutig und der Server kann den Namen zurückgewinnen (rawurldecode).
func EncodeName(name string) string {
	var b strings.Builder
	for i := 0; i < len(name); i++ {
		c := name[i]
		if c == '%' || c == '/' || c == '\\' || c == ',' || c < 0x20 || c == 0x7f || (i == 0 && (c == '_' || c == '.')) {
			fmt.Fprintf(&b, "%%%02X", c)
			continue
		}
		b.WriteByte(c)
	}
	return b.String()
}

// DumpPath ist der Pfad im Snapshot: /luma-db/<instance>/<database>.sql (database kodiert).
func DumpPath(instance, database string) string {
	return "/luma-db/" + instance + "/" + EncodeName(database) + ".sql"
}

// GlobalsPath ist der Pfad der Rollen/Benutzer einer Instanz.
func GlobalsPath(instance string) string {
	return "/luma-db/" + instance + "/" + GlobalsName + ".sql"
}

// FlatPath ist der Ausweichname ohne Ordner (/luma-db_<instance>_<database>.sql) für restic 0.18.0, das
// --stdin-filename mit Ordnern nicht speichern kann (restic #5324). Der Server bildet ihn über den Tag auf den
// dokumentierten Pfad ab; für die Aufbewahrung zählt nur, dass der Pfad je Datenbank eindeutig ist.
func FlatPath(path string) string {
	return "/" + strings.ReplaceAll(strings.TrimPrefix(path, "/"), "/", "_")
}

// DumpTag ist der Tag „db:<instance>/<database>“ (database kodiert, _globals unkodiert).
func DumpTag(instance, encoded string) string {
	return "db:" + instance + "/" + encoded
}
