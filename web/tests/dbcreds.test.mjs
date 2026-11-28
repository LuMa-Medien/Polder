import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Zugangsdaten-Eingabe und Textbausteine der Datenbank-Oberfläche (reine Logik): node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { checkCredentials, readOnlyUserExample } from '../js/dbcreds.js';
import { describeCounts, TABLE_PAGE } from '../js/dbtree.js';

test('Zugangsdaten: Benutzer und Passwort sind Pflicht, Leerzeichen im Passwort bleiben', () => {
  assert.deepEqual(checkCredentials({ user: 'polder_backup', password: 'geheim' }), {});
  assert.deepEqual(checkCredentials({ user: 'polder_backup', password: ' mit Leerzeichen ' }), {});
  assert.ok(checkCredentials({ user: '', password: 'x' }).user);
  assert.ok(checkCredentials({ user: '   ', password: 'x' }).user);
  assert.ok(checkCredentials({ user: undefined, password: 'x' }).user);
  assert.ok(checkCredentials({ user: 'u', password: '' }).password);
  assert.ok(checkCredentials({ user: 'u', password: undefined }).password);
  assert.deepEqual(Object.keys(checkCredentials({ user: '', password: '' })).sort(), ['password', 'user']);
  assert.ok(checkCredentials({ user: 'u'.repeat(300), password: 'x' }).user);
  assert.ok(checkCredentials({ user: 'u', password: 'x'.repeat(2000) }).password);
});

test('Beispiel für einen nur lesenden Benutzer: nur Leserechte, keine Schreibrechte', () => {
  for (const engine of ['mysql', 'mariadb', 'postgresql', undefined]) {
    const sql = readOnlyUserExample(engine);
    assert.doesNotMatch(sql, /\b(INSERT|UPDATE|DELETE|DROP|ALL PRIVILEGES|SUPERUSER|CREATEDB|CREATEROLE)\b/i, engine);
    assert.match(sql, /<starkes Passwort>/, 'Platzhalter, nie ein echtes Passwort');
  }
  assert.match(readOnlyUserExample('postgresql'), /pg_read_all_data/);
  assert.match(readOnlyUserExample('mariadb'), /GRANT SELECT/);
  assert.equal(readOnlyUserExample('mysql'), readOnlyUserExample('mariadb'));
});

test('Zusammenfassung einer Datenbank/Instanz', () => {
  assert.equal(describeCounts({ tables: 0, full: 0, structure: 0, skip: 0 }), 'keine Tabellen');
  assert.equal(describeCounts({ tables: 1, full: 1, structure: 0, skip: 0 }), '1 Tabelle: 1 mit Inhalt');
  assert.equal(describeCounts({ tables: 1250, full: 1000, structure: 200, skip: 50 }), '1.250 Tabellen: 1.000 mit Inhalt, 200 nur Struktur, 50 nicht');
  assert.equal(describeCounts({ tables: 3, full: 0, structure: 3, skip: 0 }), '3 Tabellen: 3 nur Struktur');
  assert.equal(TABLE_PAGE, 100);
});
