import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Rechtebaum (Hierarchie, Kinder ohne Eltern), Überschreibungen, Limits mit Einheiten und die Navigation nach Rechten.
import assert from 'node:assert/strict';
import test from 'node:test';

import {
  LIMIT_INFO, accountEffective, accountLimits, ancestorsOf, canCheck, descendantsOf, effectiveSet, formToLimit, formatBytes, formatLimit,
  limitOverridesPatch, limitToForm, orderedKeys, overrideState, overridesPatch, toggleKey, unitChoices, usageState,
} from '../js/access.js';
import { NAV, groupActive, groupCollapsed, groupNav, navItems, permissionsOf } from '../js/nav.js';

const P = (key, parent = null, depth = 0) => ({ key, label: key, description: '', parent, depth, module: null });
const CATALOG = [
  P('dashboard.view'), P('dashboard.metrics', 'dashboard.view', 1), P('dashboard.ops', 'dashboard.view', 1),
  P('dashboard.ops.tls', 'dashboard.ops', 2), P('dashboard.ops.http', 'dashboard.ops', 2), P('backup.view'), P('backup.configure', 'backup.view', 1),
];

test('Hierarchie: Nachfahren, Vorfahren, wirksame Menge', () => {
  assert.deepEqual(descendantsOf(CATALOG, 'dashboard.view'), ['dashboard.metrics', 'dashboard.ops', 'dashboard.ops.tls', 'dashboard.ops.http']);
  assert.deepEqual(descendantsOf(CATALOG, 'backup.configure'), []);
  assert.deepEqual(ancestorsOf(CATALOG, 'dashboard.ops.tls'), ['dashboard.ops', 'dashboard.view']);
  assert.deepEqual([...effectiveSet(CATALOG, ['dashboard.ops.tls'])], [], 'Kind ohne Eltern ist wirkungslos');
  assert.deepEqual([...effectiveSet(CATALOG, ['dashboard.ops.tls', 'dashboard.view'])], ['dashboard.view']);
  assert.deepEqual([...effectiveSet(CATALOG, ['dashboard.ops.tls', 'dashboard.ops', 'dashboard.view'])].sort(), ['dashboard.ops', 'dashboard.ops.tls', 'dashboard.view']);
});

test('Rechtebaum: Kind lässt sich ohne Eltern nicht anhaken, Abhaken nimmt Kinder mit', () => {
  assert.equal(canCheck(CATALOG, new Set(), 'dashboard.view'), true);
  assert.equal(canCheck(CATALOG, new Set(), 'dashboard.ops'), false);
  assert.equal(canCheck(CATALOG, new Set(['dashboard.view']), 'dashboard.ops'), true);
  assert.equal(canCheck(CATALOG, new Set(['dashboard.view']), 'dashboard.ops.tls'), false, 'Enkel braucht auch das Kind');
  assert.equal(canCheck(CATALOG, new Set(), 'gibt.es.nicht'), false);
  let s = new Set();
  s = toggleKey(CATALOG, s, 'dashboard.ops', true);
  assert.deepEqual([...s], [], 'Anhaken ohne Eltern ändert nichts');
  s = toggleKey(CATALOG, s, 'dashboard.view', true);
  s = toggleKey(CATALOG, s, 'dashboard.ops', true);
  s = toggleKey(CATALOG, s, 'dashboard.ops.tls', true);
  assert.deepEqual(orderedKeys(CATALOG, s), ['dashboard.view', 'dashboard.ops', 'dashboard.ops.tls']);
  const without = toggleKey(CATALOG, s, 'dashboard.ops', false);
  assert.deepEqual(orderedKeys(CATALOG, without), ['dashboard.view'], 'Kinder werden automatisch abgehakt');
  assert.deepEqual(orderedKeys(CATALOG, s), ['dashboard.view', 'dashboard.ops', 'dashboard.ops.tls'], 'Eingabe bleibt unverändert');
  assert.deepEqual([...toggleKey(CATALOG, s, 'dashboard.view', false)], []);
});

