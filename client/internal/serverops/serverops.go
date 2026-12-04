// Package serverops sammelt Betriebsdaten eines Linux-Servers fürs Dashboard (API „Dashboard: Betriebsdaten
// der Server“): Zustand wichtiger systemd-Dienste, Webserver-Anfragen und 5xx-Anteil, PHP-FPM, Datenbanken,
// TLS-Ablauf, ausstehende Paket-Updates und „Neustart erforderlich“.
//
// Grundsätze: Nur lesen, nichts am Server umkonfigurieren. Fehlt eine Quelle (kein stub_status, keine
// Protokolle, kein apt), fehlt der Wert. Programme laufen nur mit festen Argumentlisten (keine Shell), mit
// Zeitlimit und begrenzter Ausgabe; Datenbanken werden nur mit SHOW/SELECT in nur lesenden Sitzungen gefragt
// (databases.Detector.Status), höchstens einmal pro Minute; apt höchstens alle 6 Stunden und nie „apt update“.
//
// Takt: Webserver und PHP-FPM alle 20 s, Dienste/Neustart/Datenbanken/Prozesse jede Minute, Stichprobe der
// laufenden Datenbank-Abfragen alle 30 s (dbload.go), Systemzustand alle 5 min (system.go; SMART alle 6 h), TLS stündlich,
// Updates und Software-Bestand alle 6 Stunden, Fehlerprotokolle und
// Details jede Minute. Die schnellen Werte gehen mit den Messwerten (metrics) in
// den Heartbeat, die seltenen als „ops“ nur bei Änderung bzw. alle 5 Minuten, die Detail-Listen als
// „ops.details“ (details.go).
package serverops

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/LuMa-Medien/polder/client/internal/api"
	"github.com/LuMa-Medien/polder/client/internal/databases"
)

// Takte und Grenzen.
const (
	fastEvery    = 20 * time.Second
	minuteEvery  = time.Minute
	tlsEvery     = time.Hour
	updatesEvery = 6 * time.Hour
	// opsResend: „ops“ unverändert spätestens nach dieser Zeit erneut melden
	opsResend = 5 * time.Minute
	// fastMaxAge: PHP-FPM- und Datenbankwerte älter als das werden nicht mehr gemeldet
	fastMaxAge = 3 * time.Minute
	// maxOutput: höchstens so viel Ausgabe eines Programms wird gelesen (Rest verworfen)
	maxOutput = 4 << 20
)

