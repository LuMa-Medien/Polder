package serverops

import (
	"bufio"
	"context"
	"encoding/json"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
)

// Systemzustand (details.system, API „Dashboard: Systemzustand und Sicherheit“) – nur lesend, Programme nur mit
// festen Argumenten, mit Zeitlimit, nie über eine Shell:
//   - RAID aus /proc/mdstat (jede Messung);
//   - SMART per „smartctl --scan -j“ und je Gerät „smartctl -H -A -j -n standby“ (alle 6 h; schlafende Platten werden
//     nicht geweckt; Seriennummern werden nicht übernommen);
//   - Kernel-Fehler der letzten 24 h aus „journalctl -k“ (OOM-Kill, segfault, I/O-, Dateisystem-, ATA-Fehler) –
//     gemeldet werden nur Art, Zeit und Prozessname bzw. Gerät, nie die Meldung;
//   - Zeitsynchronisation („timedatectl show“, Abweichung aus „timedatectl timesync-status“ bzw. „chronyc -c tracking“ –
//     ohne Server-Namen/Adressen);
//   - Cron: /etc/crontab, /etc/cron.d, /var/spool/cron/crontabs und die run-parts-Verzeichnisse – nur Zeitplan, Benutzer
//     und Datei, nie der Befehl;
//   - Mail-Warteschlange: „postqueue -j“ (nur queue_name gezählt) bzw. „exim -bpc“;
//   - SSH: fehlgeschlagene Anmeldungen (24 h) aus dem Journal von ssh/sshd – nur gezählt;
//   - fail2ban: „fail2ban-client status [<jail>]“ – nur die Zähler, nie die Liste gebannter Adressen.
//
// Alle 5 Minuten (einzelne Teile seltener).
const (
	systemEvery     = 5 * time.Minute
	smartEvery      = 6 * time.Hour
	slowSystemEvery = 15 * time.Minute
	maxCron         = 300
	maxKernelRecent = 50
	maxDisks        = 32
	maxJails        = 50
)

// systemState: Zustand der Erhebung (nur aus TickSystem) und letzter Stand (unter Collector.mu).
type systemState struct {
	smartAt  time.Time
	disks    []api.DiskHealth
	slowAt   time.Time
	kernel   *api.KernelEvents
	timeSync *api.TimeSync
	cron     []api.CronEntry
	cronCut  bool
	ssh      *api.SSHFailures
}

var (
	mdLineRe     = regexp.MustCompile(`^(md[0-9a-z_]+)\s*:\s*(active|inactive)(?:\s+\((?:auto-)?read-only\))?\s*(raid\d+|linear|multipath|faulty)?\s*(.*)$`)
	mdStatusRe   = regexp.MustCompile(`\[(\d+)/(\d+)\]\s*\[([U_]+)\]`)
	mdSyncRe     = regexp.MustCompile(`(resync|recovery|check|reshape|repair)\s*=\s*([0-9.]+)%`)
	mdDeviceRe   = regexp.MustCompile(`^([a-zA-Z0-9_-]+)\[\d+\](\([FSWR]\))?$`)
	devNameRe    = regexp.MustCompile(`^/dev/[a-zA-Z0-9_/-]{1,40}$`)
	oomRe        = regexp.MustCompile(`(?:Out of memory|Memory cgroup out of memory): Killed process \d+ \(([^)]{1,32})\)`)
	segfaultRe   = regexp.MustCompile(`(?:^|\s)([^\s\[]{1,32})\[\d+\]: segfault at`)
	ioErrRe      = regexp.MustCompile(`I/O error, dev ([a-z0-9]{1,16})`)
	fsErrRe      = regexp.MustCompile(`(EXT4-fs|BTRFS) (?:error|critical) \(device ([a-z0-9_-]{1,32})\)`)
	xfsErrRe     = regexp.MustCompile(`(XFS) \(([a-z0-9_-]{1,32})\): .*(?:[Cc]orruption|I/O [Ee]rror|shut down|xfs_do_force_shutdown)`)
	ataErrRe     = regexp.MustCompile(`(ata\d+(?:\.\d+)?): (?:exception Emask|failed command|status: \{|error: \{|SError:|hard resetting link)`)
	cronUserRe   = regexp.MustCompile(`^[a-z_][a-z0-9_.-]{0,31}\$?$`)
	cronFileRe   = regexp.MustCompile(`^[A-Za-z0-9_.-]{1,64}$`)
	cronFieldRe  = regexp.MustCompile(`^[0-9*/,A-Za-z-]{1,40}$`)
	tsOffsetRe   = regexp.MustCompile(`(?m)^\s*Offset:\s*([+-]?[0-9.]+)(us|µs|ms|s|min)\s*$`)
	jailListRe   = regexp.MustCompile(`Jail list:\s*(.*)`)
	f2bNumberRe  = regexp.MustCompile(`(?m)(Currently failed|Total failed|Currently banned|Total banned):\s*(\d+)`)
	sshFailedRe  = regexp.MustCompile(`Failed (?:password|publickey|keyboard-interactive|none) for|maximum authentication attempts exceeded`)
	sshInvalidRe = regexp.MustCompile(`Invalid user .* from|invalid user .* \[preauth\]`)
	sshAccRe     = regexp.MustCompile(`Accepted (?:password|publickey|keyboard-interactive)`)
)

