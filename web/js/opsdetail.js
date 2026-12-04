// Betriebsdetails eines Servers (GET /devices/{id}/ops, docs/API.md „Dashboard: Betriebsdetails eines Servers
// (Drill-down)“) – reine Logik ohne DOM: Sortierung, Filter, Auswahl „nicht mehr überwachen“ und die Befehle zum
// Kopieren. Die Cloud führt nie etwas aus; alle Namen stammen vom Agent und gelten als nicht vertrauenswürdig:
// Befehle werden nur aus Namen gebaut, die strengen Mustern genügen, und immer in einfache Anführungszeichen gesetzt.

import { percentLevel } from './dashboard.js';
import { intlTag, t } from './i18n.js';

/** Zertifikat gilt als bald ablaufend unter so vielen Tagen (wie Dashboard::TLS_WARN_DAYS). */
export const TLS_WARN_DAYS = 14;

/** Reiter der Detailansicht und welches Kennzeichen der Kachel ihn öffnet. */
export const OPS_TABS = [
  { key: 'tls', get label() { return t('dashboard.od.tab.tls'); }, badge: 'tls', more: ['domains'] },
  { key: 'updates', get label() { return t('dashboard.od.tab.updates'); }, badge: 'updates' },
  // fehlgeschlagene Units und was läuft (Dienste, Timer, Ports, Container)
  { key: 'units', get label() { return t('dashboard.od.tab.units'); }, badge: 'services' },
  { key: 'software', get label() { return t('dashboard.od.tab.software'); }, badge: 'reboot', more: ['eol'] },
  { key: 'system', get label() { return t('dashboard.od.tab.system'); }, badge: 'storage' },
  { key: 'changes', get label() { return t('dashboard.od.tab.changes'); }, badge: 'changes' },
  { key: 'http', get label() { return t('dashboard.od.tab.http'); }, badge: 'web' },
  { key: 'db', get label() { return t('dashboard.od.tab.db'); }, badge: 'db' },
  { key: 'procs', get label() { return t('dashboard.od.tab.procs'); }, badge: 'fpm' },
  { key: 'avail', get label() { return t('dashboard.od.tab.avail'); }, badge: 'avail' },
];

/** Reiter, den CPU/RAM/Load einer Server-Kachel öffnen (Verursacher der Auslastung). */
export const LOAD_TAB = 'procs';

/** Reiter zu einem Kennzeichen der Kachel (opsBadges: key) oder null (kein Drill-down). */
export function tabForBadge(badgeKey) {
  return OPS_TABS.find((tab) => tab.badge === badgeKey || tab.more?.includes(badgeKey))?.key ?? null;
}

// --- Prüfung von Namen ---------------------------------------------------------------------

const CERTBOT_NAME = /^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/;
const PACKAGE_NAME = /^[a-z0-9][a-z0-9+.-]{0,127}(:[a-z0-9]{1,16})?$/;
// wie systemd, aber ohne führendes „-“ (sonst hielte systemctl den Namen für eine Option, z. B. „-.mount“)
const UNIT_NAME = /^[A-Za-z0-9][A-Za-z0-9:_.@\\-]{0,250}\.(service|socket|timer|mount|automount|swap|target|path|slice|scope|device)$/;
const SAFE_PATH = /^\/[A-Za-z0-9._@+/-]{1,1023}$/;
const FINGERPRINT = /^[0-9a-f]{64}$/;
const WEB_SERVERS = ['nginx', 'apache2'];
const HOST_LABEL = /^[A-Za-z0-9*_][A-Za-z0-9*_.-]{0,252}$/;

const str = (v) => (typeof v === 'string' ? v : '');

export const isCertbotName = (v) => CERTBOT_NAME.test(str(v)) && !str(v).includes('..');
export const isPackageName = (v) => PACKAGE_NAME.test(str(v));
export const isUnitName = (v) => UNIT_NAME.test(str(v));
export const isFingerprint = (v) => FINGERPRINT.test(str(v));
/** Absoluter Pfad nur aus unverdächtigen Zeichen, ohne „..“-Teile und doppelte Schrägstriche. */
export function isSafePath(v) {
  const s = str(v);
  return SAFE_PATH.test(s) && !s.split('/').some((p) => p === '..' || p === '.') && !s.includes('//') && !s.endsWith('/');
}

/** Für die POSIX-Shell in einfache Anführungszeichen setzen (' → '\''). */
export function shellQuote(s) {
  return `'${String(s).replace(/'/g, "'\\''")}'`;
}

// --- Zertifikate ---------------------------------------------------------------------------

/** Ganze Tage bis zum Ablauf (abgerundet, negativ = abgelaufen); null ohne gültiges Datum. */
export function certDaysLeft(cert, now = Date.now()) {
  const ms = Date.parse(cert?.notAfter);
  return Number.isFinite(ms) ? Math.floor((ms - now) / 86_400_000) : null;
}

/** Ampel eines Zertifikats: 'bad' (abgelaufen), 'warn' (< 14 Tage), 'ok', 'none' (unbekannt). */
export function certLevel(cert, now = Date.now()) {
  const d = certDaysLeft(cert, now);
  if (d === null) return 'none';
  return d < 0 ? 'bad' : d < TLS_WARN_DAYS ? 'warn' : 'ok';
}

/** Quelle: certbot (verwaltet, gültiger Name) oder Datei. */
export function certSource(cert) {
  return isCertbotName(cert?.certbotName) ? 'certbot' : t('dashboard.od.cert_source_file');
}

/** Zertifikate nach Ablauf (früheste zuerst, ohne Datum zuletzt), dann nach erstem Namen. */
export function sortCerts(certs) {
  const at = (c) => {
    const ms = Date.parse(c?.notAfter);
    return Number.isFinite(ms) ? ms : Infinity;
  };
  const name = (c) => str(c?.names?.[0]);
  return [...(Array.isArray(certs) ? certs : [])].sort((a, b) => at(a) - at(b) || name(a).localeCompare(name(b)));
}

/** Seiten, die das Zertifikat nutzen (aktive zuerst). */
export function certUses(cert) {
  const list = Array.isArray(cert?.usedIn) ? cert.usedIn.filter((u) => u && typeof u === 'object') : [];
  return [...list].sort((a, b) => Number(b.active !== false) - Number(a.active !== false));
}

