// Formatierung für die Oberfläche (Sprache über i18n) – reine Logik ohne DOM, getestet mit node --test.

import { locale, t, tn } from './i18n/index.js';

const t_ = t;

const loc = () => locale();

/** Bytes → „12 MB“ (1024er-Schritte wie in der Web-Oberfläche). */
export function formatBytes(n) {
  if (!Number.isFinite(n) || n < 0) return '–';
  if (n < 1024) return `${Math.round(n)} B`;
  const units = ['KB', 'MB', 'GB', 'TB'];
  let v = n / 1024;
  let i = 0;
  while (v >= 1024 && i < units.length - 1) {
    v /= 1024;
    i++;
  }
  return `${v.toLocaleString(loc(), { maximumFractionDigits: v < 10 ? 1 : 0 })} ${units[i]}`;
}

/** Zahl mit Tausenderpunkt: 12345 → „12.345“. */
export function formatCount(n) {
  return Number.isFinite(n) ? Math.round(n).toLocaleString(loc()) : '–';
}

/** „1 Datei“ / „5 Dateien“ über die Mehrzahl-Schlüssel „key.one“ / „key.other“ ({n} automatisch). */
export function plural(n, key) {
  return tn(key, n);
}

/** Sekunden → „45 s“, „12 Min.“, „2 Std. 5 Min.“. */
export function formatDuration(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '–';
  const s = Math.round(seconds);
  if (s < 60) return t('time.seconds', { n: s });
  if (s < 3600) return t('time.minutes', { n: Math.floor((s + 30) / 60) });
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  return m ? t('time.hoursMinutes', { h, m }) : t('time.hours', { n: h });
}

/** ISO-Zeit → Millisekunden (null bei leer/ungültig). */
export function parseTime(value) {
  if (!value) return null;
  const t = typeof value === 'number' ? value : Date.parse(value);
  return Number.isFinite(t) ? t : null;
}

/** „16.10.2026, 14:05“ (Ortszeit; timeZone nur für Tests). */
export function formatDateTime(value, { timeZone } = {}) {
  const t = parseTime(value);
  if (t === null) return '–';
  return new Intl.DateTimeFormat(loc(), { dateStyle: 'medium', timeStyle: 'short', timeZone }).format(t);
}

/** „16. Okt. 2026“. */
export function formatDate(value, { timeZone } = {}) {
  const t = parseTime(value);
  if (t === null) return '–';
  return new Intl.DateTimeFormat(loc(), { dateStyle: 'medium', timeZone }).format(t);
}

/** „14:05“. */
export function formatClock(value, { timeZone } = {}) {
  const t = parseTime(value);
  if (t === null) return '–';
  return new Intl.DateTimeFormat(loc(), { hour: '2-digit', minute: '2-digit', timeZone }).format(t);
}

/** „Freitag, 16. Oktober 2026“. */
export function formatLongDate(value, { timeZone } = {}) {
  const t = parseTime(value);
  if (t === null) return '–';
  return new Intl.DateTimeFormat(loc(), { dateStyle: 'full', timeZone }).format(t);
}

/** „gerade eben“, „vor 5 Min.“, „vor 3 Std.“, „vor 2 Tagen“, danach Datum und Uhrzeit; Zukunft: „in 5 Min.“. */
export function relativeTime(value, now = Date.now(), opts = {}) {
  const t = parseTime(value);
  if (t === null) return t_('time.never');
  const diff = Math.round((now - t) / 1000);
  if (diff < 0) {
    const ahead = -diff;
    if (ahead < 45) return t_('time.soon');
    const min = Math.round(ahead / 60);
    if (min < 60) return t_('time.inMinutes', { n: min });
    const hrs = Math.round(min / 60);
    if (hrs < 24) return t_('time.inHours', { n: hrs });
    return formatDateTime(t, opts);
  }
  if (diff < 45) return t_('time.justNow');
  const min = Math.round(diff / 60);
  if (min < 60) return t_('time.minutesAgo', { n: min });
  const hrs = Math.round(min / 60);
  if (hrs < 24) return t_('time.hoursAgo', { n: hrs });
  const days = Math.round(hrs / 24);
  if (days < 14) return tn('time.daysAgo', days);
  return formatDateTime(t, opts);
}