// parseMdstat liest /proc/mdstat.
func parseMdstat(text string) []api.RaidArray {
	var out []api.RaidArray
	var cur *api.RaidArray
	for _, line := range strings.Split(text, "\n") {
		if m := mdLineRe.FindStringSubmatch(strings.TrimSpace(line)); m != nil && !strings.HasPrefix(line, " ") {
			out = append(out, api.RaidArray{Name: m[1], State: m[2], Level: m[3], Devices: []string{}})
			cur = &out[len(out)-1]
			for _, f := range strings.Fields(m[4]) {
				if d := mdDeviceRe.FindStringSubmatch(f); d != nil && len(cur.Devices) < 32 {
					name := d[1]
					if d[2] == "(F)" {
						name += " (ausgefallen)"
						cur.Degraded = true
					} else if d[2] == "(S)" {
						name += " (Reserve)"
					}
					cur.Devices = append(cur.Devices, name)
				}
			}
			if cur.State == "inactive" {
				cur.Degraded = true
			}
			continue
		}
		if cur == nil {
			continue
		}
		if m := mdStatusRe.FindStringSubmatch(line); m != nil {
			cur.Status = m[3]
			if strings.Contains(m[3], "_") || m[1] != m[2] {
				cur.Degraded = true
			}
		}
		if m := mdSyncRe.FindStringSubmatch(line); m != nil {
			if p, err := strconv.ParseFloat(m[2], 64); err == nil {
				cur.SyncAction, cur.SyncPercent = m[1], &p
			}
		}
		if strings.TrimSpace(line) == "" {
			cur = nil
		}
	}
	return out
}

