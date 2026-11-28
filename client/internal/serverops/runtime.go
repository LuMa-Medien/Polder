package serverops

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Was läuft („ops.runtime“, API „Dashboard: Software, Dienste und HTTP-Statistik“): laufende systemd-Dienste und
// Timer (systemctl show, nur lesend, feste Argumente), lauschende Ports (netsock.go) und Container von Docker,
// Podman und LXC (containers.go). Alle 5 Minuten aus TickMinute; gemeldet bei Änderung (ohne
// Speicher und Timer-Zeiten, die sich ständig ändern) frühestens nach 5 Minuten, sonst alle 30 Minuten.
const (
	runtimeEvery       = 5 * time.Minute
	maxRunningServices = 300
	maxTimers          = 100
	maxContainers      = 200
	maxRuntimeBytes    = 192 << 10
	runtimeMinGap      = 5 * time.Minute
	runtimeResend      = 30 * time.Minute
)

// runningServiceProps / timerProps: abgefragte Eigenschaften (Zeiten mit --timestamp=unix als „@Sekunden“).
const (
	runningServiceProps = "--property=Id,Description,SubState,ActiveEnterTimestamp,MainPID,MemoryCurrent,NRestarts,UnitFileState"
	timerProps          = "--property=Id,Description,Unit,ActiveState,NextElapseUSecRealtime,LastTriggerUSec"
)

