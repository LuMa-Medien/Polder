// Routen der Web-Oberfläche – reine Logik ohne DOM (getestet in tests/routes.test.mjs).
//
// Intern ist eine Route immer ein Pfad mit optionalem Query, z. B. „/files/<ordnerId>“ oder
// „/devices/pair?code=ABCD-2345“. Die neuen Bereiche (Dateien, Geräte & Backups, Kopplung,
// Einladung, Einstellungen, Admin) stehen in der Adresszeile als Hash-Route: „/#/files/<id>“.
// Das ist der Vertrag mit Server, App und Agent: Einladungs- und Kopplungslinks haben die Form
// https://polder.example.org/#/invitation/<token> bzw. …/#/devices/pair?code=… (docs/API.md);
// die älteren deutschen Adressen („/#/dateien/…“, „/#/geraete“, „/#/geraet-koppeln“, „/#/einladung/…“,
// „/#/einstellungen/…“, „/#/admin/konten“ …) gelten als Aliase: normalizeRoute() übersetzt sie.
// Dashboard-Displays ohne Anmeldung: …/#/display/ldd_…; Workspace-Links ohne Anmeldung: …/#/w/lws_….
// Die Foto-Bereiche („/photos“, „/albums“, „/trash“ …) bleiben echte Pfade (die alten „/fotos“, „/alben“ … sind ebenfalls Aliase).

import { normalizePairCode } from './paircode.js';

/** Erste Segmente, die als Hash-Route in der Adresszeile stehen. */
export const HASH_ROOTS = new Set(['files', 'devices', 'backups', 'invitation', 'settings', 'admin', 'dashboard', 'display', 'w']);

const ADMIN_ROUTES = new Map([['storage', 'admin-storage'], ['settings', 'admin-settings'], ['users', 'admin-users'], ['modules', 'admin-modules'],
  ['organizations', 'admin-orgs'], ['roles', 'admin-roles'], ['audit', 'admin-audit']]);

// Ältere deutsche Adressen → englische (Lesezeichen, Links aus Mails, Desktop-Agent, Android)
const ROOT_ALIASES = { dateien: ['files'], geraete: ['devices'], 'geraet-koppeln': ['devices', 'pair'], einladung: ['invitation'], einstellungen: ['settings'],
  fotos: ['photos'], alben: ['albums'], personen: ['people'], favoriten: ['favorites'], archiv: ['archive'], papierkorb: ['trash'], sicherung: ['photo-backup'] };
const SUB_ALIASES = {
  albums: { herkunft: 'origin' },
  files: { papierkorb: 'trash', freigaben: 'shared', suche: 'search' },
  settings: { 'backup-passwort': 'backup-password', konto: 'account' },
  admin: { speicher: 'storage', einstellungen: 'settings', konten: 'users', module: 'modules', organisationen: 'organizations', rollen: 'roles', protokoll: 'audit' },
};

function canonicalSegments(seg) {
  let out = seg;
  if (Object.hasOwn(ROOT_ALIASES, out[0])) out = [...ROOT_ALIASES[out[0]], ...out.slice(1)];
  const sub = SUB_ALIASES[out[0]];
  if (sub && out.length > 1 && Object.hasOwn(sub, out[1])) out = [out[0], sub[out[1]], ...out.slice(2)];
  return out;
}
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const SNAPSHOT_ID = /^[0-9a-zA-Z]{6,128}$/;
const TOKEN = /^[A-Za-z0-9_-]{16,256}$/;
const BOX_ID = /^[A-Za-z0-9._-]{1,128}$/;
const DISPLAY_TOKEN = /^ldd_[A-Za-z0-9_-]{43}$/;
const WORKSPACE_TOKEN = /^lws_[A-Za-z0-9_-]{43}$/;

export function isUuid(s) {
  return typeof s === 'string' && UUID.test(s);
}

function splitRoute(route) {
  const i = route.indexOf('?');
  return i < 0 ? [route, ''] : [route.slice(0, i), route.slice(i + 1)];
}

/** Doppelte und abschließende Schrägstriche entfernen, ältere deutsche Adressen übersetzen; immer mit „/“ beginnend. */
export function normalizeRoute(route) {
  const [path, query] = splitRoute(String(route || '/'));
  const clean = `/${canonicalSegments(path.split('/').filter(Boolean)).join('/')}`;
  return query ? `${clean}?${query}` : clean;
}

/**
 * Route aus der Adresse: ein Hash „#/…“ hat Vorrang, sonst gilt der Pfad (ohne Query).
 * @param {{pathname?: string, hash?: string}} loc
 */
export function locationToRoute(loc = {}) {
  const { pathname = '/', hash = '' } = loc;
  if (typeof hash === 'string' && hash.startsWith('#/')) return normalizeRoute(hash.slice(1));
  return normalizeRoute(pathname);
}

/** Adresse (Pfad + Hash) für eine Route – für history.pushState und href. */
export function routeToUrl(route) {
  const r = normalizeRoute(route);
  const first = splitRoute(r)[0].split('/')[1] || '';
  return HASH_ROOTS.has(first) ? `/#${r}` : r;
}

function decode(s) {
  try {
    return decodeURIComponent(s);
  } catch {
    return s;
  }
}

/**
 * Route der neuen Bereiche → Beschreibung; null, wenn die Route nicht dazugehört
 * (dann gilt die ältere Pfad-Zuordnung der Foto-Ansichten) oder ungültig ist.
 * @returns {null | {name: string, [k: string]: any}}
 */