/** Aktive Seiten (fehlendes „active“ gilt als aktiv – lieber kein Lösch-Befehl als ein kaputter Webserver). */
export function activeUses(cert) {
  return certUses(cert).filter((u) => u.active !== false);
}

/** Bezeichnung einer nutzenden Seite: erster Servername, sonst Name der Konfigurationsdatei. */
export function useLabel(u) {
  const names = Array.isArray(u?.serverNames) ? u.serverNames.filter((n) => typeof n === 'string' && n) : [];
  const cfg = str(u?.config);
  const base = names[0] || cfg.split('/').pop() || t('dashboard.od.unknown_site');
  return `${base}${u?.server ? ` (${u.server})` : ''}`;
}

/** Webserver, die das Zertifikat nutzen (usedBy und usedIn), in fester Reihenfolge. */
export function certWebServers(cert) {
  const set = new Set([
    ...(Array.isArray(cert?.usedBy) ? cert.usedBy : []),
    ...certUses(cert).map((u) => u.server),
  ]);
  return WEB_SERVERS.filter((s) => set.has(s));
}

const RELOAD = {
  nginx: 'nginx -t && systemctl reload nginx',
  apache2: 'apachectl -t && systemctl reload apache2',
};

/**
 * Befehle zum manuellen Entfernen der ausgewählten Zertifikate (nur Anzeige, nichts wird ausgeführt).
 * - Wird ein Zertifikat noch von einer aktiven Seite genutzt, gibt es keinen Lösch-Befehl (→ blocked).
 * - Jedes Entfernen beginnt mit einer Prüfung, ob die Webserver-Konfiguration die Datei noch nennt (grep).
 * - certbot: `certbot delete --cert-name '<Name>'`; Datei-Zertifikat: nur verschieben (`mv … .unbenutzt`), nie rm.
 * - Neu geladen wird erst nach gültiger Konfiguration (`nginx -t && …`); nie ein `--deploy-hook` mit Reload.
 * Zertifikate mit unverdächtigen Namen/Pfaden fehlen sonst mit Grund (→ skipped).
 * @returns {{lines: string[], blocked: {cert: object, sites: string[]}[], skipped: {cert: object, reason: string}[]}}
 */
export function certRemovalPlan(certs) {
  const lines = [];
  const blocked = [];
  const skipped = [];
  const servers = new Set();
  for (const cert of Array.isArray(certs) ? certs : []) {
    const active = activeUses(cert);
    if (active.length) {
      blocked.push({ cert, sites: active.map(useLabel) });
      continue;
    }
    // in Kommentarzeilen nur unverdächtige Namen (ein Zeilenumbruch im Namen würde sonst zum Befehl)
    const name = HOST_LABEL.test(str(cert?.names?.[0])) ? cert.names[0] : t('dashboard.od.cert_fallback');
    const files = (Array.isArray(cert?.files) ? cert.files : []);
    if (files.some((f) => !isSafePath(f))) {
      skipped.push({ cert, reason: t('dashboard.od.skip_odd_path') });
      continue;
    }
    if (isCertbotName(cert?.certbotName)) {
      const cn = cert.certbotName;
      const dir = `/etc/letsencrypt/live/${cn}/`;
      lines.push(t('dashboard.od.cmt_certbot', { name: cn }));
      lines.push(`grep -rln ${shellQuote(dir)} /etc/apache2 /etc/nginx`);
      lines.push(`certbot delete --cert-name ${shellQuote(cn)}`);
    } else if (files.length) {
      lines.push(t('dashboard.od.cmt_file', { name }));
      for (const f of files) lines.push(`grep -rln ${shellQuote(f)} /etc/apache2 /etc/nginx`);
      lines.push(t('dashboard.od.cmt_move'));
      for (const f of files) lines.push(`mv ${shellQuote(f)} ${shellQuote(`${f}.${t('dashboard.od.unused_suffix')}`)}`);
    } else {
      skipped.push({ cert, reason: t('dashboard.od.skip_no_file') });
      continue;
    }
    for (const s of certWebServers(cert)) servers.add(s);
  }
  if (lines.length) {
    lines.push(t('dashboard.od.cmt_reload'));
    for (const s of WEB_SERVERS) if (servers.has(s)) lines.push(RELOAD[s]);
  }
  return { lines, blocked, skipped };
}

/**
 * Neue Liste ignorierter Fingerprints nach „Behalten“ (aus der Liste nehmen) bzw. „Nicht mehr überwachen“
 * (hinzufügen) für die Auswahl. Nur gültige Fingerprints, ohne Doppelte, sortiert.
 * @param {'keep'|'ignore'} action
 */
export function applyIgnore(current, selected, action) {
  const set = new Set((Array.isArray(current) ? current : []).map((f) => str(f).toLowerCase()).filter(isFingerprint));
  for (const f of Array.isArray(selected) ? selected : []) {
    const fp = str(f).toLowerCase();
    if (!isFingerprint(fp)) continue;
    if (action === 'ignore') set.add(fp);
    else set.delete(fp);
  }
  return [...set].sort();
}

// --- Updates -------------------------------------------------------------------------------

/** Updates filtern: nur Sicherheitsupdates und/oder Suche im Paketnamen/Ursprung (ohne Groß-/Kleinschreibung). */
export function filterUpdates(updates, { securityOnly = false, query = '' } = {}) {
  const q = str(query).trim().toLowerCase();
  return (Array.isArray(updates) ? updates : []).filter((u) => u && (!securityOnly || u.security === true)
    && (!q || str(u.package).toLowerCase().includes(q) || str(u.origin).toLowerCase().includes(q)));
}

/** Sicherheitsupdates zuerst, sonst nach Paketname. */
export function sortUpdates(updates) {
  return [...(Array.isArray(updates) ? updates : [])].sort((a, b) => Number(b?.security === true) - Number(a?.security === true)
    || str(a?.package).localeCompare(str(b?.package)));
}

/**
 * Befehle für Updates: alle (`apt update && apt upgrade`) oder nur die angegebenen Pakete
 * (`apt update && apt install --only-upgrade '<Paket>' …`). Pakete mit ungültigem Namen werden ausgelassen.
 * @returns {{lines: string[], skipped: string[]}}
 */
