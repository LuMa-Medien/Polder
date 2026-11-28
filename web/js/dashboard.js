// Dashboard: Auslastung von Servern und Storage Boxen – reine Logik ohne DOM
// (getestet in tests/dashboard.test.mjs). Vertrag: docs/API.md „Dashboard: Auslastung von
// Servern und Storage Boxen“. Darstellung: views/dashboard.js, views/dashdetail.js, chartsvg.js.

import { agentLinuxCommand } from './config.js';
import { parseIso } from './dates.js';
import { intlTag, t } from './i18n.js';
import { formatBytes } from './media.js';

/** Aktualisierung der Ansicht, solange sie sichtbar ist. */
export const REFRESH_MS = 30_000;

/** Schwellen der Belegung in Prozent: ab WARN gelb, ab CRIT rot. */
export const WARN_PERCENT = 80;
export const CRIT_PERCENT = 90;

/** Zeiträume: Schlüssel in `peaks` (key), Parameter von /dashboard/series (range) und Schrittweite der Messwerte. */
export const RANGES = [
  { key: 'h24', range: '24h', label: '24 h', get long() { return t('dashboard.range.h24'); }, stepMs: 5 * 60_000, spanMs: 86_400_000 },
  { key: 'd7', range: '7d', label: '7 d', get long() { return t('dashboard.range.d7'); }, stepMs: 3_600_000, spanMs: 7 * 86_400_000 },
  { key: 'd30', range: '30d', label: '30 d', get long() { return t('dashboard.range.d30'); }, stepMs: 3_600_000, spanMs: 30 * 86_400_000 },
  { key: 'd365', range: '365d', label: '365 d', get long() { return t('dashboard.range.d365'); }, stepMs: 86_400_000, spanMs: 365 * 86_400_000 },
];

export const rangeByParam = (range) => RANGES.find((r) => r.range === range) || RANGES[0];

/** Installationsbefehl für Server ohne Messwerte (Agent erneut installieren/aktualisieren). */
export const INSTALL_COMMAND = agentLinuxCommand();

// Zahlenformate in der Sprache der Oberfläche (je Sprache einmal angelegt)
const nfCache = new Map();
const nf = (digits) => {
  const key = `${intlTag()}:${digits}`;
  if (!nfCache.has(key)) nfCache.set(key, new Intl.NumberFormat(intlTag(), { maximumFractionDigits: digits, minimumFractionDigits: 0 }));
  return nfCache.get(key);
};
const NF0 = { format: (v) => nf(0).format(v) };
const NF1 = { format: (v) => nf(1).format(v) };
const NF2 = { format: (v) => nf(2).format(v) };

const isNum = (v) => typeof v === 'number' && Number.isFinite(v);

// --- Formatierung -------------------------------------------------------------------------

/** „41,2 %“; 100 und ganze Zahlen ohne Nachkommastelle; null → „–“. */
export function formatPercent(v, digits = 1) {
  if (!isNum(v)) return '–';
  return t('dashboard.pct', { v: (digits === 0 ? NF0 : NF1).format(v) });
}

/** Datenrate (Bytes pro Sekunde, siehe docs/API.md „Dashboard“): „0 B/s“, „3,3 KB/s“, „12 MB/s“. */
export function formatRate(bps) {
  if (!isNum(bps) || bps < 0) return '–';
  return `${formatBytes(Math.round(bps))}/s`;
}

/** Load-Average: „0,42“. */
export function formatLoad(v) {
  return isNum(v) ? NF2.format(v) : '–';
}

/** Laufzeit: „12 Min.“, „5 Std. 12 Min.“, „3 Tage 4 Std.“, „1 Tag“. */
export function formatUptime(seconds) {
  if (!isNum(seconds) || seconds < 0) return '–';
  const s = Math.floor(seconds);
  const days = Math.floor(s / 86400);
  const hrs = Math.floor((s % 86400) / 3600);
  const min = Math.floor((s % 3600) / 60);
  if (days > 0) return hrs ? t('dashboard.uptime.d_h', { d: days, h: hrs }) : t('dashboard.uptime.d', { d: days });
  if (hrs > 0) return min ? t('dashboard.uptime.h_m', { h: hrs, m: min }) : t('dashboard.uptime.h', { h: hrs });
  if (min > 0) return t('dashboard.uptime.m', { m: min });
  return t('dur.s', { s });
}

/** Zeit bis „voll“: aus `fullInDays`; null → „wächst nicht“ (laut Vertrag: nicht wachsend). */
export function formatFullIn(days) {
  if (!isNum(days)) return null;
  if (days < 1) return t('dashboard.full.lt1');
  if (days < 730) return t('dashboard.full.days', { n: Math.round(days) });
  const years = days / 365;
  if (years > 20) return t('dashboard.full.gt20');
  return t('dashboard.full.years', { n: Math.round(years) });
}