test('Überschreibungen: erben, erlauben, verbieten und die wirksame Folge', () => {
  const role = ['dashboard.view', 'dashboard.ops', 'dashboard.ops.tls'];
  assert.equal(overrideState({ 'a.b': true, 'c.d': false }, 'a.b'), 'allow');
  assert.equal(overrideState({ 'a.b': true, 'c.d': false }, 'c.d'), 'deny');
  assert.equal(overrideState({}, 'x'), 'inherit');
  assert.deepEqual(orderedKeys(CATALOG, accountEffective(CATALOG, role, {})), role);
  assert.deepEqual(orderedKeys(CATALOG, accountEffective(CATALOG, role, { 'dashboard.metrics': true })), ['dashboard.view', 'dashboard.metrics', 'dashboard.ops', 'dashboard.ops.tls']);
  assert.deepEqual(orderedKeys(CATALOG, accountEffective(CATALOG, role, { 'dashboard.ops': false })), ['dashboard.view'], 'Verbieten nimmt Kinder mit');
  assert.deepEqual(orderedKeys(CATALOG, accountEffective(CATALOG, role, { 'backup.configure': true })), role, 'erlaubtes Kind ohne Eltern wirkt nicht');
  assert.deepEqual(overridesPatch({ 'a': true }, { 'a': true }), {});
  assert.deepEqual(overridesPatch({ 'a': true }, {}), { a: null }, 'zurück auf erben');
  assert.deepEqual(overridesPatch({}, { b: false, c: true }), { b: false, c: true });
});

test('Limits: Einheiten, Eingabe und Anzeige', () => {
  assert.deepEqual(unitChoices('bytes').map((u) => u.id), ['TB', 'GB', 'MB']);
  assert.deepEqual(limitToForm('bytes', 5e9), { text: '5', unit: 'GB' });
  assert.deepEqual(limitToForm('bytes', 2e12), { text: '2', unit: 'TB' });
  assert.deepEqual(limitToForm('bytes', 1.5e9), { text: '1500', unit: 'MB' });
  assert.deepEqual(limitToForm('bytes', null), { text: '', unit: 'GB' });
  assert.deepEqual(limitToForm('count', 3), { text: '3', unit: 'count' });
  assert.deepEqual(limitToForm('days', undefined), { text: '', unit: 'days' });
  assert.deepEqual(formToLimit('bytes', '5', 'GB'), { value: 5e9 });
  assert.deepEqual(formToLimit('bytes', '1,5', 'TB'), { value: 1.5e12 });
  assert.deepEqual(formToLimit('count', '', 'count'), { value: null }, 'leer = unbegrenzt');
  assert.deepEqual(formToLimit('count', '0', 'count'), { value: 0 });
  assert.ok('error' in formToLimit('count', '-1', 'count'));
  assert.ok('error' in formToLimit('count', 'abc', 'count'));
  assert.ok('error' in formToLimit('count', '2.5', 'count'), 'Stückzahlen sind ganz');
  assert.ok('error' in formToLimit('bytes', '99999999999999', 'TB'));
  assert.equal(formatLimit('count', null), 'unbegrenzt');
  assert.equal(formatLimit('bytes', 5e9), '5 GB');
  assert.equal(formatLimit('days', 1), '1 Tag');
  assert.equal(formatLimit('days', 90), '90 Tage');
  assert.equal(formatLimit('kbps', 250), '250 KB/s');
  assert.equal(formatBytes(1.5e9), '1,5 GB');
  assert.equal(formatBytes(999), '999 B');
  assert.deepEqual(limitOverridesPatch({ shares: 3 }, { shares: 3 }), {});
  assert.deepEqual(limitOverridesPatch({ shares: 3 }, {}), { shares: 'inherit' });
  assert.deepEqual(limitOverridesPatch({}, { shares: null }), { shares: null }, 'unbegrenzt überschreibt eine Rolle mit Limit');
});

