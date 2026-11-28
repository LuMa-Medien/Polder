// Logik des Wiederherstellen-Assistenten – reine Funktionen ohne DOM, getestet mit node --test.
//
// Pfade in Snapshots sind restic-Pfade mit „/“. Windows-Sicherungen haben die Form „/C/Users/Max“
// (Laufwerksbuchstabe als erstes Element, docs/AGENT-LOCAL-API.md).

import { locale, t } from './i18n/index.js';

/** Pfad ohne doppelte/abschließende Schrägstriche, immer mit „/“ am Anfang. */
export function normalizePath(p) {
  const parts = String(p || '').split('/').filter(Boolean);
  return '/' + parts.join('/');
}

/** Elternpfad („/C/Users/Max“ → „/C/Users“, „/C“ → „/“). */
export function parentPath(p) {
  const parts = normalizePath(p).split('/').filter(Boolean);
  parts.pop();
  return '/' + parts.join('/');
}

/** Ist child gleich parent oder liegt darunter? */
export function isInside(child, parent) {
  const c = normalizePath(child);
  const p = normalizePath(parent);
  if (p === '/') return true;
  return c === p || c.startsWith(p + '/');
}

/** Brotkrumen für die Ordneransicht: [{ name, path }], beginnend mit der Wurzel. */
export function crumbs(path, platform, rootLabel = t('rm.backup')) {
  const parts = normalizePath(path).split('/').filter(Boolean);
  const out = [{ name: rootLabel, path: '/' }];
  let acc = '';
  parts.forEach((name, i) => {
    acc += '/' + name;
    out.push({ name: platform === 'windows' && i === 0 ? `${name}:` : name, path: acc });
  });
  return out;
}

/** Anzeigename eines Pfads: Windows „/C/Users/Max“ → „C:\Users\Max“, sonst unverändert. */
export function displayPath(path, platform) {
  const p = normalizePath(path);
  if (platform !== 'windows') return p;
  const parts = p.split('/').filter(Boolean);
  if (parts.length === 0) return 'Alle Laufwerke';
  const drive = /^[A-Za-z]$/.test(parts[0]) ? `${parts[0].toUpperCase()}:` : parts[0];
  return parts.length === 1 ? `${drive}\\` : `${drive}\\${parts.slice(1).join('\\')}`;
}

/** Anzeigename eines Eintrags auf oberster Ebene (Windows: Laufwerk). */
export function entryLabel(entry, platform, depthIsRoot) {
  if (platform === 'windows' && depthIsRoot && /^[A-Za-z]$/.test(entry.name)) return t('rm.drive', { letter: entry.name.toUpperCase() });
  return entry.name;
}

// --- Zeitpunkte -------------------------------------------------------------------------------

const pad = (n) => String(n).padStart(2, '0');

/** Tagesschlüssel „YYYY-MM-DD“ in Ortszeit (timeZone nur für Tests). */
export function dayKey(value, timeZone) {
  const t = typeof value === 'number' ? value : Date.parse(value);
  if (!Number.isFinite(t)) return '';
  const parts = new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone }).formatToParts(t);
  const get = (type) => parts.find((x) => x.type === type)?.value;
  return `${get('year')}-${get('month')}-${get('day')}`;
}

/** Snapshots, neueste zuerst. */
export function sortSnapshots(snapshots) {
  return [...(snapshots || [])].sort((a, b) => Date.parse(b.time) - Date.parse(a.time));
}

/** Snapshots je Tag: Map „YYYY-MM-DD“ → Snapshots (neueste zuerst). */
export function groupByDay(snapshots, timeZone) {
  const map = new Map();
  for (const s of sortSnapshots(snapshots)) {
    const k = dayKey(s.time, timeZone);
    if (!k) continue;
    if (!map.has(k)) map.set(k, []);
    map.get(k).push(s);
  }
  return map;
}

/**
 * Monatsraster (Woche beginnt am Montag). Zellen: { key, day, inMonth, has } – has: es gibt Snapshots.
 * @param {number} year
 * @param {number} month0 0 = Januar
 * @param {Set<string>} days Tagesschlüssel mit Snapshots
 */