export function updateCommands(updates, { all = false } = {}) {
  if (all) return { lines: ['apt update && apt upgrade'], skipped: [] };
  const ok = [];
  const skipped = [];
  for (const u of Array.isArray(updates) ? updates : []) {
    const p = u?.package;
    if (isPackageName(p)) {
      if (!ok.includes(p)) ok.push(p);
    } else skipped.push(str(p));
  }
  return { lines: ok.length ? [`apt update && apt install --only-upgrade ${ok.map(shellQuote).join(' ')}`] : [], skipped };
}

// --- Fehlgeschlagene Units -----------------------------------------------------------------

/**
 * Befehle für eine fehlgeschlagene Unit: Zustand, Protokoll, Fehlerzustand zurücksetzen; Deinstallation des Pakets
 * nur als (auskommentierter) Vorschlag. Ungültiger Unit-Name → keine Befehle.
 */
/**
 * Fehlgeschlagene Units für den Reiter „Dienste“: die Details des Agents, dazu die Namen aus der Kachel
 * (ops.services.failedNames, jede Minute aktuell), für die noch keine Details vorliegen (pending: true).
 */
export function mergeFailedUnits(details, names) {
  const list = (Array.isArray(details) ? details : []).filter((u) => u && typeof u.unit === 'string');
  const have = new Set(list.map((u) => u.unit));
  for (const n of Array.isArray(names) ? names : []) {
    if (!isUnitName(n) || have.has(n)) continue;
    have.add(n);
    list.push({ unit: n, pending: true, packages: [] });
  }
  return list;
}

export function unitCommands(unit) {
  const u = unit?.unit;
  if (!isUnitName(u)) return [];
  const q = shellQuote(u);
  const lines = [`systemctl status ${q}`, `journalctl -u ${q} -n 50`, `systemctl reset-failed ${q}`];
  const pkgs = (Array.isArray(unit.packages) ? unit.packages : []).filter(isPackageName);
  if (pkgs.length) {
    lines.push(t('dashboard.od.cmt_purge'));
    lines.push(`# apt purge ${pkgs.map(shellQuote).join(' ')}`);
  }
  return lines;
}

// --- HTTP-5xx und Fehlerprotokolle ---------------------------------------------------------

/** Top-Pfade nach Anzahl (absteigend), dann zuletzt aufgetreten. */
export function sortTop(top) {
  return [...(Array.isArray(top) ? top : [])].sort((a, b) => (Number(b?.count) || 0) - (Number(a?.count) || 0)
    || (Date.parse(b?.lastAt) || 0) - (Date.parse(a?.lastAt) || 0));
}

/** Neueste zuerst (Einträge mit „at“). */
export function newestFirst(list) {
  return [...(Array.isArray(list) ? list : [])].sort((a, b) => (Date.parse(b?.at) || 0) - (Date.parse(a?.at) || 0));
}

/** Quellen der Fehlerprotokolle, die vorkommen (für den Filter). */
export function logSources(entries) {
  return [...new Set((Array.isArray(entries) ? entries : []).map((e) => e?.source).filter((s) => typeof s === 'string' && s))].sort();
}

/** Fehlerprotokoll nach Quelle filtern ('' = alle). */
export function filterLog(entries, source = '') {
  return newestFirst(entries).filter((e) => e && (!source || e.source === source));
}

// --- Datenbank-Last ------------------------------------------------------------------------

const ENGINE_LABELS = { mysql: 'MySQL', mariadb: 'MariaDB', postgresql: 'PostgreSQL' };
const num = (v) => (typeof v === 'number' && Number.isFinite(v) ? v : null);
// Zahlenformate in der Sprache der Oberfläche (je Sprache einmal angelegt)
const nfCache = new Map();
const nfx = (digits) => {
  const key = `${intlTag()}:${digits}`;
  if (!nfCache.has(key)) nfCache.set(key, new Intl.NumberFormat(intlTag(), { maximumFractionDigits: digits }));
  return nfCache.get(key);
};
const NF1 = { format: (v) => nfx(1).format(v) };
const NF2 = { format: (v) => nfx(2).format(v) };
const NF0 = { format: (v) => nfx(0).format(v) };
const pct = (v) => t('dashboard.pct', { v });

/** Bezeichnung einer Datenbank-Instanz: „mysql-default · MariaDB“. */
export function instanceLabel(load) {
  const engine = ENGINE_LABELS[load?.engine] || '';
  return [str(load?.instance) || t('dashboard.od.instance'), engine].filter(Boolean).join(' · ');
}

/** Laufzeit kurz: „45 ms“, „1,5 s“, „12 s“, „6,9 Min.“, „2,3 Std.“; null → „–“. */
export function formatSecs(v) {
  const s = num(v);
  if (s === null || s < 0) return '–';
  if (s < 1) return `${Math.round(s * 1000)} ms`;
  if (s < 10) return `${NF2.format(Math.round(s * 100) / 100)} s`;
  if (s < 120) return `${Math.round(s)} s`;
  if (s < 3600) return t('dashboard.od.secs_min', { v: NF1.format(s / 60) });
  return t('dashboard.od.secs_h', { v: NF1.format(s / 3600) });
}

/** Ganze Zahl mit Tausenderpunkten: „120.000“; null → „–“. */
export function formatInt(v) {
  const n = num(v);
  return n === null ? '–' : NF0.format(n);
}

/**
 * Hinweis, wenn die genaue Quelle (performance_schema bzw. pg_stat_statements) nicht aktiv ist – nur Text: weder die
 * Cloud noch der Agent schalten etwas ein (optionale Schritte für den Betreiber: Betriebshandbuch 15.3).
 * @returns {{level: 'info'|'warn', text: string}|null}
 */
export function statementsHint(load) {
  const st = load?.statements;
  if (!st || typeof st !== 'object') return null;
  const pg = load?.engine === 'postgresql' || st.source === 'pg_stat_statements';
  const src = pg ? 'pg_stat_statements' : 'performance_schema';
  const only = t('dashboard.od.stmt_only');
  switch (st.status) {
    case 'ok':
      return null;
    case 'off':
      return { level: 'info', text: t('dashboard.od.stmt_off', { only }) };
    case 'no_digests':
      return { level: 'info', text: t('dashboard.od.stmt_no_digests', { only }) };
    case 'not_loaded':
      return { level: 'info', text: t('dashboard.od.stmt_not_loaded', { only }) };
    case 'no_extension':
      return { level: 'info', text: t('dashboard.od.stmt_no_extension', { only }) };
    case 'no_access':
      return { level: 'warn', text: t('dashboard.od.stmt_no_access', { src, only }) };
    default:
      return { level: 'warn', text: t('dashboard.od.stmt_unreadable', { src, only }) };
  }
}