/** Zuwachs pro Tag: „+1,2 GB/Tag“, „−300 MB/Tag“; null → „–“. */
export function formatGrowth(bytesPerDay) {
  if (!isNum(bytesPerDay)) return '–';
  if (Math.abs(bytesPerDay) < 1024 * 1024 / 10) return t('dashboard.growth.none');
  const sign = bytesPerDay < 0 ? '−' : '+';
  return t('dashboard.growth.per_day', { sign, size: formatBytes(Math.abs(bytesPerDay)) });
}

// --- Schwellen ------------------------------------------------------------------------------

/** Stufe einer Belegung in Prozent: 'none' (kein Wert) | 'ok' | 'warn' | 'bad'. */
export function percentLevel(v) {
  if (!isNum(v)) return 'none';
  if (v >= CRIT_PERCENT) return 'bad';
  if (v >= WARN_PERCENT) return 'warn';
  return 'ok';
}

/** Tooltip der Platten-Anzeige: alle Dateisysteme mit Belegung, das gezeigte zuerst markiert (Mountnamen wie geliefert). */
export function filesystemsTitle(server, picked) {
  const list = (server?.current?.filesystems || []).filter((f) => f && typeof f.mount === 'string');
  const line = (f) => {
    const pct = isNum(f.usedPercent) ? formatPercent(f.usedPercent, 0) : '–';
    const abs = isNum(f.usedBytes) && isNum(f.totalBytes) ? ` (${t('dashboard.fs.used_of', { used: formatBytes(f.usedBytes), total: formatBytes(f.totalBytes) })})` : '';
    return `${f === picked ? '▸ ' : ''}${f.mount}: ${pct}${abs}${f.network === true || f.storageBoxId ? ` · ${t('dashboard.fs.network')}` : ''}`;
  };
  return [t('dashboard.fs.title'), ...list.map(line)].join('\n');
}

/** Load (1 min) im Verhältnis zu den Kernen: ab 1,0 × Kerne gelb, ab 2,0 × Kerne rot. */
export function loadLevel(load1, cores) {
  if (!isNum(load1)) return 'none';
  const c = isNum(cores) && cores > 0 ? cores : 1;
  if (load1 >= 2 * c) return 'bad';
  if (load1 >= c) return 'warn';
  return 'ok';
}

export const LEVEL_TEXT = { ok: '', get warn() { return t('dashboard.level.warn'); }, get bad() { return t('dashboard.level.bad'); }, none: '' };

/** Balkenbreite 0…100 (begrenzt) für einen Prozentwert. */
export const barWidth = (v) => (isNum(v) ? Math.max(0, Math.min(100, v)) : 0);

// --- Server -----------------------------------------------------------------------------------

/** Hat der Server schon Messwerte geliefert? (`current` fehlt/`lastMetricsAt` null = Agent liefert (noch) keine.) */
export function hasMetrics(server) {
  return !!server?.current && !!server.lastMetricsAt;
}

/** Messwerte älter als 3 Minuten bei einem „online“ gemeldeten Gerät: Agent liefert keine aktuellen Werte. */
export function metricsStale(server, now = Date.now()) {
  const t = parseIso(server?.lastMetricsAt);
  return t !== null && now - t > 3 * 60_000;
}

/** Namen vergleichen: alphabetisch, ohne Groß-/Kleinschreibung, Zahlen natürlich („Box 2“ vor „Box 10“). */
const collators = new Map();
const nameOrder = () => {
  const tag = intlTag();
  if (!collators.has(tag)) collators.set(tag, new Intl.Collator(tag, { sensitivity: 'base', numeric: true }));
  return collators.get(tag);
};
export const compareNames = (a, b) => nameOrder().compare(String(a ?? ''), String(b ?? ''));

/**
 * Server sortieren: alphabetisch nach Namen (docs/API.md „Dashboard-Anzeige ohne Anmeldung …“), damit die
 * Kacheln auf einem Display nicht springen, wenn ein Server offline geht. Das ist die Standardreihenfolge; eine
 * gespeicherte Anordnung wendet der Server schon an („Alphabetisch“ beim Anordnen nutzt diese Funktion).
 */
export function sortServers(servers) {
  return [...servers].sort((a, b) => compareNames(a.device?.name, b.device?.name) || compareNames(a.device?.id ?? a.ref, b.device?.id ?? b.ref));
}

// --- Anordnung der Server (docs/API.md „Dashboard: Anordnung der Server“) -----------------------

/** Schlüssel eines Server-Eintrags für die Anordnung: Geräte-ID (Übersicht) bzw. `ref` (Display). */
export const serverKey = (server) => String(server?.device?.id ?? server?.ref ?? '');

/**
 * Einträge in die Reihenfolge `keys` bringen; Einträge ohne Platz in `keys` folgen dahinter in ihrer bisherigen
 * Reihenfolge, unbekannte Schlüssel werden übergangen.
 */
