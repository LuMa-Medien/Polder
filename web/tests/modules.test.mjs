import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Module, Navigation aus der Liste, Startseite mit Fallback, Hinweisseite bei Direktaufruf: reine Logik.
import assert from 'node:assert/strict';
import test from 'node:test';

import {
  AREAS, activeAreas, anyModule, areaActive, homeRoute, moduleActive, moduleSet, modulesPatch, needsLabel, routeEnabled, routeNeeds,
} from '../js/modules.js';
import { NAV, isActive, navItems } from '../js/nav.js';
import { locationToRoute, parseRoute, routeToUrl } from '../js/routes.js';
import { backupDevices } from '../js/views/backups.js';
import { startPageOptions } from '../js/views/account.js';

const ADMIN_PATHS = ['/admin/modules', '/admin/settings', '/admin/users', '/admin/organizations', '/admin/roles', '/admin/storage', '/admin/audit'];
const ALL = new Set(['backup', 'dashboard', 'photos', 'drive']);
const labels = (items) => items.filter((i) => !i.sep).map((i) => i.label);
const paths = (items) => items.filter((i) => !i.sep).map((i) => i.path);

test('Modulmenge: unbekannt = alle, unbekannte Namen entfallen', () => {
  assert.equal(moduleSet({}), null);
  assert.equal(moduleSet({ modules: 'x' }), null);
  assert.deepEqual([...moduleSet({ modules: ['photos', 'xyz', 'drive'] })], ['photos', 'drive']);
  assert.deepEqual([...moduleSet({}, ['backup'])], ['backup'], 'Rückfall auf /auth/config');
  assert.equal(anyModule(['drive'], null), true);
  assert.equal(anyModule(['devices'], new Set(['photos'])), false);
  assert.equal(anyModule(['devices'], new Set(['dashboard'])), true, 'Geräte-Basis bei backup oder dashboard');
  assert.equal(moduleActive('admin', new Set(['photos'])), true);
  assert.equal(moduleActive(undefined, new Set(['photos'])), true);
});

test('Navigation: Reihenfolge Geräte, Backups, Dashboard, dann Fotos, Dateien', () => {
  const user = { id: 1, isAdmin: false };
  const items = navItems(user, { modules: ALL });
  assert.deepEqual(labels(items), ['Geräte', 'Backups', 'Dashboard', 'Fotos', 'Alben', 'Favoriten', 'Videos', 'Archiv', 'Papierkorb', 'Foto-Sicherung', 'Dateien']);
  const first = paths(items);
  assert.ok(first.indexOf('/dashboard') < first.indexOf('/photos') && first.indexOf('/photos') < first.indexOf('/files'));
  assert.deepEqual(paths(navItems(user)), first, 'ohne Angabe sind alle Module aktiv');
});

test('Navigation: nur aktive Module, Geräte-Basis, keine Trenner am Rand', () => {
  const user = { id: 1, isAdmin: false };
  assert.deepEqual(paths(navItems(user, { modules: new Set(['drive']) })), ['/files']);
  assert.deepEqual(paths(navItems(user, { modules: new Set(['photos']) })), ['/photos', '/albums', '/favorites', '/videos', '/archive', '/trash', '/photo-backup']);
  assert.deepEqual(paths(navItems(user, { modules: new Set(['backup']) })), ['/devices', '/backups']);
  assert.deepEqual(paths(navItems(user, { modules: new Set(['dashboard']) })), ['/devices', '/dashboard']);
  assert.deepEqual(paths(navItems(user, { modules: new Set(['dashboard', 'drive']) })), ['/devices', '/dashboard', '/files']);
  for (const mods of [ALL, new Set(['drive']), new Set(['backup', 'drive']), new Set(['photos'])]) {
    for (const u of [user, { id: 2, isAdmin: true }]) {
      const items = navItems(u, { modules: mods });
      assert.ok(!items[0].sep && !items[items.length - 1].sep);
      for (let i = 1; i < items.length; i++) assert.ok(!(items[i].sep && items[i - 1].sep));
    }
  }
  // Verwaltung bleibt immer erreichbar, auch wenn jedes Modul aus ist
  const admin = navItems({ id: 2, isAdmin: true }, { modules: new Set() });
  assert.deepEqual(paths(admin), ADMIN_PATHS);
  assert.deepEqual(paths(navItems(user, { modules: new Set() })), []);
});