/** Laufende Abfragen nach Gesamtzeit (absteigend), dann zuletzt gesehen. */
export function sortRunning(list) {
  return [...(Array.isArray(list) ? list : [])].filter((e) => e && typeof e.text === 'string')
    .sort((a, b) => (num(b.totalSeconds) ?? 0) - (num(a.totalSeconds) ?? 0) || (Date.parse(b.lastAt) || 0) - (Date.parse(a.lastAt) || 0));
}

/** Abfrageformen nach Gesamtzeit (absteigend), dann Aufrufe. */
export function sortStatements(list) {
  return [...(Array.isArray(list) ? list : [])].filter((e) => e && typeof e.text === 'string')
    .sort((a, b) => (num(b.totalSeconds) ?? 0) - (num(a.totalSeconds) ?? 0) || (num(b.calls) ?? 0) - (num(a.calls) ?? 0));
}

/** Zähler der Instanz aus dem Dashboard (ops.databases.items): „7 Verb. · 16,4 q/s · 1 langsame Abfrage/Min.“ */
export function instanceCounters(server, instance) {
  const items = Array.isArray(server?.ops?.databases?.items) ? server.ops.databases.items : [];
  const it = items.find((i) => i && i.instance === instance);
  if (!it) return '';
  const parts = [];
  if (num(it.connections) !== null) parts.push(t('dashboard.od.conn_short', { n: formatInt(it.connections) }));
  if (num(it.queriesPerSecond) !== null) parts.push(`${NF1.format(it.queriesPerSecond)} q/s`);
  if (num(it.slowQueriesPerMinute) !== null) {
    const v = it.slowQueriesPerMinute;
    parts.push(t('dashboard.od.slow_per_min', { v }));
  }
  return parts.join(' · ');
}

// --- Prozesse / Verursacher ----------------------------------------------------------------

export const KIND_LABELS = {};
for (const kind of ['pool', 'container', 'unit', 'user', 'kernel', 'other']) Object.defineProperty(KIND_LABELS, kind, { enumerable: true, get: () => t(`dashboard.od.kind.${kind}`) });

/** Art einer Gruppe als Text („PHP-FPM-Pool“, „Dienst“ …). */
export const kindLabel = (kind) => KIND_LABELS[kind] || KIND_LABELS.other;

/** Name einer Gruppe, Dienste ohne „.service“ (die Art steht daneben). */
export function groupName(kind, name) {
  const n = str(name) || '–';
  return kind === 'unit' ? n.replace(/\.service$/, '') : n;
}

/** CPU (100 % = ein Kern) als Anteil am ganzen Server (0…100); null ohne Kernzahl. */
export function cpuShare(cpuPercent, cores) {
  const c = num(cpuPercent);
  const n = num(cores);
  if (c === null || n === null || n < 1) return null;
  return Math.min(100, c / n);
}

/** CPU wie top: „182 %“ bzw. „0,4 %“. */
export function formatCpu(v) {
  const c = num(v);
  if (c === null) return '–';
  return pct(c >= 10 ? NF0.format(c) : NF1.format(c));
}

/** Gruppen bzw. Prozesse nach CPU, dann RAM (absteigend). */
export function sortByLoad(list) {
  return [...(Array.isArray(list) ? list : [])].filter((g) => g && typeof g === 'object')
    .sort((a, b) => (num(b.cpuPercent) ?? 0) - (num(a.cpuPercent) ?? 0) || (num(b.rssBytes) ?? 0) - (num(a.rssBytes) ?? 0));
}

/** 24-h-Spitzen nach höchster CPU, dann Mittel. */
export function sortPeaks(list) {
  return [...(Array.isArray(list) ? list : [])].filter((p) => p && typeof p.name === 'string')
    .sort((a, b) => (num(b.maxCpuPercent) ?? 0) - (num(a.maxCpuPercent) ?? 0) || (num(b.avgCpuPercent) ?? 0) - (num(a.avgCpuPercent) ?? 0));
}

/** Stunden mit Verursachern, neueste zuerst (Stunden ohne Gruppe ab 1 % entfallen). */
export function busyHours(hourly) {
  return [...(Array.isArray(hourly) ? hourly : [])]
    .filter((x) => x && Number.isFinite(Date.parse(x.hour)) && Array.isArray(x.top) && x.top.length)
    .sort((a, b) => Date.parse(b.hour) - Date.parse(a.hour));
}

/** Zeitpunkt kurz: „17:40“ am selben Tag, sonst „7.11. 17:40“ (offsetMin: Minuten östlich von UTC; null = Browserzeit). */
export function shortTime(iso, now = Date.now(), offsetMin = null) {
  const at = Date.parse(iso);
  if (!Number.isFinite(at)) return '–';
  const off = (ms) => (offsetMin === null ? -new Date(ms).getTimezoneOffset() : offsetMin) * 60_000;
  const d = new Date(at + off(at));
  const n = new Date(now + off(now));
  const hm = `${String(d.getUTCHours()).padStart(2, '0')}:${String(d.getUTCMinutes()).padStart(2, '0')}`;
  const sameDay = d.getUTCFullYear() === n.getUTCFullYear() && d.getUTCMonth() === n.getUTCMonth() && d.getUTCDate() === n.getUTCDate();
  return sameDay ? hm : t('dashboard.od.short_dt', { date: t('dashboard.od.short_date', { d: d.getUTCDate(), m: d.getUTCMonth() + 1 }), time: hm });
}

/** Stunde als lokaler Bereich „14–15 Uhr“ (offsetMin: Minuten östlich von UTC; null = Browserzeit). */
export function hourRange(iso, offsetMin = null) {
  const at = Date.parse(iso);
  if (!Number.isFinite(at)) return '–';
  const off = offsetMin === null ? -new Date(at).getTimezoneOffset() : offsetMin;
  const hh = new Date(at + off * 60_000).getUTCHours();
  return t('dashboard.od.hour_range', { from: String(hh).padStart(2, '0'), to: String((hh + 1) % 24).padStart(2, '0') });
}

// --- Suche (Dienste, Ports, Container, Pakete) ---------------------------------------------

