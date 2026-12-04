package serverops

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Grenzen der Dienste-Meldung (wie der Server sie annimmt).
const (
	maxUnits       = 30
	maxFailedNames = 20
)

// serviceKinds: wichtige Dienste, die erkannt werden, falls vorhanden (Name in der Meldung → Muster des Unit-Namens).
var serviceKinds = []struct {
	name string
	re   *regexp.Regexp
}{
	{"nginx", regexp.MustCompile(`^nginx\.service$`)},
	{"apache2", regexp.MustCompile(`^(apache2|httpd)\.service$`)},
	{"php-fpm", regexp.MustCompile(`^(plesk-)?php[0-9.]*-fpm\.service$`)},
	{"mariadb", regexp.MustCompile(`^mariadb\.service$`)},
	{"mysql", regexp.MustCompile(`^mysqld?\.service$`)},
	{"postgresql", regexp.MustCompile(`^postgresql(@[A-Za-z0-9._-]+)?\.service$`)},
	{"redis", regexp.MustCompile(`^redis(-server)?(@[A-Za-z0-9._-]+)?\.service$`)},
	{"plesk", regexp.MustCompile(`^sw-cp-server\.service$`)},
	{"plesk-engine", regexp.MustCompile(`^sw-engine\.service$`)},
	{"psa", regexp.MustCompile(`^psa\.service$`)},
	{"docker", regexp.MustCompile(`^docker\.service$`)},
}

// unitNameRe: gültiger systemd-Unit-Name (nur solche werden weitergegeben bzw. als Argument verwendet).
var unitNameRe = regexp.MustCompile(`^[A-Za-z0-9:_.@\\-]+\.(service|socket|timer|mount|automount|swap|target|path|slice|scope|device)$`)

// unitRow ist eine Zeile aus „systemctl list-units“.
type unitRow struct {
	unit, load, active, sub string
}

// parseListUnits liest „systemctl list-units --all --no-legend --plain“ (UNIT LOAD ACTIVE SUB BESCHREIBUNG).
func parseListUnits(out string) []unitRow {
	var rows []unitRow
	for _, line := range strings.Split(out, "\n") {
		f := strings.Fields(line)
		// Markierung fehlgeschlagener Units („●“ bzw. „*“), falls systemd sie trotz --plain ausgibt
		if len(f) > 0 && (f[0] == "●" || f[0] == "*" || f[0] == "×") {
			f = f[1:]
		}
		if len(f) < 4 || !unitNameRe.MatchString(f[0]) {
			continue
		}
		rows = append(rows, unitRow{unit: f[0], load: f[1], active: f[2], sub: f[3]})
	}
	return rows
}

// parseUnitFileStates liest „systemctl show --property=Id,UnitFileState …“ (Blöcke Id=…/UnitFileState=…).
func parseUnitFileStates(out string) map[string]string {
	states := map[string]string{}
	id := ""
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), "=")
		switch {
		case !ok:
			id = ""
		case k == "Id":
			id = v
		case k == "UnitFileState" && id != "":
			states[id] = v
		}
	}
	return states
}

// serviceState: ActiveState, ein Dienst in der Neustart-Schleife (activating/auto-restart) gilt als ausgefallen.
func serviceState(r unitRow) string {
	if r.active == "activating" && r.sub == "auto-restart" {
		return "failed"
	}
	return r.active
}

// buildServices wählt die wichtigen Dienste (geladen und aktiv bzw. aktiviert) und zählt fehlgeschlagene Units.
// enabled liefert den UnitFileState inaktiver Kandidaten (nil = unbekannt → inaktive werden ausgelassen).
func buildServices(rows []unitRow, enabled func(units []string) map[string]string) *api.ServicesReport {
	rep := &api.ServicesReport{Units: []api.ServiceUnit{}, FailedUnits: []string{}}
	hasPGCluster := false
	for _, r := range rows {
		if strings.HasPrefix(r.unit, "postgresql@") && r.load == "loaded" {
			hasPGCluster = true
		}
	}
	type cand struct {
		name string
		row  unitRow
	}
	var cands []cand
	var inactive []string
	for _, r := range rows {
		if serviceState(r) == "failed" {
			rep.FailedCount++
			if len(rep.FailedUnits) < maxFailedNames {
				rep.FailedUnits = append(rep.FailedUnits, r.unit)
			}
		}
		if r.load != "loaded" {
			continue
		}
		for _, k := range serviceKinds {
			if !k.re.MatchString(r.unit) {
				continue
			}
			// postgresql.service ist auf Debian nur eine Hülle der Cluster (postgresql@16-main)
			if r.unit == "postgresql.service" && hasPGCluster {
				break
			}
			cands = append(cands, cand{k.name, r})
			if r.active == "inactive" {
				inactive = append(inactive, r.unit)
			}
			break
		}
	}
	states := map[string]string{}
	if len(inactive) > 0 && enabled != nil {
		states = enabled(inactive)
	}
	for _, c := range cands {
		// inaktiv und nicht aktiviert: auf diesem Server absichtlich aus (z. B. apache2 neben nginx) – nicht melden
		if c.row.active == "inactive" && !strings.HasPrefix(states[c.row.unit], "enabled") {
			continue
		}
		if len(rep.Units) >= maxUnits {
			break
		}
		rep.Units = append(rep.Units, api.ServiceUnit{Name: c.name, Unit: c.row.unit, State: serviceState(c.row)})
	}
	sort.SliceStable(rep.Units, func(i, j int) bool { return rep.Units[i].Unit < rep.Units[j].Unit })
	return rep
}

