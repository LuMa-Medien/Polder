// Geräte-Einstellungen (docs/KONZEPT-DATEIEN-BACKUP.md 5.3) – Umrechnung zwischen API-Objekt und
// Formularwerten sowie Prüfung. Reine Logik ohne DOM.
//
// Die API kennt Limits in KB/s (2048 = 2 MB/s), das Formular zeigt MB/s. Listen (Pfade, Muster)
// sind im Formular Textfelder mit einer Zeile je Eintrag.

import { locale, number, t } from './i18n.js';
import { MAX_EXCLUDE_PATHS, MAX_INCLUDE_PATHS, isAbsolutePath, normalizeList } from './folderpick.js';

export const DEFAULT_RETENTION = Object.freeze({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 });

export const DEFAULT_SETTINGS = Object.freeze({
  paused: false,
  intervalHours: 24,
  window: null,
  uploadLimitKBps: 0,
  downloadLimitKBps: 0,
  onlyOnAC: false,
  scope: 'computer',
  includePaths: [],
  excludePaths: [],
  excludePatterns: [],
  excludeLargerThanMB: 0,
  databaseDumps: true,
  retention: DEFAULT_RETENTION,
  syncFolders: [],
});

export const LIMITS = Object.freeze({
  intervalHours: [1, 168],
  speedMBps: [0, 9765], // Server: höchstens 10 000 000 KB/s
  excludeLargerThanMB: [0, 10_000_000],
  retentionDays: [0, 3650], // Server: keepWithinDays 1…3650, dailyDays/weeklyDays 0…3650
  monthlyDays: [0, 36_500],
  pathLength: 4096,
  patternLength: 1024,
});

const isObject = (v) => !!v && typeof v === 'object' && !Array.isArray(v);

const TIME = /^([01]\d|2[0-3]):[0-5]\d$/;

export const isTime = (s) => typeof s === 'string' && TIME.test(s);

/** KB/s → MB/s (zwei Nachkommastellen, 2048 → 2). */
export function kbpsToMBps(kbps) {
  return Math.round(((Number(kbps) || 0) / 1024) * 100) / 100;
}

/** MB/s → KB/s (ganzzahlig, 2 → 2048). */
export function mbpsToKBps(mb) {
  return Math.round((Number(mb) || 0) * 1024);
}

/** Zahl aus einem Textfeld; Komma oder Punkt als Dezimaltrenner; NaN bei ungültiger Eingabe. */
export function parseNumber(text) {
  const s = String(text ?? '').trim().replace(',', '.');
  if (s === '' || !/^-?\d+(\.\d+)?$/.test(s)) return Number.NaN;
  return Number(s);
}

/** Zahl fürs Textfeld (deutsch mit Dezimalkomma, sonst mit Punkt). */
export function numberToText(n) {
  const s = String(n ?? 0);
  return locale() === 'de' ? s.replace('.', ',') : s;
}

/** Textfeld mit einer Zeile je Eintrag → Liste (ohne leere Zeilen und Doppelte). */
export function parseLines(text) {
  const out = [];
  for (const line of String(text ?? '').split(/\r?\n/)) {
    const s = line.trim();
    if (s && !out.includes(s)) out.push(s);
  }
  return out;
}

export function linesToText(list) {
  return (Array.isArray(list) ? list : []).join('\n');
}

/** Einstellungen des Servers mit Standardwerten auffüllen (fehlende Felder, ältere Stände). */
export function withDefaults(settings) {
  const s = settings && typeof settings === 'object' ? settings : {};
  return {
    ...s,
    paused: !!s.paused,
    intervalHours: s.intervalHours ?? DEFAULT_SETTINGS.intervalHours,
    window: s.window && s.window.from && s.window.to ? { from: s.window.from, to: s.window.to } : null,
    uploadLimitKBps: s.uploadLimitKBps ?? 0,
    downloadLimitKBps: s.downloadLimitKBps ?? 0,
    onlyOnAC: !!s.onlyOnAC,
    scope: s.scope === 'folders' ? 'folders' : 'computer',
    includePaths: Array.isArray(s.includePaths) ? [...s.includePaths] : [],
    excludePaths: Array.isArray(s.excludePaths) ? [...s.excludePaths] : [],
    excludePatterns: Array.isArray(s.excludePatterns) ? [...s.excludePatterns] : [],
    excludeLargerThanMB: s.excludeLargerThanMB ?? 0,
    databaseDumps: s.databaseDumps ?? (isObject(s.databases) ? s.databases.enabled !== false : true),
    retention: { ...DEFAULT_RETENTION, ...(s.retention || {}) },
    syncFolders: Array.isArray(s.syncFolders) ? s.syncFolders.map((f) => ({ ...f })) : [],
  };
}

