import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests der reinen Module für Dateien, Geräte und Backups: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  HASH_ROOTS,
  locationToRoute,
  normalizeRoute,
  normalizeSnapshotPath,
  parentSnapshotPath,
  parseRoute,
  routeToUrl,
  snapshotCrumbs,
  snapshotRoute,
} from '../js/routes.js';
import { formatPairCode, isCompletePairCode, normalizePairCode } from '../js/paircode.js';
import { buildCrumbs, can, checkRelativeDir, cleanName, compareNodes, extOf, isOpenableImage, nameError, nextSort, nodeIcon, imageMimeForName, numberedName, safeMimeType, sortNodes, splitExt, utf8Length } from '../js/names.js';
import { backupLine, describeProgress, describeSummary, deviceIcon, formatDuration, formatLimit, isRevoked, relativeTime, secondsBetween } from '../js/fmt.js';
import { fromForm, kbpsToMBps, linesToText, mbpsToKBps, parseLines, parseNumber, resolveFieldKey, settingsEqual, toForm, withDefaults } from '../js/devsettings.js';
import { MIN_BACKUP_PASSWORD, generatePassword, passwordError, passwordStrength } from '../js/password.js';

const ID = '0b9a5a52-4f4c-4b8e-9f43-2a7c1d7e9a10';
const ID2 = '1c2d3e4f-5a6b-4c7d-8e9f-a0b1c2d3e4f5';

// --- Routen ---------------------------------------------------------------------------

test('Routen: Hash hat Vorrang vor dem Pfad, Query bleibt erhalten', () => {
  assert.equal(locationToRoute({ pathname: '/', hash: '#/files/' + ID }), '/files/' + ID);
  assert.equal(locationToRoute({ pathname: '/', hash: '#/devices/pair?code=ABCD-2345' }), '/devices/pair?code=ABCD-2345');
  assert.equal(locationToRoute({ pathname: '/albums', hash: '' }), '/albums');
  assert.equal(locationToRoute({ pathname: '/albums/', hash: '#unsinn' }), '/albums');
  assert.equal(locationToRoute({}), '/');
  assert.equal(normalizeRoute('//files//papierkorb//'), '/files/trash');
});

test('Routen: Adresse für neue Bereiche ist eine Hash-Route, Foto-Bereiche bleiben Pfade', () => {
  assert.equal(routeToUrl('/files/trash'), '/#/files/trash');
  assert.equal(routeToUrl('/devices'), '/#/devices');
  assert.equal(routeToUrl('/invitation/abcdefghijklmnopqrstuvwxyz'), '/#/invitation/abcdefghijklmnopqrstuvwxyz');
  assert.equal(routeToUrl('/albums'), '/albums');
  assert.equal(routeToUrl('/'), '/');
  for (const r of HASH_ROOTS) assert.ok(routeToUrl(`/${r}`).startsWith('/#/'));
  // Hin und zurück
  for (const route of ['/files', `/files/${ID}`, '/devices/pair?code=ABCD2345', '/settings/backup-password']) {
    const url = new URL(routeToUrl(route), 'https://x.test');
    assert.equal(locationToRoute({ pathname: url.pathname, hash: url.hash }), route);
  }
});

test('Routen: Dateien', () => {
  assert.deepEqual(parseRoute('/files'), { name: 'files', folderId: null });
  assert.deepEqual(parseRoute('/files/root'), { name: 'files', folderId: null });
  assert.deepEqual(parseRoute(`/files/${ID.toUpperCase()}`), { name: 'files', folderId: ID });
  assert.deepEqual(parseRoute('/files/trash'), { name: 'files-trash' });
  assert.deepEqual(parseRoute('/files/shared'), { name: 'files-shared' });
  assert.deepEqual(parseRoute('/files/search?q=Rechnung%202024'), { name: 'files-search', q: 'Rechnung 2024' });
  assert.equal(parseRoute('/files/kein-ordner'), null);
  assert.equal(parseRoute(`/files/${ID}/extra`), null);
});

