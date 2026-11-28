import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests der Datenbank-Sicherungen: Gruppieren, Pfade, Datei- und Datenbank-Snapshots unterscheiden: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  countKinds, dbSnapshotFolder, dbSnapshotInfo, dumpFileName, dumpPath, dumpTitle, engineOfInstance, filterByKind, groupDumps, isGlobals, snapshotKind,
} from '../js/dbdumps.js';

const d = (instance, database, snapshotId, time, bytes = 100) => ({ instance, database, snapshotId, time, bytes });

test('Pfad: genau der Pfad aus dem Vertrag', () => {
  assert.equal(dumpPath('mysql-default', 'wordpress'), '/luma-db/mysql-default/wordpress.sql');
  assert.equal(dumpPath('postgresql-main', '_globals'), '/luma-db/postgresql-main/_globals.sql');
  assert.equal(isGlobals('_globals'), true);
  assert.equal(isGlobals('wordpress'), false);
  assert.equal(dumpTitle('_globals'), 'Rollen & Benutzer');
  assert.equal(dumpTitle('wordpress'), 'wordpress');
  // Kodiert wird erst beim Download (Query-Parameter path)
  assert.equal(encodeURIComponent(dumpPath('mysql-default', 'a b')), '%2Fluma-db%2Fmysql-default%2Fa%20b.sql');
});

test('Dateiname: Datenbank + lokale Zeit, ohne Pfadzeichen', () => {
  const t = new Date(2026, 9, 17, 1, 30).toISOString();
  assert.equal(dumpFileName(d('i', 'wordpress', 'a', t)), 'wordpress_2026-10-17_0130.sql');
  assert.equal(dumpFileName(d('i', '../etc/pass:wd', 'a', t)), '.._etc_pass_wd_2026-10-17_0130.sql');
  assert.equal(dumpFileName(d('i', 'x', 'a', 'kaputt')), 'x.sql');
});

test('Engine aus der Instanz-ID', () => {
  assert.equal(engineOfInstance('mysql-default'), 'mysql');
  assert.equal(engineOfInstance('mariadb-3307'), 'mariadb');
  assert.equal(engineOfInstance('postgresql-16-main'), 'postgresql');
  assert.equal(engineOfInstance('postgresql'), 'postgresql');
  assert.equal(engineOfInstance('mongo-1'), null);
  assert.equal(engineOfInstance(undefined), null);
});

test('Gruppieren: je Instanz und Datenbank, neueste zuerst, Rollen vorn', () => {
  const groups = groupDumps([
    d('mysql-default', 'wordpress', 's1', '2026-10-15T01:00:00Z'),
    d('postgresql-main', 'app', 's2', '2026-10-16T01:00:00Z'),
    d('mysql-default', 'wordpress', 's3', '2026-10-17T01:00:00Z'),
    d('mysql-default', '_globals', 's4', '2026-10-17T01:00:00Z'),
    d('mysql-default', 'Archiv', 's5', '2026-10-10T01:00:00Z'),
    d('mysql-default', 'wordpress', 's6', '2026-10-16T01:00:00Z'),
  ]);
  assert.deepEqual(groups.map((g) => g.instance), ['mysql-default', 'postgresql-main']);
  assert.deepEqual(groups[0].groups.map((g) => g.database), ['_globals', 'Archiv', 'wordpress']);
  const wp = groups[0].groups[2];
  assert.deepEqual(wp.items.map((i) => i.snapshotId), ['s3', 's6', 's1']);
  assert.equal(wp.latest.snapshotId, 's3');
  assert.equal(wp.key, 'mysql-default/wordpress');
});

test('Gruppieren: unbrauchbare Einträge werden übersprungen, leere Liste ergibt nichts', () => {
  assert.deepEqual(groupDumps([]), []);
  assert.deepEqual(groupDumps(null), []);
  assert.deepEqual(groupDumps(undefined), []);
  const g = groupDumps([null, 'x', { instance: 'a' }, { instance: 'a', database: 'b' }, d('a', 'b', 's', '2026-01-01T00:00:00Z')]);
  assert.equal(g.length, 1);
  assert.equal(g[0].groups[0].items.length, 1);
  // Zeit kaputt: sortiert ans Ende, bricht nichts
  const h = groupDumps([d('a', 'b', 'x', 'kaputt'), d('a', 'b', 'y', '2026-01-01T00:00:00Z')]);
  assert.deepEqual(h[0].groups[0].items.map((i) => i.snapshotId), ['y', 'x']);
});

