// Navigation der Seitenleiste – zentrale Liste statt fest verdrahteter Einträge (getestet in tests/admin.test.mjs).
//
// Jeder Eintrag gehört zu einem Modul (backup, dashboard, photos, drive, „devices“ als Basis, admin) und nennt das Recht, das er
// braucht (requires): ein Schlüssel aus dem Rechte-Katalog des Servers (z. B. „dashboard.view“, „admin.users“). Der Server
// liefert die wirksamen Rechte des Kontos in /me (permissions); navItems() filtert danach und nach den aktiven Modulen
// (modules.js). Ein älterer Server ohne permissions: normale Rechte für alle, admin.* für Administratoren.
//
// Die Foto-Unterpunkte (Alben … Foto-Sicherung) tragen parent: '/photos' und werden in der Seitenleiste unter „Fotos“
// einklappbar gruppiert (groupNav, main.js); die Liste selbst bleibt flach.

import { moduleActive } from './modules.js';
import { t } from './i18n.js';

/** @typedef {{path: string, label: string, icon: string, module: string, requires?: string, parent?: string, badge?: string, match?: (p: string) => boolean} | {sep: true, module?: string}} NavEntry */

/**
 * Reihenfolge: Geräte, Backups, Dashboard vorne; dann Fotos (mit Unterpunkten) und Drive („Dateien“); dann Verwaltung.
 * module: backup | dashboard | photos | drive, „devices“ (Basis: aktiv bei backup oder dashboard) oder „admin“.
 * @type {NavEntry[]}
 */
export const NAV = [
  { path: '/devices', get label() { return t('nav.devices'); }, icon: 'devices', module: 'devices', requires: 'devices.view', match: (p) => p.startsWith('/devices') || p.startsWith('/devices/pair') },
  { path: '/backups', get label() { return t('nav.backups'); }, icon: 'cloudDone', module: 'backup', requires: 'backup.view', match: (p) => p.startsWith('/backups') || p.startsWith('/settings/backup-password') },
  { path: '/dashboard', get label() { return t('nav.dashboard'); }, icon: 'dashboard', module: 'dashboard', requires: 'dashboard.view', match: (p) => p.startsWith('/dashboard') || p.startsWith('/settings/dashboard') },
  { sep: true },
  { path: '/photos', get label() { return t('nav.photos'); }, icon: 'photos', module: 'photos', requires: 'photos.use', match: (p) => p === '/photos' },
  { path: '/albums', get label() { return t('nav.albums'); }, icon: 'albums', module: 'photos', requires: 'photos.use', parent: '/photos', match: (p) => p.startsWith('/albums') || p.startsWith('/people') },
  { path: '/favorites', get label() { return t('nav.favorites'); }, icon: 'heartOutline', module: 'photos', requires: 'photos.use', parent: '/photos' },
  { path: '/videos', get label() { return t('nav.videos'); }, icon: 'videos', module: 'photos', requires: 'photos.use', parent: '/photos' },
  { path: '/archive', get label() { return t('nav.archive'); }, icon: 'archive', module: 'photos', requires: 'photos.use', parent: '/photos' },
  { path: '/trash', get label() { return t('nav.trash'); }, icon: 'trash', module: 'photos', requires: 'photos.use', parent: '/photos' },
  { path: '/photo-backup', get label() { return t('nav.photo_backup'); }, icon: 'camera', module: 'photos', requires: 'photos.use', parent: '/photos' },
  { sep: true },
  { path: '/files', get label() { return t('nav.files'); }, icon: 'folder', module: 'drive', requires: 'drive.use', badge: 'invites', match: (p) => p.startsWith('/files') || p.startsWith('/invitation') },
  { sep: true, module: 'admin' },
  { path: '/admin/modules', get label() { return t('nav.modules'); }, icon: 'apps', module: 'admin', requires: 'admin.modules', match: (p) => p.startsWith('/admin/modules') },
  { path: '/admin/settings', get label() { return t('nav.settings'); }, icon: 'settings', module: 'admin', requires: 'admin.settings', match: (p) => p.startsWith('/admin/settings') },
  { path: '/admin/users', get label() { return t('nav.accounts'); }, icon: 'person', module: 'admin', requires: 'admin.users', match: (p) => p.startsWith('/admin/users') },
  { path: '/admin/organizations', get label() { return t('nav.orgs'); }, icon: 'apps', module: 'admin', requires: 'admin.orgs', match: (p) => p.startsWith('/admin/organizations') },
  { path: '/admin/roles', get label() { return t('nav.roles'); }, icon: 'settings', module: 'admin', requires: 'admin.orgs', match: (p) => p.startsWith('/admin/roles') },
  { path: '/admin/storage', get label() { return t('nav.storage'); }, icon: 'storage', module: 'admin', requires: 'admin.storage', match: (p) => p.startsWith('/admin/storage') },
  { path: '/admin/audit', get label() { return t('nav.audit'); }, icon: 'info', module: 'admin', requires: 'admin.audit', match: (p) => p.startsWith('/admin/audit') },
];