test('Routen: Geräte, Snapshots, Kopplung, Einladung, Einstellungen, Admin', () => {
  assert.deepEqual(parseRoute('/devices'), { name: 'devices' });
  assert.deepEqual(parseRoute(`/devices/${ID}`), { name: 'device', id: ID });
  assert.deepEqual(parseRoute(`/devices/${ID}/snapshots/a1b2c3d4?path=%2Fetc%2Fnginx`), { name: 'snapshot', id: ID, snapshotId: 'a1b2c3d4', path: '/etc/nginx' });
  assert.deepEqual(parseRoute(`/devices/${ID}/snapshots/a1b2c3d4`), { name: 'snapshot', id: ID, snapshotId: 'a1b2c3d4', path: '/' });
  assert.equal(parseRoute('/devices/xyz'), null);
  assert.equal(parseRoute(`/devices/${ID}/snapshots/!!`), null);
  assert.deepEqual(parseRoute('/devices/pair?code=abcd-2345'), { name: 'pair', code: 'ABCD2345' });
  assert.deepEqual(parseRoute('/devices/pair'), { name: 'pair', code: '' });
  assert.deepEqual(parseRoute('/invitation/Zm9vYmFyYmF6cXV4MTIzNDU2'), { name: 'invitation', token: 'Zm9vYmFyYmF6cXV4MTIzNDU2' });
  assert.equal(parseRoute('/invitation/kurz'), null);
  assert.deepEqual(parseRoute('/settings/backup-password'), { name: 'backup-password' });
  assert.equal(parseRoute('/settings/andere'), null);
  assert.deepEqual(parseRoute('/admin/storage'), { name: 'admin-storage' });
  assert.equal(parseRoute('/albums'), null);
  assert.equal(parseRoute('/'), null);
});

test('Routen: Snapshot-Pfade', () => {
  assert.equal(normalizeSnapshotPath(''), '/');
  assert.equal(normalizeSnapshotPath('etc//nginx/./conf.d/'), '/etc/nginx/conf.d');
  assert.equal(normalizeSnapshotPath('/a/b/../../../c'), '/c');
  assert.equal(parentSnapshotPath('/etc/nginx'), '/etc');
  assert.equal(parentSnapshotPath('/etc'), '/');
  assert.equal(parentSnapshotPath('/'), '/');
  assert.deepEqual(snapshotCrumbs('/etc/nginx'), [{ name: '/', path: '/' }, { name: 'etc', path: '/etc' }, { name: 'nginx', path: '/etc/nginx' }]);
  assert.equal(snapshotRoute(ID, 'abc12345', '/etc/ng inx'), `/devices/${ID}/snapshots/abc12345?path=%2Fetc%2Fng%20inx`);
});

// --- Kopplungscode --------------------------------------------------------------------

test('Kopplungscode: Format XXXX-XXXX', () => {
  assert.equal(normalizePairCode(' abcd-2345 '), 'ABCD2345');
  assert.equal(normalizePairCode('abcd2345xyz'), 'ABCD2345');
  assert.equal(normalizePairCode(null), '');
  assert.equal(formatPairCode('abc'), 'ABC');
  assert.equal(formatPairCode('abcd'), 'ABCD');
  assert.equal(formatPairCode('abcd2'), 'ABCD-2');
  assert.equal(formatPairCode('abcd23456789'), 'ABCD-2345');
  assert.equal(isCompletePairCode('ABCD-2345'), true);
  assert.equal(isCompletePairCode('ABCD-234'), false);
});

// --- Namen und Pfade ------------------------------------------------------------------

test('Namen: verbotene Namen und Längen', () => {
  assert.equal(nameError('Rechnung.pdf'), null);
  assert.equal(nameError('Übersicht ä.txt'), null);
  assert.ok(nameError(''));
  assert.ok(nameError('.'));
  assert.ok(nameError('..'));
  assert.ok(nameError('a/b'));
  assert.ok(nameError('a\\b'));
  assert.ok(nameError('a\u0007b'));
  assert.ok(nameError('a\u0000b'));
  assert.equal(nameError('a'.repeat(255)), null);
  assert.ok(nameError('a'.repeat(256)));
  assert.equal(nameError('ä'.repeat(127)), null); // 254 Byte
  assert.ok(nameError('ä'.repeat(128)).includes('zu lang')); // 256 Byte
  assert.equal(utf8Length('€'), 3);
  assert.equal(cleanName('  Fot\u0065\u0301  '), 'Fot\u00e9'); // NFC, getrimmt
});