export function applyOrder(servers, keys) {
  if (!Array.isArray(keys) || !keys.length) return [...servers];
  const pos = new Map(keys.map((k, i) => [String(k), i]));
  return servers
    .map((s, i) => [pos.has(serverKey(s)) ? pos.get(serverKey(s)) : keys.length + i, s])
    .sort((a, b) => a[0] - b[0])
    .map(([, s]) => s);
}

/** `key` um `delta` Plätze verschieben (begrenzt auf Anfang/Ende); liefert eine neue Liste. */
export function moveKey(keys, key, delta) {
  const from = keys.indexOf(key);
  if (from < 0 || !delta) return [...keys];
  const to = Math.max(0, Math.min(keys.length - 1, from + delta));
  const out = [...keys];
  out.splice(from, 1);
  out.splice(to, 0, key);
  return out;
}

/** Gleiche Reihenfolge? */
export const sameOrder = (a, b) => a.length === b.length && a.every((k, i) => k === b[i]);

/** Online-Stand eines Server-Eintrags (`online` am Eintrag, ersatzweise am Gerät). */
export function isOnline(server) {
  return server?.online ?? server?.device?.online ?? false;
}

/**
 * Höchstwerte einer Kennzahl → vier Werte in der Reihenfolge der Zeiträume (fehlend/`null` → null).
 * @param {{h24?:number|null,d7?:number|null,d30?:number|null,d365?:number|null}|undefined|null} p
 */
export function peakValues(p) {
  return RANGES.map((r) => (isNum(p?.[r.key]) ? p[r.key] : null));
}

/**
 * Zeilen der Höchstwert-Tabelle eines Servers. kind: 'percent' | 'load' | 'rate'.
 * Je Zeile `values` (vier Zeiträume) und `levels` (Warnstufe je Wert) – Laufwerke nach Einhängepunkt.
 * @returns {{key:string, label:string, kind:string, values:(number|null)[], levels:string[]}[]}
 */
export function peakRows(server) {
  const peaks = server?.peaks || {};
  const cores = server?.current?.cores;
  const rows = [];
  const add = (key, label, kind, source) => {
    const values = peakValues(source);
    const levels = values.map((v) => (kind === 'percent' ? percentLevel(v) : kind === 'load' ? loadLevel(v, cores) : 'none'));
    rows.push({ key, label, kind, values, levels });
  };
  add('cpuPercent', 'CPU', 'percent', peaks.cpuPercent);
  add('memoryPercent', t('dashboard.metric.memory'), 'percent', peaks.memoryPercent);
  add('load1', t('dashboard.metric.load'), 'load', peaks.load1);
  add('rxBps', t('dashboard.metric.net_in'), 'rate', peaks.rxBps);
  add('txBps', t('dashboard.metric.net_out'), 'rate', peaks.txBps);
  for (const o of OPS_SERIES) if (hasOpsSeries(server, o)) add(o.key, o.title, 'count', peaks[o.key]);
  const fs = peaks.filesystems && typeof peaks.filesystems === 'object' ? peaks.filesystems : {};
  for (const mount of mountOrder(server, fs)) add(`fs:${mount}`, t('dashboard.metric.fs', { mount }), 'percent', fs[mount]);
  return rows;
}

/** Einhängepunkte: erst die aktuell gemeldeten (in Meldereihenfolge), dann solche, die nur in den Höchstwerten stehen. */
function mountOrder(server, peakFs = {}) {
  const mounts = (server?.current?.filesystems || []).map((f) => f.mount);
  for (const m of Object.keys(peakFs)) if (!mounts.includes(m)) mounts.push(m);
  return mounts;
}

/** Wert einer Höchstwert-Zelle als Text. */
export function formatPeak(kind, v) {
  if (v === null || v === undefined) return '–';
  if (kind === 'percent') return formatPercent(v);
  if (kind === 'load') return formatLoad(v);
  if (kind === 'count') return formatCount(v);
  return formatRate(v);
}

/** Zahl mit höchstens einer Nachkommastelle (Anfragen/s, Verbindungen): „12,5“, „1.204“. */
export function formatCount(v) {
  return isNum(v) ? NF1.format(v) : '–';
}

// --- Betriebsdaten (docs/API.md „Dashboard: Betriebsdaten der Server“) ----------------------------

/** Zeitreihen der Betriebsdaten: Schlüssel in `peaks` bzw. `metric` von /dashboard/series. */
export const OPS_SERIES = [
  { key: 'webRps', get title() { return t('dashboard.metric.web_rps'); }, group: 'web' },
  { key: 'dbConnections', get title() { return t('dashboard.metric.db_conn'); }, group: 'databases' },
  { key: 'dbQps', get title() { return t('dashboard.metric.db_qps'); }, group: 'databases' },
];