export function parseRoute(route) {
  const [path, qs] = splitRoute(normalizeRoute(route));
  const q = new URLSearchParams(qs);
  const seg = path.split('/').filter(Boolean).map(decode);
  const [root, a, b, c] = seg;
  switch (root) {
    case 'files':
      if (seg.length === 1 || (seg.length === 2 && a === 'root')) return { name: 'files', folderId: null };
      if (seg.length === 2 && a === 'trash') return { name: 'files-trash' };
      if (seg.length === 2 && a === 'shared') return { name: 'files-shared' };
      if (seg.length === 2 && a === 'search') return { name: 'files-search', q: (q.get('q') || '').trim() };
      if (seg.length === 2 && a === 'workspaces') return { name: 'workspaces' };
      if (seg.length === 3 && a === 'workspaces' && isUuid(b)) return { name: 'workspace', id: b.toLowerCase() };
      if (seg.length === 2 && isUuid(a)) return { name: 'files', folderId: a.toLowerCase() };
      return null;
    case 'devices':
      if (seg.length === 1) return { name: 'devices' };
      if (a === 'pair') return seg.length === 2 ? { name: 'pair', code: normalizePairCode(q.get('code') || '') } : null;
      if (!isUuid(a)) return null;
      if (seg.length === 2) return { name: 'device', id: a.toLowerCase() };
      if (seg.length === 4 && b === 'snapshots' && SNAPSHOT_ID.test(c)) {
        return { name: 'snapshot', id: a.toLowerCase(), snapshotId: c, path: normalizeSnapshotPath(q.get('path') || '/') };
      }
      return null;
    case 'backups':
      return seg.length === 1 ? { name: 'backups' } : null;
    case 'invitation':
      return seg.length === 2 && TOKEN.test(a) ? { name: 'invitation', token: a } : null;
    case 'settings':
      if (seg.length === 2 && a === 'backup-password') return { name: 'backup-password' };
      if (seg.length === 2 && a === 'dashboard-displays') return { name: 'dashboard-displays' };
      if (seg.length === 2 && a === 'account') return { name: 'account' };
      return null;
    case 'display':
      // Dashboard ohne Anmeldung (Display-Link): das Token bleibt im Fragment und geht nie in eine URL an den Server
      return seg.length === 2 && DISPLAY_TOKEN.test(a) ? { name: 'display', token: a } : null;
    case 'w':
      // Workspace-Link ohne Anmeldung: wie beim Display bleibt das Token im Fragment und geht nur als Header an den Server
      return seg.length === 2 && WORKSPACE_TOKEN.test(a) ? { name: 'workspace-public', token: a } : null;
    case 'dashboard':
      if (seg.length === 1) return { name: 'dashboard' };
      if (seg.length === 3 && a === 'server' && isUuid(b)) return { name: 'dashboard-server', id: b.toLowerCase() };
      if (seg.length === 3 && a === 'box' && BOX_ID.test(b)) return { name: 'dashboard-box', id: b };
      return null;
    case 'admin':
      if (seg.length !== 2) return null;
      return ADMIN_ROUTES.has(a) ? { name: ADMIN_ROUTES.get(a) } : null;
    default:
      return null;
  }
}

// --- Routen bauen ----------------------------------------------------------------------

export const filesRoute = (folderId = null) => (folderId ? `/files/${folderId}` : '/files');
export const deviceRoute = (id) => `/devices/${id}`;
export const backupsRoute = () => '/backups';
export const accountRoute = () => '/settings/account';
export const snapshotRoute = (id, snapshotId, path = '/') => `/devices/${id}/snapshots/${snapshotId}?path=${encodeURIComponent(normalizeSnapshotPath(path))}`;
export const dashboardRoute = () => '/dashboard';
export const dashboardServerRoute = (id) => `/dashboard/server/${id}`;
export const dashboardBoxRoute = (id) => `/dashboard/box/${encodeURIComponent(id)}`;
export const dashboardDisplaysRoute = () => '/settings/dashboard-displays';
export const pairRoute = (code = '') => (code ? `/devices/pair?code=${encodeURIComponent(code)}` : '/devices/pair');
export const workspacesRoute = () => '/files/workspaces';
export const workspaceRoute = (id) => `/files/workspaces/${id}`;
export const searchRoute = (q) => `/files/search?q=${encodeURIComponent(q)}`;

// --- Pfade innerhalb eines Snapshots ---------------------------------------------------

/** „/a/./b/../c/“ → „/a/c“; „..“ verlässt die Wurzel nie; Backslashes sind normale Zeichen. */
export function normalizeSnapshotPath(p) {
  const out = [];
  for (const s of String(p ?? '/').split('/')) {
    if (s === '' || s === '.') continue;
    if (s === '..') out.pop();
    else out.push(s);
  }
  return `/${out.join('/')}`;
}

/** Brotkrumen eines Snapshot-Pfads: [{name:'/', path:'/'}, {name:'etc', path:'/etc'}, …] */
export function snapshotCrumbs(path) {
  const norm = normalizeSnapshotPath(path);
  const crumbs = [{ name: '/', path: '/' }];
  let acc = '';
  for (const s of norm.split('/').filter(Boolean)) {
    acc += `/${s}`;
    crumbs.push({ name: s, path: acc });
  }
  return crumbs;
}

export function parentSnapshotPath(path) {
  const norm = normalizeSnapshotPath(path);
  const i = norm.lastIndexOf('/');
  return i <= 0 ? '/' : norm.slice(0, i);
}