// smartDisk liest die JSON-Ausgabe von „smartctl -H -A -j“ (ohne Seriennummer, WWN, Firmware).
func smartDisk(dev, out string) (api.DiskHealth, bool) {
	var s struct {
		Device struct {
			Type string `json:"type"`
		} `json:"device"`
		ModelName   string `json:"model_name"`
		PowerMode   string `json:"power_mode"`
		SmartStatus *struct {
			Passed bool `json:"passed"`
		} `json:"smart_status"`
		Temperature *struct {
			Current int `json:"current"`
		} `json:"temperature"`
		PowerOnTime *struct {
			Hours int64 `json:"hours"`
		} `json:"power_on_time"`
		Ata *struct {
			Table []struct {
				ID  int `json:"id"`
				Raw struct {
					Value int64 `json:"value"`
				} `json:"raw"`
			} `json:"table"`
		} `json:"ata_smart_attributes"`
		UserCapacity *struct {
			Bytes uint64 `json:"bytes"`
		} `json:"user_capacity"`
		Nvme *struct {
			PercentageUsed int   `json:"percentage_used"`
			MediaErrors    int64 `json:"media_errors"`
		} `json:"nvme_smart_health_information_log"`
		Smartctl struct {
			ExitStatus int `json:"exit_status"`
		} `json:"smartctl"`
	}
	if json.Unmarshal([]byte(out), &s) != nil {
		return api.DiskHealth{}, false
	}
	d := api.DiskHealth{Device: dev, Type: cleanLabel(s.Device.Type, 16), Model: cleanLabel(s.ModelName, 64)}
	// -n standby: schlafende Platte nicht geweckt (Bit 1 des Exit-Status, keine Werte)
	if s.SmartStatus == nil && s.Smartctl.ExitStatus&2 != 0 {
		d.Standby = true
		return d, true
	}
	if s.SmartStatus != nil {
		p := s.SmartStatus.Passed
		d.Passed = &p
	}
	if s.Temperature != nil && s.Temperature.Current > 0 && s.Temperature.Current < 150 {
		t := s.Temperature.Current
		d.TemperatureC = &t
	}
	if s.PowerOnTime != nil && s.PowerOnTime.Hours > 0 {
		h := s.PowerOnTime.Hours
		d.PowerOnHours = &h
	}
	if s.UserCapacity != nil && s.UserCapacity.Bytes > 0 {
		b := s.UserCapacity.Bytes
		d.SizeBytes = &b
	}
	if s.Ata != nil {
		for _, a := range s.Ata.Table {
			v := a.Raw.Value
			switch a.ID {
			case 5:
				d.Reallocated = &v
			case 197:
				d.Pending = &v
			case 198:
				d.Uncorrectable = &v
			}
		}
	}
	if s.Nvme != nil {
		u, m := s.Nvme.PercentageUsed, s.Nvme.MediaErrors
		d.PercentUsed, d.MediaErrors = &u, &m
	}
	return d, true
}

// diskFailing: SMART-Bewertung negativ oder Medienfehler/umgelagerte/schwebende Sektoren.
func diskFailing(d api.DiskHealth) bool {
	pos := func(v *int64) bool { return v != nil && *v > 0 }
	return (d.Passed != nil && !*d.Passed) || pos(d.Pending) || pos(d.Uncorrectable) || pos(d.MediaErrors)
}

// collectSmart fragt smartctl nach den Geräten und ihren Werten (nur lesend).
func (c *Collector) collectSmart(ctx context.Context) []api.DiskHealth {
	if c.Exec == nil {
		return nil
	}
	if _, err := c.Exec.LookPath("smartctl"); err != nil {
		return nil
	}
	sctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	out, _ := run(sctx, c.Exec, "smartctl", "--scan", "-j")
	cancel()
	var scan struct {
		Devices []struct {
			Name string `json:"name"`
			Type string `json:"type"`
		} `json:"devices"`
	}
	if json.Unmarshal([]byte(out), &scan) != nil {
		return nil
	}
	disks := []api.DiskHealth{}
	for _, d := range scan.Devices {
		if len(disks) >= maxDisks || !devNameRe.MatchString(d.Name) {
			continue
		}
		dctx, cancel := context.WithTimeout(ctx, 30*time.Second)
		// Exit-Status ≠ 0 ist bei smartctl eine Bitmaske (auch bei lesbaren Werten): Ausgabe trotzdem auswerten
		text, _ := run(dctx, c.Exec, "smartctl", "-H", "-A", "-j", "-n", "standby", d.Name)
		cancel()
		if h, ok := smartDisk(d.Name, text); ok {
			disks = append(disks, h)
		}
	}
	return disks
}

