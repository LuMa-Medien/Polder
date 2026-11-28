import test from 'node:test';
import assert from 'node:assert/strict';
import { setLanguage } from '../frontend/js/i18n/index.js';

setLanguage('de');
import * as m from '../frontend/js/restore-model.js';

test('Pfade', () => {
  assert.equal(m.normalizePath('C/Users//Max/'), '/C/Users/Max');
  assert.equal(m.normalizePath(''), '/');
  assert.equal(m.parentPath('/C/Users/Max'), '/C/Users');
  assert.equal(m.parentPath('/C'), '/');
  assert.equal(m.parentPath('/'), '/');
  assert.ok(m.isInside('/C/Users/Max', '/C/Users'));
  assert.ok(m.isInside('/C/Users', '/C/Users'));
  assert.ok(!m.isInside('/C/UsersX', '/C/Users'));
  assert.ok(m.isInside('/x', '/'));
});

test('displayPath und Brotkrumen für Windows', () => {
  assert.equal(m.displayPath('/C/Users/Max', 'windows'), 'C:\\Users\\Max');
  assert.equal(m.displayPath('/C', 'windows'), 'C:\\');
  assert.equal(m.displayPath('/', 'windows'), 'Alle Laufwerke');
  assert.equal(m.displayPath('/c/x', 'windows'), 'C:\\x');
  assert.equal(m.displayPath('/Users/max', 'macos'), '/Users/max');
  assert.deepEqual(m.crumbs('/C/Users', 'windows'), [
    { name: 'Sicherung', path: '/' },
    { name: 'C:', path: '/C' },
    { name: 'Users', path: '/C/Users' },
  ]);
  assert.deepEqual(m.crumbs('/', 'linux', 'Alles'), [{ name: 'Alles', path: '/' }]);
  assert.equal(m.entryLabel({ name: 'c' }, 'windows', true), 'Laufwerk C:');
  assert.equal(m.entryLabel({ name: 'Users' }, 'windows', false), 'Users');
  assert.equal(m.entryLabel({ name: 'c' }, 'linux', true), 'c');
});

const snaps = [
  { id: 'a'.repeat(64), time: '2026-10-14T08:00:00Z' },
  { id: 'b'.repeat(64), time: '2026-10-16T21:30:00Z' },
  { id: 'c'.repeat(64), time: '2026-10-16T05:00:00Z' },
  { id: 'd'.repeat(64), time: '2026-09-30T23:30:00Z' },
];

test('Snapshots sortieren und nach Tag gruppieren', () => {
  assert.deepEqual(m.sortSnapshots(snaps).map((s) => s.id[0]), ['b', 'c', 'a', 'd']);
  const g = m.groupByDay(snaps, 'Europe/Berlin');
  assert.deepEqual([...g.keys()], ['2026-10-16', '2026-10-14', '2026-10-01']); // 23:30 UTC = 01:30 am 1.10. in Berlin
  assert.equal(g.get('2026-10-16').length, 2);
  assert.equal(g.get('2026-10-16')[0].id[0], 'b');
  assert.equal(m.dayKey('kaputt'), '');
});

test('Monatsraster', () => {
  const days = new Set(['2026-10-14', '2026-10-16']);
  const weeks = m.buildMonth(2026, 9, days); // Oktober 2026 beginnt an einem Donnerstag
  assert.equal(weeks.length, 5);
  assert.ok(weeks.every((w) => w.length === 7));
  assert.equal(weeks[0][0].key, '2026-09-28'); // Montag
  assert.equal(weeks[0][0].inMonth, false);
  assert.equal(weeks[0][3].key, '2026-10-01');
  assert.equal(weeks[0][3].inMonth, true);
  const flat = weeks.flat();
  assert.deepEqual(flat.filter((c) => c.has).map((c) => c.key), ['2026-10-14', '2026-10-16']);
  assert.equal(flat.filter((c) => c.inMonth).length, 31);
  // Februar 2027 beginnt an einem Montag und hat 28 Tage: genau 4 Wochen
  assert.equal(m.buildMonth(2027, 1).length, 4);
  // Sonntag am Monatsanfang: 6 Wochen möglich (März 2026 beginnt am Sonntag)
  assert.equal(m.buildMonth(2026, 2)[0][6].key, '2026-03-01');
});

test('Monate verschieben', () => {
  assert.deepEqual(m.shiftMonth({ year: 2026, month0: 0 }, -1), { year: 2025, month0: 11 });
  assert.deepEqual(m.shiftMonth({ year: 2026, month0: 11 }, 1), { year: 2027, month0: 0 });
  assert.deepEqual(m.shiftMonth({ year: 2026, month0: 5 }, 14), { year: 2027, month0: 7 });
  assert.deepEqual(m.monthOf('2026-10-16'), { year: 2026, month0: 9 });
  assert.equal(m.monthTitle(2026, 9), 'Oktober 2026');
});