var (
	imageRe     = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._/:@+-]{0,254}$`)
	subStateRe  = regexp.MustCompile(`^[a-z][a-z-]{0,31}$`)
	fileStateRe = regexp.MustCompile(`^[a-z][a-z-]{0,31}$`)
)

// collectRuntime stellt die laufenden Dienste, Timer, Ports und Container zusammen (rows aus list-units; nil =
// systemd nicht lesbar).
func (c *Collector) collectRuntime(ctx context.Context, rows []unitRow, now time.Time) *api.RuntimeDetails {
	rt := &api.RuntimeDetails{CollectedAt: truncSecond(now), Services: []api.RunningService{}, Timers: []api.TimerInfo{},
		Ports: []api.ListenPort{}, Containers: []api.ContainerInfo{}}
	var services, timers []string
	for _, r := range rows {
		if r.load != "loaded" {
			continue
		}
		switch {
		case strings.HasSuffix(r.unit, ".service") && r.active == "active" && r.sub == "running":
			if len(services) < maxRunningServices {
				services = append(services, r.unit)
			} else {
				rt.Truncated = true
			}
		case strings.HasSuffix(r.unit, ".timer"):
			if len(timers) < maxTimers {
				timers = append(timers, r.unit)
			} else {
				rt.Truncated = true
			}
		}
	}
	if len(services) > 0 && c.Exec != nil {
		for _, b := range c.showUnits(ctx, runningServiceProps, services) {
			rt.Services = append(rt.Services, runningService(b))
		}
	}
	if len(timers) > 0 && c.Exec != nil {
		for _, b := range c.showUnits(ctx, timerProps, timers) {
			rt.Timers = append(rt.Timers, timerInfo(b))
		}
	}
	sort.Slice(rt.Services, func(i, j int) bool { return rt.Services[i].Unit < rt.Services[j].Unit })
	sort.Slice(rt.Timers, func(i, j int) bool { return rt.Timers[i].Unit < rt.Timers[j].Unit })
	ports, cut := c.listenPorts()
	rt.Ports = append(rt.Ports, ports...)
	containers, cut2 := c.readContainers()
	rt.Containers = append(rt.Containers, containers...)
	rt.Truncated = rt.Truncated || cut || cut2
	fitRuntime(rt, maxRuntimeBytes)
	return rt
}

// showUnits: „systemctl show“ für die Units (nur gültige Namen), bei älterem systemd ohne --timestamp.
func (c *Collector) showUnits(ctx context.Context, props string, units []string) []map[string]string {
	var names []string
	for _, u := range units {
		if unitNameRe.MatchString(u) {
			names = append(names, u)
		}
	}
	if len(names) == 0 {
		return nil
	}
	sctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	text, err := run(sctx, c.Exec, append([]string{"systemctl", "show", props, "--timestamp=unix", "--no-pager", "--"}, names...)...)
	if err != nil {
		if text, err = run(sctx, c.Exec, append([]string{"systemctl", "show", props, "--no-pager", "--"}, names...)...); err != nil {
			return nil
		}
	}
	var out []map[string]string
	for _, b := range parseShowBlocks(text) {
		if unitNameRe.MatchString(b["Id"]) {
			out = append(out, b)
		}
	}
	return out
}

func runningService(b map[string]string) api.RunningService {
	s := api.RunningService{Unit: b["Id"], Description: cleanText(b["Description"], 200), Since: parseSystemdTime(b["ActiveEnterTimestamp"])}
	if v := b["SubState"]; subStateRe.MatchString(v) {
		s.Sub = v
	}
	if v := b["UnitFileState"]; fileStateRe.MatchString(v) {
		s.Enabled = v
	}
	if n, err := strconv.Atoi(b["MainPID"]); err == nil && n > 0 {
		s.MainPID = &n
	}
	// MemoryCurrent: „[not set]“ bzw. 2^64-1 ohne Speicher-Accounting
	if n, err := strconv.ParseUint(b["MemoryCurrent"], 10, 64); err == nil && n < 1<<62 {
		s.MemoryBytes = &n
	}
	if n, err := strconv.Atoi(b["NRestarts"]); err == nil && n >= 0 {
		s.Restarts = &n
	}
	return s
}

func timerInfo(b map[string]string) api.TimerInfo {
	t := api.TimerInfo{Unit: b["Id"], Description: cleanText(b["Description"], 200), Active: b["ActiveState"] == "active",
		Next: parseSystemdTime(b["NextElapseUSecRealtime"]), Last: parseSystemdTime(b["LastTriggerUSec"])}
	if u := b["Unit"]; unitNameRe.MatchString(u) {
		t.Activates = u
	}
	return t
}

func isHex(s string) bool {
	for _, r := range s {
		if (r < '0' || r > '9') && (r < 'a' || r > 'f') {
			return false
		}
	}
	return true
}

// fitRuntime kürzt die größte Liste, bis die Meldung höchstens limit Bytes groß ist.
func fitRuntime(rt *api.RuntimeDetails, limit int) {
	for range 32 {
		b, err := json.Marshal(rt)
		if err != nil || len(b) <= limit {
			return
		}
		rt.Truncated = true
		sizes := []int{jsonSize(rt.Services), jsonSize(rt.Timers), jsonSize(rt.Ports), jsonSize(rt.Containers)}
		best := 0
		for i, s := range sizes {
			if s > sizes[best] {
				best = i
			}
		}
		switch best {
		case 0:
			rt.Services = rt.Services[:len(rt.Services)/2]
		case 1:
			rt.Timers = rt.Timers[:len(rt.Timers)/2]
		case 2:
			rt.Ports = rt.Ports[:len(rt.Ports)/2]
		default:
			rt.Containers = rt.Containers[:len(rt.Containers)/2]
		}
	}
}

// runtimeKey: Prüfsumme ohne Werte, die sich ständig ändern (Speicher, Zeitpunkte der Timer, Zeitpunkt der Messung).
func runtimeKey(rt *api.RuntimeDetails) string {
	cp := *rt
	cp.CollectedAt = time.Time{}
	cp.Services = make([]api.RunningService, len(rt.Services))
	for i, s := range rt.Services {
		s.MemoryBytes = nil
		cp.Services[i] = s
	}
	cp.Timers = make([]api.TimerInfo, len(rt.Timers))
	for i, t := range rt.Timers {
		t.Next, t.Last = nil, nil
		cp.Timers[i] = t
	}
	b, _ := json.Marshal(cp)
	sum := sha256.Sum256(b)
	return hex.EncodeToString(sum[:])
}