/** API-Einstellungen → Formularwerte (alles Texte bzw. Booleans, wie die Eingabefelder sie halten). */
export function toForm(settings) {
  const s = withDefaults(settings);
  return {
    paused: s.paused,
    intervalHours: String(s.intervalHours),
    windowEnabled: !!s.window,
    windowFrom: s.window?.from || '01:00',
    windowTo: s.window?.to || '06:00',
    uploadLimitMB: numberToText(kbpsToMBps(s.uploadLimitKBps)),
    downloadLimitMB: numberToText(kbpsToMBps(s.downloadLimitKBps)),
    onlyOnAC: s.onlyOnAC,
    scope: s.scope,
    includePaths: linesToText(s.includePaths),
    excludePaths: linesToText(s.excludePaths),
    excludePatterns: linesToText(s.excludePatterns),
    excludeLargerThanMB: String(s.excludeLargerThanMB),
    databaseDumps: s.databaseDumps,
    retention: Object.fromEntries(Object.keys(DEFAULT_RETENTION).map((k) => [k, String(s.retention[k])])),
    syncFolders: s.syncFolders.map((f) => ({ id: f.id, localPath: f.localPath ?? '', remoteFolderId: f.remoteFolderId ?? '', paused: !!f.paused })),
  };
}

function intIn(text, [min, max], label, errors, key, { allowEmpty = false } = {}) {
  if (allowEmpty && String(text ?? '').trim() === '') return 0;
  const n = parseNumber(text);
  if (!Number.isFinite(n) || !Number.isInteger(n)) {
    errors[key] = t('backup.set.err_integer', { label });
    return null;
  }
  if (n < min || n > max) {
    errors[key] = t('backup.set.err_range', { label, min: number(min), max: number(max) });
    return null;
  }
  return n;
}

function pathListErrors(list, max, label, errors, key) {
  for (const p of list) {
    // eslint-disable-next-line no-control-regex
    if (/[\u0000]/.test(p)) return void (errors[key] = t('backup.set.err_char', { label, path: p.slice(0, 40) }));
    if (p.length > max) return void (errors[key] = t('backup.set.err_too_long', { label, max: number(max) }));
  }
}

/** Pfade müssen absolut sein (`/…`, `C:\…`, `\\\\server\\freigabe`), sonst lehnt der Server mit 422 ab. */
function absolutePathErrors(list, label, errors, key) {
  if (errors[key]) return;
  const bad = list.find((p) => !isAbsolutePath(p));
  if (bad !== undefined) errors[key] = t('backup.set.err_not_absolute', { label, path: bad.slice(0, 40) });
}

/**
 * Formularwerte prüfen und in das API-Objekt umrechnen.
 * @param {object} form Ergebnis von toForm (ggf. vom Nutzer geändert)
 * @param {object} base bisherige Einstellungen des Geräts (unbekannte Felder bleiben erhalten)
 * @returns {{settings: object|null, errors: Record<string,string>}} Schlüssel wie in der API („retention.dailyDays“, „syncFolders.0.localPath“)
 */