test('Nutzung gegen Limit: über dem Limit bleibt sichtbar', () => {
  assert.equal(usageState(null, 5).state, 'free');
  assert.deepEqual(usageState(10, 5), { used: 5, limit: 10, percent: 50, state: 'ok' });
  assert.equal(usageState(10, 9).state, 'warn');
  assert.equal(usageState(10, 12).state, 'over');
  assert.equal(usageState(0, 1).state, 'over');
  assert.equal(usageState(0, 0).state, 'warn');
});

test('Mein Konto: nur gesetzte Limits in Katalogreihenfolge', () => {
  const me = { limits: { backupServers: { limit: 2, used: 1 }, shares: { limit: null, used: 4 }, storageDriveBytes: { limit: 5e9, used: 1e9 } } };
  assert.deepEqual(accountLimits(me).map((l) => [l.key, l.limit, l.used]), [['backupServers', 2, 1], ['storageDriveBytes', 5e9, 1e9]]);
  assert.deepEqual(accountLimits({}), []);
  assert.equal(Object.keys(LIMIT_INFO).length, 9);
});

test('Navigation nach echten Rechten', () => {
  const labels = (u, o) => navItems(u, o).filter((i) => !i.sep).map((i) => i.label);
  assert.deepEqual(labels({ permissions: ['devices.view'] }), ['Geräte']);
  assert.deepEqual(labels({ permissions: ['dashboard.view', 'drive.use'] }, { modules: null }), ['Dashboard', 'Dateien']);
  assert.deepEqual(labels({ permissions: ['admin.audit'] }), ['Protokoll']);
  assert.deepEqual(labels({ permissions: ['admin.orgs'] }), ['Organisationen', 'Rollen und Rechte']);
  assert.deepEqual(labels({ permissions: [] }), []);
  // Modul aus: das Recht allein reicht nicht
  assert.deepEqual(labels({ permissions: ['backup.view', 'dashboard.view'] }, { modules: new Set(['dashboard']) }), ['Dashboard']);
  assert.ok(NAV.every((n) => n.sep || n.requires), 'jeder Eintrag nennt sein Recht');
  assert.equal(permissionsOf({ permissions: ['a'] }).has('a'), true);
});

test('Foto-Unterpunkte: unter „Fotos“ gruppiert, standardmäßig eingeklappt', () => {
  const items = navItems({ permissions: ['photos.use', 'devices.view', 'drive.use'] });
  const groups = groupNav(items);
  const photos = groups.find((g) => g.item?.path === '/photos');
  assert.deepEqual(photos.children.map((c) => c.label), ['Alben', 'Favoriten', 'Videos', 'Archiv', 'Papierkorb', 'Foto-Sicherung']);
  assert.deepEqual(groups.filter((g) => !g.sep).map((g) => g.item.label), ['Geräte', 'Fotos', 'Dateien'], 'Unterpunkte stehen nicht mehr auf oberster Ebene');
  assert.equal(groupCollapsed(photos, '/devices'), true, 'standardmäßig eingeklappt');
  assert.equal(groupCollapsed(photos, '/devices', { '/photos': false }), false, 'gemerkt: offen');
  assert.equal(groupCollapsed(photos, '/devices', { '/photos': true }), true);
  assert.equal(groupCollapsed(photos, '/albums/abc', { '/photos': true }), false, 'aktiver Unterpunkt klappt die Gruppe auf');
  assert.equal(groupActive(photos, '/trash'), true);
  assert.equal(groupActive(photos, '/files'), false);
  // Ohne Foto-Recht gibt es weder Gruppe noch Unterpunkte
  assert.equal(groupNav(navItems({ permissions: ['devices.view'] })).some((g) => g.item?.path === '/photos'), false);
});