function hasOpsSeries(server, o) {
  return !!server?.ops?.[o.group] || peakValues(server?.peaks?.[o.key]).some((v) => v !== null);
}

/** Schwellen der Betriebsdaten: TLS gelb unter 14 Tagen, rot ab Ablauf; 5xx gelb ab 1 %, rot ab 5 %. */
export const TLS_WARN_DAYS = 14;
export const ERR5XX_WARN = 1;
export const ERR5XX_CRIT = 5;

function formatDay(iso) {
  const ms = parseIso(iso);
  if (ms === null || ms === undefined || !Number.isFinite(ms)) return '';
  return new Intl.DateTimeFormat(intlTag(), { day: '2-digit', month: '2-digit', year: 'numeric' }).format(ms);
}

/** Kennzeichen „Dienste“: ausgefallene Dienste bzw. fehlgeschlagene Units rot, sonst „Dienste ok“. */
function servicesBadge(sv) {
  const down = isNum(sv.down) ? sv.down : 0;
  const failed = isNum(sv.failedUnits) ? sv.failedUnits : 0;
  const units = Array.isArray(sv.units) ? sv.units : [];
  const failedNames = Array.isArray(sv.failedNames) ? sv.failedNames : [];
  const details = [];
  const downNames = units.filter((u) => u && u.ok === false).map((u) => `${u.unit || u.name} (${u.state})`);
  if (downNames.length) details.push(t('dashboard.ops.down_names', { names: downNames.join(', ') }));
  if (failedNames.length) details.push(t('dashboard.ops.failed_names', { names: failedNames.join(', '), more: failed > failedNames.length ? ' …' : '' }));
  const okNames = [...new Set(units.filter((u) => u && u.ok).map((u) => u.name))];
  if (okNames.length) details.push(t('dashboard.ops.running_names', { names: okNames.join(', ') }));
  const title = (fallback) => (details.length ? details.join('\n') : fallback);
  if (down > 0) return { key: 'services', level: 'bad', text: t('dashboard.ops.services_down', { n: down }), title: title(t('dashboard.ops.services_down_title', { down, total: sv.total ?? '?' })) };
  if (failed > 0) return { key: 'services', level: 'bad', text: t('dashboard.ops.units_failed', { n: failed }), title: title(t('dashboard.ops.units_failed_title', { n: failed })) };
  const total = isNum(sv.total) ? sv.total : 0;
  return { key: 'services', level: 'ok', text: total > 0 ? t('dashboard.ops.services_ok_n', { n: total }) : t('dashboard.ops.services_ok'), title: title(t('dashboard.ops.services_ok_title', { n: total })) };
}

function webBadge(web) {
  const err = isNum(web.errorPercent5xx) ? web.errorPercent5xx : null;
  const rps = formatCount(web.requestsPerSecond);
  return {
    key: 'web',
    level: err === null ? 'none' : err >= ERR5XX_CRIT ? 'bad' : err >= ERR5XX_WARN ? 'warn' : 'none',
    text: `${rps} req/s${err === null ? '' : ` · 5xx ${formatPercent(err)}`}`,
    title: t('dashboard.ops.web_title', { rps }) + (err === null ? '' : t('dashboard.ops.web_errors', { err: formatPercent(err) }))
      + (isNum(web.activeConnections) ? t('dashboard.ops.web_conns', { n: web.activeConnections }) : ''),
  };
}

function dbBadge(db) {
  const slow = isNum(db.slowQueriesPerMinute) ? db.slowQueriesPerMinute : null;
  const qps = isNum(db.queriesPerSecond) ? ` · ${formatCount(db.queriesPerSecond)} q/s` : '';
  const lines = [t('dashboard.ops.db_title', { n: db.connections })
    + (isNum(db.queriesPerSecond) ? t('dashboard.ops.db_qps_title', { v: formatCount(db.queriesPerSecond) }) : '') + (slow !== null ? t('dashboard.ops.db_slow', { v: formatCount(slow) }) : '')];
  for (const it of Array.isArray(db.items) ? db.items : []) {
    lines.push(t('dashboard.ops.db_item', { name: it.instance || it.engine || t('dashboard.ops.instance'), n: it.connections, qps: isNum(it.queriesPerSecond) ? `, ${formatCount(it.queriesPerSecond)} q/s` : '' }));
  }
  return { key: 'db', level: slow !== null && slow >= 1 ? 'warn' : 'none', text: t('dashboard.ops.db_text', { n: db.connections, qps }), title: lines.join('\n') };
}

