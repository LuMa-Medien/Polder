// LDAP in der Oberfläche und Rechte-Hilfen: reine Logik.
import assert from 'node:assert/strict';
import test from 'node:test';

import { loginIdLabel } from '../js/auth.js';
import { OPS_TABS } from '../js/opsdetail.js';
import { abilities, OPS_TAB_PERMISSION, retentionBlocked, retentionShortened, uiAbilities, visibleOpsTabs } from '../js/perms.js';
import { ldapPatch, mappingSummary, rulesFromSetting, rulesToPayload, ruleHasTarget, testRows } from '../js/views/adminldap.js';
import { canSetPassword, loginLabel } from '../js/views/adminusers.js';

test('Anmeldefeld: mit LDAP auch Benutzername', () => {
  assert.equal(loginIdLabel({ ldap: true }), 'Email address or username');
  assert.equal(loginIdLabel({ ldap: false }), 'Email address');
  assert.equal(loginIdLabel(undefined), 'Email address');
});

test('Kontenliste: Anmeldewege und Passwort nur für lokale Konten', () => {
  assert.equal(loginLabel({ login: { ldap: true, password: false, google: false } }), 'LDAP');
  assert.equal(loginLabel({ login: { password: true, google: true } }), 'Password + Google');
  assert.equal(canSetPassword({ source: 'ldap' }), false);
  assert.equal(canSetPassword({ source: 'local' }), true);
  assert.equal(canSetPassword({}), true);
});

test('Gruppen-Zuordnung: Zeilen <-> Server-Liste', () => {
  const rows = rulesFromSetting('[{"group":"a","role":"betrachter"},{"group":"b","org":3,"orgRole":"admin"},{"group":"c","instanceAdmin":true}]');
  assert.equal(rows.length, 3);
  assert.equal(rows[2].instanceAdmin, true);
  assert.deepEqual(rulesToPayload(rows), [{ group: 'a', role: 'betrachter' }, { group: 'b', org: 3, orgRole: 'admin' }, { group: 'c', instanceAdmin: true }]);
  assert.deepEqual(rulesFromSetting('kaputt'), []);
  assert.deepEqual(rulesFromSetting(null), []);
  assert.deepEqual(rulesToPayload([{ group: '  ', role: 'x', instanceAdmin: false, org: '', orgRole: 'member' }]), []);
  assert.equal(ruleHasTarget({ group: 'x', role: '', instanceAdmin: false, org: '' }), false);
  assert.equal(ruleHasTarget({ group: 'x', role: '', instanceAdmin: false, org: '0' }), true);
});

test('PATCH-Körper: nur Änderungen, Geheimnis nur bei Eingabe', () => {
  const defs = [
    { key: 'LDAP_URI', type: 'uris', value: 'ldaps://a' },
    { key: 'LDAP_BIND_PASSWORD', type: 'secret', secret: true, isSet: true },
    { key: 'LDAP_ENABLED', type: 'bool', value: '0', default: '0' },
    { key: 'LDAP_START_TLS', type: 'bool', default: '1' },
    { key: 'LDAP_GROUP_MAP', type: 'groupmap', value: '[{"group":"a","role":"x"}]' },
    { key: 'LDAP_USER_BASE', type: 'dn', value: 'ou=p' },
  ];
  assert.deepEqual(ldapPatch(defs, { LDAP_URI: 'ldaps://a', LDAP_BIND_PASSWORD: '', LDAP_ENABLED: false, LDAP_START_TLS: true, LDAP_GROUP_MAP: rulesFromSetting(defs[4].value) }), {});
  assert.deepEqual(ldapPatch(defs, { LDAP_URI: ' ldaps://b ', LDAP_BIND_PASSWORD: 'neu', LDAP_ENABLED: true, LDAP_START_TLS: false }),
    { LDAP_URI: 'ldaps://b', LDAP_BIND_PASSWORD: 'neu', LDAP_ENABLED: true, LDAP_START_TLS: false });
  assert.deepEqual(ldapPatch(defs, { LDAP_USER_BASE: '   ' }), { LDAP_USER_BASE: null });
  assert.deepEqual(ldapPatch(defs, { LDAP_URI: null, LDAP_BIND_PASSWORD: null }), { LDAP_URI: null, LDAP_BIND_PASSWORD: null });
  assert.deepEqual(ldapPatch(defs, { LDAP_GROUP_MAP: [] }), { LDAP_GROUP_MAP: null });
  assert.deepEqual(ldapPatch(defs, { LDAP_GROUP_MAP: [{ group: 'n', role: 'y', instanceAdmin: false, org: '', orgRole: 'member' }] }), { LDAP_GROUP_MAP: [{ group: 'n', role: 'y' }] });
});

