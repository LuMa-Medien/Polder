// Versionen einer Datei im Backup (docs/API.md „Versionen einer Datei“, GET /devices/{id}/versions) – reine Logik.
//
// Eine Version fasst aufeinanderfolgende Sicherungen zusammen, in denen die Datei unverändert war
// (gleiche Änderungszeit und Größe): von `from` bis `until`. Heruntergeladen wird über `snapshotId`.

import { dateTime, parseIso } from './dates.js';
import { formatBytes } from './fmt.js';
import { t } from './i18n.js';

/** Pfad für die Anfrage (Query-Parameter, kodiert). */
export function versionsUrl(deviceId, path) {
  return `/devices/${deviceId}/versions?path=${encodeURIComponent(path)}`;
}

/** „1.10.2026, 10:00“ bzw. „1.10.2026, 10:00 – 3.10.2026, 22:00“ (Zeitpunkte der Sicherungen). */
export function versionSpan(v) {
  const from = parseIso(v.from ?? v.time);
  const until = parseIso(v.until ?? v.time);
  if (from === null && until === null) return '–';
  if (from === null || until === null || from === until) return dateTime(until ?? from);
  return `${dateTime(from)} – ${dateTime(until)}`;
}

/** Zweite Zeile: „12,3 KB · geändert 30.9.2026, 08:00 · in 3 Sicherungen“. */
export function versionDetails(v) {
  const parts = [formatBytes(v.size ?? 0)];
  const m = parseIso(v.mtime);
  if (m !== null) parts.push(t('backup.versions.changed', { when: dateTime(m) }));
  if ((v.snapshotCount ?? 1) > 1) parts.push(t('backup.versions.in_backups', { n: Number(v.snapshotCount) }));
  return parts.join(' · ');
}

/** Hinweis, wenn die Datei im neuesten Stand fehlt (sonst null). */
export function deletedNote(res) {
  if (!res?.deletedInLatest) return null;
  const since = parseIso(res.deletedSince);
  return t(since !== null ? 'backup.versions.deleted_since' : 'backup.versions.deleted', { when: since !== null ? dateTime(since) : '' });
}

/** Elternordner eines Snapshot-Pfads („/C/Users/a.txt“ → „/C/Users“). */
export function parentOf(path) {
  const parts = String(path || '').split('/').filter(Boolean);
  parts.pop();
  return `/${parts.join('/')}`;
}