function tlsBadge(tls) {
  const d = tls.daysLeft;
  const n = isNum(tls.certificates) ? tls.certificates : 0;
  const when = formatDay(tls.earliestExpiry);
  const extra = [when, tls.domain].filter(Boolean).join(', ');
  return {
    key: 'tls',
    level: d < 0 ? 'bad' : d < TLS_WARN_DAYS ? 'warn' : 'ok',
    text: d < 0 ? t('dashboard.ops.tls_expired') : t('dashboard.ops.tls_days', { n: d }),
    title: t(d < 0 ? 'dashboard.ops.tls_title_past' : 'dashboard.ops.tls_title_future', { c: n, d: Math.abs(d), extra: extra ? ` (${extra})` : '' })
      + ignoredNote(tls),
  };
}

/** Zusatz „, 2 nicht überwacht“ (nur angemeldet: Displays kennen „ignored“ nicht). */
function ignoredNote(tls) {
  const i = isNum(tls.ignored) ? tls.ignored : 0;
  return i > 0 ? t('dashboard.ops.tls_ignored_note', { n: i }) : '';
}

function updatesBadge(up) {
  const sec = isNum(up.security) ? up.security : 0;
  return {
    key: 'updates',
    level: sec > 0 ? 'warn' : up.pending > 0 ? 'none' : 'ok',
    text: sec > 0 ? t('dashboard.ops.upd_security', { n: sec }) : up.pending > 0 ? t('dashboard.ops.upd_pending', { n: up.pending }) : t('dashboard.ops.upd_current'),
    title: t('dashboard.ops.upd_title', { pending: up.pending, sec, checked: up.checkedAt ? t('dashboard.ops.upd_checked', { date: formatDay(up.checkedAt) }) : '' }),
  };
}

/**
 * Kompakte Kennzeichen der Betriebsdaten eines Servers für die Kachel: Dienste, Webserver, PHP-FPM, Datenbanken,
 * TLS, Updates, Neustart. Warnungen zuerst (rot, dann gelb), sonst in dieser Reihenfolge. Auf Displays fehlen
 * Namen (Dienste, Domains, Instanzen) – die Tooltips nennen dann nur Zahlen.
 * @returns {{key:string, text:string, level:'ok'|'warn'|'bad'|'none', title:string}[]}
 */
export function opsBadges(ops) {
  if (!ops || typeof ops !== 'object') return [];
  const out = [];
  if (ops.services && typeof ops.services === 'object') out.push(servicesBadge(ops.services));
  if (ops.web && isNum(ops.web.requestsPerSecond)) out.push(webBadge(ops.web));
  const fpm = ops.phpFpm;
  if (fpm && isNum(fpm.processes)) {
    const pools = isNum(fpm.pools) ? fpm.pools : 0;
    out.push({ key: 'fpm', level: 'none', text: `FPM ${pools}/${fpm.processes}`, title: t('dashboard.ops.fpm_title', { pools, proc: fpm.processes }) });
  }
  if (ops.databases && isNum(ops.databases.connections)) out.push(dbBadge(ops.databases));
  if (ops.tls && isNum(ops.tls.daysLeft)) out.push(tlsBadge(ops.tls));
  else if (ops.tls && isNum(ops.tls.ignored) && ops.tls.ignored > 0) {
    // alle gemeldeten Zertifikate „nicht mehr überwacht“: unauffällig, aber erreichbar (Klick → Details)
    out.push({ key: 'tls', level: 'none', text: t('dashboard.ops.tls_ignored', { n: ops.tls.ignored }), title: t('dashboard.ops.tls_none_title', { note: ignoredNote(ops.tls) }) });
  }
  if (ops.updates && isNum(ops.updates.pending)) out.push(updatesBadge(ops.updates));
  if (ops.rebootRequired === true) out.push({ key: 'reboot', level: 'warn', text: t('dashboard.ops.reboot'), title: t('dashboard.ops.reboot_title') });
  // nur im Dashboard des Eigentümers (Displays bekommen diese Felder nicht): RAID/SMART, Ende der Unterstützung, Domains
  const st = ops.storage;
  if (st && Array.isArray(st.raidDegraded) && st.raidDegraded.length) {
    out.push({ key: 'storage', level: 'bad', text: t('dashboard.ops.raid', { names: st.raidDegraded.join(', ') }), title: t('dashboard.ops.raid_title') });
  }
  if (st && Array.isArray(st.smartFailing) && st.smartFailing.length) {
    out.push({ key: 'storage', level: 'bad', text: t('dashboard.ops.smart', { names: st.smartFailing.join(', ') }), title: t('dashboard.ops.smart_title') });
  }
  if (Array.isArray(ops.eol) && ops.eol.length) {
    const expired = ops.eol.filter((e) => e?.level === 'expired');
    out.push({ key: 'eol', level: expired.length ? 'bad' : 'warn', text: expired.length ? t('dashboard.ops.eol_expired', { n: expired.length }) : t('dashboard.ops.eol_soon', { n: ops.eol.length }),
      title: ops.eol.map((e) => t(e.level === 'expired' ? 'dashboard.ops.eol_ended' : 'dashboard.ops.eol_ends', { label: e.label, eol: e.eol })).join('\n') });
  }
  if (Array.isArray(ops.domains) && ops.domains.length) {
    const d = ops.domains[0];
    out.push({ key: 'domains', level: ops.domains.some((x) => x?.level === 'expired') ? 'bad' : 'warn',
      text: ops.domains.length === 1 ? (isNum(d.daysLeft) && d.daysLeft >= 0 ? t('dashboard.ops.domain_days', { domain: d.domain, d: d.daysLeft }) : t('dashboard.ops.domain_expired', { domain: d.domain })) : t('dashboard.ops.domains_expiring', { n: ops.domains.length }),
      title: ops.domains.map((x) => (isNum(x.daysLeft) ? (x.daysLeft < 0 ? t('dashboard.ops.domain_line_expired', { domain: x.domain }) : t('dashboard.ops.domain_line_left', { domain: x.domain, d: x.daysLeft })) : `${x.domain}: –`)).join('\n') });
  }
  const rank = { bad: 0, warn: 1 };
  return out.map((b, i) => ({ b, i })).sort((x, y) => (rank[x.b.level] ?? 2) - (rank[y.b.level] ?? 2) || x.i - y.i).map((x) => x.b);
}

