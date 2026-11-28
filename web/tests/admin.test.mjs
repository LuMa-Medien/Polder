// Einrichtung, Navigation, Verwaltung und Client-Downloads: reine Logik.
import assert from 'node:assert/strict';
import test from 'node:test';

import { downloadsFor, noticesOf, platformDownloads, shortSha } from '../js/clients.js';
import { agentLinuxCommand } from '../js/config.js';
import { isActive, NAV, navItems, permissionsOf } from '../js/nav.js';
import { parseRoute } from '../js/routes.js';
import { formatSetupKey, normalizeSetupKey, setupPayload } from '../js/setup.js';
import { settingsPatch } from '../js/views/adminsettings.js';
import { userActions } from '../js/views/adminusers.js';

test('Navigation aus der zentralen Liste: Rechte, Module, Trenner', () => {
  const user = { id: 1, isAdmin: false };
  const admin = { id: 2, isAdmin: true };
  const paths = (items) => items.filter((i) => !i.sep).map((i) => i.path);
  assert.ok(!paths(navItems(user)).some((p) => p.startsWith('/admin')));
  assert.deepEqual(paths(navItems(admin)).filter((p) => p.startsWith('/admin')), ['/admin/modules', '/admin/settings', '/admin/users', '/admin/organizations', '/admin/roles', '/admin/storage', '/admin/audit']);
  for (const items of [navItems(user), navItems(admin), navItems(admin, { modules: new Set(['dashboard']) })]) {
    assert.ok(!items[0].sep && !items[items.length - 1].sep, 'kein Trenner am Rand');
    for (let i = 1; i < items.length; i++) assert.ok(!(items[i].sep && items[i - 1].sep), 'keine doppelten Trenner');
  }
  // nur ein Modul aktiv
  assert.deepEqual(paths(navItems(admin, { modules: new Set(['dashboard']) })).filter((p) => !p.startsWith('/admin')), ['/devices', '/dashboard']);
  // älterer Server ohne permissions: alles Normale, admin.* nur für Administratoren
  assert.equal(permissionsOf(user).has('dashboard.view'), true);
  assert.equal(permissionsOf(user).has('admin.users'), false);
  assert.equal(permissionsOf(admin).has('admin.users'), true);
  assert.deepEqual([...permissionsOf({ permissions: ['backup.view', 'admin.audit'] })].sort(), ['admin.audit', 'backup.view']);
  assert.equal(permissionsOf(null).size, 0);
  const konten = NAV.find((n) => n.path === '/admin/users');
  assert.equal(isActive(konten, '/admin/users'), true);
  assert.equal(isActive(konten, '/admin/storage'), false);
  assert.ok(NAV.every((n) => n.sep || (n.module && n.label && n.icon)), 'jeder Eintrag hat Modul, Text, Symbol');
});

test('Routen der Verwaltung', () => {
  assert.deepEqual(parseRoute('/admin/settings'), { name: 'admin-settings' });
  assert.deepEqual(parseRoute('/admin/users'), { name: 'admin-users' });
  assert.deepEqual(parseRoute('/admin/storage'), { name: 'admin-storage' });
  assert.deepEqual(parseRoute('/admin/modules'), { name: 'admin-modules' });
  assert.deepEqual(parseRoute('/admin/organizations'), { name: 'admin-orgs' });
  assert.deepEqual(parseRoute('/admin/roles'), { name: 'admin-roles' });
  assert.deepEqual(parseRoute('/admin/audit'), { name: 'admin-audit' });
  assert.equal(parseRoute('/admin/constructor'), null);
  assert.equal(parseRoute('/admin/users/1'), null);
});

test('Einrichtungs-Key: tolerante Eingabe und Anzeige in Gruppen', () => {
  assert.equal(normalizeSetupKey(' abcde fghjk-mnpqr  stvwx yz012 '), 'ABCDEFGHJKMNPQRSTVWXYZ012');
  assert.equal(normalizeSetupKey('o0il'), '0011');
  assert.equal(formatSetupKey('abcdefghjkmnpqrstvwxyz0123456'), 'ABCDE-FGHJK-MNPQR-STVWX-YZ012');
  assert.equal(formatSetupKey('abc'), 'ABC');
  assert.equal(formatSetupKey('abcdef'), 'ABCDE-F');
});

test('Einrichtung: Anfrage je Modus', () => {
  const basics = { instanceName: ' Archiv ', publicUrl: 'https://polder.example.org/', registrationMode: 'closed' };
  assert.deepEqual(setupPayload({ key: 'K', mode: 'new', account: { name: ' Ada ', email: ' a@example.org ', password: 'pw', adminId: 9 }, basics }),
    { setupKey: 'K', password: 'pw', name: 'Ada', email: 'a@example.org', instanceName: 'Archiv', publicUrl: 'https://polder.example.org', registrationMode: 'closed' });
  assert.deepEqual(setupPayload({ key: 'K', mode: 'adopt', account: { adminId: 3, password: 'pw', email: 'x' }, basics: { instanceName: '' } }),
    { setupKey: 'K', password: 'pw', adminId: 3 });
  assert.deepEqual(setupPayload({ key: 'K', mode: 'adopt', account: { adminId: 3, password: 'pw' }, basics: { modules: ['photos', 'drive'] } }),
    { setupKey: 'K', password: 'pw', adminId: 3, modules: ['photos', 'drive'] });
  assert.equal('modules' in setupPayload({ key: 'K', mode: 'adopt', account: { adminId: 3, password: 'pw' }, basics: { modules: [] } }), false);
});