// Collector sammelt die Betriebsdaten im Hintergrund (Run) und liefert sie für den Heartbeat.
type Collector struct {
	Log  *slog.Logger
	Exec databases.Exec
	// Detector liefert die Datenbank-Erkennung mit den aktuellen Zugangsdaten (nil bzw. Ergebnis nil = keine).
	Detector func() *databases.Detector
	// Enabled: sammeln nur, solange das true liefert (Agent: Gerät ist ein Server); nil = immer.
	Enabled func() bool
	// Filesystems liefert die zuletzt gemessenen Dateisysteme (Agent: Metrik-Sampler); nil = keine Tabelle.
	Filesystems func() []api.Filesystem
	// Root ist ein Präfix für alle Dateipfade (Tests mit nachgebauten Dateien); leer = echtes System.
	Root string
	// StatusURLs überschreibt die geprüften Status-Seiten der Webserver (Tests); nil = Standard.
	StatusURLs []StatusURL

	now    func() time.Time
	client *http.Client

	mu       sync.Mutex
	web      webState
	fpm      *api.PhpFpmMetrics
	fpmAt    time.Time
	dbs      []api.DbStatusMetric
	dbsAt    time.Time
	db       dbState
	services *api.ServicesReport
	reboot   *bool
	tls      *api.TLSReport
	updates  *api.UpdatesReport
	sentKey  string
	sentAt   time.Time

	// Details
	tlsCerts      []api.TLSCertDetail
	tlsCut        bool
	updateItems   []api.UpdateDetail
	failedDetails []api.FailedUnit
	h5            h5State
	errs          errLogState
	errFiles      []logFile
	details       *api.OpsDetails
	detailsKey    string
	detSentKey    string
	detSentAt     time.Time
	// detFailed/detSentFailed: fehlgeschlagene Units im zuletzt gebauten bzw. gemeldeten Stand – ändern sie sich,
	// gehen die Details sofort mit (ohne detailsMinGap)
	detFailed     string
	detSentFailed string
	// pkgCache: Paket je Unit-Datei (dpkg -S); unitLogs: Journal je fehlgeschlagener Unit; nur aus TickMinute benutzt
	pkgCache map[string]pkgEntry
	unitLogs map[string]unitLogEntry

	// Datenbank-Last (dbload.go): angemeldete Instanzen (unter mu) und Stichproben (eigener Mutex)
	dbTarget *dbTarget
	dbl      dbLoadState
	// Verursacher der Auslastung (procs.go): Zustand nur aus TickMinute, Ergebnis unter mu
	procs       procState
	procDetails *api.ProcessDetails
	// HTTP-Statistik (httpstats.go, unter mu)
	http httpState
	// Software-Bestand (inventory.go) und was läuft (runtime.go): eigene Teile der ops-Meldung (unter mu)
	software    *api.SoftwareInventory
	softwareKey string
	swSent      partSent
	runtime     *api.RuntimeDetails
	runtimeKey  string
	rtSent      partSent
	// Systemzustand (system.go): Erhebung nur aus TickSystem, Ergebnis unter mu
	sys     systemState
	system  *api.SystemHealth
	storage *api.OpsStorage
	// rtAt: letzte Erhebung von runtime (nur aus TickMinute)
	rtAt time.Time
}

// partSent: zuletzt bestätigte Meldung eines Teils (Prüfsumme und Zeitpunkt).
type partSent struct {
	key string
	at  time.Time
}

// due: Teil in diese Meldung? Bei Änderung frühestens minGap nach der letzten, sonst nach resend.
func (p partSent) due(key string, now time.Time, minGap, resend time.Duration) bool {
	if key == "" {
		return false
	}
	if p.at.IsZero() {
		return true
	}
	since := now.Sub(p.at)
	return since >= resend || (key != p.key && since >= minGap)
}

// New liefert einen Collector für dieses System.
func New(log *slog.Logger, ex databases.Exec) *Collector {
	return &Collector{Log: log, Exec: ex, now: time.Now}
}

func (c *Collector) clock() time.Time {
	if c.now == nil {
		return time.Now()
	}
	return c.now()
}

func (c *Collector) enabled() bool { return c.Enabled == nil || c.Enabled() }

