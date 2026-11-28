// Datenbank-Sicherungen (docs/API.md „Datenbanken“, Endpunkt GET /devices/{id}/database-dumps) – reine Logik.
//
// Der Agent streamt je Datenbank einen Dump nach restic: Pfad /luma-db/<Instanz>/<Datenbank>.sql, Tags
// „luma-db“ und „db:<Instanz>/<Datenbank>“. Je Instanz gibt es zusätzlich /luma-db/<Instanz>/_globals.sql
// (Rollen und Benutzer). Diese Datei hilft, Dumps zu gruppieren, Datei-Snapshots von Datenbank-Snapshots
// zu unterscheiden und die Pfade für den Download zu bilden.

import { locale, t as translate } from './i18n.js';

export const DB_ROOT = '/luma-db';
export const GLOBALS_NAME = '_globals';
export const DB_TAG = 'luma-db';

/** Pfad der Dump-Datei im Snapshot (Instanz und Datenbank unverändert; das Kodieren übernimmt der Download). */
export function dumpPath(instance, database) {
  return `${DB_ROOT}/${instance}/${database}.sql`;
}

const pad = (n) => String(n).padStart(2, '0');

/** Dateiname für den Download, falls der Server keinen liefert: „wordpress_2026-10-17_0130.sql“ (lokale Zeit). */
export function dumpFileName(dump) {
  const t = new Date(dump.time);
  const stamp = Number.isNaN(t.getTime()) ? '' : `_${t.getFullYear()}-${pad(t.getMonth() + 1)}-${pad(t.getDate())}_${pad(t.getHours())}${pad(t.getMinutes())}`;
  return `${String(dump.database).replace(/[\\/:*?"<>|\u0000-\u001f]/g, '_')}${stamp}.sql`;
}

export const isGlobals = (database) => database === GLOBALS_NAME;

/** Engine aus der Instanz-ID („mysql-default“, „postgresql-main“, „mariadb-3307“), sonst null. */
export function engineOfInstance(instanceId) {
  const m = /^(mysql|mariadb|postgresql)(?:-|$)/.exec(String(instanceId ?? ''));
  return m ? m[1] : null;
}

/**
 * Dumps nach Instanz und Datenbank gruppieren; je Gruppe neueste zuerst.
 * Reihenfolge: Instanzen alphabetisch, darin „Rollen & Benutzer“ zuerst, dann die Datenbanken alphabetisch.
 * @param {Array<{instance: string, database: string, snapshotId: string, time: string, bytes?: number|null}>} dumps
 * @returns {Array<{instance: string, groups: Array<{key: string, instance: string, database: string, items: object[], latest: object}>}>}
 */
export function groupDumps(dumps) {
  const t = (d) => Date.parse(d.time) || 0;
  const map = new Map();
  for (const d of Array.isArray(dumps) ? dumps : []) {
    if (!d || typeof d.instance !== 'string' || typeof d.database !== 'string' || typeof d.snapshotId !== 'string') continue;
    const key = `${d.instance}/${d.database}`;
    let g = map.get(key);
    if (!g) map.set(key, (g = { key, instance: d.instance, database: d.database, items: [] }));
    g.items.push(d);
  }
  const cmp = (a, b) => String(a).localeCompare(String(b), locale(), { numeric: true, sensitivity: 'base' });
  const byInstance = new Map();
  for (const g of map.values()) {
    g.items.sort((a, b) => t(b) - t(a));
    g.latest = g.items[0];
    if (!byInstance.has(g.instance)) byInstance.set(g.instance, []);
    byInstance.get(g.instance).push(g);
  }
  return [...byInstance.keys()].sort(cmp).map((instance) => ({
    instance,
    groups: byInstance.get(instance).sort((a, b) => (isGlobals(a.database) ? -1 : 0) - (isGlobals(b.database) ? -1 : 0) || cmp(a.database, b.database)),
  }));
}

/** Anzeigename einer Gruppe. */
export function dumpTitle(database) {
  return isGlobals(database) ? translate('backup.dumps.globals') : database;
}

// --- Datei- und Datenbank-Snapshots unterscheiden ---------------------------------------------------

const underDbRoot = (p) => typeof p === 'string' && (p === DB_ROOT || p.startsWith(`${DB_ROOT}/`));

/**
 * 'db' für Datenbank-Snapshots, sonst 'files'. Maßgeblich ist das Feld `kind` (falls der Server es liefert; 'db'/'database' bzw.
 * 'files'/'file'), sonst der Tag „luma-db“ oder – wenn alle Pfade unter /luma-db/ liegen – der Pfad.
 */
export function snapshotKind(snapshot) {
  const s = snapshot && typeof snapshot === 'object' ? snapshot : {};
  if (typeof s.kind === 'string') {
    const k = s.kind.toLowerCase();
    if (k === 'db' || k === 'database') return 'db';
    if (k === 'files' || k === 'file') return 'files';
  }
  if (Array.isArray(s.tags) && s.tags.includes(DB_TAG)) return 'db';
  const paths = Array.isArray(s.paths) ? s.paths : [];
  if (paths.length && paths.every(underDbRoot)) return 'db';
  return 'files';
}

/**
 * Instanz und Datenbank eines Datenbank-Snapshots: aus dem Tag „db:<Instanz>/<Datenbank>“, sonst aus dem Pfad
 * /luma-db/<Instanz>/<Datenbank>.sql; null, wenn nichts erkennbar ist.
 * @returns {{instance: string, database: string, path: string|null}|null}
 */
export function dbSnapshotInfo(snapshot) {
  const s = snapshot && typeof snapshot === 'object' ? snapshot : {};
  const path = (Array.isArray(s.paths) ? s.paths : []).find(underDbRoot) ?? null;
  const tag = (Array.isArray(s.tags) ? s.tags : []).find((t) => typeof t === 'string' && t.startsWith('db:'));
  if (tag) {
    const rest = tag.slice(3);
    const i = rest.indexOf('/');
    if (i > 0 && i < rest.length - 1) return { instance: rest.slice(0, i), database: rest.slice(i + 1), path };
  }
  if (path) {
    const m = /^\/luma-db\/([^/]+)\/(.+)\.sql$/.exec(path);
    if (m) return { instance: m[1], database: m[2], path };
  }
  return null;
}

/** Ordner, den der Snapshot-Browser für einen Datenbank-Snapshot öffnet (die Datei liegt darin). */
export function dbSnapshotFolder(snapshot) {
  const p = dbSnapshotInfo(snapshot)?.path ?? (Array.isArray(snapshot?.paths) ? snapshot.paths.find(underDbRoot) : null);
  if (!p) return DB_ROOT;
  const i = p.lastIndexOf('/');
  return i <= 0 ? '/' : p.slice(0, i);
}

/** Anzahl je Art, z. B. { files: 12, db: 30 }. */
export function countKinds(snapshots) {
  const out = { files: 0, db: 0 };
  for (const s of Array.isArray(snapshots) ? snapshots : []) out[snapshotKind(s)]++;
  return out;
}

/** Snapshots nach Art filtern: 'all' | 'files' | 'db'. */
export function filterByKind(snapshots, kind) {
  const list = Array.isArray(snapshots) ? snapshots : [];
  return kind === 'files' || kind === 'db' ? list.filter((s) => snapshotKind(s) === kind) : list;
}