/** Verbleibende Zeit der Entsperrung: „14:32“ (Minuten:Sekunden), 0 wenn abgelaufen. */
export function countdown(untilIso, now = Date.now()) {
  const t = parseTime(untilIso);
  if (t === null) return '0:00';
  const s = Math.max(0, Math.ceil((t - now) / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** Fortschritt → { percent: 0…100|null, text }. */
export function describeProgress(p) {
  if (!p) return { percent: null, text: '' };
  let percent = Number.isFinite(p.percent) ? Math.max(0, Math.min(100, p.percent)) : null;
  const parts = [];
  if (percent !== null) parts.push(`${Math.floor(percent)} %`);
  if (p.totalFiles) parts.push(t('progress.filesOf', { done: formatCount(p.filesDone ?? 0), total: plural(p.totalFiles, 'unit.file') }));
  if (p.totalBytes) parts.push(t('progress.bytesOf', { done: formatBytes(p.bytesDone ?? 0), total: formatBytes(p.totalBytes) }));
  if (Number.isFinite(p.etaSeconds) && p.etaSeconds > 0) parts.push(t('progress.eta', { time: formatDuration(p.etaSeconds) }));
  return { percent, text: parts.join(' · ') };
}

/** Fortschritt einer Wiederherstellung (andere Feldnamen als beim Backup). */
export function describeRestoreProgress(p) {
  if (!p) return { percent: null, text: '' };
  const percent = Number.isFinite(p.percent) ? Math.max(0, Math.min(100, p.percent)) : null;
  const parts = [];
  if (percent !== null) parts.push(`${Math.floor(percent)} %`);
  if (p.totalFiles) {
    const skipped = p.filesSkipped ? t('progress.skipped', { n: formatCount(p.filesSkipped) }) : '';
    parts.push(t('progress.filesOf', { done: formatCount(p.filesRestored ?? 0), total: plural(p.totalFiles, 'unit.file') }) + skipped);
  }
  if (p.totalBytes) parts.push(t('progress.bytesOf', { done: formatBytes(p.bytesRestored ?? 0), total: formatBytes(p.totalBytes) }));
  if (Number.isFinite(p.secondsElapsed) && p.secondsElapsed > 0) parts.push(t('progress.since', { time: formatDuration(p.secondsElapsed) }));
  return { percent, text: parts.join(' · ') };
}

/** Beschriftungen werden bei jedem Zugriff übersetzt (Sprache kann wechseln). */
function labelled(map) {
  const out = {};
  for (const [k, [key, tone]] of Object.entries(map)) {
    out[k] = { get label() { return t_(key); }, tone };
  }
  return out;
}

export const BACKUP_STATUS = labelled({
  success: ['status.success', 'ok'],
  warning: ['status.warning', 'warn'],
  error: ['status.failed', 'bad'],
  cancelled: ['status.cancelled', 'neutral'],
});

export const RESTORE_STATE = labelled({
  running: ['status.running', 'info'],
  success: ['status.done', 'ok'],
  warning: ['status.warning', 'warn'],
  error: ['status.failed', 'bad'],
  cancelled: ['status.cancelled', 'neutral'],
});

export const SYNC_STATE = labelled({
  starting: ['status.starting', 'info'],
  idle: ['status.upToDate', 'ok'],
  syncing: ['status.syncing', 'info'],
  paused: ['status.paused', 'neutral'],
  error: ['status.error', 'bad'],
});

export const PLATFORM_NAMES = { windows: 'Windows', macos: 'macOS', linux: 'Linux' };

/** Zusammenfassung des letzten Sync-Abgleichs in einem Satz („2 hoch, 1 runter“) oder ''. */
export function describeSyncStats(s) {
  if (!s) return '';
  const parts = [];
  if (s.uploaded) parts.push(t_('sync.stat.uploaded', { n: formatCount(s.uploaded) }));
  if (s.downloaded) parts.push(t_('sync.stat.downloaded', { n: formatCount(s.downloaded) }));
  if (s.deletedRemote) parts.push(t_('sync.stat.deletedRemote', { n: formatCount(s.deletedRemote) }));
  if (s.trashedLocal) parts.push(t_('sync.stat.trashedLocal', { n: formatCount(s.trashedLocal) }));
  if (s.foldersCreated) parts.push(t_('sync.stat.foldersCreated', { n: formatCount(s.foldersCreated) }));
  if (s.conflicts) parts.push(plural(s.conflicts, 'unit.conflict'));
  // Geschützte Orte (Git-Hooks, PowerShell-Profil …): nicht aus der Cloud übernommen, Pfade in warnings
  if (s.blocked) parts.push(t_('sync.stat.blocked', { n: formatCount(s.blocked) }));
  return parts.join(' · ');
}

/** Intervall in Stunden → „alle 24 Stunden“, „täglich“, „wöchentlich“. */
export function describeInterval(hours) {
  if (!Number.isFinite(hours)) return '–';
  if (hours === 24) return t_('interval.daily');
  if (hours === 168) return t_('interval.weekly');
  if (hours % 24 === 0) return t_('interval.everyDays', { n: hours / 24 });
  return hours === 1 ? t_('interval.hourly') : t_('interval.everyHours', { n: hours });
}

/** Bandbreitenlimit: 0 = unbegrenzt, sonst „2 MB/s“ bzw. „512 KB/s“. */
export function describeLimit(kbps) {
  if (!kbps) return t_('limit.unlimited');
  if (kbps >= 1024) return `${(kbps / 1024).toLocaleString(loc(), { maximumFractionDigits: 2 })} MB/s`;
  return `${kbps.toLocaleString(loc())} KB/s`;
}

/** Dateiname/Ordnername aus einem Pfad (Windows oder Unix). */
export function baseName(path) {
  const parts = String(path || '').split(/[\\/]+/).filter(Boolean);
  return parts.length ? parts[parts.length - 1] : '';
}
