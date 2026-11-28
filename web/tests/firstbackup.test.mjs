import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests „Erste Sicherung erst nach Bestätigung“: wann ein Gerät wartet, Kurz-Checkliste: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { awaitingConfirmation, firstBackupHint, setupChecklist } from '../js/firstbackup.js';

const server = (settings = {}, extra = {}) => ({ id: 'd1', type: 'agent', kind: 'server', revokedAt: null, backupConfirmedAt: null, online: true, settings, ...extra });

test('Wartet nur bei aktiven Agents mit backupConfirmedAt: null', () => {
  assert.equal(awaitingConfirmation(server()), true);
  assert.equal(awaitingConfirmation(server({}, { backupConfirmedAt: '2026-11-08T10:00:00Z' })), false);
  // älterer Server ohne das Feld: gilt als bestätigt
  const old = server();
  delete old.backupConfirmedAt;
  assert.equal(awaitingConfirmation(old), false);
  assert.equal(awaitingConfirmation(server({}, { revokedAt: '2026-11-08T10:00:00Z' })), false);
  assert.equal(awaitingConfirmation({ type: 'app', backupConfirmedAt: null }), false);
  assert.equal(awaitingConfirmation(null), false);
});

test('Checkliste mit Standardeinstellungen: alle vier Punkte, Zeitfenster/Umfang/Ausschlüsse/Datenbanken markiert', () => {
  const items = setupChecklist(server({ intervalHours: 24, window: null, scope: 'computer', includePaths: [], excludePaths: [], excludePatterns: [], excludeLargerThanMB: 0, databases: { enabled: true, defaultMode: 'full', instances: {}, rules: [] } }));
  assert.deepEqual(items.map((i) => i.key), ['window', 'scope', 'excludes', 'databases']);
  assert.deepEqual(items.map((i) => i.warn), [true, true, true, true]);
  assert.match(items[0].value, /Kein Zeitfenster/);
  assert.match(items[0].value, /täglich/);
  assert.match(items[1].value, /ganze Gerät/);
  assert.match(items[2].value, /Kartenkacheln/);
  assert.match(items[3].value, /alle erkannten Datenbanken/);
});

test('Checkliste mit eingestellten Werten: keine Markierung', () => {
  const items = setupChecklist(server({
    window: { from: '01:00', to: '05:00' }, uploadLimitKBps: 2048, scope: 'folders', includePaths: ['/var/www', '/etc'],
    excludePaths: ['/var/www/tiles'], excludePatterns: ['*.mbtiles'], excludeLargerThanMB: 500,
    databases: { enabled: true, defaultMode: 'structure', instances: {}, rules: [{ instance: 'mysql-default', database: 'shop', table: null, mode: 'full', contentEveryDays: null }] },
  }));
  assert.deepEqual(items.map((i) => i.warn), [false, false, false, false]);
  assert.match(items[0].value, /01:00–05:00 Uhr/);
  assert.match(items[0].value, /2 MB\/s/);
  assert.equal(items[1].value, 'Ausgewählte Ordner (2 Ordner)');
  assert.equal(items[2].value, 'Ausgeschlossen: 1 Ordner, 1 Muster, Dateien über 500 MB');
  assert.equal(items[3].value, 'Dumps an – Standard nur Struktur, 1 eigene Regel');
  const off = setupChecklist(server({ databases: { enabled: false, defaultMode: 'full', instances: {}, rules: [] } }));
  assert.equal(off[3].value, 'Datenbank-Dumps aus');
  assert.equal(off[3].warn, false);
});

test('Hinweis nach dem Aktivieren', () => {
  assert.match(firstBackupHint(server({ window: { from: '02:00', to: '06:00' } })), /ab 02:00 Uhr/);
  assert.match(firstBackupHint(server({ window: null })), /in Kürze/);
  assert.match(firstBackupHint(server({ paused: true })), /pausiert/);
});