/** Trifft die Suche (Leerzeichen = alle Wörter, ohne Groß-/Kleinschreibung) auf eines der Felder? */
export function matchesQuery(obj, fields, query) {
  const words = str(query).trim().toLowerCase().split(/\s+/).filter(Boolean);
  if (!words.length) return true;
  const hay = fields.map((f) => {
    const v = obj?.[f];
    return typeof v === 'number' ? String(v) : str(v);
  }).join(' ').toLowerCase();
  return words.every((w) => hay.includes(w));
}

/** Liste filtern (nur Objekte). */
export function filterList(list, fields, query) {
  return (Array.isArray(list) ? list : []).filter((x) => x && typeof x === 'object' && matchesQuery(x, fields, query));
}

// --- Dauer und Zeiten ----------------------------------------------------------------------

/** Dauer kurz: „45 s“, „12 Min.“, „1 Std. 20 Min.“, „3 Tage 4 Std.“; ungültig → „–“. */
export function formatDuration(seconds) {
  const s = num(seconds);
  if (s === null || s < 0) return '–';
  const whole = Math.floor(s);
  const d = Math.floor(whole / 86400);
  const h = Math.floor((whole % 86400) / 3600);
  const m = Math.floor((whole % 3600) / 60);
  if (d > 0) return h ? t('dashboard.uptime.d_h', { d, h }) : t('dashboard.uptime.d', { d });
  if (h > 0) return m ? t('dashboard.uptime.h_m', { h, m }) : t('dashboard.uptime.h', { h });
  if (m > 0) return t('dashboard.uptime.m', { m });
  return t('dur.s', { s: whole });
}

/** „seit 12 Min.“, „seit 5 Std.“, „seit 1 Tag“, „seit 3 Tagen“ (iso = Beginn); ungültig → ''. */
export function sinceText(iso, now = Date.now()) {
  const at = Date.parse(iso);
  if (!Number.isFinite(at)) return '';
  const s = Math.max(0, Math.floor((now - at) / 1000));
  if (s < 60) return t('dashboard.od.since_now');
  if (s < 3600) return t('dashboard.od.since_min', { n: Math.floor(s / 60) });
  if (s < 86400) return t('dashboard.od.since_h', { n: Math.floor(s / 3600) });
  return t('dashboard.od.since_d', { n: Math.floor(s / 86400) });
}

/** Laufzeit seit iso bis jetzt („3 Tage 4 Std.“) bzw. „–“. */
export function ageText(iso, now = Date.now()) {
  const at = Date.parse(iso);
  return Number.isFinite(at) ? formatDuration(Math.max(0, (now - at) / 1000)) : '–';
}

// --- Dienste (runtime) ---------------------------------------------------------------------

/** Dienst ohne „.service“ für die Anzeige. */
export const unitLabel = (unit) => str(unit).replace(/\.(service|timer)$/, '');

/** Zustand eines Containers als Text und Stufe. */
export function containerState(c) {
  const map = { running: 'ok', paused: 'warn', restarting: 'warn', exited: 'none', dead: 'bad', created: 'none', stopped: 'none' };
  const known = Object.hasOwn(map, c?.state);
  const text = t(`dashboard.od.cstate.${known ? c.state : 'unknown'}`);
  const level = known ? map[c.state] : 'none';
  // beendet mit Fehlercode bzw. „unhealthy“: auffällig
  if (c?.state === 'exited' && num(c?.exitCode) !== null && c.exitCode !== 0) return { text: t('dashboard.od.cstate.exited_code', { code: c.exitCode }), level: 'warn' };
  if (c?.state === 'running' && c?.health === 'unhealthy') return { text: t('dashboard.od.cstate.unhealthy'), level: 'bad' };
  return { text, level };
}

/** Container: laufende zuerst, dann nach Name. */
export function sortContainers(list) {
  return [...(Array.isArray(list) ? list : [])].filter((c) => c && typeof c === 'object')
    .sort((a, b) => Number(b.state === 'running') - Number(a.state === 'running') || str(a.name).localeCompare(str(b.name)));
}

const CONTAINER_ENGINES = { docker: 'Docker', podman: 'Podman', lxc: 'LXC' };

/** Engine eines Containers als Text (ohne Angabe: Docker – ältere Agents kannten nur Docker). */
export const engineLabel = (e) => CONTAINER_ENGINES[e || 'docker'] || str(e);

/**
 * Container nach Engine und Compose-Projekt gruppiert: Docker-Compose-Projekte (alphabetisch), dann einzelne
 * Docker-Container, Podman, LXC. Innerhalb einer Gruppe laufende zuerst.
 * @returns {{key: string, label: string, running: number, items: object[]}[]}
 */
export function groupContainers(list) {
  const groups = new Map();
  for (const c of sortContainers(list)) {
    const engine = c.engine || 'docker';
    const project = engine === 'docker' && c.composeProject ? str(c.composeProject) : '';
    const key = `${engine}\u0000${project}`;
    if (!groups.has(key)) {
      groups.set(key, { key, engine, project, label: project ? t('dashboard.od.group_compose', { engine: engineLabel(engine), project }) : engine === 'docker' ? t('dashboard.od.group_single') : engineLabel(engine), running: 0, items: [] });
    }
    const g = groups.get(key);
    g.items.push(c);
    if (c.state === 'running') g.running++;
  }
  const order = { docker: 0, podman: 1, lxc: 2 };
  return [...groups.values()].sort((a, b) => (order[a.engine] ?? 3) - (order[b.engine] ?? 3)
    || Number(!a.project) - Number(!b.project) || a.project.localeCompare(b.project))
    .map(({ key, label, running, items }) => ({ key, label, running, items }));
}

/** Veröffentlichte Ports: „8080→80/tcp, 5353→53/udp“ (Host → Container), leer ''. */
export function containerPorts(ports) {
  return (Array.isArray(ports) ? ports : []).filter((p) => p && num(p.hostPort) !== null && num(p.containerPort) !== null)
    .map((p) => (p.hostPort === p.containerPort ? `${p.hostPort}/${str(p.proto) || 'tcp'}` : `${p.hostPort}→${p.containerPort}/${str(p.proto) || 'tcp'}`)).join(', ');
}

/** Kategorien der weiteren Software in Anzeigereihenfolge. */
export const APP_CATEGORIES = [
  ...['panel', 'mail', 'cache', 'proxy', 'security', 'tls', 'dns', 'files', 'backup', 'search', 'monitoring', 'runtime']
    .map((key) => ({ key, get label() { return t(`dashboard.od.cat.${key}`); } })),
];