test('Auswahl: Ordner ersetzt Untereinträge, Unterelemente eines gewählten Ordners sind abgedeckt', () => {
  const s = new m.Selection();
  assert.ok(s.add({ path: '/C/Users/Max/Dokumente/a.txt', name: 'a.txt', type: 'file' }));
  assert.ok(s.add({ path: '/C/Users/Max/Bilder', name: 'Bilder', type: 'dir' }));
  assert.equal(s.size, 2);
  // Elternordner wählen → Datei darunter entfällt
  assert.ok(s.add({ path: '/C/Users/Max/Dokumente', name: 'Dokumente', type: 'dir' }));
  assert.deepEqual(s.paths(), ['/C/Users/Max/Bilder', '/C/Users/Max/Dokumente']);
  // Unter einem gewählten Ordner kann man nichts zusätzlich wählen
  assert.equal(s.add({ path: '/C/Users/Max/Dokumente/b.txt', name: 'b.txt', type: 'file' }), false);
  assert.ok(s.covers('/C/Users/Max/Dokumente/x/y'));
  assert.ok(s.coveredByParent('/C/Users/Max/Dokumente/x'));
  assert.ok(!s.coveredByParent('/C/Users/Max/Dokumente'));
  assert.ok(!s.covers('/C/Users/Max/Musik'));
  assert.ok(s.has('/C/Users/Max/Bilder'));
  // Geschwister mit gleichem Präfix werden nicht verwechselt
  assert.ok(s.add({ path: '/C/Users/Max/Bilder2', name: 'Bilder2', type: 'dir' }));
  assert.equal(s.size, 3);
  // toggle
  assert.equal(s.toggle({ path: '/C/Users/Max/Bilder', name: 'Bilder', type: 'dir' }), false);
  assert.ok(!s.has('/C/Users/Max/Bilder'));
  assert.equal(s.toggle({ path: '/C/Users/Max/Bilder', name: 'Bilder', type: 'dir' }), true);
  assert.ok(s.remove('/C/Users/Max/Bilder'));
  assert.ok(!s.remove('/gibt/es/nicht'));
  s.clear();
  assert.equal(s.size, 0);
  assert.deepEqual(s.list(), []);
});

const base = { deviceId: 'dev-1', currentDeviceId: 'dev-1', snapshotId: 'f'.repeat(64), paths: ['/C/Users/Max'], toOriginal: false, target: 'D:\\Wiederhergestellt ', overwrite: 'if-changed' };

test('Wiederherstellungsanfrage: Erfolg', () => {
  const r = m.buildRestoreRequest(base);
  assert.equal(r.ok, true);
  assert.deepEqual(r.body, { deviceId: '', snapshotId: 'f'.repeat(64), paths: ['/C/Users/Max'], toOriginal: false, overwrite: 'if-changed', target: 'D:\\Wiederhergestellt' });
  // anderes Gerät → ID bleibt
  const o = m.buildRestoreRequest({ ...base, deviceId: 'dev-2' });
  assert.equal(o.body.deviceId, 'dev-2');
  // Originalort: target entfällt
  const r2 = m.buildRestoreRequest({ ...base, toOriginal: true, target: '' });
  assert.equal(r2.ok, true);
  assert.equal('target' in r2.body, false);
  assert.equal(r2.body.toOriginal, true);
  // Pfade normalisiert; Wurzel = alles
  assert.deepEqual(m.buildRestoreRequest({ ...base, paths: ['C/Users/'] }).body.paths, ['/C/Users']);
  assert.deepEqual(m.buildRestoreRequest({ ...base, paths: ['/'] }).body.paths, []);
  assert.deepEqual(m.buildRestoreRequest({ ...base, paths: [] }).body.paths, []);
});

test('Wiederherstellungsanfrage: Fehler', () => {
  assert.match(m.buildRestoreRequest({ ...base, deviceId: '' }).error, /Gerät/);
  assert.match(m.buildRestoreRequest({ ...base, snapshotId: '' }).error, /Zeitpunkt/);
  assert.match(m.buildRestoreRequest({ ...base, target: '  ' }).error, /Zielordner/);
  assert.match(m.buildRestoreRequest({ ...base, toOriginal: true, paths: [] }).error, /auswählen/);
  assert.match(m.buildRestoreRequest({ ...base, toOriginal: true, paths: ['/'] }).error, /auswählen/);
  assert.match(m.buildRestoreRequest({ ...base, overwrite: 'rename' }).error, /Überschreib/);
});

test('Auswahltexte und Geräte', () => {
  assert.equal(m.describePaths([], 'windows'), 'die gesamte Sicherung');
  assert.equal(m.describePaths(['/C/A', '/C/B'], 'windows'), 'C:\\A, C:\\B');
  assert.equal(m.describePaths(['/a', '/b', '/c', '/d', '/e'], 'linux'), '/a, /b, /c und 2 weitere');
  const devices = [
    { id: 'x', name: 'Zeta', backup: { repoId: 'r' } },
    { id: 'me', name: 'Mein PC', backup: { repoId: 'r2' } },
    { id: 'old', name: 'Alt', backup: { repoId: 'r3' }, revokedAt: '2026-01-01T00:00:00Z' },
    { id: 'y', name: 'Alpha', backup: null },
  ];
  const s = m.sortDevices(devices, 'me');
  assert.deepEqual(s.map((d) => d.id), ['me', 'y', 'x', 'old']);
  assert.ok(s[0].current && s[0].restorable);
  assert.ok(!s[1].restorable);
  assert.deepEqual(m.OVERWRITE_OPTIONS.map((o) => o.value), ['if-changed', 'if-newer', 'always', 'never']);
});
