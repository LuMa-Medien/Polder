package serverops

import (
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
)

// Webserver-Konfiguration (nur lesen): Zertifikats- und Schlüsselpfade, Servernamen der Blöcke und
// Fehlerprotokolle. Aktiv ist nur, was der Webserver lädt (siehe tls.go); die übrigen Dateien unter
// /etc/nginx bzw. /etc/apache2 (z. B. sites-available ohne Link) werden nur gelesen, um zu zeigen, wo ein
// gemeldetes Zertifikat außerdem noch eingetragen ist (usedIn mit active=false) – ihre Zertifikate zählen
// nicht. Schlüsseldateien werden nie geöffnet, nur ihre Pfade aus der Konfiguration verglichen.
const (
	maxUsedIn      = 50
	maxServerNames = 20
)

var (
	nginxCertRe     = regexp.MustCompile(`^\s*ssl_certificate\s+["']?([^"'\s;]+)["']?\s*;`)
	apacheCertRe    = regexp.MustCompile(`(?i)^\s*SSLCertificateFile\s+["']?([^"'\s]+)["']?`)
	nginxKeyRe      = regexp.MustCompile(`^\s*ssl_certificate_key\s+["']?([^"'\s;]+)["']?\s*;`)
	apacheKeyRe     = regexp.MustCompile(`(?i)^\s*SSLCertificateKeyFile\s+["']?([^"'\s]+)["']?`)
	nginxIncludeRe  = regexp.MustCompile(`^\s*include\s+["']?([^"'\s;]+)["']?\s*;`)
	apacheIncludeRe = regexp.MustCompile(`(?i)^\s*Include(?:Optional)?\s+["']?([^"'\s]+)["']?`)
	nginxErrLogRe   = regexp.MustCompile(`^\s*error_log\s+["']?([^"'\s;]+)["']?`)
	apacheErrLogRe  = regexp.MustCompile(`(?i)^\s*ErrorLog\s+["']?([^"'\s]+)["']?`)
	nginxNamesRe    = regexp.MustCompile(`^\s*server_name\s+([^;]*);`)
	apacheNamesRe   = regexp.MustCompile(`(?i)^\s*Server(?:Name|Alias)\s+(.+)$`)
	apacheVhostRe   = regexp.MustCompile(`(?i)^\s*<VirtualHost[\s>]`)
	apacheVhostEnd  = regexp.MustCompile(`(?i)^\s*</VirtualHost\s*>`)
	// keyFileRe: Pfade, die nach privatem Schlüssel aussehen, werden nie als Zertifikat geöffnet (Fehlkonfiguration)
	keyFileRe = regexp.MustCompile(`(?i)(^privkey[^/]*\.pem$|\.key$)`)
)

// webServer beschreibt, wie die Konfiguration eines Webservers gelesen wird.
type webServer struct {
	name                                      string // nginx | apache2 (Wert von usedBy bzw. source)
	dir                                       string
	certRe, keyRe, includeRe, errLogRe, names *regexp.Regexp
	// start: Einstiegsdateien bzw. Verzeichnisse (deren Dateien), relativ zu dir
	start []string
}

var webServers = []webServer{
	{"nginx", "/etc/nginx", nginxCertRe, nginxKeyRe, nginxIncludeRe, nginxErrLogRe, nginxNamesRe, []string{"nginx.conf"}},
	{"apache2", "/etc/apache2", apacheCertRe, apacheKeyRe, apacheIncludeRe, apacheErrLogRe, apacheNamesRe,
		[]string{"apache2.conf", "ports.conf", "conf-enabled", "mods-enabled", "sites-enabled"}},
}

// logFile ist ein Protokoll mit seiner Quelle (nginx | apache2 | php-fpm).
type logFile struct {
	path, source string
}

// confRef: ein Server-Block (bzw. die Direktiven außerhalb von Blöcken einer Datei), der Zertifikate oder
// Schlüssel einträgt. Pfade mit root davor, config ohne.
type confRef struct {
	server, config string
	names          []string
	active         bool
	certs, keys    []string
	// isTop: Direktiven außerhalb von Blöcken einer Datei (nicht in einen Block eingebunden)
	isTop bool
}

// webConf ist das Ergebnis der Durchsicht der Webserver-Konfiguration (Pfade mit root davor).
type webConf struct {
	certs     []string
	usedBy    map[string]map[string]bool
	refs      []confRef
	errorLogs []logFile
}