test('Art des Snapshots: Feld kind hat Vorrang, dann Tag, dann Pfad', () => {
  assert.equal(snapshotKind({ kind: 'db', paths: ['/home'] }), 'db');
  assert.equal(snapshotKind({ kind: 'database', paths: ['/home'] }), 'db');
  assert.equal(snapshotKind({ kind: 'files', paths: ['/luma-db/x/y.sql'], tags: ['luma-db'] }), 'files');
  assert.equal(snapshotKind({ kind: 'file' }), 'files');
  assert.equal(snapshotKind({ tags: ['luma-db', 'db:mysql-default/wp'], paths: ['/luma-db/mysql-default/wp.sql'] }), 'db');
  assert.equal(snapshotKind({ tags: ['luma-db'], paths: [] }), 'db');
  assert.equal(snapshotKind({ paths: ['/luma-db/mysql-default/wp.sql'] }), 'db');
  assert.equal(snapshotKind({ paths: ['/luma-db'] }), 'db');
  assert.equal(snapshotKind({ kind: 'etwas-neues', paths: ['/luma-db/a/b.sql'] }), 'db', 'unbekanntes kind: Rückfall auf Tag und Pfad');
  assert.equal(snapshotKind({ paths: ['/etc', '/var/backups/polder-agent'] }), 'files');
  assert.equal(snapshotKind({ paths: ['/luma-db-alt/x', '/luma-dbx'] }), 'files', 'nur der Ordner /luma-db selbst zählt');
  assert.equal(snapshotKind({ paths: ['/luma-db/a/b.sql', '/etc'] }), 'files', 'gemischt: Dateien');
  assert.equal(snapshotKind({ paths: [] }), 'files');
  assert.equal(snapshotKind({}), 'files');
  assert.equal(snapshotKind(null), 'files');
  assert.equal(snapshotKind({ tags: 'luma-db' }), 'files', 'kaputte Tags stören nicht');
  assert.equal(snapshotKind({ kind: 5, paths: 'x' }), 'files');
});

test('Datenbank-Snapshot: Instanz und Datenbank aus Tag oder Pfad', () => {
  assert.deepEqual(dbSnapshotInfo({ tags: ['luma-db', 'db:mysql-default/wordpress'], paths: ['/luma-db/mysql-default/wordpress.sql'] }),
    { instance: 'mysql-default', database: 'wordpress', path: '/luma-db/mysql-default/wordpress.sql' });
  // Datenbankname mit Schrägstrich bleibt ganz (die erste Trennung gehört der Instanz)
  assert.deepEqual(dbSnapshotInfo({ tags: ['db:i/a/b'] }), { instance: 'i', database: 'a/b', path: null });
  assert.deepEqual(dbSnapshotInfo({ paths: ['/luma-db/postgresql-main/app.sql'] }), { instance: 'postgresql-main', database: 'app', path: '/luma-db/postgresql-main/app.sql' });
  assert.equal(dbSnapshotInfo({ paths: ['/luma-db/postgresql-main/_globals.sql'] }).database, '_globals');
  assert.equal(dbSnapshotInfo({ tags: ['db:'] }), null);
  assert.equal(dbSnapshotInfo({ tags: ['db:/x'] }), null);
  assert.equal(dbSnapshotInfo({ tags: ['db:x/'] }), null);
  assert.equal(dbSnapshotInfo({ paths: ['/etc'] }), null);
  assert.equal(dbSnapshotInfo({ paths: ['/luma-db'] }), null);
  assert.equal(dbSnapshotInfo(null), null);
});

test('Ordner im Snapshot-Browser', () => {
  assert.equal(dbSnapshotFolder({ paths: ['/luma-db/mysql-default/wp.sql'], tags: ['luma-db'] }), '/luma-db/mysql-default');
  assert.equal(dbSnapshotFolder({ tags: ['luma-db'] }), '/luma-db');
  assert.equal(dbSnapshotFolder({ paths: ['/luma-db'] }), '/');
  assert.equal(dbSnapshotFolder({}), '/luma-db');
});

test('Zählen und Filtern nach Art', () => {
  const snaps = [{ paths: ['/etc'] }, { tags: ['luma-db'] }, { kind: 'db' }, { paths: ['/home'] }, { paths: ['/luma-db/a/b.sql'] }];
  assert.deepEqual(countKinds(snaps), { files: 2, db: 3 });
  assert.deepEqual(countKinds(null), { files: 0, db: 0 });
  assert.equal(filterByKind(snaps, 'all').length, 5);
  assert.equal(filterByKind(snaps, 'files').length, 2);
  assert.equal(filterByKind(snaps, 'db').length, 3);
  assert.equal(filterByKind(snaps, 'unbekannt').length, 5);
  assert.deepEqual(filterByKind(null, 'db'), []);
});