// parseKernelLog wertet „journalctl -k -o short-unix“ aus: je Art die Anzahl, die neuesten Einträge.
func parseKernelLog(text string) *api.KernelEvents {
	k := &api.KernelEvents{WindowHours: 24, Counts: map[string]int{"oom": 0, "segfault": 0, "io": 0, "fs": 0, "ata": 0}, Recent: []api.KernelEvent{}}
	var all []api.KernelEvent
	sc := bufio.NewScanner(strings.NewReader(text))
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	for sc.Scan() {
		line := sc.Text()
		ts, rest, ok := strings.Cut(line, " ")
		if !ok {
			continue
		}
		sec, err := strconv.ParseFloat(ts, 64)
		if err != nil {
			continue
		}
		at := time.Unix(int64(sec), 0).UTC()
		var kind, subject string
		switch {
		case oomRe.MatchString(rest):
			kind, subject = "oom", oomRe.FindStringSubmatch(rest)[1]
		case segfaultRe.MatchString(rest):
			kind, subject = "segfault", segfaultRe.FindStringSubmatch(rest)[1]
		case xfsErrRe.MatchString(rest):
			m := xfsErrRe.FindStringSubmatch(rest)
			kind, subject = "fs", m[2]+" ("+m[1]+")"
		case fsErrRe.MatchString(rest):
			m := fsErrRe.FindStringSubmatch(rest)
			kind, subject = "fs", m[2]+" ("+m[1]+")"
		case ioErrRe.MatchString(rest):
			kind, subject = "io", ioErrRe.FindStringSubmatch(rest)[1]
		case ataErrRe.MatchString(rest):
			kind, subject = "ata", ataErrRe.FindStringSubmatch(rest)[1]
		default:
			continue
		}
		k.Counts[kind]++
		all = append(all, api.KernelEvent{At: at, Kind: kind, Subject: cleanLabel(subject, 48)})
	}
	sort.SliceStable(all, func(i, j int) bool { return all[i].At.After(all[j].At) })
	if len(all) > maxKernelRecent {
		all = all[:maxKernelRecent]
	}
	k.Recent = append(k.Recent, all...)
	return k
}

// parseCron liest eine Crontab: system = mit Benutzerspalte (/etc/crontab, cron.d), sonst Benutzer = Dateiname.
func parseCron(text, file, user string, system bool) []api.CronEntry {
	var out []api.CronEntry
	for _, line := range strings.Split(text, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || line[0] == '#' {
			continue
		}
		f := strings.Fields(line)
		if len(f) == 0 {
			continue
		}
		var sched []string
		var rest []string
		if strings.HasPrefix(f[0], "@") {
			if !cronFieldRe.MatchString(f[0][1:]) {
				continue
			}
			sched, rest = f[:1], f[1:]
		} else {
			if len(f) < 6 || strings.Contains(f[0], "=") {
				continue // Variablen (MAILTO=…, PATH=…) und Kaputtes
			}
			ok := true
			for _, x := range f[:5] {
				ok = ok && cronFieldRe.MatchString(x)
			}
			if !ok {
				continue
			}
			sched, rest = f[:5], f[5:]
		}
		u := user
		if system {
			if len(rest) < 2 || !cronUserRe.MatchString(rest[0]) {
				continue
			}
			u = rest[0]
		} else if len(rest) < 1 {
			continue
		}
		out = append(out, api.CronEntry{File: file, User: u, Schedule: strings.Join(sched, " ")})
	}
	return out
}