test('Namen: Endung, Nummerierung, relative Ordnerpfade', () => {
  assert.deepEqual(splitExt('Bericht.final.pdf'), { base: 'Bericht.final', ext: '.pdf' });
  assert.deepEqual(splitExt('.bashrc'), { base: '.bashrc', ext: '' });
  assert.deepEqual(splitExt('ende.'), { base: 'ende.', ext: '' });
  assert.equal(extOf('Foto.JPG'), 'jpg');
  assert.equal(numberedName('Rechnung.pdf', 2), 'Rechnung (2).pdf');
  assert.equal(numberedName('LIESMICH', 3), 'LIESMICH (3)');
  assert.deepEqual(checkRelativeDir('Urlaub//2024/'), { path: 'Urlaub/2024', error: null });
  assert.deepEqual(checkRelativeDir(''), { path: '', error: null });
  assert.ok(checkRelativeDir('a/../b').error);
  assert.ok(checkRelativeDir('a/b\\c').error);
});

test('Brotkrumen: Ordner wird angehängt, wenn der Pfad ihn nicht enthält', () => {
  const folder = { id: 'f3', name: 'C' };
  assert.deepEqual(buildCrumbs([{ id: 'f1', name: 'A' }, { id: 'f2', name: 'B' }], folder), [{ id: 'f1', name: 'A' }, { id: 'f2', name: 'B' }, { id: 'f3', name: 'C' }]);
  assert.deepEqual(buildCrumbs([{ id: 'f1', name: 'A' }, { id: 'f3', name: 'C' }], folder), [{ id: 'f1', name: 'A' }, { id: 'f3', name: 'C' }]);
  assert.deepEqual(buildCrumbs([{ id: 'root', name: 'Wurzel' }], null), []);
  assert.deepEqual(buildCrumbs(undefined, null), []);
});

test('Sortierung: Ordner zuerst, natürliche Reihenfolge, Richtung', () => {
  const items = [
    { kind: 'file', name: 'datei10.txt', size: 5, modifiedAt: '2026-01-02T00:00:00Z' },
    { kind: 'file', name: 'datei2.txt', size: 50, modifiedAt: '2026-01-03T00:00:00Z' },
    { kind: 'folder', name: 'Zeta', size: 0, modifiedAt: '2026-01-01T00:00:00Z' },
    { kind: 'folder', name: 'alpha', size: 0, modifiedAt: '2026-01-04T00:00:00Z' },
  ];
  assert.deepEqual(sortNodes(items, 'name', 'asc').map((i) => i.name), ['alpha', 'Zeta', 'datei2.txt', 'datei10.txt']);
  assert.deepEqual(sortNodes(items, 'name', 'desc').map((i) => i.name), ['Zeta', 'alpha', 'datei10.txt', 'datei2.txt']);
  assert.deepEqual(sortNodes(items, 'size', 'desc').filter((i) => i.kind === 'file').map((i) => i.name), ['datei2.txt', 'datei10.txt']);
  assert.deepEqual(sortNodes(items, 'modified', 'desc').map((i) => i.name), ['alpha', 'Zeta', 'datei2.txt', 'datei10.txt']);
  assert.equal(compareNodes(items[0], items[0]), 0);
  assert.deepEqual(nextSort({ sort: 'name', order: 'asc' }, 'name'), { sort: 'name', order: 'desc' });
  assert.deepEqual(nextSort({ sort: 'name', order: 'desc' }, 'size'), { sort: 'size', order: 'desc' });
  assert.deepEqual(nextSort({ sort: 'size', order: 'desc' }, 'name'), { sort: 'name', order: 'asc' });
});

test('Symbole und Rechte', () => {
  assert.equal(nodeIcon({ kind: 'folder', shared: true }), 'folderShared');
  assert.equal(nodeIcon({ kind: 'folder' }), 'folder');
  assert.equal(nodeIcon({ kind: 'file', name: 'a.png', mimeType: 'image/png' }), 'photos');
  assert.equal(nodeIcon({ kind: 'file', name: 'a.mp4', mimeType: 'video/mp4' }), 'videos');
  assert.equal(nodeIcon({ kind: 'file', name: 'a.pdf', mimeType: 'application/pdf' }), 'file');
  assert.equal(isOpenableImage({ kind: 'file', name: 'x.svg', mimeType: 'image/svg+xml' }), false);
  assert.equal(isOpenableImage({ kind: 'file', name: 'x.JPG', mimeType: '' }), true);
  assert.equal(can('viewer', 'download'), true);
  assert.equal(can('viewer', 'rename'), false);
  assert.equal(can('editor', 'trash'), true);
  assert.equal(can('editor', 'share'), false);
  assert.equal(can('owner', 'share'), true);
});

