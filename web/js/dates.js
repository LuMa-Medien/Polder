// Datums- und Zeitlogik wie in der App (util/MediaTime.kt, util/DateLabels.kt):
// Ortszeit = takenAt + Offset; ohne Offset gilt die Zeitzone des Browsers.
// „Lokale Millis“ sind Wanduhr-Millis seit Epoche; Tage/Monate werden daraus mit UTC-Gettern gebildet.

import { intlTag, t } from './i18n.js';

export const DAY_MS = 86_400_000;

// Die Wanduhr-Millis werden mit timeZone UTC formatiert (Ortszeit steckt schon darin); Sprache: i18n.js
const fmt = (ms, opts) => new Intl.DateTimeFormat(intlTag(), { timeZone: 'UTC', ...opts }).format(ms);

/** ISO 8601 → UTC-Millis (null bei ungültig/leer). */
export function parseIso(value) {
  if (!value) return null;
  const t = Date.parse(value);
  return Number.isFinite(t) ? t : null;
}

/** Wanduhr-Millis der Ortszeit. */
export function localMillis(utcMs, offsetMin) {
  if (offsetMin !== null && offsetMin !== undefined) return utcMs + offsetMin * 60_000;
  return utcMs - new Date(utcMs).getTimezoneOffset() * 60_000;
}

export function epochDay(localMs) {
  return Math.floor(localMs / DAY_MS);
}

export function todayEpochDay(now = Date.now()) {
  return epochDay(localMillis(now, null));
}

/** Monatsschlüssel (Jahr * 12 + Monat) einer lokalen Zeit. */
export function monthKey(localMs) {
  const d = new Date(localMs);
  return d.getUTCFullYear() * 12 + d.getUTCMonth();
}

/** Paket-Periode „YYYY-MM“ exakt wie der Server: Ortszeit mit Offset, ohne Offset UTC. */
export function period(utcMs, offsetMin) {
  const d = new Date(utcMs + (offsetMin ?? 0) * 60_000);
  return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
}

/** Tagesüberschrift wie Samsung Galerie: „Heute“, „Gestern“, „14. Okt.“ (mit Jahr, wenn nicht aktuell). */
export function dayHeader(day, today = todayEpochDay()) {
  if (day === today) return t('date.today');
  if (day === today - 1) return t('date.yesterday');
  const d = new Date(day * DAY_MS);
  const year = new Date(today * DAY_MS).getUTCFullYear();
  return fmt(day * DAY_MS, d.getUTCFullYear() === year ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' });
}

/** „Oktober 2026“ aus einem Monatsschlüssel. */
export function monthHeader(key) {
  return fmt(Date.UTC(Math.floor(key / 12), key % 12, 1), { month: 'long', year: 'numeric' });
}

/** „Okt. 2026“ (Schnellscroll-Blase). */
export function shortMonthYear(localMs) {
  return fmt(localMs, { month: 'short', year: 'numeric' });
}

/** „Mittwoch, 15. Oktober 2026“ */
export function fullDate(localMs) {
  return fmt(localMs, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
}

/** „15. Oktober 2026“ (Kopfzeile der Einzelansicht). */
export function dayMonthYear(localMs) {
  return fmt(localMs, { day: 'numeric', month: 'long', year: 'numeric' });
}

/** „Mi., 15. Okt. 2026“ */
export function shortDateWithYear(localMs) {
  return fmt(localMs, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
}

/** „14:05“ */
export function clock(localMs) {
  const d = new Date(localMs);
  return `${String(d.getUTCHours()).padStart(2, '0')}:${String(d.getUTCMinutes()).padStart(2, '0')}`;
}

/** „UTC+2“, „UTC−5:30“ */
export function offsetLabel(offsetMin) {
  if (offsetMin === null || offsetMin === undefined) return '';
  const sign = offsetMin < 0 ? '−' : '+';
  const a = Math.abs(offsetMin);
  const h = Math.floor(a / 60);
  const m = a % 60;
  return `UTC${sign}${h}${m ? ':' + String(m).padStart(2, '0') : ''}`;
}

/** Videodauer „0:42“ bzw. „1:02:03“. */
export function duration(ms) {
  if (!ms || ms < 0) return '0:00';
  const s = Math.round(ms / 1000);
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = String(s % 60).padStart(2, '0');
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`;
}

/** Datum + Uhrzeit für Listen (Sitzungen): „15.10.2026, 14:05“ in Browserzeit. */
export function dateTime(utcMs) {
  if (utcMs === null || utcMs === undefined) return '–';
  const lt = localMillis(utcMs, null);
  return `${fmt(lt, { day: 'numeric', month: 'numeric', year: 'numeric' })}, ${clock(lt)}`;
}

/** Tage bis zur endgültigen Löschung (Papierkorb), mindestens 0. */
export function daysLeft(purgeAtMs, now = Date.now()) {
  if (!purgeAtMs) return null;
  return Math.max(0, Math.ceil((purgeAtMs - now) / DAY_MS));
}