export function buildMonth(year, month0, days = new Set()) {
  const first = new Date(Date.UTC(year, month0, 1));
  const lead = (first.getUTCDay() + 6) % 7; // Montag = 0
  const start = Date.UTC(year, month0, 1 - lead);
  const total = Math.ceil((lead + new Date(Date.UTC(year, month0 + 1, 0)).getUTCDate()) / 7) * 7;
  const cells = [];
  for (let i = 0; i < total; i++) {
    const d = new Date(start + i * 86_400_000);
    const key = `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;
    cells.push({ key, day: d.getUTCDate(), inMonth: d.getUTCMonth() === month0, has: days.has(key) });
  }
  const weeks = [];
  for (let i = 0; i < cells.length; i += 7) weeks.push(cells.slice(i, i + 7));
  return weeks;
}


/** „Oktober 2026“. */
export function monthTitle(year, month0) {
  const name = new Intl.DateTimeFormat(locale(), { month: 'long', timeZone: 'UTC' }).format(Date.UTC(2024, ((month0 % 12) + 12) % 12, 1));
  return `${name} ${year}`;
}

/** Monat verschieben: { year, month0 } ± delta Monate. */
export function shiftMonth({ year, month0 }, delta) {
  const idx = year * 12 + month0 + delta;
  return { year: Math.floor(idx / 12), month0: ((idx % 12) + 12) % 12 };
}

/** Monat eines Tagesschlüssels. */
export function monthOf(key) {
  const [y, m] = key.split('-').map(Number);
  return { year: y, month0: m - 1 };
}

// --- Auswahl ------------------------------------------------------------------------------------

/**
 * Auswahl von Dateien/Ordnern im Snapshot. Wird ein Ordner gewählt, entfallen gewählte Elemente
 * darunter; Elemente unter einem gewählten Ordner gelten als „mit ausgewählt“.
 */
export class Selection {
  constructor() {
    this.items = new Map(); // path → { path, name, type }
  }

  get size() {
    return this.items.size;
  }

  /** Liegt der Pfad selbst oder ein Elternordner in der Auswahl? */
  covers(path) {
    const p = normalizePath(path);
    for (const k of this.items.keys()) if (isInside(p, k)) return true;
    return false;
  }

  /** Ist genau dieser Pfad gewählt? */
  has(path) {
    return this.items.has(normalizePath(path));
  }

  /** Ein Elternordner (nicht der Pfad selbst) ist gewählt. */
  coveredByParent(path) {
    const p = normalizePath(path);
    for (const k of this.items.keys()) if (k !== p && isInside(p, k)) return true;
    return false;
  }

  add(entry) {
    const path = normalizePath(entry.path);
    if (this.coveredByParent(path)) return false;
    for (const k of [...this.items.keys()]) if (k !== path && isInside(k, path)) this.items.delete(k);
    this.items.set(path, { path, name: entry.name, type: entry.type });
    return true;
  }

  remove(path) {
    return this.items.delete(normalizePath(path));
  }

  toggle(entry) {
    const path = normalizePath(entry.path);
    if (this.items.has(path)) {
      this.items.delete(path);
      return false;
    }
    return this.add(entry);
  }

  clear() {
    this.items.clear();
  }

  /** Gewählte Pfade, sortiert. */
  paths() {
    return [...this.items.keys()].sort();
  }

  list() {
    return this.paths().map((p) => this.items.get(p));
  }
}

// --- Anfrage ------------------------------------------------------------------------------------

const overwriteOption = (value, key) => ({ value, get label() { return t(`rm.ow.${key}`); }, get hint() { return t(`rm.ow.${key}Hint`); } });

export const OVERWRITE_OPTIONS = [
  overwriteOption('if-changed', 'changed'),
  overwriteOption('if-newer', 'newer'),
  overwriteOption('always', 'always'),
  overwriteOption('never', 'never'),
];

/**
 * Baut den Body für POST /v1/restores und prüft die Eingaben.
 * @returns {{ ok: true, body: object } | { ok: false, error: string }}
 */
export function buildRestoreRequest({ deviceId, currentDeviceId, snapshotId, paths, toOriginal, target, overwrite }) {
  if (!deviceId) return { ok: false, error: t('rm.err.device') };
  if (!snapshotId) return { ok: false, error: t('rm.err.snapshot') };
  let list = (paths || []).map(normalizePath);
  if (list.includes('/')) list = []; // Wurzel = alles
  if (toOriginal && list.length === 0) {
    return { ok: false, error: t('rm.err.original') };
  }
  if (!toOriginal && !String(target || '').trim()) return { ok: false, error: t('rm.err.target') };
  if (!OVERWRITE_OPTIONS.some((o) => o.value === overwrite)) return { ok: false, error: t('rm.err.overwrite') };
  const body = {
    deviceId: deviceId === currentDeviceId ? '' : deviceId,
    snapshotId,
    paths: list,
    toOriginal: !!toOriginal,
    overwrite,
  };
  if (!toOriginal) body.target = String(target).trim();
  return { ok: true, body };
}

/** Kurzfassung der gewählten Pfade für Bestätigungsdialog und Liste. */
export function describePaths(paths, platform, max = 3) {
  const list = paths || [];
  if (list.length === 0) return t('rm.wholeBackupLower');
  const shown = list.slice(0, max).map((p) => displayPath(p, platform));
  const more = list.length - shown.length;
  return more > 0 ? t('rm.andMore', { list: shown.join(', '), n: more }) : shown.join(', ');
}

/** Geräte für die Auswahl: eigenes zuerst, dann nach Name; Geräte ohne Repository sind nicht wählbar. */
export function sortDevices(devices, currentDeviceId) {
  return [...(devices || [])]
    .map((d) => ({ ...d, current: d.id === currentDeviceId, restorable: !!d.backup?.repoId }))
    .sort((a, b) => Number(b.current) - Number(a.current) || Number(!!a.revokedAt) - Number(!!b.revokedAt) || String(a.name).localeCompare(String(b.name), locale()));
}
