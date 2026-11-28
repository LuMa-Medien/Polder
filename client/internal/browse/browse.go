// Package browse beantwortet Anfragen der Ordnerauswahl im Web (docs/API.md „Ordnerauswahl“):
// Unterordner eines Pfads auf diesem Gerät, nur Ordner (keine Dateien, keine Inhalte), ohne
// symbolischen Links zu folgen. Jeder Eintrag sagt, ob er unter die eingebauten Ausschlüsse fällt
// (gleiche Muster und gleiche Auswertung wie beim Backup) und ob er ein Mountpunkt ist.
package browse

import (
	"context"
	"errors"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/excludes"
	"github.com/LuMa-Medien/polder/client/internal/platform"
)

// Grenzen der Antwort (Server: höchstens 5000 Einträge, Namen ≤ 255 Zeichen, Pfade ≤ 4096
// Zeichen, Body ≤ 2 MB).
const (
	MaxEntries    = 5000
	MaxNameRunes  = 255
	MaxPathRunes  = 4096
	MaxBodyBytes  = 1_800_000
	probeLimit    = 256
	entryOverhead = 140 // JSON-Gerüst eines Eintrags (Schlüssel, Typ, Wahrheitswerte)
)

// Dateisysteme im Netz bzw. über FUSE: hasChildren wird dort nicht geprüft (kann hängen).
var remoteFS = map[string]bool{
	"nfs": true, "nfs4": true, "cifs": true, "smb3": true, "smbfs": true, "sshfs": true, "9p": true,
	"davfs": true, "fuse.sshfs": true, "fuse.rclone": true, "afpfs": true, "ceph": true, "glusterfs": true,
}

// Options beschreiben das Gerät.
type Options struct {
	// Platform: windows | macos | linux
	Platform string
	// Excludes: eingebaute Ausschlüsse wie beim Backup (excludes.Defaults + Agent-Verzeichnisse).
	Excludes []string
	// Roots: Sicherungswurzeln bei scope=computer (backup.ComputerPaths). Ordner außerhalb
	// (und nicht darüber) werden ohne ausdrückliche Auswahl nicht gesichert.
	Roots []string
	// Drives liefert die Laufwerke (Windows, Pfad „C:\“).
	Drives func() []string
	// Mounts: Mountpunkt → Dateisystemtyp (Linux, aus /proc/self/mounts).
	Mounts map[string]string
	// Deadline für das Prüfen von hasChildren (danach wird „true“ angenommen).
	ProbeBudget time.Duration
}

// Fehlertexte für die Antwort.
var (
	errNotFound   = errors.New("Ordner nicht gefunden")
	errDenied     = errors.New("Zugriff verweigert")
	errNotDir     = errors.New("Kein Ordner")
	errSymlink    = errors.New("Symbolische Links werden nicht verfolgt")
	errNotAbsPath = errors.New("Absoluter Pfad erwartet")
)

// List beantwortet eine Anfrage: path "" = Wurzeln (Windows: Laufwerke, sonst „/“).
func List(ctx context.Context, path string, o Options) api.BrowseResult {
	l := &lister{o: o, windows: o.Platform == "windows", matcher: excludes.NewMatcher(o.Excludes, o.Platform == "windows")}
	budget := o.ProbeBudget
	if budget <= 0 {
		budget = 20 * time.Second
	}
	l.probeUntil = time.Now().Add(budget)
	l.ctx = ctx
	if path == "" && l.windows {
		return l.drives()
	}
	if path == "" {
		path = "/"
	}
	dir, err := l.clean(path)
	if err != nil {
		return errResult(err)
	}
	return l.list(dir)
}

type lister struct {
	o          Options
	windows    bool
	matcher    *excludes.Matcher
	probeUntil time.Time
	ctx        context.Context
}

func errResult(err error) api.BrowseResult {
	msg := err.Error()
	return api.BrowseResult{Entries: []api.BrowseEntry{}, Error: &msg}
}