// collectCron: alle Cron-Einträge (nur Zeitplan, Benutzer, Datei) und die Skripte der run-parts-Verzeichnisse.
func collectCron(root string) ([]api.CronEntry, bool) {
	out := []api.CronEntry{}
	add := func(list []api.CronEntry) {
		out = append(out, list...)
	}
	add(parseCron(readSmall(root+"/etc/crontab", 256<<10), "/etc/crontab", "", true))
	files, _ := filepath.Glob(root + "/etc/cron.d/*")
	sort.Strings(files)
	for _, f := range files {
		if b := filepath.Base(f); cronFileRe.MatchString(b) && !strings.HasPrefix(b, ".") {
			add(parseCron(readSmall(f, 256<<10), "/etc/cron.d/"+b, "", true))
		}
	}
	files, _ = filepath.Glob(root + "/var/spool/cron/crontabs/*")
	sort.Strings(files)
	for _, f := range files {
		if b := filepath.Base(f); cronUserRe.MatchString(b) {
			add(parseCron(readSmall(f, 256<<10), "/var/spool/cron/crontabs/"+b, b, false))
		}
	}
	for _, p := range []string{"hourly", "daily", "weekly", "monthly"} {
		files, _ = filepath.Glob(root + "/etc/cron." + p + "/*")
		sort.Strings(files)
		for _, f := range files {
			if b := filepath.Base(f); cronFileRe.MatchString(b) && !strings.HasPrefix(b, ".") && b != "placeholder" {
				add([]api.CronEntry{{File: "/etc/cron." + p + "/" + b, User: "root", Schedule: "@" + p}})
			}
		}
	}
	if len(out) > maxCron {
		return out[:maxCron], true
	}
	return out, false
}

// parseTimedatectl: „timedatectl show“ (NTP=yes, NTPSynchronized=yes).
func parseTimedatectl(out string) (ntp, synced *bool) {
	for _, line := range strings.Split(out, "\n") {
		k, v, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok {
			continue
		}
		b := v == "yes"
		switch k {
		case "NTP":
			ntp = &b
		case "NTPSynchronized":
			synced = &b
		}
	}
	return ntp, synced
}

// parseTimesyncOffset: „Offset: -1.234ms“ aus „timedatectl timesync-status“ in Sekunden.
func parseTimesyncOffset(out string) *float64 {
	m := tsOffsetRe.FindStringSubmatch(out)
	if m == nil {
		return nil
	}
	v, err := strconv.ParseFloat(m[1], 64)
	if err != nil {
		return nil
	}
	switch m[2] {
	case "us", "µs":
		v /= 1e6
	case "ms":
		v /= 1e3
	case "min":
		v *= 60
	}
	return &v
}

// parseChronyTracking: Feld „System time“ (Sekunden) aus „chronyc -c tracking“ (CSV; Ref-Name wird nicht gelesen).
func parseChronyTracking(out string) (offset *float64, synced *bool) {
	f := strings.Split(strings.TrimSpace(out), ",")
	if len(f) < 6 {
		return nil, nil
	}
	if v, err := strconv.ParseFloat(f[4], 64); err == nil {
		offset = &v
	}
	// Stratum 0 bzw. Ref-ID 0 = nicht synchronisiert
	st, err := strconv.Atoi(f[2])
	b := err == nil && st > 0 && st < 16 && f[0] != "00000000"
	return offset, &b
}

// collectTimeSync: timesyncd/timedatectl, sonst chrony.
func (c *Collector) collectTimeSync(ctx context.Context) *api.TimeSync {
	if c.Exec == nil {
		return nil
	}
	ts := &api.TimeSync{Source: "none"}
	if _, err := c.Exec.LookPath("chronyc"); err == nil {
		tctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		out, err := run(tctx, c.Exec, "chronyc", "-c", "tracking")
		cancel()
		if err == nil {
			ts.Source = "chrony"
			ts.OffsetSeconds, ts.Synchronized = parseChronyTracking(out)
		}
	}
	if _, err := c.Exec.LookPath("timedatectl"); err == nil {
		tctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		out, err := run(tctx, c.Exec, "timedatectl", "show")
		cancel()
		if err == nil {
			ntp, synced := parseTimedatectl(out)
			ts.NTPEnabled = ntp
			if ts.Synchronized == nil {
				ts.Synchronized = synced
			}
			if ts.Source == "none" && ntp != nil && *ntp {
				ts.Source = "timesyncd"
				tctx, cancel := context.WithTimeout(ctx, 10*time.Second)
				if out, err := run(tctx, c.Exec, "timedatectl", "timesync-status"); err == nil {
					ts.OffsetSeconds = parseTimesyncOffset(out)
				}
				cancel()
			}
		}
	}
	if ts.Source == "none" && ts.Synchronized == nil {
		return nil
	}
	return ts
}