func (c *Collector) logger() *slog.Logger {
	if c.Log == nil {
		return slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	return c.Log
}

// Run sammelt, bis ctx endet (auf anderen Plattformen als Linux sofort zurück).
func (c *Collector) Run(ctx context.Context) {
	if !supported {
		return
	}
	var wg sync.WaitGroup
	for _, l := range []struct {
		every, delay time.Duration
		fn           func(context.Context)
	}{
		{fastEvery, 0, c.TickFast},
		{minuteEvery, 5 * time.Second, c.TickMinute},
		{dbSampleEvery, 20 * time.Second, c.TickDBLoad},
		{tlsEvery, 30 * time.Second, c.TickTLS},
		{updatesEvery, 2 * time.Minute, c.TickUpdates},
		// nach der ersten Anmeldung an den Datenbanken (TickMinute), versetzt zu den Updates
		{inventoryEvery, 3 * time.Minute, c.TickInventory},
		{systemEvery, 40 * time.Second, c.TickSystem},
	} {
		wg.Add(1)
		go func() {
			defer wg.Done()
			c.loop(ctx, l.every, l.delay, l.fn)
		}()
	}
	wg.Wait()
}

func (c *Collector) loop(ctx context.Context, every, delay time.Duration, fn func(context.Context)) {
	select {
	case <-ctx.Done():
		return
	case <-time.After(delay):
	}
	t := time.NewTicker(every)
	defer t.Stop()
	for {
		if c.enabled() {
			c.safe(ctx, fn)
		}
		select {
		case <-ctx.Done():
			return
		case <-t.C:
		}
	}
}

// safe: ein Fehler in einer Messung darf den Agent nicht beenden.
func (c *Collector) safe(ctx context.Context, fn func(context.Context)) {
	defer func() {
		if r := recover(); r != nil {
			c.logger().Warn("Betriebsdaten: Messung abgebrochen", "err", r)
		}
	}()
	fn(ctx)
}

// TickFast misst Webserver und PHP-FPM.
func (c *Collector) TickFast(ctx context.Context) {
	now := c.clock()
	c.sampleWeb(ctx, now)
	fpm, err := countFPM(c.Root + "/proc")
	c.mu.Lock()
	defer c.mu.Unlock()
	if err == nil {
		c.fpm, c.fpmAt = fpm, now
	}
}

// TickMinute misst Dienste, „Neustart erforderlich“, die Datenbanken und die Prozesse, liest die
// Fehlerprotokolle und stellt die Details zusammen.
func (c *Collector) TickMinute(ctx context.Context) {
	sctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	services, failed, rows, err := collectServiceRows(sctx, c.Exec, c.Root)
	cancel()
	if err != nil {
		c.logger().Debug("Betriebsdaten: systemd nicht lesbar", "err", err)
	}
	fctx, cancel := context.WithTimeout(ctx, time.Minute)
	failedDetails := c.failedUnitDetails(fctx, failed)
	cancel()
	reboot := rebootRequired(c.Root)
	dbs := c.pollDatabases(ctx, c.clock())
	procs := c.scanProcesses(c.clock())
	c.mu.Lock()
	c.services, c.reboot, c.failedDetails = services, reboot, failedDetails
	if procs != nil {
		c.procDetails = procs
	}
	if dbs != nil {
		c.dbs, c.dbsAt = dbs, c.clock()
	}
	c.mu.Unlock()
	// was läuft: alle 5 Minuten (Dienste und Timer nur mit systemd)
	if now := c.clock(); c.rtAt.IsZero() || now.Sub(c.rtAt) >= runtimeEvery-5*time.Second {
		c.rtAt = now
		rctx, cancel := context.WithTimeout(ctx, time.Minute)
		rt := c.collectRuntime(rctx, rows, now)
		cancel()
		key := runtimeKey(rt)
		c.mu.Lock()
		c.runtime, c.runtimeKey = rt, key
		c.mu.Unlock()
	}
	c.readErrorLogs(c.clock())
	c.buildDetails(c.clock())
}

// TickTLS liest die Zertifikate der Webserver-Konfiguration und ermittelt dabei die Fehlerprotokolle.
func (c *Collector) TickTLS(context.Context) {
	w := scanWebConf(c.Root)
	tls, certs, cut := collectTLS(c.Root, w)
	files := errorLogFiles(c.Root, w)
	c.mu.Lock()
	c.tls, c.tlsCerts, c.tlsCut, c.errFiles = tls, certs, cut, files
	c.mu.Unlock()
}

// TickUpdates zählt die ausstehenden Paket-Updates (apt list --upgradable, kein apt update).
func (c *Collector) TickUpdates(ctx context.Context) {
	uctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	u, items, err := collectUpdates(uctx, c.Exec, c.clock())
	if err != nil {
		c.logger().Debug("Betriebsdaten: Paket-Updates nicht lesbar", "err", err)
	}
	c.mu.Lock()
	c.updates, c.updateItems = u, items
	c.mu.Unlock()
}

// Fast liefert Webserver (Mittel/Maximum seit dem letzten Aufruf), PHP-FPM und Datenbanken für die Messwerte.
func (c *Collector) Fast() (*api.WebMetrics, *api.PhpFpmMetrics, []api.DbStatusMetric) {
	if !supported || !c.enabled() {
		return nil, nil, nil
	}
	now := c.clock()
	c.mu.Lock()
	defer c.mu.Unlock()
	web := c.web.take()
	var fpm *api.PhpFpmMetrics
	if c.fpm != nil && now.Sub(c.fpmAt) <= fastMaxAge {
		f := *c.fpm
		fpm = &f
	}
	var dbs []api.DbStatusMetric
	if len(c.dbs) > 0 && now.Sub(c.dbsAt) <= fastMaxAge {
		dbs = append(dbs, c.dbs...)
	}
	return web, fpm, dbs
}

// Report liefert „ops“, wenn sich etwas geändert hat oder die letzte Meldung länger als 5 Minuten her ist bzw. die
// Details fällig sind (detailsDue), sonst nil. key bestätigt die Meldung nach erfolgreichem Heartbeat (Sent); bis
// dahin wird sie erneut geliefert.
func (c *Collector) Report() (r *api.OpsReport, key string) {
	if !supported || !c.enabled() {
		return nil, ""
	}
	now := c.clock()
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.services == nil && c.tls == nil && c.updates == nil && c.reboot == nil && c.details == nil && c.software == nil && c.runtime == nil {
		return nil, ""
	}
	rep := &api.OpsReport{Services: c.services, TLS: c.tls, Updates: c.updates, RebootRequired: c.reboot, Storage: c.storage}
	b, err := json.Marshal(rep)
	if err != nil {
		return nil, ""
	}
	opsKey := string(b)
	details := c.detailsDue(now)
	software := c.software != nil && c.swSent.due(c.softwareKey, now, 0, inventoryResend)
	runtime := c.runtime != nil && c.rtSent.due(c.runtimeKey, now, runtimeMinGap, runtimeResend)
	if !details && !software && !runtime && opsKey == c.sentKey && now.Sub(c.sentAt) < opsResend {
		return nil, ""
	}
	key = opsKey
	if details {
		rep.Details = c.details
		key += partSep + "details:" + c.detailsKey + "/" + c.detFailed
	}
	if software {
		rep.Software = c.software
		key += partSep + "software:" + c.softwareKey
	}
	if runtime {
		rep.Runtime = c.runtime
		key += partSep + "runtime:" + c.runtimeKey
	}
	return rep, key
}

// partSep trennt im Bestätigungsschlüssel „ops“ und die Prüfsummen der mitgesendeten Teile (details, software,
// runtime).
const partSep = "\x00"

// Sent merkt eine erfolgreich gemeldete „ops“-Meldung (und ggf. die mitgesendeten Teile).
func (c *Collector) Sent(key string) {
	if key == "" {
		return
	}
	parts := strings.Split(key, partSep)
	now := c.clock()
	c.mu.Lock()
	defer c.mu.Unlock()
	c.sentKey, c.sentAt = parts[0], now
	for _, p := range parts[1:] {
		name, sum, _ := strings.Cut(p, ":")
		switch name {
		case "details":
			sum, failed, _ := strings.Cut(sum, "/")
			c.detSentKey, c.detSentAt, c.detSentFailed = sum, now, failed
		case "software":
			c.swSent = partSent{sum, now}
		case "runtime":
			c.rtSent = partSent{sum, now}
		}
	}
}

// capWriter nimmt höchstens max Bytes an und verwirft den Rest (Programm läuft trotzdem zu Ende).
type capWriter struct {
	buf bytes.Buffer
	max int
}

func (w *capWriter) Write(p []byte) (int, error) {
	if room := w.max - w.buf.Len(); room > 0 {
		if len(p) > room {
			w.buf.Write(p[:room])
		} else {
			w.buf.Write(p)
		}
	}
	return len(p), nil
}

// run führt ein Programm mit fester Argumentliste aus (C-Locale, ohne Pager/Farben), Ausgabe begrenzt.
func run(ctx context.Context, ex databases.Exec, argv ...string) (string, error) {
	out := &capWriter{max: maxOutput}
	env := []string{"LANG=C", "LC_ALL=C", "SYSTEMD_COLORS=0", "SYSTEMD_PAGER=", "PAGER=cat"}
	err := ex.Run(ctx, out, env, argv...)
	return out.buf.String(), err
}