/** Weitere Software nach Kategorien (unbekannte Kategorien entfallen; innerhalb nach Name). */
export function groupApps(apps) {
  const list = (Array.isArray(apps) ? apps : []).filter((a) => a && typeof a.name === 'string');
  return APP_CATEGORIES.map((c) => ({ ...c, items: list.filter((a) => a.category === c.key).sort((x, y) => x.name.localeCompare(y.name)) }))
    .filter((g) => g.items.length);
}

/** Ports nach Port, Protokoll, Adresse (IPv4 vor IPv6). */
export function sortPorts(list) {
  return [...(Array.isArray(list) ? list : [])].filter((p) => p && typeof p === 'object')
    .sort((a, b) => (num(a.port) ?? 0) - (num(b.port) ?? 0) || str(a.proto).localeCompare(str(b.proto))
      // IPv4 vor IPv6, sonst nach Text
      || Number(str(a.address).includes(':')) - Number(str(b.address).includes(':')) || (str(a.address) < str(b.address) ? -1 : str(a.address) > str(b.address) ? 1 : 0));
}

/** Bind-Adresse: „alle“ für 0.0.0.0/::, „nur lokal“ für Loopback, sonst die Adresse. */
export function bindLabel(address) {
  const a = str(address);
  if (a === '0.0.0.0' || a === '::') return t('dashboard.od.bind_all', { a });
  if (a === '127.0.0.1' || a === '::1' || a.startsWith('127.')) return t('dashboard.od.bind_local', { a });
  return a || '–';
}

// --- Software ------------------------------------------------------------------------------

const FLAVOR_LABELS = { debian: 'Debian', plesk: 'Plesk', alt: 'TuxCare/alt-php' };

export const flavorLabel = (f) => FLAVOR_LABELS[f] || str(f) || '–';
export const moduleSourceLabel = (s) => (['enabled', 'builtin', 'dynamic'].includes(s) ? t(`dashboard.od.modsrc.${s}`) : '');

/**
 * Erweiterungen der SAPIs einer PHP-Version zusammengefasst: gemeinsame und nur in einzelnen SAPIs geladene.
 * @returns {{common: string[], only: {sapi: string, extensions: string[]}[]}}
 */
export function phpExtensionSummary(php) {
  const sapis = (Array.isArray(php?.sapis) ? php.sapis : []).filter((s) => s && Array.isArray(s.extensions));
  if (!sapis.length) return { common: [], only: [] };
  const sets = sapis.map((s) => new Set(s.extensions.filter((e) => typeof e === 'string')));
  const common = [...sets[0]].filter((e) => sets.every((s) => s.has(e))).sort();
  const only = sapis.map((s, i) => ({ sapi: str(s.name), extensions: [...sets[i]].filter((e) => !common.includes(e)).sort() }))
    .filter((x) => x.extensions.length);
  return { common, only };
}

/** Plugins einer Datenbank ohne die üblichen eingebauten Speicher-Engines und Anmeldeverfahren (für die Übersicht). */
export function notablePlugins(plugins) {
  const builtin = new Set(['binlog', 'mysql_native_password', 'mysql_old_password', 'MEMORY', 'MyISAM', 'MRG_MyISAM', 'CSV', 'Aria', 'InnoDB',
    'PERFORMANCE_SCHEMA', 'SEQUENCE', 'wsrep', 'partition', 'caching_sha2_password', 'sha256_password', 'daemon_keyring_proxy_plugin',
    'ngram', 'mysqlx', 'mysqlx_cache_cleaner', 'BLACKHOLE', 'ARCHIVE', 'FEDERATED', 'unix_socket', 'sql_error_log', 'SQL_SEQUENCE',
    'user_variables', 'THREAD_POOL_GROUPS', 'THREAD_POOL_QUEUES', 'THREAD_POOL_STATS', 'THREAD_POOL_WAITS', 'inet6', 'inet4', 'uuid']);
  return (Array.isArray(plugins) ? plugins : []).filter((p) => p && typeof p.name === 'string' && !builtin.has(p.name));
}

/** PostgreSQL-Erweiterungen je Datenbank: [{ database, items: [{name, version}] }] (plpgsql ausgeblendet). */
export function extensionsByDatabase(exts) {
  const by = new Map();
  for (const e of Array.isArray(exts) ? exts : []) {
    if (!e || typeof e.name !== 'string' || e.name === 'plpgsql') continue;
    const db = str(e.database) || '–';
    if (!by.has(db)) by.set(db, []);
    by.get(db).push({ name: e.name, version: str(e.version) });
  }
  return [...by.entries()].sort((a, b) => a[0].localeCompare(b[0])).map(([database, items]) => ({ database, items }));
}

// --- HTTP-Statistik ------------------------------------------------------------------------

/** Statusgruppen der HTTP-Statistik in Anzeigereihenfolge (Schlüssel wie der Agent meldet). */
export const HTTP_GROUPS = [
  ...[['2xx', 'ok'], ['3xx', 'none'], ['404', 'none'], ['401_403', 'warn'], ['429', 'warn'], ['499', 'warn'], ['4xx', 'warn'],
    ['500', 'bad'], ['502', 'bad'], ['503', 'bad'], ['504', 'bad'], ['5xx', 'bad']]
    .map(([key, level]) => ({ key, get label() { return t(`dashboard.od.http.${key}`); }, level })),
];

/**
 * Zusammenfassung der Zähler: Summe, 4xx, 5xx, Zeitüberschreitungen (408 steckt in „übrige 4xx“, daher 499 + 504),
 * Anteile in Prozent (null ohne Anfragen).
 */
export function httpSummary(counts) {
  const c = counts && typeof counts === 'object' ? counts : {};
  const n = (k) => num(c[k]) ?? 0;
  const total = HTTP_GROUPS.reduce((s, g) => s + n(g.key), 0);
  const err4 = ['404', '401_403', '429', '499', '4xx'].reduce((s, k) => s + n(k), 0);
  const err5 = ['500', '502', '503', '504', '5xx'].reduce((s, k) => s + n(k), 0);
  const share = (v) => (total > 0 ? (v / total) * 100 : null);
  return { total, err4xx: err4, err5xx: err5, timeouts: n('499') + n('504'), pct4xx: share(err4), pct5xx: share(err5) };
}