/** Schlimmste Stufe der Betriebsdaten eines Servers: 'bad' | 'warn' | 'ok' | 'none' (keine Daten). */
export function opsLevel(ops) {
  const levels = opsBadges(ops).map((b) => b.level);
  if (levels.includes('bad')) return 'bad';
  if (levels.includes('warn')) return 'warn';
  return levels.length ? 'ok' : 'none';
}

/** Kennzahlen für die Verlaufsdiagramme eines Servers (Schlüssel = `metric` von /dashboard/series). */
export function serverMetrics(server) {
  const list = [
    { metric: 'cpuPercent', title: t('dashboard.metric.cpu'), kind: 'percent' },
    { metric: 'memoryPercent', title: t('dashboard.metric.memory'), kind: 'percent' },
    { metric: 'load1', title: t('dashboard.metric.load'), kind: 'load' },
    { metric: 'rxBps', title: t('dashboard.metric.net_in'), kind: 'rate' },
    { metric: 'txBps', title: t('dashboard.metric.net_out'), kind: 'rate' },
  ];
  // Betriebsdaten: nur, wenn der Agent sie meldet bzw. gemeldet hat
  for (const o of OPS_SERIES) if (hasOpsSeries(server, o)) list.push({ metric: o.key, title: o.title, kind: 'count' });
  const fs = server?.peaks?.filesystems && typeof server.peaks.filesystems === 'object' ? server.peaks.filesystems : {};
  for (const mount of mountOrder(server, fs)) list.push({ metric: `fs:${mount}`, title: t('dashboard.metric.fs', { mount }), kind: 'percent' });
  return list;
}

// --- Storage Boxen ---------------------------------------------------------------------------

/** Beschriftung einer Quelle: „Polder-Speicherpool Box 1“, „eingebunden auf files unter /mnt/files“. */
export function sourceLabel(source) {
  if (!source || typeof source !== 'object') return '';
  if (source.type === 'polder-pool') return t('dashboard.source.pool', { id: source.boxId });
  if (source.type === 'agent') return t('dashboard.source.agent', { device: source.deviceName || source.deviceId, mount: source.mount });
  return '';
}

const sourceKey = (s) => (s.type === 'polder-pool' ? `pool:${s.boxId}` : `agent:${s.deviceId}:${s.mount}`);

/**
 * Boxen mit gleicher `id` (Konto) zu einer zusammenführen. Der Server liefert sie laut Vertrag schon
 * zusammengeführt; das hier fängt doppelte Einträge ab (z. B. zwei Meldungen mit derselben Kennung):
 * Quellen werden vereinigt, die jüngste Messung bestimmt Belegung und Online-Stand, Höchstwerte
 * je Zeitraum sind das Maximum, der Zuwachs der größere.
 */
