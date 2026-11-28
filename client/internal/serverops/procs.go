package serverops

import (
	"encoding/json"
	"math"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Verursacher der Auslastung (details.processes): jede Minute einmal /proc lesen – je Prozess stat (CPU-Zeit,
// RSS), status (Benutzer) und cgroup (systemd-Unit bzw. Container), bei PHP-FPM zusätzlich die Befehlszeile für
// den Pool-Namen (bei Plesk die Domain). Gemeldet werden nur Programmname (comm), Benutzer und Gruppe – nie
// Befehlszeilen (sie können Passwörter enthalten). CPU wie top: 100 % = ein Kern, Mittel über die letzte Minute.
//
// Gruppen: PHP-FPM-Pool > Container (Docker/Podman/containerd/LXC; Name aus config.v2.json von Docker, nur das
// Feld „Name“, sonst die kurze ID) > systemd-Unit (.service/.scope) > Benutzersitzung (user-UID.slice) > Kernel-
// Threads > sonst Programmname. Je Gruppe bleiben 24 Stundeneimer (Höchst- und Mittelwerte), damit auch eine
// vergangene Spitze ihrem Verursacher zugeordnet werden kann.
const (
	procWindow      = 24 * time.Hour
	procTopCPU      = 10
	procTopRSS      = 10
	procGroupsCPU   = 15
	procGroupsRSS   = 10
	procPeaksCPU    = 20
	procPeaksRSS    = 10
	procHourTop     = 3
	procMaxGroups   = 400
	procMaxPIDs     = 20000
	procMaxContName = 1000
	procCommMax     = 32
	procNameMax     = 128
	clkTck          = 100 // USER_HZ unter Linux

	KindPool      = "pool"
	KindContainer = "container"
	KindUnit      = "unit"
	KindUser      = "user"
	KindKernel    = "kernel"
	KindOther     = "other"
)

var (
	containerIDRe = regexp.MustCompile(`(?:^|/)(?:docker|libpod|cri-containerd|crio|containerd)-([0-9a-f]{64})\.scope$|^/docker/([0-9a-f]{64})$|/docker/([0-9a-f]{64})$`)
	lxcRe         = regexp.MustCompile(`(?:^|/)(?:lxc\.payload\.|lxc/)([A-Za-z0-9_.-]{1,64})(?:/|$)`)
	userSliceRe   = regexp.MustCompile(`(?:^|/)user-(\d{1,10})\.slice(?:/|$)`)
	safeNameRe    = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$`)
)

type procPrev struct {
	start, ticks uint64
}

type procHourBucket struct {
	hour     int64
	sumCPU   float64
	maxCPU   float64
	maxCPUAt time.Time
	maxRSS   uint64
	maxRSSAt time.Time
}

type procGroupHist struct {
	kind, name string
	hours      []procHourBucket
	lastAt     time.Time
}

type contName struct {
	name string
	at   time.Time
}

type procState struct {
	prev        map[int]procPrev
	prevAt      time.Time
	prevUptime  float64
	hist        map[string]*procGroupHist
	hourSamples map[int64]int
	containers  map[string]contName
	users       map[int]string
	usersAt     time.Time
}

// procInfo: ein Prozess der aktuellen Messung.
type procInfo struct {
	pid, ppid   int
	comm, user  string
	kind, group string
	start       uint64
	ticks       uint64
	rss         uint64
	cpu         float64
}

// scanProcesses liest /proc und liefert die Details (nil bei der ersten Messung: CPU braucht zwei Messungen).
func (c *Collector) scanProcesses(now time.Time) *api.ProcessDetails {
	s := &c.procs // nur aus TickMinute
	proc := c.Root + "/proc"
	entries, err := os.ReadDir(proc)
	if err != nil {
		return nil
	}
	if s.users == nil || now.Sub(s.usersAt) >= 10*time.Minute {
		s.users, s.usersAt = readPasswd(c.Root+"/etc/passwd"), now
	}
	uptime := readUptime(proc + "/uptime")
	page := uint64(os.Getpagesize())
	elapsed := now.Sub(s.prevAt).Seconds()
	valid := s.prev != nil && elapsed >= 5 && elapsed <= 15*60
	next := make(map[int]procPrev, len(entries))
	var list []procInfo
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil || pid <= 0 {
			continue
		}
		if len(next) >= procMaxPIDs {
			break
		}
		dir := proc + "/" + e.Name()
		p, ok := parseProcStat(readSmall(dir+"/stat", 2048))
		if !ok {
			continue
		}
		p.pid = pid
		p.rss *= page
		next[pid] = procPrev{start: p.start, ticks: p.ticks}
		if valid {
			if old, ok := s.prev[pid]; ok && old.start == p.start && p.ticks >= old.ticks {
				p.cpu = float64(p.ticks-old.ticks) / clkTck / elapsed * 100
			} else if !ok && s.prevUptime > 0 && float64(p.start)/clkTck >= s.prevUptime {
				// seit der letzten Messung gestartet: die ganze CPU-Zeit fällt in das Intervall
				p.cpu = float64(p.ticks) / clkTck / elapsed * 100
			}
		}
		uid := statusUID(readSmall(dir+"/status", 4096))
		p.user = s.userName(uid)
		p.kind, p.group = c.classify(p, dir)
		list = append(list, p)
	}
	s.prev, s.prevAt, s.prevUptime = next, now, uptime
	if !valid {
		return nil
	}
	cores := countCPUs(proc + "/stat")
	groups := groupProcs(list)
	s.record(groups, now)
	return &api.ProcessDetails{
		SampledAt: now.UTC().Truncate(time.Second), IntervalSeconds: int(math.Round(elapsed)), Cores: cores,
		WindowHours: int(procWindow / time.Hour),
		Top:         topProcs(list), Groups: topGroups(groups), Peaks: s.peaks(now), Hourly: s.hourly(now),
	}
}

// parseProcStat liest comm, ppid, utime+stime, starttime und rss (Seiten) aus /proc/<pid>/stat.
func parseProcStat(s string) (procInfo, bool) {
	l, r := strings.IndexByte(s, '('), strings.LastIndexByte(s, ')')
	if l < 0 || r < l {
		return procInfo{}, false
	}
	f := strings.Fields(s[r+1:])
	// Felder ab 3 (state): ppid 4, utime 14, stime 15, starttime 22, rss 24
	if len(f) < 22 {
		return procInfo{}, false
	}
	num := func(i int) uint64 {
		v, _ := strconv.ParseUint(f[i-3], 10, 64)
		return v
	}
	ppid, _ := strconv.Atoi(f[1])
	rss, _ := strconv.ParseInt(f[21], 10, 64)
	return procInfo{comm: cleanLabel(s[l+1:r], procCommMax), ppid: ppid, ticks: num(14) + num(15), start: num(22), rss: uint64(max(0, rss))}, true
}

// statusUID: reale UID aus /proc/<pid>/status (-1 = unbekannt).
func statusUID(s string) int {
	for _, line := range strings.Split(s, "\n") {
		if rest, ok := strings.CutPrefix(line, "Uid:"); ok {
			f := strings.Fields(rest)
			if len(f) > 0 {
				if v, err := strconv.Atoi(f[0]); err == nil {
					return v
				}
			}
			break
		}
	}
	return -1
}

func readPasswd(path string) map[int]string {
	m := map[int]string{}
	for _, line := range strings.Split(readSmall(path, 4<<20), "\n") {
		f := strings.Split(line, ":")
		if len(f) < 3 || f[0] == "" || strings.HasPrefix(f[0], "#") {
			continue
		}
		if uid, err := strconv.Atoi(f[2]); err == nil {
			if _, dup := m[uid]; !dup {
				m[uid] = cleanLabel(f[0], dbLabelMax)
			}
		}
	}
	return m
}

func (s *procState) userName(uid int) string {
	if uid < 0 {
		return ""
	}
	if n, ok := s.users[uid]; ok && n != "" {
		return n
	}
	return "uid " + strconv.Itoa(uid)
}

func readUptime(path string) float64 {
	f := strings.Fields(readSmall(path, 256))
	if len(f) == 0 {
		return 0
	}
	v, _ := strconv.ParseFloat(f[0], 64)
	return v
}

func countCPUs(path string) int {
	n := 0
	for _, line := range strings.Split(readSmall(path, 1<<20), "\n") {
		if len(line) > 3 && strings.HasPrefix(line, "cpu") && line[3] >= '0' && line[3] <= '9' {
			n++
		}
	}
	if n == 0 {
		return runtime.NumCPU()
	}
	return n
}

// classify ordnet einen Prozess seiner Gruppe zu (Pool > Container > Unit > Benutzer > Kernel > Programm).
func (c *Collector) classify(p procInfo, dir string) (kind, name string) {
	if strings.HasPrefix(p.comm, "php-fpm") {
		cmd := strings.TrimSpace(strings.ReplaceAll(readSmall(dir+"/cmdline", 512), "\x00", " "))
		if m := fpmPoolRe.FindStringSubmatch(cmd); m != nil {
			if n := cleanLabel(m[1], procNameMax); n != "" {
				return KindPool, n
			}
		}
	}
	path := cgroupPath(readSmall(dir+"/cgroup", 8192))
	if p.pid == 2 || p.ppid == 2 {
		return KindKernel, "Kernel-Threads"
	}
	kind, name, id := cgroupGroup(path)
	if kind == KindContainer && id != "" {
		return kind, c.containerName(id)
	}
	if kind == KindUser {
		uid, _ := strconv.Atoi(name)
		return kind, c.procs.userName(uid)
	}
	if kind != "" {
		return kind, name
	}
	return KindOther, p.comm
}

// cgroupPath: Pfad aus /proc/<pid>/cgroup (cgroup v2 „0::“, sonst die systemd-Hierarchie, sonst der erste).
func cgroupPath(s string) string {
	first, sd := "", ""
	for _, line := range strings.Split(s, "\n") {
		parts := strings.SplitN(line, ":", 3)
		if len(parts) != 3 {
			continue
		}
		if parts[0] == "0" && parts[1] == "" {
			return parts[2]
		}
		if parts[1] == "name=systemd" {
			sd = parts[2]
		}
		if first == "" && parts[2] != "" && parts[2] != "/" {
			first = parts[2]
		}
	}
	if sd != "" {
		return sd
	}
	return first
}

// cgroupGroup ordnet einen cgroup-Pfad zu: Container (id = volle ID bei Docker & Co.), Benutzer (name = UID) oder
// systemd-Unit; sonst kind leer.
func cgroupGroup(path string) (kind, name, id string) {
	if path == "" || path == "/" {
		return "", "", ""
	}
	if m := containerIDRe.FindStringSubmatch(path); m != nil {
		for _, v := range m[1:] {
			if v != "" {
				return KindContainer, v[:12], v
			}
		}
	}
	// Container innerhalb einer Unit (…/docker-<id>.scope/…)
	for _, comp := range strings.Split(path, "/") {
		if m := containerIDRe.FindStringSubmatch(comp); m != nil && m[1] != "" {
			return KindContainer, m[1][:12], m[1]
		}
	}
	if m := lxcRe.FindStringSubmatch(path); m != nil {
		return KindContainer, m[1], ""
	}
	if m := userSliceRe.FindStringSubmatch(path); m != nil {
		return KindUser, m[1], ""
	}
	comps := strings.Split(strings.Trim(path, "/"), "/")
	for i := len(comps) - 1; i >= 0; i-- {
		if strings.HasSuffix(comps[i], ".service") || strings.HasSuffix(comps[i], ".scope") {
			if n := cleanLabel(comps[i], procNameMax); n != "" {
				return KindUnit, n, ""
			}
		}
	}
	if n := cleanLabel(comps[len(comps)-1], procNameMax); n != "" {
		return KindUnit, n, ""
	}
	return "", "", ""
}

// containerName: Name eines Docker-Containers aus config.v2.json (nur das Feld „Name“; zwischengespeichert),
// sonst die kurze ID.
func (c *Collector) containerName(id string) string {
	s := &c.procs
	now := c.clock()
	if n, ok := s.containers[id]; ok && now.Sub(n.at) < time.Hour {
		return n.name
	}
	if s.containers == nil || len(s.containers) >= procMaxContName {
		s.containers = map[string]contName{}
	}
	name := id[:12]
	var cfg struct {
		Name string `json:"Name"`
	}
	b := readSmall(filepath.Join(c.Root, "/var/lib/docker/containers", id, "config.v2.json"), 4<<20)
	if b != "" && json.Unmarshal([]byte(b), &cfg) == nil {
		if n := strings.TrimPrefix(cfg.Name, "/"); safeNameRe.MatchString(n) {
			name = n
		}
	}
	s.containers[id] = contName{name: name, at: now}
	return name
}

// procGroup: Summe einer Gruppe in der aktuellen Messung.
type procGroup struct {
	kind, name string
	procs      int
	cpu        float64
	rss        uint64
	userCPU    map[string]float64
	userN      map[string]int
	commCPU    map[string]float64
	commN      map[string]int
}

func groupKey(kind, name string) string { return kind + "\x00" + name }

func groupProcs(list []procInfo) map[string]*procGroup {
	out := map[string]*procGroup{}
	for _, p := range list {
		k := groupKey(p.kind, p.group)
		g := out[k]
		if g == nil {
			g = &procGroup{kind: p.kind, name: p.group, userCPU: map[string]float64{}, userN: map[string]int{}, commCPU: map[string]float64{}, commN: map[string]int{}}
			out[k] = g
		}
		g.procs++
		g.cpu += p.cpu
		g.rss += p.rss
		g.userCPU[p.user] += p.cpu
		g.userN[p.user]++
		g.commCPU[p.comm] += p.cpu
		g.commN[p.comm]++
	}
	return out
}

// best: Schlüssel absteigend nach CPU, dann Anzahl, dann Name.
func best(cpu map[string]float64, n map[string]int, limit int) []string {
	keys := make([]string, 0, len(n))
	for k := range n {
		if k != "" {
			keys = append(keys, k)
		}
	}
	sort.Slice(keys, func(i, j int) bool {
		a, b := keys[i], keys[j]
		if cpu[a] != cpu[b] {
			return cpu[a] > cpu[b]
		}
		if n[a] != n[b] {
			return n[a] > n[b]
		}
		return a < b
	})
	if len(keys) > limit {
		keys = keys[:limit]
	}
	return keys
}

// pickTop: die ersten nCPU nach a, ergänzt um die ersten nRSS nach b (ohne Doppelte), in der Reihenfolge von a.
func pickTop[T any](list []T, nCPU, nRSS int, byCPU, byRSS func(a, b T) bool, key func(T) string) []T {
	cpu := append([]T(nil), list...)
	sort.SliceStable(cpu, func(i, j int) bool { return byCPU(cpu[i], cpu[j]) })
	rss := append([]T(nil), list...)
	sort.SliceStable(rss, func(i, j int) bool { return byRSS(rss[i], rss[j]) })
	seen := map[string]bool{}
	out := []T{}
	for i := 0; i < len(cpu) && i < nCPU; i++ {
		seen[key(cpu[i])] = true
		out = append(out, cpu[i])
	}
	for i := 0; i < len(rss) && i < nRSS; i++ {
		if !seen[key(rss[i])] {
			seen[key(rss[i])] = true
			out = append(out, rss[i])
		}
	}
	sort.SliceStable(out, func(i, j int) bool { return byCPU(out[i], out[j]) })
	return out
}

func topProcs(list []procInfo) []api.ProcessEntry {
	top := pickTop(list, procTopCPU, procTopRSS,
		func(a, b procInfo) bool { return a.cpu > b.cpu || a.cpu == b.cpu && a.rss > b.rss },
		func(a, b procInfo) bool { return a.rss > b.rss },
		func(p procInfo) string { return strconv.Itoa(p.pid) })
	out := make([]api.ProcessEntry, 0, len(top))
	for _, p := range top {
		out = append(out, api.ProcessEntry{PID: p.pid, Comm: p.comm, User: p.user, Kind: p.kind, Group: p.group, CPUPercent: round1(p.cpu), RSSBytes: p.rss})
	}
	return out
}

func topGroups(groups map[string]*procGroup) []api.ProcessGroup {
	list := make([]*procGroup, 0, len(groups))
	for _, g := range groups {
		list = append(list, g)
	}
	sort.Slice(list, func(i, j int) bool {
		return groupKey(list[i].kind, list[i].name) < groupKey(list[j].kind, list[j].name)
	})
	top := pickTop(list, procGroupsCPU, procGroupsRSS,
		func(a, b *procGroup) bool { return a.cpu > b.cpu || a.cpu == b.cpu && a.rss > b.rss },
		func(a, b *procGroup) bool { return a.rss > b.rss },
		func(g *procGroup) string { return groupKey(g.kind, g.name) })
	out := make([]api.ProcessGroup, 0, len(top))
	for _, g := range top {
		user := ""
		if u := best(g.userCPU, g.userN, 1); len(u) > 0 {
			user = u[0]
		}
		out = append(out, api.ProcessGroup{Kind: g.kind, Name: g.name, User: user, Processes: g.procs, CPUPercent: round1(g.cpu), RSSBytes: g.rss,
			Comms: best(g.commCPU, g.commN, 3)})
	}
	return out
}

// record übernimmt die Gruppen der Messung in die Stundeneimer (24 h).
func (s *procState) record(groups map[string]*procGroup, now time.Time) {
	if s.hist == nil {
		s.hist = map[string]*procGroupHist{}
		s.hourSamples = map[int64]int{}
	}
	hour := now.Truncate(time.Hour).Unix()
	s.hourSamples[hour]++
	for k, g := range groups {
		h := s.hist[k]
		if h == nil {
			h = &procGroupHist{kind: g.kind, name: g.name}
			s.hist[k] = h
		}
		h.lastAt = now
		if n := len(h.hours); n == 0 || h.hours[n-1].hour != hour {
			h.hours = append(h.hours, procHourBucket{hour: hour})
		}
		b := &h.hours[len(h.hours)-1]
		b.sumCPU += g.cpu
		if g.cpu > b.maxCPU || b.maxCPUAt.IsZero() {
			b.maxCPU, b.maxCPUAt = g.cpu, now
		}
		if g.rss > b.maxRSS || b.maxRSSAt.IsZero() {
			b.maxRSS, b.maxRSSAt = g.rss, now
		}
	}
	// Älteres als 24 h vergessen, höchstens procMaxGroups Gruppen (die am längsten nicht gesehenen fallen weg)
	cut := now.Add(-procWindow).Truncate(time.Hour).Unix()
	for h := range s.hourSamples {
		if h < cut {
			delete(s.hourSamples, h)
		}
	}
	for k, h := range s.hist {
		i := 0
		for i < len(h.hours) && h.hours[i].hour < cut {
			i++
		}
		h.hours = h.hours[i:]
		if len(h.hours) == 0 {
			delete(s.hist, k)
		}
	}
	if len(s.hist) > procMaxGroups {
		keys := make([]string, 0, len(s.hist))
		for k := range s.hist {
			keys = append(keys, k)
		}
		sort.Slice(keys, func(i, j int) bool { return s.hist[keys[i]].lastAt.Before(s.hist[keys[j]].lastAt) })
		for _, k := range keys[:len(keys)-procMaxGroups] {
			delete(s.hist, k)
		}
	}
}

// peaks: Höchstwerte je Gruppe über 24 h (die stärksten nach CPU, ergänzt um die größten nach RSS).
func (s *procState) peaks(now time.Time) []api.ProcessPeak {
	total := 0
	for _, n := range s.hourSamples {
		total += n
	}
	list := make([]api.ProcessPeak, 0, len(s.hist))
	for _, h := range s.hist {
		p := api.ProcessPeak{Kind: h.kind, Name: h.name}
		var sum float64
		for _, b := range h.hours {
			sum += b.sumCPU
			if b.maxCPU > p.MaxCPUPercent || p.MaxCPUAt.IsZero() {
				p.MaxCPUPercent, p.MaxCPUAt = b.maxCPU, b.maxCPUAt
			}
			if b.maxRSS > p.MaxRSSBytes || p.MaxRSSAt.IsZero() {
				p.MaxRSSBytes, p.MaxRSSAt = b.maxRSS, b.maxRSSAt
			}
		}
		if total > 0 {
			p.AvgCPUPercent = round1(sum / float64(total))
		}
		p.MaxCPUPercent = round1(p.MaxCPUPercent)
		p.MaxCPUAt, p.MaxRSSAt = p.MaxCPUAt.UTC().Truncate(time.Second), p.MaxRSSAt.UTC().Truncate(time.Second)
		list = append(list, p)
	}
	sort.Slice(list, func(i, j int) bool {
		return groupKey(list[i].Kind, list[i].Name) < groupKey(list[j].Kind, list[j].Name)
	})
	return pickTop(list, procPeaksCPU, procPeaksRSS,
		func(a, b api.ProcessPeak) bool {
			return a.MaxCPUPercent > b.MaxCPUPercent || a.MaxCPUPercent == b.MaxCPUPercent && a.AvgCPUPercent > b.AvgCPUPercent
		},
		func(a, b api.ProcessPeak) bool { return a.MaxRSSBytes > b.MaxRSSBytes },
		func(p api.ProcessPeak) string { return groupKey(p.Kind, p.Name) })
}

// hourly: je Stunde (neueste zuerst) die Gruppen mit der höchsten CPU-Last (ab 1 %).
func (s *procState) hourly(now time.Time) []api.ProcessHour {
	type top struct {
		kind, name string
		cpu        float64
	}
	by := map[int64][]top{}
	for _, h := range s.hist {
		for _, b := range h.hours {
			if b.maxCPU >= 1 {
				by[b.hour] = append(by[b.hour], top{h.kind, h.name, b.maxCPU})
			}
		}
	}
	hours := make([]int64, 0, len(s.hourSamples))
	for h := range s.hourSamples {
		hours = append(hours, h)
	}
	sort.Slice(hours, func(i, j int) bool { return hours[i] > hours[j] })
	out := []api.ProcessHour{}
	for _, h := range hours {
		if len(out) >= int(procWindow/time.Hour) {
			break
		}
		list := by[h]
		sort.Slice(list, func(i, j int) bool {
			if list[i].cpu != list[j].cpu {
				return list[i].cpu > list[j].cpu
			}
			return groupKey(list[i].kind, list[i].name) < groupKey(list[j].kind, list[j].name)
		})
		e := api.ProcessHour{Hour: time.Unix(h, 0).UTC(), Top: []api.ProcessHourTop{}}
		for i := 0; i < len(list) && i < procHourTop; i++ {
			e.Top = append(e.Top, api.ProcessHourTop{Kind: list[i].kind, Name: list[i].name, MaxCPUPercent: round1(list[i].cpu)})
		}
		out = append(out, e)
	}
	return out
}