// parsePostqueue zählt „postqueue -j“ (eine JSON-Zeile je Nachricht) je queue_name; Adressen werden nicht gelesen.
func parsePostqueue(out string) *api.MailQueue {
	q := &api.MailQueue{MTA: "postfix"}
	var active, deferred, hold int
	for _, line := range strings.Split(out, "\n") {
		if strings.TrimSpace(line) == "" {
			continue
		}
		var m struct {
			Queue string `json:"queue_name"`
		}
		if json.Unmarshal([]byte(line), &m) != nil {
			continue
		}
		q.Total++
		switch m.Queue {
		case "active", "incoming":
			active++
		case "deferred":
			deferred++
		case "hold":
			hold++
		}
	}
	q.Active, q.Deferred, q.Hold = &active, &deferred, &hold
	return q
}

// collectMailQueue: Postfix (postqueue -j) bzw. Exim (exim -bpc / exim4 -bpc).
func (c *Collector) collectMailQueue(ctx context.Context) *api.MailQueue {
	if c.Exec == nil {
		return nil
	}
	qctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	if _, err := c.Exec.LookPath("postqueue"); err == nil && dirExists(c.Root+"/etc/postfix") {
		if out, err := run(qctx, c.Exec, "postqueue", "-j"); err == nil {
			return parsePostqueue(out)
		}
	}
	for _, bin := range []string{"exim", "exim4"} {
		if _, err := c.Exec.LookPath(bin); err == nil {
			if out, err := run(qctx, c.Exec, bin, "-bpc"); err == nil {
				if n, err := strconv.Atoi(strings.TrimSpace(out)); err == nil && n >= 0 {
					return &api.MailQueue{MTA: "exim", Total: n}
				}
			}
		}
	}
	return nil
}

// countSSH zählt Anmeldungen im Journal von ssh/sshd (-o cat: nur die Meldungen).
func countSSH(out string) *api.SSHFailures {
	s := &api.SSHFailures{WindowHours: 24}
	for _, line := range strings.Split(out, "\n") {
		switch {
		case sshFailedRe.MatchString(line):
			s.Failed++
		case sshInvalidRe.MatchString(line):
			s.InvalidUsers++
		case sshAccRe.MatchString(line):
			s.Accepted++
		}
	}
	return s
}

// parseFail2ban: Zähler aus „fail2ban-client status <jail>“ (die Liste gebannter Adressen wird übergangen).
func parseFail2ban(jail, out string) api.Fail2banJail {
	j := api.Fail2banJail{Jail: jail}
	for _, m := range f2bNumberRe.FindAllStringSubmatch(out, -1) {
		n, _ := strconv.Atoi(m[2])
		switch m[1] {
		case "Currently failed":
			j.CurrentlyFailed = n
		case "Total failed":
			j.TotalFailed = n
		case "Currently banned":
			j.CurrentlyBanned = n
		case "Total banned":
			j.TotalBanned = n
		}
	}
	return j
}

func (c *Collector) collectFail2ban(ctx context.Context) []api.Fail2banJail {
	if c.Exec == nil {
		return nil
	}
	if _, err := c.Exec.LookPath("fail2ban-client"); err != nil {
		return nil
	}
	fctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	out, err := run(fctx, c.Exec, "fail2ban-client", "status")
	if err != nil {
		return nil
	}
	m := jailListRe.FindStringSubmatch(out)
	if m == nil {
		return nil
	}
	jails := []api.Fail2banJail{}
	for _, j := range strings.Split(m[1], ",") {
		j = strings.TrimSpace(j)
		if !jailSectionRe.MatchString("["+j+"]") || len(jails) >= maxJails {
			continue
		}
		if text, err := run(fctx, c.Exec, "fail2ban-client", "status", j); err == nil {
			jails = append(jails, parseFail2ban(j, text))
		}
	}
	return jails
}