export function fromForm(form, base = {}) {
  const errors = {};
  const s = withDefaults(base);

  const intervalHours = intIn(form.intervalHours, LIMITS.intervalHours, t('backup.set.l_interval'), errors, 'intervalHours');

  let window = null;
  if (form.windowEnabled) {
    if (!isTime(form.windowFrom) || !isTime(form.windowTo)) errors.window = t('backup.set.err_window_format');
    else if (form.windowFrom === form.windowTo) errors.window = t('backup.set.err_window_equal');
    else window = { from: form.windowFrom, to: form.windowTo };
  }

  const speed = (text, key, label) => {
    const mb = parseNumber(text);
    if (!Number.isFinite(mb) || mb < LIMITS.speedMBps[0] || mb > LIMITS.speedMBps[1]) {
      errors[key] = t('backup.set.err_speed', { label, max: number(LIMITS.speedMBps[1]) });
      return null;
    }
    return mbpsToKBps(mb);
  };
  const uploadLimitKBps = speed(form.uploadLimitMB, 'uploadLimitKBps', t('backup.set.l_upload'));
  const downloadLimitKBps = speed(form.downloadLimitMB, 'downloadLimitKBps', t('backup.set.l_download'));

  const scope = form.scope === 'folders' ? 'folders' : 'computer';
  const includePaths = parseLines(form.includePaths);
  pathListErrors(includePaths, LIMITS.pathLength, t('backup.set.l_paths'), errors, 'includePaths');
  absolutePathErrors(includePaths, t('backup.set.l_paths'), errors, 'includePaths');
  if (includePaths.length > MAX_INCLUDE_PATHS && !errors.includePaths) errors.includePaths = t('backup.set.err_max_entries', { label: t('backup.set.l_paths'), max: number(MAX_INCLUDE_PATHS) });
  if (scope === 'folders' && includePaths.length === 0 && !errors.includePaths) errors.includePaths = t('backup.set.err_need_folder');
  const excludePaths = parseLines(form.excludePaths);
  pathListErrors(excludePaths, LIMITS.pathLength, t('backup.set.l_excluded'), errors, 'excludePaths');
  absolutePathErrors(excludePaths, t('backup.set.l_excluded'), errors, 'excludePaths');
  if (excludePaths.length > MAX_EXCLUDE_PATHS && !errors.excludePaths) errors.excludePaths = t('backup.set.err_max_entries', { label: t('backup.set.l_excluded'), max: number(MAX_EXCLUDE_PATHS) });
  const excludePatterns = parseLines(form.excludePatterns);
  pathListErrors(excludePatterns, LIMITS.patternLength, t('backup.set.l_patterns'), errors, 'excludePatterns');

  const excludeLargerThanMB = intIn(form.excludeLargerThanMB, LIMITS.excludeLargerThanMB, t('backup.set.l_size_limit'), errors, 'excludeLargerThanMB', { allowEmpty: true });

  const labels = { keepWithinDays: t('backup.set.l_keep_all'), dailyDays: t('backup.set.l_daily'), weeklyDays: t('backup.set.l_weekly'), monthlyDays: t('backup.set.l_monthly') };
  const retention = {};
  for (const k of Object.keys(DEFAULT_RETENTION)) {
    const range = k === 'keepWithinDays' ? [1, LIMITS.retentionDays[1]] : k === 'monthlyDays' ? LIMITS.monthlyDays : LIMITS.retentionDays;
    retention[k] = intIn(form.retention?.[k], range, labels[k], errors, `retention.${k}`);
  }

  // Sync-Paare legt nur das Gerät an; hier lassen sie sich nur pausieren oder entfernen. Bestehende Paare gehen
  // deshalb unverändert zurück (der Server vergleicht Pfade genau – auch Leerzeichen am Rand und Groß-/Kleinschreibung),
  // nur `paused` kommt aus dem Formular; Paare, die es im Gerät nicht gibt, entfallen.
  const baseFolders = Array.isArray(s.syncFolders) ? s.syncFolders : [];
  const syncFolders = [];
  for (const f of form.syncFolders || []) {
    const orig = baseFolders.find((b) => b && f && b.id === f.id);
    if (orig && !syncFolders.some((x) => x.id === orig.id)) syncFolders.push({ ...orig, paused: !!f.paused });
  }

  if (Object.keys(errors).length) return { settings: null, errors };
  return {
    settings: {
      ...s,
      paused: !!form.paused,
      intervalHours,
      window,
      uploadLimitKBps,
      downloadLimitKBps,
      onlyOnAC: !!form.onlyOnAC,
      scope,
      includePaths: normalizeList(includePaths),
      excludePaths: normalizeList(excludePaths),
      excludePatterns,
      excludeLargerThanMB,
      // Gibt es `databases`, gilt dessen `enabled` (Bereich „Datenbanken“); das ältere Feld zieht nur nach
      databaseDumps: isObject(s.databases) ? s.databases.enabled !== false : !!form.databaseDumps,
      retention,
      syncFolders,
    },
    errors,
  };
}