// clean prüft und normalisiert den angefragten Pfad. Windows: nur Laufwerkspfade „C:\…“ – UNC- und
// Gerätepfade (\\host\share, \\?\…) lehnt der Agent ab: der Dienst würde sich als Computerkonto bei einem
// vom Server bestimmten Rechner anmelden.
func (l *lister) clean(p string) (string, error) {
	if l.windows {
		p = strings.ReplaceAll(p, "/", `\`)
		if !platform.IsLocalAbs("windows", p) {
			return "", errNotAbsPath
		}
		c := filepath.Clean(p)
		if len(c) == 2 && c[1] == ':' { // „C:“ → Wurzel des Laufwerks
			c += `\`
		}
		return c, nil
	}
	if !platform.IsLocalAbs("linux", p) {
		return "", errNotAbsPath
	}
	return filepath.Clean(p), nil
}

func (l *lister) drives() api.BrowseResult {
	var drives []string
	if l.o.Drives != nil {
		drives = l.o.Drives()
	}
	res := api.BrowseResult{Entries: []api.BrowseEntry{}}
	for _, d := range drives {
		name := strings.TrimRight(d, `\/`)
		if name == "" {
			name = d
		}
		e := api.BrowseEntry{Name: name, Path: d, Type: "drive", HasChildren: l.hasChildren(d, false)}
		l.classify(&e)
		res.Entries = append(res.Entries, e)
	}
	return res
}

func (l *lister) list(dir string) api.BrowseResult {
	fi, err := os.Lstat(dir)
	switch {
	case err != nil:
		return errResult(describe(err))
	case fi.Mode()&fs.ModeSymlink != 0:
		return errResult(errSymlink)
	case !fi.IsDir():
		return errResult(errNotDir)
	}
	f, err := os.Open(dir)
	if err != nil {
		return errResult(describe(err))
	}
	defer f.Close()
	parentDev, parentDevOK := deviceID(fi)

	res := api.BrowseResult{Entries: []api.BrowseEntry{}}
	var entries []api.BrowseEntry
	for {
		batch, rerr := f.ReadDir(1024)
		for _, d := range batch {
			if !isDir(d) {
				continue
			}
			name := d.Name()
			p := filepath.Join(dir, name)
			if !validName(name) || utf8.RuneCountInString(p) > MaxPathRunes || !utf8.ValidString(p) {
				continue
			}
			if len(entries) >= MaxEntries {
				res.Truncated = true
				break
			}
			entries = append(entries, api.BrowseEntry{Name: name, Path: p, Type: "dir"})
		}
		if res.Truncated || rerr != nil {
			if rerr != nil && !errors.Is(rerr, io.EOF) && len(entries) == 0 {
				return errResult(describe(rerr))
			}
			break
		}
	}
	sort.Slice(entries, func(i, j int) bool {
		a, b := strings.ToLower(entries[i].Name), strings.ToLower(entries[j].Name)
		if a != b {
			return a < b
		}
		return entries[i].Name < entries[j].Name
	})
	size := 0
	for i := range entries {
		e := &entries[i]
		size += len(e.Name) + len(e.Path) + entryOverhead
		if size > MaxBodyBytes {
			res.Truncated = true
			break
		}
		remote := false
		if fstype, ok := l.o.Mounts[e.Path]; ok {
			e.Type = "mount"
			remote = remoteFS[fstype] || strings.HasPrefix(fstype, "fuse")
		} else if l.o.Platform == "macos" && dir != "/" && parentDevOK {
			// macOS: andere Volumes (unter „/“ liegen nur Firmlinks des Daten-Volumes)
			if cfi, err := os.Lstat(e.Path); err == nil {
				if dev, ok := deviceID(cfi); ok && dev != parentDev {
					e.Type = "mount"
				}
			}
		}
		e.HasChildren = l.hasChildren(e.Path, remote)
		l.classify(e)
		res.Entries = append(res.Entries, *e)
	}
	return res
}

// isDir: echte Ordner (keine symbolischen Links, keine Junctions; Windows meldet Junctions nicht als Ordner).
func isDir(d fs.DirEntry) bool {
	t := d.Type()
	return t.IsDir() && t&fs.ModeSymlink == 0
}

// validName: Namen, die sich unverändert als JSON übertragen lassen (gültiges UTF-8, ohne
// Steuerzeichen, höchstens MaxNameRunes Zeichen).
func validName(n string) bool {
	if n == "" || !utf8.ValidString(n) || utf8.RuneCountInString(n) > MaxNameRunes {
		return false
	}
	for _, r := range n {
		if unicode.IsControl(r) {
			return false
		}
	}
	return true
}

// hasChildren: höchstens ein ReadDir mit Grenze. Ohne Ordner unter den ersten probeLimit Einträgen
// gilt: weniger Einträge → keine Unterordner, sonst unbekannt → true. Nicht lesbar → true (der
// Nutzer sieht den Fehler beim Aufklappen).
func (l *lister) hasChildren(p string, remote bool) bool {
	if remote || time.Now().After(l.probeUntil) || l.ctx.Err() != nil {
		return true
	}
	f, err := os.Open(p)
	if err != nil {
		return true
	}
	defer f.Close()
	list, err := f.ReadDir(probeLimit)
	for _, d := range list {
		if isDir(d) {
			return true
		}
	}
	if err != nil && !errors.Is(err, io.EOF) {
		return true
	}
	return len(list) >= probeLimit
}

// classify setzt defaultExcluded/excludeReason: eingebaute Ausschlüsse (wie beim Backup), andere
// Dateisysteme, die das Backup nicht umfasst, und Ordner außerhalb der Sicherungswurzeln.
func (l *lister) classify(e *api.BrowseEntry) {
	reason := ""
	if ok, by := l.matcher.Match(e.Path); ok {
		reason = excludes.Reason(by)
	} else if e.Type == "mount" && !l.isRoot(e.Path) {
		reason = "mount"
	} else if len(l.o.Roots) > 0 && !l.coveredByRoots(e.Path) {
		reason = "system"
	}
	if reason != "" {
		e.DefaultExcluded = true
		e.ExcludeReason = &reason
	}
}

func (l *lister) norm(p string) string {
	if l.windows {
		p = strings.ToLower(filepath.Clean(strings.ReplaceAll(p, "/", `\`)))
	} else {
		p = filepath.Clean(p)
	}
	return p
}

func (l *lister) isRoot(p string) bool {
	p = l.norm(p)
	for _, r := range l.o.Roots {
		if l.norm(r) == p {
			return true
		}
	}
	return false
}

// coveredByRoots: p liegt in einer Wurzel oder darüber (enthält eine Wurzel).
func (l *lister) coveredByRoots(p string) bool {
	p = l.norm(p)
	for _, r := range l.o.Roots {
		r = l.norm(r)
		if inside(p, r, l.windows) || inside(r, p, l.windows) {
			return true
		}
	}
	return false
}

func inside(p, dir string, windows bool) bool {
	sep := "/"
	if windows {
		sep = `\`
	}
	return p == dir || strings.HasPrefix(p, strings.TrimSuffix(dir, sep)+sep)
}

func describe(err error) error {
	switch {
	case errors.Is(err, fs.ErrNotExist):
		return errNotFound
	case errors.Is(err, fs.ErrPermission):
		return errDenied
	}
	return err
}

// LinuxMounts liest die Mountpunkte (Pfad → Dateisystemtyp) aus /proc/self/mounts.
func LinuxMounts() map[string]string {
	b, err := os.ReadFile("/proc/self/mounts")
	if err != nil {
		return nil
	}
	return ParseMounts(string(b))
}

// ParseMounts wertet den Inhalt von /proc/self/mounts aus (spätere Einträge überdecken frühere).
func ParseMounts(s string) map[string]string {
	out := map[string]string{}
	for _, line := range strings.Split(s, "\n") {
		f := strings.Fields(line)
		if len(f) < 3 {
			continue
		}
		out[unescapeMount(f[1])] = f[2]
	}
	return out
}

// unescapeMount dekodiert Oktal-Escapes (\040 für Leerzeichen).
func unescapeMount(s string) string {
	if !strings.Contains(s, `\`) {
		return s
	}
	var b strings.Builder
	for i := 0; i < len(s); i++ {
		if s[i] == '\\' && i+3 < len(s) && isOct(s[i+1]) && isOct(s[i+2]) && isOct(s[i+3]) {
			b.WriteByte((s[i+1]-'0')<<6 | (s[i+2]-'0')<<3 | (s[i+3] - '0'))
			i += 3
			continue
		}
		b.WriteByte(s[i])
	}
	return b.String()
}

func isOct(c byte) bool { return c >= '0' && c <= '7' }
