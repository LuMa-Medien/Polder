// Formatierung für Dateien, Geräte und Backups – reine Logik ohne DOM.

import { dateTime, parseIso } from './dates.js';
import { formatBytes } from './media.js';
import { intlTag, labels, t } from './i18n.js';

export { formatBytes };

/** „gerade eben“, „vor 5 Min.“, „vor 3 Std.“, „vor 2 Tagen“, danach Datum und Uhrzeit. */
export function relativeTime(value, now = Date.now()) {
  const ts = typeof value === 'number' ? value : parseIso(value);
  if (ts === null || ts === undefined) return t('time.never');
  const s = Math.round((now - ts) / 1000);
  if (s < -60) return dateTime(ts);
  if (s < 45) return t('time.just_now');
  const min = Math.round(s / 60);
  if (min < 60) return t('time.min_ago', { n: min });
  const hrs = Math.round(min / 60);
  if (hrs < 24) return t('time.hours_ago', { n: hrs });
  const days = Math.round(hrs / 24);
  if (days < 14) return t('time.days_ago', { n: days });
  return dateTime(ts);
}

/** Datum für Listen: „15.10.2026“ (Browserzeit). */
export function shortDate(value) {
  const ts = typeof value === 'number' ? value : parseIso(value);
  if (ts === null || ts === undefined) return '–';
  return dateTime(ts).split(',')[0];
}

/** Dauer in Sekunden: „45 s“, „12 Min. 5 s“, „2 Std. 3 Min.“. */
export function formatDuration(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '–';
  const s = Math.round(seconds);
  if (s < 60) return t('dur.s', { s });
  const m = Math.floor(s / 60);
  if (m < 60) return s % 60 ? t('dur.m_s', { m, s: s % 60 }) : t('dur.m', { m });
  const h = Math.floor(m / 60);
  return m % 60 ? t('dur.h_m', { h, m: m % 60 }) : t('dur.h', { h });
}

/** Zeitspanne zwischen zwei ISO-Zeitpunkten in Sekunden (null, wenn eine fehlt). */
export function secondsBetween(startIso, endIso) {
  const a = parseIso(startIso);
  const b = parseIso(endIso);
  return a === null || b === null ? null : Math.max(0, (b - a) / 1000);
}

/** Geschwindigkeitsgrenze: 0 = unbegrenzt, sonst „2 MB/s“ bzw. „512 KB/s“. */
export function formatLimit(kbps) {
  if (!kbps) return t('common.unlimited');
  if (kbps >= 1024) {
    const mb = kbps / 1024;
    return `${mb.toLocaleString(intlTag(), { maximumFractionDigits: 2 })} MB/s`;
  }
  return `${kbps.toLocaleString(intlTag())} KB/s`;
}

/** Anzahl mit Einheit, Einzahl/Mehrzahl ohne DOM-Abhängigkeit. */
export function count(n, one, many) {
  return `${(n ?? 0).toLocaleString(intlTag())} ${n === 1 ? one : many}`;
}

export const PLATFORM_LABELS = { windows: 'Windows', macos: 'macOS', linux: 'Linux', android: 'Android', web: 'Browser' };
export const KIND_LABELS = labels('kind', ['desktop', 'server', 'phone', 'browser']);

export const STATE_LABELS = labels('state', ['idle', 'backing_up', 'syncing', 'restoring', 'error']);

export const RUN_STATUS_LABELS = labels('run', ['running', 'success', 'warning', 'error', 'cancelled']);

/** Entfernter Agent (API: revokedAt): meldet nicht mehr, die Backups bestehen aber noch. */
export const isRevoked = (device) => device?.type === 'agent' && !!device.revokedAt;

/** Symbolname (icons.js) für ein Gerät. */
export function deviceIcon(device) {
  switch (device?.kind) {
    case 'server':
      return 'server';
    case 'phone':
      return 'phone';
    case 'browser':
      return 'browser';
    default:
      return 'computer';
  }
}

/**
 * Fortschritt eines laufenden Vorgangs → Anzeige. progress: { percent, filesDone, totalFiles,
 * bytesDone, totalBytes, currentFile, etaSeconds } (alles optional).
 * @returns {{percent: number|null, text: string}}
 */
export function describeProgress(progress) {
  if (!progress) return { percent: null, text: '' };
  // API: percent ist 0…100 (nicht 0…1); ein Wert wie 0,4 sind 0,4 %
  let percent = Number.isFinite(progress.percent) ? progress.percent : null;
  if (percent !== null) percent = Math.max(0, Math.min(100, percent));
  const parts = [];
  if (percent !== null) parts.push(`${Math.round(percent)} %`);
  if (progress.filesDone !== undefined && progress.totalFiles) parts.push(t('progress.files_of', { done: (progress.filesDone ?? 0).toLocaleString(intlTag()), total: progress.totalFiles.toLocaleString(intlTag()) }));
  if (progress.bytesDone !== undefined && progress.totalBytes) parts.push(t('progress.bytes_of', { done: formatBytes(progress.bytesDone ?? 0), total: formatBytes(progress.totalBytes) }));
  if (Number.isFinite(progress.etaSeconds) && progress.etaSeconds > 0) parts.push(t('progress.eta', { time: formatDuration(progress.etaSeconds) }));
  return { percent, text: parts.join(' · ') };
}

/** Zusammenfassung eines Laufs (restic-Zusammenfassung) in einem Satz. */
export function describeSummary(summary) {
  if (!summary || typeof summary !== 'object') return '';
  const parts = [];
  const nNew = summary.filesNew ?? summary.files_new;
  const nChanged = summary.filesChanged ?? summary.files_changed;
  const added = summary.dataAdded ?? summary.data_added;
  if (Number.isFinite(nNew)) parts.push(t('summary.new_files', { n: nNew }));
  if (Number.isFinite(nChanged)) parts.push(t('summary.changed', { n: nChanged }));
  if (Number.isFinite(added)) parts.push(t('summary.added', { size: formatBytes(added) }));
  return parts.join(' · ');
}

/** Wie lange ist die letzte Sicherung her – und ist das Gerät überfällig? */
export function backupLine(device, now = Date.now()) {
  const b = device?.backup;
  if (!b) return t('backup.none_configured');
  if (!b.lastSuccessAt) return t('backup.no_success_yet');
  return t('backup.last', { when: relativeTime(b.lastSuccessAt, now) });
}
