package filesync

import (
	"database/sql"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	_ "modernc.org/sqlite" // reines Go, kein CGO
)

// baseEntry ist der zuletzt abgeglichene Stand eines Pfads (gemeinsamer Vorfahr im
// Drei-Wege-Abgleich).
type baseEntry struct {
	Path      string
	Kind      string // file | folder
	NodeID    string
	VersionID string
	SHA256    string
	Size      int64
	MTime     int64 // lokale Änderungszeit (ns) beim Abgleich
}

// remoteNode ist ein Knoten des Fern-Ordners (Spiegel aus /files/changes).
type remoteNode struct {
	ID         string
	ParentID   string
	Name       string
	Kind       string
	VersionID  string
	SHA256     string
	Size       int64
	ModifiedAt time.Time
}

// hashEntry merkt sich den SHA-256 einer lokalen Datei bei gegebener Größe/mtime.
type hashEntry struct {
	Size  int64
	MTime int64
	SHA   string
}

// stateDB ist die SQLite-Datei eines Sync-Paars.
type stateDB struct {
	db *sql.DB
}

const schema = `
CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS base (
  path TEXT PRIMARY KEY, kind TEXT NOT NULL, node_id TEXT NOT NULL, version_id TEXT NOT NULL,
  sha256 TEXT NOT NULL, size INTEGER NOT NULL, mtime INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS remote (
  node_id TEXT PRIMARY KEY, parent_id TEXT NOT NULL, name TEXT NOT NULL, kind TEXT NOT NULL,
  version_id TEXT NOT NULL, sha256 TEXT NOT NULL, size INTEGER NOT NULL, modified_at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS hashes (path TEXT PRIMARY KEY, size INTEGER NOT NULL, mtime INTEGER NOT NULL, sha256 TEXT NOT NULL);
`

func openState(path string) (*stateDB, error) {
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}
	db, err := sql.Open("sqlite", "file:"+filepath.ToSlash(path)+"?_pragma=busy_timeout(5000)&_pragma=journal_mode(WAL)&_pragma=synchronous(NORMAL)")
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(1)
	if _, err := db.Exec(schema); err != nil {
		db.Close()
		return nil, fmt.Errorf("Sync-Datenbank %s: %w", path, err)
	}
	return &stateDB{db: db}, nil
}

func (s *stateDB) Close() error { return s.db.Close() }

// HasState meldet, ob im Datenverzeichnis Zustandsdateien von Sync-Paaren liegen (auf diesem Gerät liefen
// schon Sync-Ordner).
func HasState(dataDir string) bool {
	m, err := filepath.Glob(filepath.Join(dataDir, "sync", "*.db"))
	return err == nil && len(m) > 0
}

// StateMatches meldet für die einmalige Übernahme bestehender Paare in die lokalen Freigaben, ob ein Paar auf
// diesem Gerät mit diesem Zielordner und diesem lokalen Ordner lief (Zustandsdatei im Datenverzeichnis des
// Agents – die kann nur der Agent selbst angelegt haben): meta remote_root muss passen und local_root ebenso.
// Ältere Zustandsdateien haben kein local_root; dann muss der lokale Ordner existieren und schon abgeglichene
// Dateien enthalten (Größe und Änderungszeit wie im gespeicherten Stand).
func StateMatches(dataDir, id, remoteRoot, localPath string) bool {
	p := DBPath(dataDir, id)
	if fi, err := os.Lstat(p); err != nil || !fi.Mode().IsRegular() {
		return false
	}
	db, err := openState(p)
	if err != nil {
		return false
	}
	defer db.Close()
	if v, _ := db.getMeta("remote_root"); v == "" || v != remoteRoot {
		return false
	}
	ci := runtime.GOOS == "windows" || runtime.GOOS == "darwin"
	if v, _ := db.getMeta("local_root"); v != "" {
		return sameRoot(v, localPath, ci)
	}
	return indexedFilesPresent(db, localPath)
}

// indexedFilesPresent: Liegen im Ordner Dateien aus dem gespeicherten Stand (mindestens die Hälfte der
// geprüften, höchstens 50)?
func indexedFilesPresent(db *stateDB, root string) bool {
	if fi, err := os.Stat(root); err != nil || !fi.IsDir() {
		return false
	}
	rows, err := db.db.Query(`SELECT path, size, mtime FROM base WHERE kind = 'file' ORDER BY path LIMIT 50`)
	if err != nil {
		return false
	}
	defer rows.Close()
	checked, found := 0, 0
	for rows.Next() {
		var key string
		var size, mtime int64
		if err := rows.Scan(&key, &size, &mtime); err != nil {
			return false
		}
		checked++
		if l, err := statLocal(key, osPathFor(root, key)); err == nil && l != nil && l.Kind == "file" && l.Size == size && l.MTime == mtime {
			found++
		}
	}
	return rows.Err() == nil && found > 0 && found*2 >= checked
}

// sameRoot vergleicht zwei lokale Ordner (bereinigt, ggf. ohne Groß-/Kleinschreibung).
func sameRoot(a, b string, caseInsensitive bool) bool {
	a, b = filepath.Clean(a), filepath.Clean(b)
	if caseInsensitive {
		return strings.EqualFold(a, b)
	}
	return a == b
}