// collectServices fragt systemd (nur lesend: list-units, show). Ohne systemctl: nil. failed = Namen der
// fehlgeschlagenen Units (höchstens maxFailedDetails) für die Details.
func collectServices(ctx context.Context, ex databases.Exec, root string) (rep *api.ServicesReport, failed []string, err error) {
	rep, failed, _, err = collectServiceRows(ctx, ex, root)
	return rep, failed, err
}

// collectServiceRows wie collectServices, liefert zusätzlich alle Zeilen von list-units (für runtime.go).
func collectServiceRows(ctx context.Context, ex databases.Exec, root string) (rep *api.ServicesReport, failed []string, rows []unitRow, err error) {
	if ex == nil {
		return nil, nil, nil, errors.New("kein Exec")
	}
	if _, err := ex.LookPath("systemctl"); err != nil {
		return nil, nil, nil, nil
	}
	if !dirExists(root + "/run/systemd/system") {
		return nil, nil, nil, nil // systemd ist nicht das Init-System (Container)
	}
	out, err := run(ctx, ex, "systemctl", "list-units", "--all", "--no-legend", "--plain", "--no-pager", "--full")
	if err != nil {
		return nil, nil, nil, err
	}
	rows = parseListUnits(out)
	if len(rows) == 0 {
		return nil, nil, nil, errors.New("systemctl list-units ohne Units")
	}
	for _, r := range rows {
		if serviceState(r) == "failed" && len(failed) < maxFailedDetails {
			failed = append(failed, r.unit)
		}
	}
	return buildServices(rows, func(units []string) map[string]string {
		argv := []string{"systemctl", "show", "--property=Id,UnitFileState", "--no-pager", "--"}
		for _, u := range units {
			if unitNameRe.MatchString(u) {
				argv = append(argv, u)
			}
		}
		out, err := run(ctx, ex, argv...)
		if err != nil {
			return nil
		}
		return parseUnitFileStates(out)
	}), failed, rows, nil
}

// maxFailedDetails: höchstens so viele fehlgeschlagene Units in den Details.
const maxFailedDetails = 50

// failedUnitProps: abgefragte Eigenschaften der fehlgeschlagenen Units (StateChangeTimestamp = seit wann).
const failedUnitProps = "--property=Id,Description,Result,StateChangeTimestamp,ExecMainStatus,FragmentPath"

// pkgCacheTTL: so lange gilt das per dpkg -S ermittelte Paket einer Unit-Datei.
const pkgCacheTTL = 6 * time.Hour

type pkgEntry struct {
	pkgs []string
	at   time.Time
}

// Journal der fehlgeschlagenen Units: die letzten unitLogLines Zeilen für höchstens unitLogUnits Units, je Unit und
// Zeitpunkt des Fehlers zwischengespeichert (journalctl nur, wenn eine Unit neu bzw. erneut fehlgeschlagen ist).
const (
	unitLogLines = 15
	unitLogUnits = 10
)

type unitLogEntry struct {
	since int64
	lines []string
}

// parseShowBlocks liest „systemctl show“ für mehrere Units (Blöcke durch Leerzeilen getrennt; die Reihenfolge
// der Eigenschaften legt systemd fest, Id steht also nicht unbedingt vorn).
func parseShowBlocks(out string) []map[string]string {
	var blocks []map[string]string
	cur := map[string]string{}
	flush := func() {
		if cur["Id"] != "" {
			blocks = append(blocks, cur)
		}
		cur = map[string]string{}
	}
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(strings.TrimRight(line, "\r"), "=")
		if !ok {
			if strings.TrimSpace(line) == "" {
				flush()
			}
			continue
		}
		cur[k] = v
	}
	flush()
	return blocks
}

var (
	unitResultRe = regexp.MustCompile(`^[a-z][a-z-]{0,39}$`)
	unitFileRe   = regexp.MustCompile(`^/[A-Za-z0-9/._@\\:+-]{1,510}$`)
)