func (w *webConf) addCert(p, server string) {
	if p == "" || strings.Contains(p, "$") || keyFileRe.MatchString(filepath.Base(p)) {
		return
	}
	if w.usedBy[p] == nil {
		if len(w.certs) >= maxCertFiles {
			return
		}
		w.usedBy[p] = map[string]bool{}
		w.certs = append(w.certs, p)
	}
	if server != "" {
		w.usedBy[p][server] = true
	}
}

func (w *webConf) addErrorLog(p, source string) {
	if len(w.errorLogs) >= maxErrorLogs {
		return
	}
	for _, l := range w.errorLogs {
		if l.path == p {
			return
		}
	}
	w.errorLogs = append(w.errorLogs, logFile{p, source})
}

// confScanner liest Konfigurationsdateien (insgesamt begrenzt) und merkt sich die gelesenen echten Pfade.
type confScanner struct {
	root   string
	files  int
	read   map[string]bool
	out    *webConf
	apache string // APACHE_LOG_DIR
}

// scanWebConf liest die aktive Konfiguration von nginx und Apache (und die Plesk-Verzeichnisse), danach die
// übrigen Dateien der Konfigurationsverzeichnisse als inaktiv.
func scanWebConf(root string) *webConf {
	s := &confScanner{root: root, read: map[string]bool{}, out: &webConf{usedBy: map[string]map[string]bool{}},
		apache: apacheLogDir(root)}
	for _, srv := range webServers {
		base := realDir(root + srv.dir)
		// Konfiguration eines Webservers, der gar nicht läuft (z. B. nginx bei Plesk nur mit Apache), ist nicht aktiv:
		// Plesk schreibt sie dann auch nicht mehr neu, sie verweist auf längst ersetzte Zertifikate
		if base == "" || !webServerRunning(root, srv.name) {
			continue
		}
		for _, st := range srv.start {
			s.readPath(srv, root+srv.dir+"/"+st, base, 0)
		}
		s.walk(srv, root+srv.dir+"/plesk.conf.d", base, true)
	}
	for _, srv := range webServers {
		if base := realDir(root + srv.dir); base != "" {
			s.walk(srv, root+srv.dir, base, false)
		}
	}
	return s.out
}

func realDir(p string) string {
	r, err := filepath.EvalSymlinks(p)
	if err != nil || !dirExists(r) {
		return ""
	}
	return r
}

func within(p, base string) bool {
	return p == base || strings.HasPrefix(p, base+string(filepath.Separator))
}

// readPath liest eine Datei bzw. die Dateien eines Verzeichnisses der aktiven Konfiguration. Links werden
// aufgelöst, das Ziel muss aber im Konfigurationsverzeichnis des Webservers liegen.
func (s *confScanner) readPath(srv webServer, p, base string, depth int) {
	s.readPathIn(srv, p, base, depth, nil)
}

func (s *confScanner) readPathIn(srv webServer, p, base string, depth int, parent *confRef) {
	if depth > maxIncludeDepth || s.files >= maxConfFiles {
		return
	}
	real, err := filepath.EvalSymlinks(p)
	if err != nil || !within(real, base) {
		return
	}
	fi, err := os.Stat(real)
	if err != nil {
		return
	}
	if fi.IsDir() {
		entries, err := os.ReadDir(real)
		if err != nil {
			return
		}
		for _, e := range entries {
			if !strings.HasPrefix(e.Name(), ".") {
				s.readPathIn(srv, filepath.Join(p, e.Name()), base, depth+1, parent)
			}
		}
		return
	}
	// eine Datei auf oberster Ebene nur einmal; innerhalb eines Blocks eingebunden (Schnipsel) je Block
	if parent == nil && s.read[real] {
		return
	}
	s.readFile(srv, real, strings.TrimPrefix(p, s.root), base, depth, true, parent)
}

// walk liest die Dateien unter dir, die noch nicht gelesen wurden: Plesk-Verzeichnisse aktiv (Links auf Dateien
// werden verfolgt, z. B. nach /var/www/vhosts/system/<Domain>/conf), sonst inaktiv (nur für usedIn). Ohne
// Includes, Symlink-Verzeichnisse nicht, Tiefe und Anzahl begrenzt.
func (s *confScanner) walk(srv webServer, dir, base string, active bool) {
	_ = filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil
		}
		if d.IsDir() {
			if rel, _ := filepath.Rel(dir, p); strings.Count(rel, string(filepath.Separator)) >= maxConfDepth {
				return filepath.SkipDir
			}
			return nil
		}
		if s.files >= maxConfFiles {
			return filepath.SkipAll
		}
		real, err := filepath.EvalSymlinks(p)
		if err != nil || s.read[real] {
			return nil
		}
		s.readFile(srv, real, strings.TrimPrefix(p, s.root), base, maxIncludeDepth, active, nil)
		return nil
	})
}