test('Navigation: jeder Eintrag hat ein bekanntes Modul und die Aktivmarkierung stimmt', () => {
  const known = new Set(['devices', 'backup', 'dashboard', 'photos', 'drive', 'admin']);
  assert.ok(NAV.every((n) => n.sep || known.has(n.module)));
  const item = (p) => NAV.find((n) => n.path === p);
  assert.equal(isActive(item('/backups'), '/settings/backup-password'), true);
  assert.equal(isActive(item('/devices'), '/settings/backup-password'), false);
  assert.equal(isActive(item('/devices'), '/devices/abc'), true);
  assert.equal(isActive(item('/dashboard'), '/settings/dashboard-displays'), true);
  assert.equal(isActive(item('/photos'), '/photos'), true);
  assert.equal(isActive(item('/photos'), '/albums'), false);
  assert.equal(isActive(item('/albums'), '/people/x'), true);
});

test('Startseite: eigene Wahl, Standard, Fallback auf den ersten aktiven Bereich', () => {
  const mods = (...m) => new Set(m);
  assert.equal(homeRoute({ startPage: 'photos' }, ALL), '/photos');
  assert.equal(homeRoute({ startPage: 'drive' }, ALL), '/files');
  assert.equal(homeRoute({ startPage: 'backups' }, ALL), '/backups');
  // Bereich abgeschaltet: erster aktiver Bereich (Reihenfolge der Navigation)
  assert.equal(homeRoute({ startPage: 'photos' }, mods('backup', 'drive')), '/devices');
  assert.equal(homeRoute({ startPage: 'backups' }, mods('dashboard', 'drive')), '/devices');
  assert.equal(homeRoute({ startPage: 'dashboard' }, mods('drive')), '/files');
  assert.equal(homeRoute({ startPage: 'photos' }, mods('photos')), '/photos');
  // ohne Angabe: erster aktiver Bereich bzw. alle aktiv (älterer Server)
  assert.equal(homeRoute({}, ALL), '/devices');
  assert.equal(homeRoute({}, null), '/devices');
  assert.equal(homeRoute({ startPage: 'unbekannt' }, mods('photos')), '/photos');
  assert.equal(homeRoute({ modules: ['drive'], startPage: 'drive' }), '/files', 'Menge aus user.modules');
  assert.equal(homeRoute({ modules: [] }), '/settings/account', 'ohne aktiven Bereich bleibt die Kontoseite');
  assert.deepEqual(activeAreas(mods('backup')).map((a) => a.id), ['devices', 'backups']);
  assert.deepEqual(activeAreas(mods('photos', 'drive')).map((a) => a.id), ['photos', 'drive']);
  assert.equal(areaActive('dashboard', mods('backup')), false);
  assert.ok(AREAS.every((a) => parseRoute(a.route) || a.route === '/photos'), 'jede Startseite ist eine gültige Route');
});