export function mergeStorageBoxes(boxes) {
  const byId = new Map();
  for (const b of boxes || []) {
    if (!b || b.id === undefined || b.id === null) continue;
    const cur = byId.get(b.id);
    if (!cur) {
      byId.set(b.id, { ...b, sources: dedupeSources(b.sources), peaks: { usedPercent: { ...(b.peaks?.usedPercent || {}) } } });
      continue;
    }
    const newer = (parseIso(b.measuredAt) ?? 0) > (parseIso(cur.measuredAt) ?? 0);
    const merged = newer ? { ...cur, ...b } : { ...b, ...cur };
    merged.sources = dedupeSources([...(cur.sources || []), ...(b.sources || [])]);
    merged.online = !!(cur.online || b.online);
    if (!merged.name && (cur.name || b.name)) merged.name = cur.name || b.name;
    const up = {};
    for (const r of RANGES) {
      const vals = [cur.peaks?.usedPercent?.[r.key], b.peaks?.usedPercent?.[r.key]].filter(isNum);
      up[r.key] = vals.length ? Math.max(...vals) : null;
    }
    merged.peaks = { usedPercent: up };
    const g = [cur.growthBytesPerDay30d, b.growthBytesPerDay30d].filter(isNum);
    merged.growthBytesPerDay30d = g.length ? Math.max(...g) : null;
    const f = [cur.fullInDays, b.fullInDays].filter(isNum);
    merged.fullInDays = f.length ? Math.min(...f) : null;
    byId.set(b.id, merged);
  }
  return [...byId.values()];
}

function dedupeSources(list) {
  const seen = new Set();
  const out = [];
  for (const s of list || []) {
    if (!s || typeof s !== 'object') continue;
    const k = sourceKey(s);
    if (seen.has(k)) continue;
    seen.add(k);
    out.push(s);
  }
  return out;
}

/** Boxen sortieren: alphabetisch nach Namen (ersatzweise Kennung), wie der Server. */
export function sortBoxes(boxes) {
  return [...boxes].sort((a, b) => compareNames(a.name || a.id, b.name || b.id) || compareNames(a.id, b.id));
}

/** Belegung einer Box: absolut und Prozent (aus Bytes, falls `usedPercent` fehlt); null, wenn nie gemessen. */
export function boxUsage(box) {
  const cap = box?.capacityBytes;
  const used = box?.usedBytes;
  if (!isNum(cap) || cap <= 0 || !isNum(used)) return null;
  const percent = isNum(box.usedPercent) ? box.usedPercent : (used / cap) * 100;
  return { usedBytes: used, capacityBytes: cap, freeBytes: Math.max(0, cap - used), percent };
}

// --- Diagramme: Skalierung und Pfade -----------------------------------------------------------

/** Auf „schöne“ Werte (1, 2, 2,5, 5, 10 × Zehnerpotenz) aufrunden. */
export function niceCeil(v) {
  if (!(v > 0)) return 1;
  const exp = Math.floor(Math.log10(v));
  const f = v / 10 ** exp;
  const nice = f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10;
  return nice * 10 ** exp;
}

/**
 * Wertachse von 0 bis zu einem schönen Höchstwert mit gleichmäßigen Teilstrichen.
 * kind: 'percent' (höchstens 100), 'load', 'rate' (Bytes/s; schöne Werte zur Basis 1024).
 * @returns {{max:number, ticks:number[]}}
 */
export function valueAxis(kind, dataMax, tickCount = 4) {
  const top = isNum(dataMax) && dataMax > 0 ? dataMax : 0;
  let max;
  if (kind === 'percent') {
    max = top <= 5 ? 5 : top <= 10 ? 10 : top <= 25 ? 25 : top <= 50 ? 50 : 100;
  } else if (kind === 'rate') {
    if (top <= 0) max = 1024;
    else {
      const unit = 1024 ** Math.max(0, Math.min(4, Math.floor(Math.log(top) / Math.log(1024))));
      max = niceCeil(top / unit) * unit;
      if (max < 1024) max = niceCeil(top);
    }
  } else {
    max = top <= 0 ? 1 : niceCeil(top * 1.05);
  }
  const ticks = [];
  for (let i = 0; i <= tickCount; i++) ticks.push((max / tickCount) * i);
  return { max, ticks };
}

/** Linearer Maßstab: Wert aus [d0,d1] → Pixel [r0,r1]. */
export function linearScale(d0, d1, r0, r1) {
  const span = d1 - d0 || 1;
  return (v) => r0 + ((v - d0) / span) * (r1 - r0);
}

/** Punkte der Antwort säubern: gültige Zeit, `avg` zahlenwertig; `max` mindestens `avg`; aufsteigend nach Zeit. */
export function normalizePoints(points) {
  const out = [];
  for (const p of points || []) {
    const t = parseIso(p?.t);
    if (t === null || !isNum(p.avg)) continue;
    const max = isNum(p.max) ? Math.max(p.max, p.avg) : p.avg;
    out.push({ t, avg: p.avg, max });
  }
  out.sort((a, b) => a.t - b.t);
  return out;
}

/** Größter Wert (Höchstwert) einer Reihe – für die Achse. */
export function seriesMax(points) {
  let m = 0;
  for (const p of points) m = Math.max(m, p.max, p.avg);
  return m;
}

/**
 * Reihe in zusammenhängende Abschnitte teilen: Lücken größer als 2,5 Messschritte (Gerät war
 * offline, Agent ohne Meldung) werden nicht überbrückt.
 */