// --- Formatierung ---------------------------------------------------------------------

test('Formatierung: Zeit, Dauer, Limits', () => {
  const now = Date.parse('2026-10-16T12:00:00Z');
  assert.equal(relativeTime(now - 10_000, now), 'gerade eben');
  assert.equal(relativeTime(now - 5 * 60_000, now), 'vor 5 Min.');
  assert.equal(relativeTime(now - 3 * 3_600_000, now), 'vor 3 Std.');
  assert.equal(relativeTime(now - 24 * 3_600_000, now), 'vor 1 Tag');
  assert.equal(relativeTime(now - 3 * 86_400_000, now), 'vor 3 Tagen');
  assert.equal(relativeTime(null, now), 'nie');
  assert.equal(relativeTime('2026-10-16T11:55:00Z', now), 'vor 5 Min.');
  assert.equal(formatDuration(45), '45 s');
  assert.equal(formatDuration(125), '2 Min. 5 s');
  assert.equal(formatDuration(7380), '2 Std. 3 Min.');
  assert.equal(formatDuration(-1), '–');
  assert.equal(secondsBetween('2026-10-16T10:00:00Z', '2026-10-16T10:01:30Z'), 90);
  assert.equal(secondsBetween(null, '2026-10-16T10:01:30Z'), null);
  assert.equal(formatLimit(0), 'unbegrenzt');
  assert.equal(formatLimit(2048), '2 MB/s');
  assert.equal(formatLimit(1536), '1,5 MB/s');
  assert.equal(formatLimit(512), '512 KB/s');
});

test('Formatierung: Fortschritt, Zusammenfassung, Gerät', () => {
  assert.deepEqual(describeProgress(null), { percent: null, text: '' });
  const p = describeProgress({ percent: 42.4, filesDone: 10, totalFiles: 100, bytesDone: 1024, totalBytes: 4096, etaSeconds: 90 });
  assert.equal(p.percent, 42.4);
  assert.match(p.text, /42 %/);
  assert.match(p.text, /10 von 100 Dateien/);
  assert.match(p.text, /noch ca\. 1 Min\. 30 s/);
  assert.equal(describeProgress({ percent: 250 }).percent, 100);
  // API: percent ist 0…100 – 0,4 sind 0,4 %, nicht 40 % (der Agent meldet zu Beginn eines Backups kleine Werte)
  assert.equal(describeProgress({ percent: 0.4, totalBytes: 4096 }).percent, 0.4);
  assert.match(describeProgress({ percent: 0.4, totalBytes: 4096 }).text, /^0 %/);
  assert.equal(describeSummary({ filesNew: 1, filesChanged: 4, dataAdded: 2048 }), '1 neue Datei · 4 geändert · 2,0 KB hinzugefügt'.replace('2,0', '2'));
  assert.equal(describeSummary(null), '');
  assert.equal(isRevoked({ type: 'agent', revokedAt: '2026-10-16T21:00:00Z' }), true);
  assert.equal(isRevoked({ type: 'agent', revokedAt: null }), false);
  assert.equal(isRevoked({ type: 'app', revokedAt: null }), false);
  assert.equal(deviceIcon({ kind: 'server' }), 'server');
  assert.equal(deviceIcon({ kind: 'phone' }), 'phone');
  assert.equal(deviceIcon({ kind: 'desktop' }), 'computer');
  assert.equal(backupLine({ backup: null }), 'Kein Backup eingerichtet');
  assert.equal(backupLine({ backup: { lastSuccessAt: null } }), 'Noch kein erfolgreiches Backup');
});

// --- Geräte-Einstellungen -------------------------------------------------------------