// journal: „journalctl“ mit festen Argumenten (24 h), Ausgabe begrenzt; "" ohne journalctl.
func (c *Collector) journal(ctx context.Context, args ...string) string {
	if c.Exec == nil {
		return ""
	}
	if _, err := c.Exec.LookPath("journalctl"); err != nil {
		return ""
	}
	jctx, cancel := context.WithTimeout(ctx, time.Minute)
	defer cancel()
	out, _ := run(jctx, c.Exec, append([]string{"journalctl", "--no-pager", "-q", "--since=-24h"}, args...)...)
	return out
}

// TickSystem erhebt den Systemzustand (RAID jedes Mal, SMART alle 6 h, Kernel/Zeit/Cron/SSH alle 15 min).
func (c *Collector) TickSystem(ctx context.Context) {
	now := c.clock()
	s := &c.sys
	if s.smartAt.IsZero() || now.Sub(s.smartAt) >= smartEvery {
		s.smartAt = now
		s.disks = c.collectSmart(ctx)
	}
	if s.slowAt.IsZero() || now.Sub(s.slowAt) >= slowSystemEvery-5*time.Second {
		s.slowAt = now
		if out := c.journal(ctx, "-k", "-o", "short-unix"); out != "" {
			s.kernel = parseKernelLog(out)
		}
		s.timeSync = c.collectTimeSync(ctx)
		s.cron, s.cronCut = collectCron(c.Root)
		if out := c.journal(ctx, "-u", "ssh.service", "-u", "sshd.service", "-o", "cat"); out != "" {
			s.ssh = countSSH(out)
		}
	}
	mdstat := readSmall(c.Root+"/proc/mdstat", 256<<10)
	blocks := collectBlocks(c.Root)
	h := &api.SystemHealth{CheckedAt: truncSecond(now), Raid: parseMdstat(mdstat), Disks: s.disks, Blocks: blocks,
		Kernel: s.kernel, TimeSync: s.timeSync, Cron: s.cron, MailQueue: c.collectMailQueue(ctx), SSH: s.ssh, Fail2ban: c.collectFail2ban(ctx),
		Truncated: s.cronCut}
	if h.Raid == nil {
		h.Raid = []api.RaidArray{}
	}
	// Größen: Arrays aus mdstat (sonst /sys/block), SMART-Geräte aus /sys/block (sonst aus smartctl)
	sizes := parseMdSizes(mdstat)
	for i := range h.Raid {
		if n, ok := sizes[h.Raid[i].Name]; ok && n > 0 {
			h.Raid[i].SizeBytes = &n
		} else {
			for _, b := range blocks {
				if b.Name == h.Raid[i].Name {
					n := b.SizeBytes
					h.Raid[i].SizeBytes = &n
				}
			}
		}
	}
	for i := range h.Disks {
		if n := blockSizeFor(h.Disks[i].Device, blocks); n != nil {
			h.Disks[i].SizeBytes = n
		}
	}
	h.Filesystems = []api.FsInfo{}
	if c.Filesystems != nil {
		h.Filesystems = filesystemInfos(c.Filesystems())
	}
	if h.Disks == nil {
		h.Disks = []api.DiskHealth{}
	} else {
		at := truncSecond(s.smartAt)
		h.DisksAt = &at
	}
	if h.Cron == nil {
		h.Cron = []api.CronEntry{}
	}
	if h.Fail2ban == nil {
		h.Fail2ban = []api.Fail2banJail{}
	}
	st := &api.OpsStorage{RaidDegraded: []string{}, SmartFailing: []string{}}
	for _, r := range h.Raid {
		if r.Degraded {
			st.RaidDegraded = append(st.RaidDegraded, r.Name)
		}
	}
	for _, d := range h.Disks {
		if diskFailing(d) {
			st.SmartFailing = append(st.SmartFailing, strings.TrimPrefix(d.Device, "/dev/"))
		}
	}
	c.mu.Lock()
	c.system, c.storage = h, st
	c.mu.Unlock()
}