export function splitSegments(points, stepMs) {
  const segs = [];
  let cur = [];
  for (const p of points) {
    if (cur.length && p.t - cur[cur.length - 1].t > stepMs * 2.5) {
      segs.push(cur);
      cur = [];
    }
    cur.push(p);
  }
  if (cur.length) segs.push(cur);
  return segs;
}

const fmtNum = (n) => (Math.round(n * 10) / 10).toString();

/** SVG-Pfad „M x y L x y …“ einer Linie über die Punkte (≥ 2). */
export function linePath(points, x, y, pick = 'avg') {
  return points.map((p, i) => `${i ? 'L' : 'M'}${fmtNum(x(p.t))} ${fmtNum(y(p[pick]))}`).join('');
}

/** Geschlossener Pfad der Fläche unter einer Linie bis zur Grundlinie `baseY`. */
export function areaPath(points, x, y, baseY, pick = 'max') {
  if (points.length < 2) return '';
  const top = points.map((p, i) => `${i ? 'L' : 'M'}${fmtNum(x(p.t))} ${fmtNum(y(p[pick]))}`).join('');
  return `${top}L${fmtNum(x(points[points.length - 1].t))} ${fmtNum(baseY)}L${fmtNum(x(points[0].t))} ${fmtNum(baseY)}Z`;
}

/** Index des Punkts, dessen Zeit der Zeit t am nächsten liegt (-1 bei leerer Reihe). */
export function nearestIndex(points, t) {
  if (!points.length) return -1;
  let lo = 0;
  let hi = points.length - 1;
  while (lo < hi) {
    const mid = (lo + hi) >> 1;
    if (points[mid].t < t) lo = mid + 1;
    else hi = mid;
  }
  if (lo > 0 && Math.abs(points[lo - 1].t - t) <= Math.abs(points[lo].t - t)) return lo - 1;
  return lo;
}

const HOUR = 3_600_000;

/**
 * Teilstriche der Zeitachse (Ortszeit des Browsers) zwischen t0 und t1 mit Beschriftung:
 * 24 h alle 4 Std. („14:00“), 7 d täglich („Mo. 12.“), 30 d alle 5 Tage („12.10.“), 365 d monatlich („Okt.“).
 * @returns {{t:number, label:string}[]}
 */
export function timeTicks(range, t0, t1) {
  const out = [];
  const fmt = (opts) => new Intl.DateTimeFormat(intlTag(), opts);
  if (range === '24h') {
    const f = fmt({ hour: '2-digit', minute: '2-digit' });
    const d = new Date(t0);
    d.setMinutes(0, 0, 0);
    while (d.getTime() < t0 || d.getHours() % 4 !== 0) d.setHours(d.getHours() + 1);
    for (; d.getTime() <= t1; d.setHours(d.getHours() + 4)) out.push({ t: d.getTime(), label: f.format(d) });
    return out;
  }
  const d = new Date(t0);
  d.setHours(0, 0, 0, 0);
  if (d.getTime() < t0) d.setDate(d.getDate() + 1);
  if (range === '7d') {
    const f = fmt({ weekday: 'short', day: 'numeric' });
    for (; d.getTime() <= t1; d.setDate(d.getDate() + 1)) out.push({ t: d.getTime(), label: f.format(d) });
    return out;
  }
  if (range === '30d') {
    const f = fmt({ day: 'numeric', month: 'numeric' });
    for (; d.getTime() <= t1; d.setDate(d.getDate() + 5)) out.push({ t: d.getTime(), label: f.format(d) });
    return out;
  }
  const f = fmt({ month: 'short' });
  d.setDate(1);
  if (d.getTime() < t0) d.setMonth(d.getMonth() + 1);
  for (; d.getTime() <= t1; d.setMonth(d.getMonth() + 1)) out.push({ t: d.getTime(), label: f.format(d) });
  return out;
}

/** Zeitstempel für Tooltips: 24 h/7 d/30 d mit Uhrzeit, 365 d nur Datum. */
export function formatPointTime(range, ts) {
  const opts = range === '365d' ? { weekday: 'short', day: 'numeric', month: 'numeric', year: 'numeric' } : { weekday: 'short', day: 'numeric', month: 'numeric', hour: '2-digit', minute: '2-digit' };
  return new Intl.DateTimeFormat(intlTag(), opts).format(ts);
}

/** Wertformatierer je Kennzahlart. */
export const formatterFor = (kind) => (kind === 'rate' ? formatRate : kind === 'load' ? formatLoad : kind === 'count' ? formatCount : formatPercent);

/** Kurze Achsenbeschriftung (ohne Nachkommastellen, wo möglich). */
export function formatAxisValue(kind, v) {
  if (kind === 'percent') return t('dashboard.pct', { v: NF0.format(v) });
  if (kind === 'load' || kind === 'count') return NF1.format(v);
  return formatRate(v).replace(/[,.]0 /, ' ');
}
