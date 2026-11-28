// Versionen & Historie – reine Logik ohne DOM, getestet mit node --test.
//
// - Versionen einer Datei (GET /v1/devices/{id}/versions, gleiche Felder wie docs/API.md „Versionen einer Datei“):
//   eine Version fasst aufeinanderfolgende Sicherungen mit unverändertem Stand zusammen (von … bis …).
// - Aufbewahrung (settings.retention) in Worten, Voreinstellungen wie im Web (docs/API.md „Versionen & Historie“)
//   und „ältester wiederherstellbarer Stand“.

import { formatBytes, formatDate, formatDateTime, parseTime } from './format.js';
import { locale, t } from './i18n/index.js';

const DAY_MS = 86_400_000;
const KEYS = ['keepWithinDays', 'dailyDays', 'weeklyDays', 'monthlyDays'];

/** Voreinstellungen (im Web wählbar); alles andere ist „benutzerdefiniert“. */
export const RETENTION_PRESETS = [
  { key: '30d', labelKey: 'retention.30d', retention: { keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 } },
  { key: '90d', labelKey: 'retention.90d', retention: { keepWithinDays: 14, dailyDays: 90, weeklyDays: 0, monthlyDays: 0 } },
  { key: '1y', labelKey: 'retention.1y', retention: { keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 0 } },
  { key: '5y', labelKey: 'retention.5y', retention: { keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 } },
];

const whole = (v) => (Number.isInteger(v) && v >= 0 ? v : null);

/** Name der Voreinstellung („1 Jahr“) oder „Benutzerdefiniert“; null ohne gültige Werte. */
export function retentionLabel(r) {
  if (!r || KEYS.some((k) => whole(r[k]) === null)) return null;
  const p = RETENTION_PRESETS.find((x) => KEYS.every((k) => r[k] === x.retention[k]));
  return p ? t(p.labelKey) : t('retention.custom');
}

/** Größte Dauer in Tagen (so weit reicht die Historie zurück); null bei ungültigen Werten. */
export function retentionHorizonDays(r) {
  if (!r || KEYS.some((k) => whole(r[k]) === null) || r.keepWithinDays < 1) return null;
  return Math.max(...KEYS.map((k) => r[k]));
}

/** „1 Tag“, „14 Tage“, „6 Monate“, „1 Jahr“, „5 Jahre“. */
export function formatDays(d) {
  if (d % 365 === 0) return d === 365 ? t('days.year') : t('days.years', { n: (d / 365).toLocaleString(locale()) });
  if (d >= 60 && d % 30 === 0 && d !== 90) return t('days.months', { n: d / 30 });
  return d === 1 ? t('days.day') : t('days.days', { n: d.toLocaleString(locale()) });
}

/** „Jede Sicherung bleibt 14 Tage erhalten. Danach bleibt ein Stand pro Tag bis 90 Tage, …“ (null bei ungültig). */
export function describeRetention(r) {
  if (retentionHorizonDays(r) === null) return null;
  let reach = r.keepWithinDays;
  const tiers = [];
  for (const k of ['dailyDays', 'weeklyDays', 'monthlyDays']) {
    if (r[k] > reach) {
      tiers.push(t(tiers.length ? 'retention.tier.next' : 'retention.tier.first', { what: t(`retention.what.${k}`), until: formatDays(r[k]) }));
      reach = r[k];
    }
  }
  const first = t('retention.first', { days: formatDays(r.keepWithinDays) });
  if (!tiers.length) return first;
  const list = tiers.length === 1 ? tiers[0] : t('retention.join', { head: tiers.slice(0, -1).join(', '), last: tiers[tiers.length - 1] });
  return t('retention.then', { first, list });
}

/**
 * Ältester wiederherstellbarer Stand: der spätere Zeitpunkt aus ältestem Datei-Snapshot und „neuester Snapshot −
 * größte Dauer“; pending = ältere Stände entfallen bei der nächsten nächtlichen Bereinigung.
 */
export function oldestRestorable({ retention, oldestSnapshotAt, lastSnapshotAt, now = Date.now() }) {
  const horizon = retentionHorizonDays(retention);
  const oldest = parseTime(oldestSnapshotAt);
  if (horizon === null || oldest === null) return { at: null, pending: false };
  const limit = (parseTime(lastSnapshotAt) ?? now) - horizon * DAY_MS;
  return oldest >= limit ? { at: oldest, pending: false } : { at: limit, pending: true };
}

/** Kurztext für die Einstellungsseite: „1 Jahr – ältester Stand 3. Mai 2026“. */
export function historyLine(retention, backup, now = Date.now()) {
  const label = retentionLabel(retention);
  if (!label) return '–';
  const o = oldestRestorable({ retention, oldestSnapshotAt: backup?.oldestSnapshotAt, lastSnapshotAt: backup?.lastSuccessAt, now });
  return o.at === null ? label : t('history.oldest', { label, date: formatDate(o.at) });
}

/** „1.10.2026, 10:00“ bzw. „1.10.2026, 10:00 – 3.10.2026, 22:00“. */
export function versionSpan(v, opts = {}) {
  const from = parseTime(v.from ?? v.time);
  const until = parseTime(v.until ?? v.time);
  if (from === null && until === null) return '–';
  if (from === null || until === null || from === until) return formatDateTime(until ?? from, opts);
  return `${formatDateTime(from, opts)} – ${formatDateTime(until, opts)}`;
}

/** „12 KB · geändert 30.09.2026, 08:00 · in 3 Sicherungen“. */
export function versionDetails(v, opts = {}) {
  const parts = [formatBytes(v.size ?? 0)];
  if (parseTime(v.mtime) !== null) parts.push(t('version.changed', { when: formatDateTime(v.mtime, opts) }));
  if ((v.snapshotCount ?? 1) > 1) parts.push(t('version.inBackups', { n: Number(v.snapshotCount).toLocaleString(locale()) }));
  return parts.join(' · ');
}

/** Hinweis, wenn die Datei im neuesten Stand fehlt (sonst null). */
export function deletedNote(res, opts = {}) {
  if (!res?.deletedInLatest) return null;
  const since = parseTime(res.deletedSince);
  return t('version.deleted', { since: since !== null ? t('version.deletedSince', { when: formatDateTime(since, opts) }) : '' });
}