// parseSystemdTime: „@1729166400“ (--timestamp=unix) bzw. „Thu 2026-10-17 12:00:00 CEST“ (ältere systemd).
func parseSystemdTime(v string) *time.Time {
	v = strings.TrimSpace(v)
	if v == "" || v == "n/a" {
		return nil
	}
	if sec, ok := strings.CutPrefix(v, "@"); ok {
		n, err := strconv.ParseInt(sec, 10, 64)
		if err != nil || n <= 0 {
			return nil
		}
		t := time.Unix(n, 0).UTC()
		return &t
	}
	t, err := time.ParseInLocation("Mon 2006-01-02 15:04:05 MST", v, time.Local)
	if err != nil {
		return nil
	}
	t = t.UTC()
	return &t
}

// failedUnitDetails fragt systemd (nur lesend) nach Beschreibung, Ergebnis, Zeitpunkt, Exit-Code und Unit-Datei
// der fehlgeschlagenen Units und dpkg -S (Zeitlimit, zwischengespeichert) nach dem Paket der Unit-Datei.
func (c *Collector) failedUnitDetails(ctx context.Context, units []string) []api.FailedUnit {
	out := []api.FailedUnit{}
	var names []string
	for _, u := range units {
		if unitNameRe.MatchString(u) && len(names) < maxFailedDetails {
			names = append(names, u)
		}
	}
	if len(names) == 0 || c.Exec == nil {
		return out
	}
	argv := append([]string{"systemctl", "show", failedUnitProps, "--timestamp=unix", "--no-pager", "--"}, names...)
	text, err := run(ctx, c.Exec, argv...)
	if err != nil {
		// ältere systemd ohne --timestamp
		argv = append([]string{"systemctl", "show", failedUnitProps, "--no-pager", "--"}, names...)
		if text, err = run(ctx, c.Exec, argv...); err != nil {
			return out
		}
	}
	byID := map[string]map[string]string{}
	for _, b := range parseShowBlocks(text) {
		byID[b["Id"]] = b
	}
	now := c.clock()
	for _, u := range names {
		b := byID[u]
		f := api.FailedUnit{Unit: u, Description: cleanText(b["Description"], 200), Packages: []string{}}
		if r := b["Result"]; unitResultRe.MatchString(r) {
			f.Result = r
		}
		f.Since = parseSystemdTime(b["StateChangeTimestamp"])
		if v, err := strconv.Atoi(b["ExecMainStatus"]); err == nil && strings.HasSuffix(u, ".service") {
			f.ExecMainStatus = &v
		}
		if p := filepath.Clean(b["FragmentPath"]); b["FragmentPath"] != "" && unitFileRe.MatchString(p) {
			f.UnitFile = &p
			f.Packages = c.unitPackages(ctx, p, now)
		}
		if len(out) < unitLogUnits {
			f.Log = c.unitLog(ctx, u, f.Since)
		}
		out = append(out, f)
	}
	// Zwischenspeicher: nur noch fehlgeschlagene Units behalten
	for k := range c.unitLogs {
		if !slices.Contains(names, k) {
			delete(c.unitLogs, k)
		}
	}
	return out
}

// unitLog: die letzten Zeilen des Journals einer fehlgeschlagenen Unit („journalctl -u“, feste Argumente,
// Zeitlimit), bereinigt wie die Fehlerprotokolle (keine Zugangsdaten, keine öffentlichen Adressen). Ohne
// journalctl nil.
func (c *Collector) unitLog(ctx context.Context, unit string, since *time.Time) []string {
	var key int64
	if since != nil {
		key = since.Unix()
	}
	if e, ok := c.unitLogs[unit]; ok && e.since == key && key != 0 {
		return e.lines
	}
	if _, err := c.Exec.LookPath("journalctl"); err != nil {
		return nil
	}
	jctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	text, err := run(jctx, c.Exec, "journalctl", "--no-pager", "-q", "-o", "short-iso", "-n", strconv.Itoa(unitLogLines), "-u", unit)
	cancel()
	if err != nil && text == "" {
		return nil
	}
	var lines []string
	for _, l := range strings.Split(text, "\n") {
		if l = sanitizeMessage(l); l != "" {
			lines = append(lines, l)
		}
	}
	if len(lines) > unitLogLines {
		lines = lines[len(lines)-unitLogLines:]
	}
	if c.unitLogs == nil {
		c.unitLogs = map[string]unitLogEntry{}
	}
	c.unitLogs[unit] = unitLogEntry{key, lines}
	return lines
}