/** Prozent kurz: „0,12 %“, „12 %“; null → „–“. */
export function formatPct(v) {
  const p = num(v);
  if (p === null) return '–';
  if (p === 0) return pct('0');
  if (p < 0.01) return pct(`< ${NF2.format(0.01)}`);
  return pct(p < 10 ? NF2.format(p) : NF0.format(p));
}

/** Hosts nach Fehlern (5xx, dann 4xx), dann Anfragen. */
export function sortHosts(hosts) {
  return [...(Array.isArray(hosts) ? hosts : [])].filter((h) => h && typeof h === 'object').map((h) => ({ ...h, sum: httpSummary(h.counts) }))
    .sort((a, b) => b.sum.err5xx - a.sum.err5xx || b.sum.err4xx - a.sum.err4xx || (num(b.total) ?? 0) - (num(a.total) ?? 0));
}

// --- Verfügbarkeit -------------------------------------------------------------------------

/** Ursache eines Ausfalls als Text (laufend → „läuft noch“). */
export function causeLabel(outage) {
  if (outage?.ongoing) return t('dashboard.od.cause.ongoing');
  return ['reboot', 'agent_restart', 'network'].includes(outage?.cause) ? t(`dashboard.od.cause.${outage.cause}`) : t('dashboard.od.cause.unknown');
}

const FAILURE_KINDS = ['timeout', 'dns', 'refused', 'reset', 'tls', 'http5xx', 'other'];

/** Art eines fehlgeschlagenen Verbindungsversuchs als Text. */
export const failureKindLabel = (k) => t(`dashboard.od.fail.${FAILURE_KINDS.includes(k) ? k : 'other'}`);

/** Fehlschläge je Art (nur > 0), häufigste zuerst. */
export function failureKinds(failures) {
  const by = failures?.byKind && typeof failures.byKind === 'object' ? failures.byKind : {};
  return Object.entries(by).filter(([, n]) => num(n) !== null && n > 0).sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))
    .map(([kind, count]) => ({ kind, label: failureKindLabel(kind), count }));
}

/** Verfügbarkeit: „100 %“, „99,95 %“, „99,999 %“ (so viele Stellen wie nötig, höchstens 3); null → „–“. */
export function formatAvailability(v) {
  const p = num(v);
  if (p === null) return '–';
  if (p >= 100) return pct('100');
  const nf = new Intl.NumberFormat(intlTag(), { maximumFractionDigits: p >= 99.9 ? 3 : 2 });
  return pct(nf.format(Math.floor(p * 1000) / 1000));
}

/** Stufe der Verfügbarkeit: ab 99,9 % ok, ab 99 % warn, sonst bad; null → none. */
export function availabilityLevel(v) {
  const p = num(v);
  if (p === null) return 'none';
  return p >= 99.9 ? 'ok' : p >= 99 ? 'warn' : 'bad';
}

/**
 * Zustand für die Kachel des Eigentümers (server.connectivity aus GET /dashboard): „seit 3 Tagen“ bzw. null.
 * Ein Ausfall in den letzten 24 h ergibt ein Kennzeichen (Klick → Verfügbarkeit).
 * @returns {{since: string, title: string, badge: {key: string, level: string, text: string, title: string}|null}|null}
 */
export function connectivityInfo(conn, now = Date.now()) {
  if (!conn || typeof conn !== 'object') return null;
  const last = conn.lastOutage && typeof conn.lastOutage === 'object' ? conn.lastOutage : null;
  const lastText = last && !last.ongoing
    ? t('dashboard.od.last_outage', { when: shortTime(last.startedAt, now), dur: formatDuration(last.durationSeconds), cause: causeLabel(last) }) : '';
  const since = conn.onlineSince ? (conn.sinceTrackingStart ? t('dashboard.od.since_at_least', { since: sinceText(conn.onlineSince, now) }) : sinceText(conn.onlineSince, now)) : '';
  const n = num(conn.outages24h) ?? 0;
  const badge = n > 0 ? {
    key: 'avail', level: 'warn', text: t('dashboard.od.outages_badge', { n }),
    title: t('dashboard.od.outages_title', { n, dur: formatDuration(conn.downtime24hSeconds), avail: formatAvailability(conn.availability24h), last: lastText ? `\n${lastText}` : '' }),
  } : null;
  return { since, title: [conn.onlineSince ? t('dashboard.od.online_since', { since }) : '', lastText].filter(Boolean).join('\n'), badge };
}

// --- Systemzustand -------------------------------------------------------------------------

/** Zustand eines RAID-Arrays als Text und Stufe. */
export function raidState(r) {
  if (!r || typeof r !== 'object') return { text: '–', level: 'none' };
  if (r.state === 'inactive') return { text: t('dashboard.od.raid.inactive'), level: 'bad' };
  const action = ['resync', 'recovery', 'check', 'reshape', 'repair'].includes(r.syncAction) ? t(`dashboard.od.raid.${r.syncAction}`) : r.syncAction;
  const sync = r.syncAction && num(r.syncPercent) !== null ? ` · ${action} ${pct(NF1.format(r.syncPercent))}` : '';
  if (r.degraded) return { text: t('dashboard.od.raid.degraded', { sync }), level: 'bad' };
  return { text: t('dashboard.od.raid.ok', { sync }), level: sync && r.syncAction !== 'check' ? 'warn' : 'ok' };
}

/** Bewertung eines Datenträgers (SMART): Text und Stufe. */
export function diskState(d) {
  if (!d || typeof d !== 'object') return { text: '–', level: 'none' };
  if (d.standby) return { text: t('dashboard.od.disk.standby'), level: 'none' };
  const pos = (v) => num(v) !== null && v > 0;
  if (d.passed === false) return { text: t('dashboard.od.disk.smart_failed'), level: 'bad' };
  if (pos(d.pending) || pos(d.uncorrectable) || pos(d.mediaErrors)) return { text: t('dashboard.od.disk.bad_sectors'), level: 'bad' };
  if (pos(d.reallocated) || (num(d.percentUsed) !== null && d.percentUsed >= 90)) return { text: t('dashboard.od.disk.watch'), level: 'warn' };
  if (d.passed === true) return { text: t('dashboard.od.disk.ok'), level: 'ok' };
  return { text: t('dashboard.od.disk.unknown'), level: 'none' };
}

/**
 * Größe eines Datenträgers dezimal (1 TB = 10¹² Byte, wie auf dem Etikett): „512 GB“, „1,92 TB“, „4 TB“; null → „–“.
 * (formatBytes der übrigen Ansichten rechnet binär; Datenträger werden dezimal angegeben.)
 */