/** Sind zwei Einstellungsobjekte inhaltlich gleich? (Reihenfolge der Schlüssel egal) */
export function settingsEqual(a, b) {
  const norm = (v) => {
    if (Array.isArray(v)) return v.map(norm);
    if (v && typeof v === 'object') return Object.fromEntries(Object.keys(v).sort().map((k) => [k, norm(v[k])]));
    return v;
  };
  return JSON.stringify(norm(a)) === JSON.stringify(norm(b));
}

/**
 * Fehlerschlüssel des Servers (422 `fields`) einem Formularfeld zuordnen. Der Server kann
 * „settings.retention.dailyDays“, „syncFolders[0].localPath“ oder nur „retention“ melden;
 * gesucht wird der längste bekannte Präfix.
 * @param {string} serverKey
 * @param {Iterable<string>} known Schlüssel der Formularfelder („intervalHours“, „retention.dailyDays“ …)
 * @returns {string|null}
 */
export function resolveFieldKey(serverKey, known) {
  const set = new Set(known);
  let key = String(serverKey || '').replace(/\[(\d+)\]/g, '.$1').replace(/^settings\./, '');
  while (key) {
    if (set.has(key)) return key;
    const i = key.lastIndexOf('.');
    if (i < 0) return null;
    key = key.slice(0, i);
  }
  return null;
}

/** Ein kurzer Satz zum Sicherungsumfang für die Geräteübersicht. */
export function describeSchedule(settings) {
  const s = withDefaults(settings);
  const h = s.intervalHours;
  const every = h === 1 ? t('backup.set.hourly') : h === 168 ? t('backup.set.weekly') : h % 24 === 0 ? (h === 24 ? t('backup.set.daily') : t('backup.set.every_days', { n: h / 24 })) : t('backup.set.every_hours_short', { n: h });
  return s.paused ? t('backup.set.paused') : every;
}

// --- Versionen & Historie (docs/API.md „Versionen & Historie“) ------------------------------

const DAY_MS = 86_400_000;

/** Voreinstellungen der Aufbewahrung; alles andere gilt als „Benutzerdefiniert“. */
export const RETENTION_PRESETS = Object.freeze([
  { key: '30d', get label() { return t('backup.set.preset_30d'); }, retention: Object.freeze({ keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }) },
  { key: '90d', get label() { return t('backup.set.preset_90d'); }, retention: Object.freeze({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 0, monthlyDays: 0 }) },
  { key: '1y', get label() { return t('backup.set.preset_1y'); }, retention: Object.freeze({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 0 }) },
  { key: '5y', get label() { return t('backup.set.preset_5y'); }, retention: Object.freeze({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 }) },
]);

/** Sicherungstakt zur Auswahl (Stunden); andere Werte über „Anderer Wert …“. */
export const INTERVAL_PRESETS = Object.freeze([
  { hours: 1, get label() { return t('backup.set.int_1'); } },
  { hours: 2, get label() { return t('backup.set.int_n', { n: 2 }); } },
  { hours: 4, get label() { return t('backup.set.int_n', { n: 4 }); } },
  { hours: 6, get label() { return t('backup.set.int_n', { n: 6 }); } },
  { hours: 12, get label() { return t('backup.set.int_n', { n: 12 }); } },
  { hours: 24, get label() { return t('backup.set.int_24'); } },
  { hours: 168, get label() { return t('backup.set.int_168'); } },
]);

const RET_KEYS = Object.keys(DEFAULT_RETENTION);

/** Ganzzahl ≥ 0 aus Formularwert oder Zahl; sonst null. */
function wholeDays(v) {
  const n = typeof v === 'number' ? v : parseNumber(v);
  return Number.isInteger(n) && n >= 0 ? n : null;
}

/** Schlüssel der Voreinstellung („30d“ …) oder „custom“. Werte dürfen Texte aus dem Formular sein. */
export function retentionPreset(retention) {
  const r = retention || {};
  const p = RETENTION_PRESETS.find((x) => RET_KEYS.every((k) => wholeDays(r[k]) === x.retention[k]));
  return p ? p.key : 'custom';
}