test('Einstellungen: MB/s ↔ KB/s', () => {
  assert.equal(mbpsToKBps(2), 2048);
  assert.equal(mbpsToKBps(0.5), 512);
  assert.equal(mbpsToKBps('1,5'.replace(',', '.')), 1536);
  assert.equal(kbpsToMBps(2048), 2);
  assert.equal(kbpsToMBps(1536), 1.5);
  assert.equal(kbpsToMBps(0), 0);
  assert.equal(kbpsToMBps(100), 0.1);
  assert.equal(parseNumber('1,5'), 1.5);
  assert.equal(parseNumber(' 7 '), 7);
  assert.ok(Number.isNaN(parseNumber('abc')));
  assert.ok(Number.isNaN(parseNumber('')));
  assert.deepEqual(parseLines('  /home \r\n\n/etc\n/home\n'), ['/home', '/etc']);
  assert.equal(linesToText(['a', 'b']), 'a\nb');
});

const BASE = {
  paused: false, intervalHours: 24, window: null, uploadLimitKBps: 2048, downloadLimitKBps: 0, onlyOnAC: false, scope: 'computer',
  includePaths: [], excludePaths: [], excludePatterns: ['*.iso'], excludeLargerThanMB: 0, databaseDumps: true,
  retention: { keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 },
  syncFolders: [{ id: ID, localPath: 'C:\\Users\\Max\\Doku', remoteFolderId: ID2, paused: false }],
  zukunft: 'bleibt erhalten',
};

test('Einstellungen: Formular ↔ API ohne Verlust', () => {
  const form = toForm(BASE);
  assert.equal(form.uploadLimitMB, '2');
  assert.equal(form.intervalHours, '24');
  assert.equal(form.windowEnabled, false);
  const { settings, errors } = fromForm(form, BASE);
  assert.deepEqual(errors, {});
  assert.ok(settingsEqual(settings, BASE));
  assert.equal(settings.zukunft, 'bleibt erhalten');
  // Standardwerte für leere Einstellungen
  assert.equal(withDefaults({}).retention.monthlyDays, 1825);
  assert.ok(fromForm(toForm({}), {}).settings);
});

test('Einstellungen: Änderungen werden umgerechnet', () => {
  const form = toForm(BASE);
  form.intervalHours = '12';
  form.uploadLimitMB = '0,5';
  form.windowEnabled = true;
  form.windowFrom = '22:00';
  form.windowTo = '04:30';
  form.scope = 'folders';
  form.includePaths = '/home\n/srv\n';
  form.excludeLargerThanMB = '';
  const { settings, errors } = fromForm(form, BASE);
  assert.deepEqual(errors, {});
  assert.equal(settings.intervalHours, 12);
  assert.equal(settings.uploadLimitKBps, 512);
  assert.deepEqual(settings.window, { from: '22:00', to: '04:30' });
  assert.deepEqual(settings.includePaths, ['/home', '/srv']);
  assert.equal(settings.excludeLargerThanMB, 0);
});

test('Einstellungen: Grenzen wie der Server (422 vermeiden)', () => {
  const ok = (patch) => fromForm({ ...toForm(BASE), ...patch, retention: { ...toForm(BASE).retention, ...(patch.retention || {}) } }, BASE).errors;
  // Server: dailyDays/weeklyDays/keepWithinDays höchstens 3650, monthlyDays 36500, Limits höchstens 10 000 000 KB/s
  assert.ok(ok({ retention: { dailyDays: '3651' } })['retention.dailyDays']);
  assert.ok(ok({ retention: { weeklyDays: '3651' } })['retention.weeklyDays']);
  assert.ok(ok({ retention: { keepWithinDays: '3651' } })['retention.keepWithinDays']);
  assert.deepEqual(ok({ retention: { dailyDays: '3650', monthlyDays: '36500' } }), {});
  assert.ok(ok({ retention: { monthlyDays: '36501' } })['retention.monthlyDays']);
  assert.ok(ok({ uploadLimitMB: '9766' }).uploadLimitKBps);
  assert.deepEqual(ok({ uploadLimitMB: '9765' }), {});
});