// unitPackages: Paket(e) einer Unit-Datei per „dpkg -S <Datei>“ (bei usrmerge auch unter dem anderen Pfad).
func (c *Collector) unitPackages(ctx context.Context, path string, now time.Time) []string {
	if e, ok := c.pkgCache[path]; ok && now.Sub(e.at) < pkgCacheTTL {
		return e.pkgs
	}
	pkgs := []string{}
	if _, err := c.Exec.LookPath("dpkg"); err == nil {
		cands := []string{path}
		if rest, ok := strings.CutPrefix(path, "/usr/lib/"); ok {
			cands = append(cands, "/lib/"+rest)
		} else if rest, ok := strings.CutPrefix(path, "/lib/"); ok {
			cands = append(cands, "/usr/lib/"+rest)
		}
		for _, p := range cands {
			dctx, cancel := context.WithTimeout(ctx, 10*time.Second)
			text, err := run(dctx, c.Exec, "dpkg", "-S", "--", p)
			cancel()
			if err == nil {
				if pkgs = parseDpkgS(text, p); len(pkgs) > 0 {
					break
				}
			}
		}
	}
	if c.pkgCache == nil {
		c.pkgCache = map[string]pkgEntry{}
	}
	for k, e := range c.pkgCache {
		if now.Sub(e.at) >= pkgCacheTTL {
			delete(c.pkgCache, k)
		}
	}
	c.pkgCache[path] = pkgEntry{pkgs, now}
	return pkgs
}

// parseDpkgS: „certbot: /lib/systemd/system/certbot.service“ bzw. „a, b: /pfad“ (Architektur-Zusatz entfällt,
// Umleitungen „diversion by …“ werden übersprungen).
func parseDpkgS(out, path string) []string {
	pkgs := []string{}
	for _, line := range strings.Split(out, "\n") {
		list, p, ok := strings.Cut(line, ": ")
		if !ok || strings.TrimSpace(p) != path || strings.HasPrefix(line, "diversion ") {
			continue
		}
		for _, name := range strings.Split(list, ",") {
			name, _, _ = strings.Cut(strings.TrimSpace(name), ":")
			if debPackageRe.MatchString(name) && !contains(pkgs, name) && len(pkgs) < 10 {
				pkgs = append(pkgs, name)
			}
		}
	}
	return pkgs
}

// rebootRequired: /run/reboot-required (unattended-upgrades/update-notifier legen es an, wenn ein Update einen
// Neustart braucht) oder ein neuerer installierter Kernel derselben Variante als der laufende (/boot/vmlinuz-*).
func rebootRequired(root string) *bool {
	v := false
	for _, p := range []string{"/run/reboot-required", "/var/run/reboot-required"} {
		if _, err := os.Stat(root + p); err == nil {
			v = true
		}
	}
	if !v {
		if b, err := os.ReadFile(root + "/proc/sys/kernel/osrelease"); err == nil {
			images, _ := filepath.Glob(root + "/boot/vmlinuz-*")
			v = newerKernel(strings.TrimSpace(string(b)), images)
		}
	}
	return &v
}

// kernelRe trennt die Kernel-Version in Nummern und Variante („6.12.48+deb13-amd64“ → „6.12.48+deb13“, „amd64“).
var kernelRe = regexp.MustCompile(`^([0-9][0-9.+~a-z-]*?)-([a-z][a-z0-9-]*)$`)

// newerKernel: liegt in /boot ein Kernel derselben Variante mit höherer Version als der laufende?
func newerKernel(running string, images []string) bool {
	rm := kernelRe.FindStringSubmatch(running)
	if rm == nil {
		return false
	}
	for _, img := range images {
		v := strings.TrimPrefix(filepath.Base(img), "vmlinuz-")
		m := kernelRe.FindStringSubmatch(v)
		if m != nil && m[2] == rm[2] && compareVersions(m[1], rm[1]) > 0 {
			return true
		}
	}
	return false
}

// compareVersions vergleicht die Zahlenfolgen zweier Versionen (6.1.0-21 > 6.1.0-18; 6.12.48 > 6.12.9).
func compareVersions(a, b string) int {
	na, nb := versionNumbers(a), versionNumbers(b)
	for i := 0; i < len(na) || i < len(nb); i++ {
		var x, y int
		if i < len(na) {
			x = na[i]
		}
		if i < len(nb) {
			y = nb[i]
		}
		if x != y {
			if x > y {
				return 1
			}
			return -1
		}
	}
	return 0
}

func versionNumbers(v string) []int {
	var out []int
	for _, f := range strings.FieldsFunc(v, func(r rune) bool { return r < '0' || r > '9' }) {
		n, err := strconv.Atoi(f)
		if err != nil || len(out) >= 16 {
			break
		}
		out = append(out, n)
	}
	return out
}