/** Wie weit die Historie zurückreicht (größte Dauer in Tagen); null bei ungültigen Werten. */
export function retentionHorizonDays(retention) {
  const r = retention || {};
  const vals = RET_KEYS.map((k) => wholeDays(r[k]));
  if (vals.some((v) => v === null) || vals[0] < 1) return null;
  return Math.max(...vals);
}

/** „1 Tag“, „30 Tage“, „6 Monate“, „1 Jahr“, „5 Jahre“. */
export function formatDays(d) {
  if (d % 365 === 0) return t('backup.set.years', { n: d / 365 });
  if (d >= 60 && d % 30 === 0 && d !== 90) return t('backup.set.months', { n: d / 30 });
  return t('backup.set.days', { n: d });
}

/**
 * Aufbewahrung in Worten: „Jede Sicherung bleibt 14 Tage erhalten. Danach bleibt ein Stand pro Tag bis 90 Tage,
 * einer pro Woche bis 1 Jahr und einer pro Monat bis 5 Jahre.“ Stufen, die nicht über die vorige hinausreichen,
 * wirken nicht und entfallen. null bei ungültigen Werten.
 */
export function describeRetention(retention) {
  if (retentionHorizonDays(retention) === null) return null;
  const r = Object.fromEntries(RET_KEYS.map((k) => [k, wholeDays(retention[k])]));
  let reach = r.keepWithinDays;
  const tiers = [];
  for (const [k, what] of [['dailyDays', 'day'], ['weeklyDays', 'week'], ['monthlyDays', 'month']]) {
    if (r[k] > reach) {
      tiers.push(t(tiers.length ? 'backup.set.tier_next' : 'backup.set.tier_first', { unit: t(`backup.set.unit_${what}`), to: formatDays(r[k]) }));
      reach = r[k];
    }
  }
  const first = t('backup.set.keep_first', { days: formatDays(r.keepWithinDays) });
  if (!tiers.length) return first;
  const list = tiers.length === 1 ? tiers[0] : t('backup.set.list_and', { head: tiers.slice(0, -1).join(', '), last: tiers[tiers.length - 1] });
  return `${first} ${t('backup.set.then_keeps', { list })}`;
}

/**
 * Ältester wiederherstellbarer Stand: der spätere Zeitpunkt aus dem ältesten vorhandenen Datei-Snapshot und
 * „neuester Snapshot − größte Dauer“ (so rechnet restic forget). `pending`: Es gibt noch ältere Stände, die bei der
 * nächsten nächtlichen Bereinigung entfallen. `at` null = noch keine Sicherung bzw. ungültige Werte.
 * @returns {{at: number|null, pending: boolean, horizonDays: number|null}}
 */
export function oldestRestorable({ retention, oldestSnapshotAt, lastSnapshotAt, now = Date.now() }) {
  const horizonDays = retentionHorizonDays(retention);
  const oldest = oldestSnapshotAt ? Date.parse(oldestSnapshotAt) : Number.NaN;
  if (horizonDays === null || !Number.isFinite(oldest)) return { at: null, pending: false, horizonDays };
  const last = lastSnapshotAt ? Date.parse(lastSnapshotAt) : Number.NaN;
  const limit = (Number.isFinite(last) ? last : now) - horizonDays * DAY_MS;
  return oldest >= limit ? { at: oldest, pending: false, horizonDays } : { at: limit, pending: true, horizonDays };
}

/** Schlüssel des Takts für die Auswahl („1“, „24“ …) oder „custom“. */
export function intervalPreset(hours) {
  const n = wholeDays(hours);
  return INTERVAL_PRESETS.some((p) => p.hours === n) ? String(n) : 'custom';
}

/** Feinheit der Versionen in Worten: „ein Stand pro Stunde“, „ein Stand alle 6 Stunden“, „ein Stand pro Tag“ … */
export function describeGranularity(hours) {
  const n = wholeDays(hours);
  if (n === null || n < 1) return null;
  if (n === 1) return t('backup.set.gran_hour');
  if (n === 24) return t('backup.set.gran_day');
  if (n === 168) return t('backup.set.gran_week');
  if (n % 24 === 0) return t('backup.set.gran_days', { n: n / 24 });
  return t('backup.set.gran_hours', { n });
}