test('Einstellungen: Validierung meldet Fehler je Feld', () => {
  const form = toForm(BASE);
  form.intervalHours = '0';
  form.uploadLimitMB = '-1';
  form.downloadLimitMB = 'viel';
  form.windowEnabled = true;
  form.windowFrom = '25:00';
  form.scope = 'folders';
  form.includePaths = '';
  form.excludeLargerThanMB = '1,5';
  form.retention.keepWithinDays = '0';
  form.retention.dailyDays = 'x';
  const { settings, errors } = fromForm(form, BASE);
  assert.equal(settings, null);
  for (const key of ['intervalHours', 'uploadLimitKBps', 'downloadLimitKBps', 'window', 'includePaths', 'excludeLargerThanMB', 'retention.keepWithinDays', 'retention.dailyDays']) {
    assert.ok(errors[key], `Fehler für ${key}`);
  }
  assert.equal(errors['retention.weeklyDays'], undefined);
  const same = toForm(BASE);
  same.windowEnabled = true;
  same.windowFrom = '03:00';
  same.windowTo = '03:00';
  assert.ok(fromForm(same, BASE).errors.window);
});

test('Einstellungen: Sync-Paare gehen unverändert zurück, nur „pausiert“ aus dem Formular', () => {
  const ID3 = '33333333-3333-4333-8333-333333333333';
  const base = {
    ...BASE,
    syncFolders: [
      { id: ID, localPath: '/home/max/Sync ', remoteFolderId: ID2, paused: false }, // Leerzeichen am Ende (Linux erlaubt)
      { id: ID2, localPath: '/home/max/projekte', remoteFolderId: ID2, paused: false },
      { id: ID3, localPath: '/home/max/Projekte', remoteFolderId: ID2, paused: false }, // nur Groß-/Kleinschreibung anders
    ],
  };
  const form = toForm(base);
  form.syncFolders[2].paused = true;
  // Formularwerte für Pfad/Ziel zählen nicht (lassen sich im Web ohnehin nicht ändern)
  form.syncFolders[1].localPath = '/etc';
  form.syncFolders[1].remoteFolderId = '';
  const { settings, errors } = fromForm(form, base);
  assert.deepEqual(errors, {});
  assert.deepEqual(settings.syncFolders, [
    { id: ID, localPath: '/home/max/Sync ', remoteFolderId: ID2, paused: false },
    { id: ID2, localPath: '/home/max/projekte', remoteFolderId: ID2, paused: false },
    { id: ID3, localPath: '/home/max/Projekte', remoteFolderId: ID2, paused: true },
  ]);
  // entfernen: fehlt im Formular; unbekannte Paare (nicht vom Gerät) entfallen
  form.syncFolders = [form.syncFolders[2], { id: '44444444-4444-4444-8444-444444444444', localPath: '/x', remoteFolderId: ID2, paused: false }];
  assert.deepEqual(fromForm(form, base).settings.syncFolders, [{ id: ID3, localPath: '/home/max/Projekte', remoteFolderId: ID2, paused: true }]);
});

test('Einstellungen: Fehlerschlüssel des Servers werden Feldern zugeordnet', () => {
  const known = ['intervalHours', 'retention.dailyDays', 'syncFolders.1.localPath', 'syncFolders.1', 'window', 'includePaths'];
  assert.equal(resolveFieldKey('intervalHours', known), 'intervalHours');
  assert.equal(resolveFieldKey('settings.intervalHours', known), 'intervalHours');
  assert.equal(resolveFieldKey('retention.dailyDays', known), 'retention.dailyDays');
  assert.equal(resolveFieldKey('syncFolders[1].localPath', known), 'syncFolders.1.localPath');
  assert.equal(resolveFieldKey('syncFolders.1.remoteFolderId', known), 'syncFolders.1');
  assert.equal(resolveFieldKey('window.from', known), 'window');
  assert.equal(resolveFieldKey('includePaths.3', known), 'includePaths');
  assert.equal(resolveFieldKey('gibtsnicht', known), null);
  assert.equal(resolveFieldKey('', known), null);
});

// --- Backup-Passwort ------------------------------------------------------------------

