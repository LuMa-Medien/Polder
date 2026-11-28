// Module der Instanz und Startseite – reine Logik ohne DOM (getestet in tests/modules.test.mjs).
//
// Der Server (GET /me, GET /auth/config) nennt die aktiven Module: backup, dashboard, photos, drive. „Geräte“ ist
// die gemeinsame Basis und aktiv, sobald backup oder dashboard aktiv ist. Fehlt die Angabe (älterer Server),
// gelten alle Module als aktiv. Abgeschaltete Bereiche verschwinden aus der Navigation; ruft jemand ihre Adresse
// direkt auf, erscheint eine Hinweisseite statt eines Fehlers.

import { parseRoute } from './routes.js';
import { t } from './i18n.js';

export const MODULE_IDS = ['backup', 'dashboard', 'photos', 'drive'];

export const MODULE_INFO = {
  backup: { get label() { return t('module.backup.label'); }, get description() { return t('module.backup.description'); } },
  dashboard: { get label() { return t('module.dashboard.label'); }, get description() { return t('module.dashboard.description'); } },
  photos: { get label() { return t('module.photos.label'); }, get description() { return t('module.photos.description'); } },
  drive: { get label() { return t('module.drive.label'); }, get description() { return t('module.drive.description'); } },
};

/** Bereiche, aus denen die Startseite gewählt wird: Reihenfolge wie in der Navigation. needs = mindestens eines der Module. */
export const AREAS = [
  { id: 'devices', get label() { return t('nav.devices'); }, route: '/devices', needs: ['backup', 'dashboard'] },
  { id: 'backups', get label() { return t('nav.backups'); }, route: '/backups', needs: ['backup'] },
  { id: 'dashboard', get label() { return t('nav.dashboard'); }, route: '/dashboard', needs: ['dashboard'] },
  { id: 'photos', get label() { return t('nav.photos'); }, route: '/photos', needs: ['photos'] },
  { id: 'drive', get label() { return t('nav.files'); }, route: '/files', needs: ['drive'] },
];

const FALLBACK_ROUTE = '/settings/account';

/** Aktive Module des Kontos als Menge; null = unbekannt (älterer Server) = alle. */
export function moduleSet(user, fallback = null) {
  const list = Array.isArray(user?.modules) ? user.modules : Array.isArray(fallback) ? fallback : null;
  return list ? new Set(list.filter((m) => MODULE_IDS.includes(m))) : null;
}

/** Mindestens eines der Module aktiv? mods = null: alle. Die Basis „devices“ gilt bei backup oder dashboard. */
export function anyModule(needs, mods) {
  if (!mods) return true;
  return needs.some((n) => (n === 'devices' ? mods.has('backup') || mods.has('dashboard') : mods.has(n)));
}

/** Passt der Nav-Eintrag/Bereich (Modulname, „devices“ oder „admin“) zur Auswahl? */
export function moduleActive(module, mods) {
  if (!module || module === 'admin') return true;
  return anyModule([module], mods);
}

export function areaActive(areaId, mods) {
  const a = AREAS.find((x) => x.id === areaId);
  return !!a && anyModule(a.needs, mods);
}

/** Aktive Bereiche in Reihenfolge der Navigation. */
export function activeAreas(mods) {
  return AREAS.filter((a) => anyModule(a.needs, mods));
}

/**
 * Startseite eines Kontos als Route: der vom Server gelieferte Bereich (user.startPage), sofern er (noch) aktiv ist,
 * sonst der erste aktive Bereich, sonst die Kontoseite.
 */
export function homeRoute(user, mods = moduleSet(user)) {
  const own = user?.startPage;
  if (own && areaActive(own, mods)) return AREAS.find((a) => a.id === own).route;
  const first = activeAreas(mods)[0];
  return first ? first.route : FALLBACK_ROUTE;
}

const PHOTO_PATHS = ['/photos', '/albums', '/people', '/favorites', '/videos', '/archive', '/trash', '/photo-backup'];

/**
 * Welche Module braucht eine Route? null = immer erreichbar (Konto, Verwaltung, Einladung wird über Drive …).
 * @returns {null | {needs: string[], area: string}}
 */
export function routeNeeds(route) {
  const full = String(route || '/');
  const path = full.split('?')[0] || '/';
  const parsed = parseRoute(full);
  if (parsed) {
    switch (parsed.name) {
      case 'files': case 'files-trash': case 'files-shared': case 'files-search': case 'workspaces': case 'workspace': case 'invitation':
        return { needs: ['drive'], area: 'drive' };
      case 'devices': case 'device': case 'pair':
        return { needs: ['backup', 'dashboard'], area: 'devices' };
      case 'snapshot': case 'backup-password': case 'backups':
        return { needs: ['backup'], area: 'backups' };
      case 'dashboard': case 'dashboard-server': case 'dashboard-box': case 'dashboard-displays':
        return { needs: ['dashboard'], area: 'dashboard' };
      default:
        return null;
    }
  }
  if (PHOTO_PATHS.some((p) => path === p || path.startsWith(`${p}/`))) return { needs: ['photos'], area: 'photos' };
  return null;
}

/** Darf die Route mit der aktuellen Modulauswahl geöffnet werden? */
export function routeEnabled(route, mods) {
  const n = routeNeeds(route);
  return !n || anyModule(n.needs, mods);
}

/** Beschriftung für die Hinweisseite „nicht aktiviert“. */
export function needsLabel(needs) {
  const names = needs.map((n) => MODULE_INFO[n]?.label || n);
  return names.join(` ${t('module.or')} `);
}

/** Körper des PATCH /admin/settings für die Modul-Verwaltung (nur Änderungen). */
export function modulesPatch(current, next) {
  const out = {};
  const sameList = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);
  const order = (l) => MODULE_IDS.filter((m) => l.includes(m));
  const want = order(next.enabled);
  if (!sameList(order(current.enabled), want)) out.MODULES = want;
  if ((next.startPage || null) !== (current.startPage || null)) out.START_PAGE = next.startPage || null;
  return out;
}