test('Einstellungen: nur Änderungen senden, Geheimnisse nur zum Ersetzen', () => {
  const defs = [
    { key: 'MAIL_FROM', type: 'email', value: 'a@example.org' },
    { key: 'TRASH_RETENTION_DAYS', type: 'int', value: '30' },
    { key: 'CLIENT_BUILD_WINDOWS', type: 'bool', value: '0' },
    { key: 'SMTP_DSN', type: 'secret', secret: true, value: null },
    { key: 'PUBLIC_URL', type: 'url', value: 'https://polder.example.org' },
  ];
  assert.deepEqual(settingsPatch(defs, { MAIL_FROM: ' a@example.org ', TRASH_RETENTION_DAYS: '14', CLIENT_BUILD_WINDOWS: true, SMTP_DSN: '' }),
    { TRASH_RETENTION_DAYS: 14, CLIENT_BUILD_WINDOWS: true });
  assert.deepEqual(settingsPatch(defs, { SMTP_DSN: 'smtp://x', PUBLIC_URL: null }), { SMTP_DSN: 'smtp://x', PUBLIC_URL: null });
  assert.deepEqual(settingsPatch(defs, { SMTP_DSN: null }), { SMTP_DSN: null });
  assert.deepEqual(settingsPatch(defs, { UNBEKANNT: 'x' }), {});
});

test('Konten: Aktionen je Zustand, eigenes Konto geschützt', () => {
  const ids = (u, me = 1) => userActions(u, me).map((a) => a.id);
  assert.deepEqual(ids({ id: 2, status: 'pending', isAdmin: false }), ['activate', 'block']);
  assert.deepEqual(ids({ id: 2, status: 'active', isAdmin: false }), ['block', 'admin']);
  assert.deepEqual(ids({ id: 2, status: 'blocked', isAdmin: false }), ['unblock']);
  assert.deepEqual(ids({ id: 2, status: 'active', isAdmin: true }), ['block', 'unadmin']);
  assert.deepEqual(ids({ id: 1, status: 'active', isAdmin: true }), [], 'sich selbst weder sperren noch herabstufen');
});

test('Client-Downloads vom eigenen Server', () => {
  const sha = 'a'.repeat(64);
  const manifest = { files: [
    { platform: 'windows', file: 'Polder-Setup.exe', sha256: sha, builtAt: '2026-11-01T00:00:00Z', version: '0.1.0' },
    { platform: 'windows', file: 'Polder-Setup-alt.exe', sha256: sha, builtAt: '2026-10-01T00:00:00Z' },
    { platform: 'windows', file: '../etc/passwd', sha256: sha },
    { platform: 'windows', file: 'x.exe', sha256: 'kurz' },
    { platform: 'android', file: 'polder.apk', sha256: sha },
  ] };
  const win = downloadsFor(manifest, 'windows');
  assert.deepEqual(win.map((f) => f.file), ['Polder-Setup.exe', 'Polder-Setup-alt.exe']);
  assert.equal(win[0].url, '/downloads/Polder-Setup.exe');
  assert.equal(downloadsFor(manifest, 'macos').length, 0);
  // macOS-App vom Mac hochgeladen: Adresse der API; fremde Adressen werden nicht übernommen
  const mac = downloadsFor({ files: [{ platform: 'macos', kind: 'desktop', file: 'Polder.pkg', sha256: sha, url: '/api/v1/clients/macos/Polder.pkg' }] }, 'macos');
  assert.equal(mac[0].url, '/api/v1/clients/macos/Polder.pkg');
  assert.equal(downloadsFor({ files: [{ platform: 'macos', file: 'Polder.pkg', sha256: sha, url: 'https://evil.example/x' }] }, 'macos')[0].url, '/downloads/Polder.pkg');
  assert.equal(downloadsFor(null, 'windows').length, 0);
  assert.deepEqual(noticesOf({ notices: { file: 'THIRD_PARTY_NOTICES.txt', sha256: sha } }),
    { file: 'THIRD_PARTY_NOTICES.txt', sha256: sha, url: '/downloads/THIRD_PARTY_NOTICES.txt' });
  assert.equal(noticesOf(manifest), null);
  assert.equal(noticesOf({ notices: { file: '../x.txt', sha256: sha } }), null);
  assert.equal(noticesOf({ notices: { file: '.hidden', sha256: sha } }), null);
  assert.equal(noticesOf({ notices: { file: 'N.txt', sha256: 'kurz' } }), null);
  assert.equal(noticesOf(null), null);
  // Hauptpaket und Agent-Programme je Prozessor getrennt
  const both = { files: [
    { platform: 'macos', kind: 'agent', arch: 'arm64', file: 'polder-agent-darwin-arm64', sha256: sha, builtAt: '2026-11-02T00:00:00Z' },
    { platform: 'macos', kind: 'agent', arch: 'amd64', file: 'polder-agent-darwin-amd64', sha256: sha, builtAt: '2026-11-02T00:00:00Z' },
    { platform: 'macos', kind: 'desktop', arch: 'universal', file: 'Polder.pkg', sha256: sha, url: '/api/v1/clients/macos/Polder.pkg', builtAt: '2026-11-01T00:00:00Z' },
  ] };
  const pd = platformDownloads(both, 'macos');
  assert.equal(pd.main.file, 'Polder.pkg');
  assert.deepEqual(pd.agents.map((f) => f.arch), ['amd64', 'arm64']);
  const onlyAgents = platformDownloads({ files: both.files.slice(0, 2) }, 'macos');
  assert.equal(onlyAgents.main, null);
  assert.equal(onlyAgents.agents.length, 2);
  assert.deepEqual(platformDownloads(null, 'windows'), { main: null, agents: [] });
  assert.equal(shortSha(sha), 'aaaaaaaa…aaaaaaaa');
  assert.equal(agentLinuxCommand('https://polder.example.org/'), 'curl -fsSL https://polder.example.org/agent/install.sh | sudo bash');
});