/** Rechte eines älteren Servers (ohne permissions in /me): alles Normale, admin.* nur für Administratoren. */
class LegacyPermissions {
  constructor(admin) {
    this.admin = admin;
  }

  has(key) {
    return String(key).startsWith('admin.') ? this.admin : true;
  }

  get size() {
    return 1;
  }
}

/**
 * Wirksame Rechte eines Kontos: user.permissions (Schlüssel wie „dashboard.view“) aus /me. Ohne die Angabe
 * (älterer Server) gelten die normalen Rechte, admin.* nur für Administratoren. Ohne Konto: leer.
 * @returns {{has: (key: string) => boolean, size: number}}
 */
export function permissionsOf(user) {
  if (!user) return new Set();
  if (Array.isArray(user.permissions)) return new Set(user.permissions.map(String));
  return new LegacyPermissions(!!user.isAdmin);
}

/** Hat das Konto das Recht? */
export function can(user, key) {
  return permissionsOf(user).has(key);
}

/**
 * Sichtbare Einträge für ein Konto: ohne fehlende Rechte, ohne abgeschaltete Module (modules: null = alle),
 * ohne doppelte bzw. randständige Trenner.
 * @param {any} user
 * @param {{modules?: Set<string>|null, nav?: NavEntry[]}} [o]
 */
export function navItems(user, { modules = null, nav = NAV } = {}) {
  const perms = permissionsOf(user);
  const out = [];
  for (const item of nav) {
    if (item.sep) {
      if (out.length && !out[out.length - 1].sep) out.push(item);
      continue;
    }
    if (!moduleActive(item.module, modules)) continue;
    if (item.requires && !perms.has(item.requires)) continue;
    out.push(item);
  }
  while (out.length && out[out.length - 1].sep) out.pop();
  return out;
}

/** Ist ein Eintrag für die (ohne Query) aktive Route aktiv? */
export function isActive(item, path) {
  return item.match ? item.match(path) : path === item.path;
}

/**
 * Seitenleiste in Gruppen: [{item, children: [...]}, {sep: true}, …]. Ein Eintrag mit Unterpunkten (parent) bekommt sie als
 * children; Unterpunkte ohne vorhandenen Eltern-Eintrag stehen für sich.
 * @param {NavEntry[]} items Ergebnis von navItems
 */
export function groupNav(items) {
  const out = [];
  for (const item of items) {
    if (item.sep) {
      out.push(item);
      continue;
    }
    const parent = item.parent ? out.find((g) => g.item?.path === item.parent) : null;
    if (parent) parent.children.push(item);
    else out.push({ item, children: [] });
  }
  return out;
}

/** Ist der Eintrag der Gruppe oder einer ihrer Unterpunkte gerade aktiv (dann bleibt sie aufgeklappt)? */
export function groupActive(group, path) {
  return !!group.item && (isActive(group.item, path) || group.children.some((c) => isActive(c, path)));
}

/** Zustand „eingeklappt“ einer Gruppe: gespeichert (Objekt Pfad → bool), sonst eingeklappt; die aktive Gruppe ist immer offen. */
export function groupCollapsed(group, path, saved = {}) {
  if (groupActive(group, path)) return false;
  const v = saved?.[group.item.path];
  return typeof v === 'boolean' ? v : true;
}