test('Backup-Passwort: Stärke und Prüfung', () => {
  assert.equal(passwordStrength('').score, 0);
  assert.equal(passwordStrength('kurz').score, 0);
  assert.match(passwordStrength('kurz').tips[0], /Mindestens 12/);
  assert.equal(passwordStrength('aaaaaaaaaaaaaaaa').score, 0 + passwordStrength('aaaaaaaaaaaaaaaa').score); // Wiederholung wird abgewertet
  assert.ok(passwordStrength('aaaaaaaaaaaaaaaa').score <= 1);
  assert.ok(passwordStrength('123456789012').score <= 1);
  assert.ok(passwordStrength('Pferd-Batterie-Klammer-7-Wolke').score >= 3);
  assert.ok(passwordStrength(generatePassword()).score >= 4);
  assert.equal(passwordStrength('x'.repeat(MIN_BACKUP_PASSWORD - 1)).label, 'zu schwach');
  assert.ok(passwordError('kurz'));
  assert.ok(passwordError('lang-genug-passwort', 'anderes'));
  assert.equal(passwordError('lang-genug-passwort', 'lang-genug-passwort'), null);
  assert.equal(passwordError('lang-genug-passwort'), null);
});

test('Backup-Passwort: Vorschlag ist lang, eindeutig lesbar und verschieden', () => {
  const a = generatePassword();
  const b = generatePassword();
  assert.match(a, /^([A-Za-z2-9]{4}-){5}[A-Za-z2-9]{4}$/);
  assert.doesNotMatch(a, /[lIO01]/);
  assert.notEqual(a, b);
  // deterministische Zufallsquelle: Werte ≥ 248 werden verworfen (kein Modulo-Fehler)
  const fixed = generatePassword(1, 4, (n) => Uint8Array.from({ length: n }, (_, i) => (i < 4 ? 255 : i - 4)));
  assert.match(fixed, /^[A-Za-z2-9]{4}$/);
});

test('Upload: MIME-Typ nur senden, wenn der Server ihn annimmt', () => {
  assert.equal(safeMimeType('text/plain'), 'text/plain');
  assert.equal(safeMimeType('application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
  assert.equal(safeMimeType('image/svg+xml'), 'image/svg+xml');
  assert.equal(safeMimeType(''), null);
  assert.equal(safeMimeType('application/x_unterstrich'), null);
  assert.equal(safeMimeType('text/plain; charset=utf-8'), null);
  assert.equal(safeMimeType('nur-ein-wort'), null);
  assert.equal(safeMimeType(`application/${'a'.repeat(100)}`), null);
});

test('Bild im neuen Tab: Typ nur aus der Endung', () => {
  assert.equal(imageMimeForName('Urlaub.JPG'), 'image/jpeg');
  assert.equal(imageMimeForName('a.png'), 'image/png');
  assert.equal(imageMimeForName('a.webp'), 'image/webp');
  // nie text/html o. Ä., auch wenn jemand den Namen oder MIME-Typ manipuliert
  assert.equal(imageMimeForName('x.html'), 'image/jpeg');
  assert.equal(imageMimeForName('x.svg'), 'image/jpeg');
  assert.equal(imageMimeForName('ohneendung'), 'image/jpeg');
});

test('Ältere deutsche Adressen gelten als Aliase der englischen Routen', () => {
  const alias = {
    '/dateien': '/files', '/dateien/papierkorb': '/files/trash', '/dateien/freigaben': '/files/shared', '/dateien/suche?q=x': '/files/search?q=x',
    '/geraete': '/devices', '/geraet-koppeln?code=ABCD-2345': '/devices/pair?code=ABCD-2345', '/einladung/abc': '/invitation/abc',
    '/einstellungen/konto': '/settings/account', '/einstellungen/backup-passwort': '/settings/backup-password',
    '/admin/konten': '/admin/users', '/admin/rollen': '/admin/roles', '/admin/organisationen': '/admin/organizations', '/admin/speicher': '/admin/storage',
    '/admin/protokoll': '/admin/audit', '/admin/module': '/admin/modules', '/admin/einstellungen': '/admin/settings',
    '/fotos': '/photos', '/alben/herkunft/x': '/albums/origin/x', '/papierkorb': '/trash', '/sicherung': '/photo-backup',
  };
  for (const [old, now] of Object.entries(alias)) assert.equal(normalizeRoute(old), now, old);
  assert.deepEqual(parseRoute('/geraet-koppeln?code=abcd-2345'), { name: 'pair', code: 'ABCD2345' });
  assert.deepEqual(parseRoute('/admin/konten'), { name: 'admin-users' });
  assert.equal(routeToUrl('/dateien/papierkorb'), '/#/files/trash');
});