// readFile wertet eine Konfigurationsdatei aus. parent: Block, in den die Datei eingebunden ist (nil = eigene
// Datei auf oberster Ebene, Direktiven außerhalb von Blöcken gelten dann für die Datei).
func (s *confScanner) readFile(srv webServer, real, display, base string, depth int, active bool, parent *confRef) {
	s.read[real] = true
	b, err := readRegular(real, maxConfSize)
	if err != nil {
		return
	}
	s.files++
	top := parent
	if top == nil {
		top = &confRef{server: srv.name, config: display, active: active, isTop: true}
	}
	var block *confRef
	cur := func() *confRef {
		if block != nil {
			return block
		}
		return top
	}
	stmt := func(text string) { s.directive(srv, text, base, depth, active, cur()) }
	if srv.name == "nginx" {
		var stack []bool // je offenem Block: ist es ein server-Block?
		nginxTokens(b, func(kind byte, text string) {
			switch kind {
			case '{':
				isServer := text == "server"
				stack = append(stack, isServer)
				if isServer && block == nil {
					block = &confRef{server: srv.name, config: cur().config, active: active}
				}
			case '}':
				if len(stack) == 0 {
					return
				}
				isServer := stack[len(stack)-1]
				stack = stack[:len(stack)-1]
				if isServer && block != nil && !containsTrue(stack) {
					s.emit(block)
					block = nil
				}
			default:
				stmt(text + ";")
			}
		})
	} else {
		for _, line := range strings.Split(string(b), "\n") {
			switch {
			case apacheVhostRe.MatchString(line):
				if block != nil {
					s.emit(block)
				}
				block = &confRef{server: srv.name, config: cur().config, active: active}
			case apacheVhostEnd.MatchString(line):
				if block != nil {
					s.emit(block)
					block = nil
				}
			default:
				stmt(line)
			}
		}
	}
	if block != nil {
		s.emit(block)
	}
	if parent == nil {
		s.emit(top)
	}
}

func containsTrue(list []bool) bool {
	for _, v := range list {
		if v {
			return true
		}
	}
	return false
}

// directive wertet eine Direktive aus (Zertifikat, Schlüssel, Servernamen, Fehlerprotokoll, Include).
func (s *confScanner) directive(srv webServer, line, base string, depth int, active bool, ref *confRef) {
	if m := srv.certRe.FindStringSubmatch(line); m != nil {
		p := s.confPath(srv, m[1])
		if p == "" {
			return
		}
		ref.certs = append(ref.certs, p)
		if active {
			s.out.addCert(p, srv.name)
		}
		return
	}
	if m := srv.keyRe.FindStringSubmatch(line); m != nil {
		// nur der Pfad – Schlüsseldateien werden nie geöffnet
		if p := s.confPath(srv, m[1]); p != "" {
			ref.keys = append(ref.keys, p)
		}
		return
	}
	if m := srv.names.FindStringSubmatch(line); m != nil {
		for _, n := range strings.Fields(m[1]) {
			if len(ref.names) >= maxServerNames {
				break
			}
			if i := strings.Index(n, "://"); i >= 0 {
				n = n[i+3:]
			}
			if h := validHost(strings.TrimPrefix(n, ".")); h != "" && !contains(ref.names, h) {
				ref.names = append(ref.names, h)
			}
		}
		return
	}
	if !active {
		return
	}
	if m := srv.errLogRe.FindStringSubmatch(line); m != nil {
		if p := s.errorLogPath(srv, m[1]); p != "" {
			s.out.addErrorLog(s.root+p, srv.name)
		}
		return
	}
	if m := srv.includeRe.FindStringSubmatch(line); m != nil && depth < maxIncludeDepth && base != "" {
		inc := m[1]
		if strings.Contains(inc, "$") {
			return
		}
		if !filepath.IsAbs(inc) {
			inc = filepath.Join(srv.dir, inc)
		}
		matches, _ := filepath.Glob(s.root + filepath.Clean(inc))
		sort.Strings(matches)
		// innerhalb eines Server-Blocks gehört die eingebundene Datei zu diesem Block, sonst zu sich selbst
		parent := ref
		if ref.isTop {
			parent = nil
		}
		for _, mp := range matches {
			s.readPathIn(srv, mp, base, depth+1, parent)
		}
	}
}