test('Verbindungstest: Anzeige', () => {
  const rows = testRows({ steps: [{ step: 'connect', ok: true, message: 'ok' }, { step: 'bind', ok: false, message: 'abgelehnt' }, { step: 'neu', ok: true }] });
  assert.deepEqual(rows.map((r) => [r.label, r.ok]), [['Connection', true], ['Service account', false], ['neu', true]]);
  assert.deepEqual(testRows(null), []);
  const info = { roles: [{ key: 'betrachter', name: 'Betrachter' }], orgs: [{ id: 3, name: 'Team A' }] };
  assert.equal(mappingSummary({ role: 'betrachter', instanceAdmin: true, orgs: [{ orgId: 3, role: 'admin' }] }, info), 'Role Betrachter · Instance administrator · Team A: Administrator');
  assert.equal(mappingSummary({ role: null, instanceAdmin: false, orgs: [] }, info), 'no mapping');
  assert.equal(mappingSummary(null, info), '');
});

test('Rechte: Fähigkeiten und Betriebsdetails-Reiter', () => {
  const viewer = { permissions: ['devices.view', 'backup.view', 'dashboard.view', 'dashboard.ops', 'dashboard.ops.tls'] };
  const a = abilities(viewer);
  assert.equal(a.backupConfigure, false);
  assert.equal(a.devicesRemove, false);
  assert.equal(a.devicesPair, false);
  assert.equal(a.dashboardOps, true);
  assert.equal(a.backupDeleteRepo, false);
  const full = abilities({ permissions: ['devices.remove', 'backup.delete_snapshots', 'backup.configure'] });
  assert.equal(full.backupDeleteRepo, true);
  assert.equal(full.backupConfigure, true);
  assert.deepEqual(visibleOpsTabs(viewer, OPS_TABS).map((t) => t.key), ['tls']);
  assert.deepEqual(visibleOpsTabs({ permissions: ['dashboard.view'] }, OPS_TABS), [], 'ohne dashboard.ops keiner');
  // jeder Reiter hat ein Recht; älterer Server (ohne permissions): alles Normale
  assert.ok(OPS_TABS.every((t) => OPS_TAB_PERMISSION[t.key]));
  assert.equal(visibleOpsTabs({ id: 1, isAdmin: false }, OPS_TABS).length, OPS_TABS.length);
  assert.equal(abilities({ id: 1 }).backupConfigure, true);
});

test('Aufbewahrung kürzer?', () => {
  const b = { keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 };
  assert.equal(retentionShortened(b, { ...b }), false);
  assert.equal(retentionShortened(b, { ...b, dailyDays: 30 }), true);
  assert.equal(retentionShortened(b, { ...b, monthlyDays: 3650 }), false);
});

test('Rechte: uiAbilities und gesperrte Aufbewahrung', () => {
  const b = { keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 };
  const shorter = { ...b, dailyDays: 30 };
  // ohne Konto (noch nicht geladen) ist alles erlaubt, der Server prüft
  assert.equal(uiAbilities(null).backupRestore, true);
  assert.equal(uiAbilities(undefined).dashboardDisplays, true);
  assert.equal(retentionBlocked(null, b, shorter), null);
  // Betrachter: nichts davon
  const viewer = { permissions: ['devices.view', 'backup.view', 'dashboard.view'] };
  const a = uiAbilities(viewer);
  assert.deepEqual([a.backupRestore, a.backupConfigure, a.backupDeleteSnapshots, a.dashboardArrange, a.dashboardDisplays], [false, false, false, false, false]);
  assert.match(retentionBlocked(viewer, b, shorter), /Delete backups/);
  assert.equal(retentionBlocked(viewer, b, { ...b, dailyDays: 120 }), null, 'längere Aufbewahrung ist frei');
  // einzelne Rechte schalten einzeln frei
  const u = uiAbilities({ permissions: ['backup.view', 'backup.restore', 'dashboard.view', 'dashboard.displays'] });
  assert.deepEqual([u.backupRestore, u.dashboardDisplays, u.dashboardArrange, u.backupConfigure], [true, true, false, false]);
  assert.equal(retentionBlocked({ permissions: ['backup.view', 'backup.delete_snapshots'] }, b, shorter), null);
  // Dashboard-Rechte setzen dashboard.view voraus
  assert.equal(uiAbilities({ permissions: ['dashboard.arrange'] }).dashboardArrange, false);
});