test('Direktaufruf: welche Module eine Route braucht', () => {
  const needs = (r) => routeNeeds(r)?.needs ?? null;
  assert.deepEqual(needs('/files/workspaces'), ['drive']);
  assert.deepEqual(needs('/files/search?q=x'), ['drive']);
  assert.deepEqual(needs('/invitation/' + 'a'.repeat(24)), ['drive']);
  assert.deepEqual(needs('/devices'), ['backup', 'dashboard']);
  assert.deepEqual(needs('/devices/pair?code=ABCD-2345'), ['backup', 'dashboard']);
  assert.deepEqual(needs('/backups'), ['backup']);
  assert.deepEqual(needs('/settings/backup-password'), ['backup']);
  assert.deepEqual(needs('/devices/11111111-1111-4111-8111-111111111111/snapshots/abcdef12?path=/'), ['backup']);
  assert.deepEqual(needs('/dashboard'), ['dashboard']);
  assert.deepEqual(needs('/settings/dashboard-displays'), ['dashboard']);
  for (const p of ['/photos', '/albums', '/albums/herkunft/x', '/people/abc', '/favorites', '/videos', '/archive', '/trash', '/photo-backup']) assert.deepEqual(needs(p), ['photos'], p);
  for (const p of ['/settings/account', '/admin/modules', '/admin/users', '/admin/settings', '/admin/storage', '/']) assert.equal(needs(p), null, p);

  assert.equal(routeEnabled('/files', new Set(['photos'])), false);
  assert.equal(routeEnabled('/files', new Set(['drive'])), true);
  assert.equal(routeEnabled('/files', null), true);
  assert.equal(routeEnabled('/devices', new Set(['dashboard'])), true);
  assert.equal(routeEnabled('/backups', new Set(['dashboard'])), false);
  assert.equal(routeEnabled('/admin/modules', new Set()), true);
  assert.equal(needsLabel(['backup', 'dashboard']), 'Backups oder Dashboard');
});

test('Routen: Backups, Konto, neue Fotopfade', () => {
  assert.deepEqual(parseRoute('/backups'), { name: 'backups' });
  assert.equal(parseRoute('/backups/x'), null);
  assert.deepEqual(parseRoute('/settings/account'), { name: 'account' });
  assert.equal(routeToUrl('/backups'), '/#/backups');
  assert.equal(routeToUrl('/photos'), '/photos', 'Foto-Bereiche bleiben echte Pfade');
  assert.equal(locationToRoute({ pathname: '/', hash: '#/backups' }), '/backups');
  assert.equal(parseRoute('/photos'), null);
});

test('Modul-Verwaltung: nur Änderungen als PATCH', () => {
  const cur = { enabled: ['backup', 'dashboard', 'photos', 'drive'], startPage: null };
  assert.deepEqual(modulesPatch(cur, { ...cur }), {});
  assert.deepEqual(modulesPatch(cur, { ...cur, enabled: ['drive', 'photos'] }), { MODULES: ['photos', 'drive'] });
  assert.deepEqual(modulesPatch(cur, { ...cur, enabled: ['photos', 'drive', 'dashboard', 'backup'] }), {}, 'Reihenfolge egal');
  assert.deepEqual(modulesPatch(cur, { ...cur, startPage: 'photos' }), { START_PAGE: 'photos' });
  assert.deepEqual(modulesPatch({ ...cur, startPage: 'photos' }, { ...cur, startPage: null }), { START_PAGE: null });
  assert.deepEqual(modulesPatch(cur, { ...cur, userMayChoose: false }), {}, 'die Wahl der Startseite ist ein Recht (startpage.choose), keine Einstellung mehr');
});

test('Startseiten-Auswahl im Konto: Standard der Instanz plus aktive Bereiche', () => {
  const me = { modules: ['backup', 'photos'], defaultStartPage: 'photos' };
  assert.deepEqual(startPageOptions(me), [
    { value: '', label: 'Standard der Instanz (Fotos)' },
    { value: 'devices', label: 'Geräte' }, { value: 'backups', label: 'Backups' }, { value: 'photos', label: 'Fotos' },
  ]);
  assert.equal(startPageOptions({ modules: ['drive'] })[0].label, 'Standard der Instanz');
});

test('Backups-Übersicht: nur Agents, Überfällige und Entfernte sortiert', () => {
  const devs = [
    { id: '1', type: 'agent', name: 'b', backup: {} },
    { id: '2', type: 'app', name: 'Handy' },
    { id: '3', type: 'agent', name: 'a', backup: { overdue: true } },
    { id: '4', type: 'agent', name: 'c', revokedAt: '2026-01-01T00:00:00Z' },
  ];
  assert.deepEqual(backupDevices(devs).map((d) => d.id), ['3', '1', '4']);
  assert.deepEqual(backupDevices(null), []);
});