// confPath: Pfad aus der Konfiguration (relativ zu dir aufgelöst) mit root davor; Variablen, engine:… → "".
func (s *confScanner) confPath(srv webServer, v string) string {
	if v == "" || strings.Contains(v, "$") || (!filepath.IsAbs(v) && strings.Contains(v, ":")) {
		return ""
	}
	if !filepath.IsAbs(v) {
		v = filepath.Join(srv.dir, v)
	}
	return s.root + filepath.Clean(v)
}

func (s *confScanner) emit(r *confRef) {
	if len(r.certs) == 0 && len(r.keys) == 0 {
		return
	}
	s.out.refs = append(s.out.refs, *r)
}

// nginxTokens zerlegt eine nginx-Konfiguration in Anweisungen: fn('{', Kopf) beim Öffnen eines Blocks, fn('}')
// beim Schließen, fn(';', Anweisung) sonst. Kommentare (#), Anführungszeichen und ${var} werden beachtet.
func nginxTokens(b []byte, fn func(kind byte, text string)) {
	var buf strings.Builder
	flush := func(kind byte) {
		t := strings.Join(strings.Fields(buf.String()), " ")
		buf.Reset()
		if kind != ';' || t != "" {
			fn(kind, t)
		}
	}
	for i := 0; i < len(b); i++ {
		ch := b[i]
		switch {
		case ch == '#':
			for i < len(b) && b[i] != '\n' {
				i++
			}
			buf.WriteByte(' ')
		case ch == '"' || ch == '\'':
			buf.WriteByte(ch)
			for i++; i < len(b) && b[i] != ch; i++ {
				if b[i] == '\\' && i+1 < len(b) {
					buf.WriteByte(b[i])
					i++
				}
				buf.WriteByte(b[i])
			}
			buf.WriteByte(ch)
		case ch == '$' && i+1 < len(b) && b[i+1] == '{':
			for ; i < len(b) && b[i] != '}'; i++ {
				buf.WriteByte(b[i])
			}
			buf.WriteByte('}')
		case ch == '{':
			flush('{')
		case ch == '}':
			flush(';')
			fn('}', "")
		case ch == ';':
			flush(';')
		default:
			buf.WriteByte(ch)
		}
	}
	flush(';')
}

// errorLogPath: Pfad eines Fehlerprotokolls aus error_log bzw. ErrorLog (ohne root); syslog, stderr, Pipes und
// unbekannte Variablen → "".
func (s *confScanner) errorLogPath(srv webServer, v string) string {
	if srv.name == "apache2" {
		v = strings.ReplaceAll(v, "${APACHE_LOG_DIR}", s.apache)
	}
	switch {
	case v == "" || v == "stderr" || strings.HasPrefix(v, "|") || strings.HasPrefix(v, "syslog") ||
		strings.HasPrefix(v, "memory:") || strings.HasPrefix(v, "/dev/") || strings.Contains(v, "$"):
		return ""
	case !filepath.IsAbs(v):
		if srv.name != "apache2" {
			return "" // nginx: relativ zum Installationspräfix – selten, ausgelassen
		}
		v = filepath.Join(srv.dir, v)
	}
	return filepath.Clean(v)
}

var envLogDirRe = regexp.MustCompile(`(?m)^\s*(?:export\s+)?APACHE_LOG_DIR=["']?([^"'\s]+)`)

// apacheLogDir: APACHE_LOG_DIR aus /etc/apache2/envvars (ohne $SUFFIX), sonst /var/log/apache2.
func apacheLogDir(root string) string {
	b, _ := readRegular(root+"/etc/apache2/envvars", 64<<10)
	if m := envLogDirRe.FindSubmatch(b); m != nil {
		v := strings.ReplaceAll(string(m[1]), "$SUFFIX", "")
		if filepath.IsAbs(v) && !strings.Contains(v, "$") {
			return filepath.Clean(v)
		}
	}
	return "/var/log/apache2"
}

// webServerRunning: läuft ein Prozess des Webservers (/proc/<pid>/comm)? Ohne lesbares /proc (Tests mit
// nachgebauten Dateien ohne /proc) gilt er als laufend – dann zählt wie bisher allein die Konfiguration.
func webServerRunning(root, name string) bool {
	comms := map[string][]string{"nginx": {"nginx"}, "apache2": {"apache2", "httpd"}}[name]
	entries, err := os.ReadDir(root + "/proc")
	if err != nil || len(comms) == 0 {
		return true
	}
	for _, e := range entries {
		if e.Name() == "" || e.Name()[0] < '0' || e.Name()[0] > '9' {
			continue
		}
		c := strings.TrimSpace(readSmall(root+"/proc/"+e.Name()+"/comm", 64))
		for _, want := range comms {
			if c == want {
				return true
			}
		}
	}
	return false
}