func (s *stateDB) getMeta(key string) (string, error) {
	var v string
	err := s.db.QueryRow(`SELECT value FROM meta WHERE key = ?`, key).Scan(&v)
	if err == sql.ErrNoRows {
		return "", nil
	}
	return v, err
}

func (s *stateDB) setMeta(key, value string) error {
	_, err := s.db.Exec(`INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value`, key, value)
	return err
}

func (s *stateDB) loadBase() (map[string]*baseEntry, error) {
	rows, err := s.db.Query(`SELECT path, kind, node_id, version_id, sha256, size, mtime FROM base`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := map[string]*baseEntry{}
	for rows.Next() {
		var b baseEntry
		if err := rows.Scan(&b.Path, &b.Kind, &b.NodeID, &b.VersionID, &b.SHA256, &b.Size, &b.MTime); err != nil {
			return nil, err
		}
		out[b.Path] = &b
	}
	return out, rows.Err()
}

func (s *stateDB) putBase(b *baseEntry) error {
	_, err := s.db.Exec(`INSERT INTO base (path, kind, node_id, version_id, sha256, size, mtime) VALUES (?, ?, ?, ?, ?, ?, ?)
		ON CONFLICT(path) DO UPDATE SET kind = excluded.kind, node_id = excluded.node_id, version_id = excluded.version_id,
		sha256 = excluded.sha256, size = excluded.size, mtime = excluded.mtime`,
		b.Path, b.Kind, b.NodeID, b.VersionID, b.SHA256, b.Size, b.MTime)
	return err
}

// deleteBaseTree löscht path und alles darunter.
func (s *stateDB) deleteBaseTree(path string) error {
	_, err := s.db.Exec(`DELETE FROM base WHERE path = ? OR substr(path, 1, ?) = ?`, path, len(path)+1, path+"/")
	return err
}

func (s *stateDB) loadRemote() (map[string]*remoteNode, error) {
	rows, err := s.db.Query(`SELECT node_id, parent_id, name, kind, version_id, sha256, size, modified_at FROM remote`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := map[string]*remoteNode{}
	for rows.Next() {
		var n remoteNode
		var mod int64
		if err := rows.Scan(&n.ID, &n.ParentID, &n.Name, &n.Kind, &n.VersionID, &n.SHA256, &n.Size, &mod); err != nil {
			return nil, err
		}
		n.ModifiedAt = time.Unix(0, mod).UTC()
		out[n.ID] = &n
	}
	return out, rows.Err()
}

// saveRemote schreibt Änderungen am Fern-Spiegel und den Cursor in einer Transaktion.
func (s *stateDB) saveRemote(upserts []*remoteNode, deletes []string, cursor string, replaceAll bool) error {
	tx, err := s.db.Begin()
	if err != nil {
		return err
	}
	defer tx.Rollback() //nolint:errcheck // nach Commit wirkungslos
	if replaceAll {
		if _, err := tx.Exec(`DELETE FROM remote`); err != nil {
			return err
		}
	}
	for _, id := range deletes {
		if _, err := tx.Exec(`DELETE FROM remote WHERE node_id = ?`, id); err != nil {
			return err
		}
	}
	for _, n := range upserts {
		if _, err := tx.Exec(`INSERT INTO remote (node_id, parent_id, name, kind, version_id, sha256, size, modified_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(node_id) DO UPDATE SET parent_id = excluded.parent_id,
			name = excluded.name, kind = excluded.kind, version_id = excluded.version_id, sha256 = excluded.sha256,
			size = excluded.size, modified_at = excluded.modified_at`,
			n.ID, n.ParentID, n.Name, n.Kind, n.VersionID, n.SHA256, n.Size, n.ModifiedAt.UnixNano()); err != nil {
			return err
		}
	}
	if _, err := tx.Exec(`INSERT INTO meta (key, value) VALUES ('cursor', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value`, cursor); err != nil {
		return err
	}
	return tx.Commit()
}

func (s *stateDB) loadHashes() (map[string]hashEntry, error) {
	rows, err := s.db.Query(`SELECT path, size, mtime, sha256 FROM hashes`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := map[string]hashEntry{}
	for rows.Next() {
		var p string
		var h hashEntry
		if err := rows.Scan(&p, &h.Size, &h.MTime, &h.SHA); err != nil {
			return nil, err
		}
		out[p] = h
	}
	return out, rows.Err()
}

func (s *stateDB) putHash(path string, h hashEntry) error {
	_, err := s.db.Exec(`INSERT INTO hashes (path, size, mtime, sha256) VALUES (?, ?, ?, ?)
		ON CONFLICT(path) DO UPDATE SET size = excluded.size, mtime = excluded.mtime, sha256 = excluded.sha256`,
		path, h.Size, h.MTime, h.SHA)
	return err
}

func (s *stateDB) pruneHashes(keep map[string]bool) error {
	rows, err := s.db.Query(`SELECT path FROM hashes`)
	if err != nil {
		return err
	}
	var drop []string
	for rows.Next() {
		var p string
		if err := rows.Scan(&p); err != nil {
			rows.Close()
			return err
		}
		if !keep[p] {
			drop = append(drop, p)
		}
	}
	rows.Close()
	for _, p := range drop {
		if _, err := s.db.Exec(`DELETE FROM hashes WHERE path = ?`, p); err != nil {
			return err
		}
	}
	return nil
}