export function formatDiskSize(n) {
  const v0 = num(n);
  if (v0 === null || v0 < 0) return '–';
  const units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB'];
  let v = v0;
  let i = 0;
  while (v >= 1000 && i < units.length - 1) {
    v /= 1000;
    i += 1;
  }
  const digits = i === 0 ? 0 : v < 10 ? 2 : v < 100 ? 1 : 0;
  return `${new Intl.NumberFormat(intlTag(), { maximumFractionDigits: digits }).format(v)} ${units[i]}`;
}

const BLOCK_KINDS = { nvme: 'NVMe', scsi: 'SATA/SAS/USB', virtio: 'dashboard.od.block.virtio', mmc: 'SD/eMMC', raid: 'RAID', lvm: 'LVM', crypt: 'dashboard.od.block.crypt', dm: 'dashboard.od.block.dm' };
const PHYSICAL_KINDS = new Set(['nvme', 'scsi', 'virtio', 'mmc']);

/** Art eines Datenträgers als Text („NVMe“, „RAID“ …). */
export const blockKindLabel = (k) => {
  const v = BLOCK_KINDS[k];
  return v ? (v.startsWith('dashboard.') ? t(v) : v) : str(k);
};

/** Datenträger aus dem Systemzustand: physische (NVMe, SATA/SAS, virtio, MMC) und davon getrennt RAID/LVM/Verschlüsselung. */
export function splitBlocks(blocks) {
  const list = (Array.isArray(blocks) ? blocks : []).filter((b) => b && typeof b === 'object' && typeof b.name === 'string' && num(b.sizeBytes) !== null);
  return { physical: list.filter((b) => PHYSICAL_KINDS.has(b.kind)), logical: list.filter((b) => !PHYSICAL_KINDS.has(b.kind)) };
}

/** Zeile der Dateisystem-Tabelle: Typ („Netzwerk“ statt Dateisystemtyp), Größe, belegt, frei, Prozent und Stufe. */
export function fsRow(f) {
  const total = num(f?.totalBytes);
  const used = num(f?.usedBytes);
  const pct = total && used !== null ? Math.round((used / total) * 1000) / 10 : null;
  return {
    mount: str(f?.mount), type: f?.fsType === 'network' ? t('dashboard.od.fs_network') : str(f?.fsType) || '–', device: str(f?.device) || '–',
    total: formatDiskSize(total), used: formatDiskSize(used), free: total !== null && used !== null ? formatDiskSize(Math.max(0, total - used)) : '–',
    percent: pct, percentText: pct === null ? '–' : t('dashboard.pct', { v: NF1.format(pct) }), level: percentLevel(pct),
  };
}

/** Zeitabweichung: „+3,5 ms“, „−120 µs“, „+2,1 s“; null → „–“. */
export function formatOffset(sec) {
  const s = num(sec);
  if (s === null) return '–';
  const sign = s < 0 ? '−' : '+';
  const a = Math.abs(s);
  if (a < 0.001) return `${sign}${NF0.format(a * 1e6)} µs`;
  if (a < 1) return `${sign}${NF1.format(a * 1000)} ms`;
  return `${sign}${NF1.format(a)} s`;
}

const KERNEL_KINDS = ['oom', 'segfault', 'io', 'fs', 'ata'];
export const kernelKindLabel = (k) => (KERNEL_KINDS.includes(k) ? t(`dashboard.od.kernel.${k}`) : str(k));

// --- Änderungen ----------------------------------------------------------------------------

const CHANGE_KINDS = {
  package_added: 'ok', package_removed: 'warn', package_changed: 'none',
  container_added: 'ok', container_removed: 'warn', container_image: 'none',
  service_added: 'ok', service_removed: 'warn',
};

/** Art einer Änderung als Text und Stufe. */
export function changeKind(kind) {
  const known = Object.hasOwn(CHANGE_KINDS, kind);
  return { text: t(`dashboard.od.change.${known ? kind : 'other'}`), level: known ? CHANGE_KINDS[kind] : 'none' };
}

/** Änderungen nach Zeitpunkt (Meldung) gruppiert, neueste zuerst; Filter nach Art ('' alle, 'package', 'container', 'service') und Suche. */
export function groupChanges(changes, { type = '', query = '' } = {}) {
  const list = (Array.isArray(changes) ? changes : []).filter((c) => c && typeof c.kind === 'string' && (!type || c.kind.startsWith(type))
    && matchesQuery(c, ['name', 'old', 'new'], query));
  const by = new Map();
  for (const c of list) {
    if (!by.has(c.at)) by.set(c.at, []);
    by.get(c.at).push(c);
  }
  return [...by.entries()].sort((a, b) => (Date.parse(b[0]) || 0) - (Date.parse(a[0]) || 0)).map(([at, items]) => ({ at, items }));
}

// --- Ende der Unterstützung und Domains ----------------------------------------------------

/** „abgelaufen seit 12 Tagen“, „endet in 30 Tagen“, „bis 30.06.2028“ – bei Debian-Paketen mit Hinweis auf Debian. */
export function eolText(e) {
  const d = num(e?.daysLeft);
  if (d === null) return '–';
  const date = (v) => {
    const ms = Date.parse(`${str(v)}T00:00:00Z`);
    return Number.isFinite(ms) ? new Intl.DateTimeFormat(intlTag(), { timeZone: 'UTC', day: '2-digit', month: '2-digit', year: 'numeric' }).format(ms) : str(v);
  };
  const via = e.via ? (e.upstreamEol ? t('dashboard.od.eol_via_vendor', { via: e.via, date: date(e.upstreamEol) }) : t('dashboard.od.eol_via', { via: e.via })) : '';
  if (d < 0) return t('dashboard.od.eol_ended', { n: -d, via });
  if (e.level === 'soon') return t('dashboard.od.eol_soon', { n: d, via });
  return t('dashboard.od.eol_until', { date: date(e.eol), via });
}

/** Domain-Ablauf als Text. */
export function domainText(d) {
  if (!d || num(d.daysLeft) === null) return d?.error ? t('dashboard.od.domain_unknown', { error: d.error }) : t('dashboard.od.domain_unchecked');
  if (d.daysLeft < 0) return t('dashboard.od.domain_expired', { n: -d.daysLeft });
  return t('dashboard.od.domain_left', { n: d.daysLeft });
}
