import test from 'node:test';
import assert from 'node:assert/strict';
import { setLanguage } from '../frontend/js/i18n/index.js';

setLanguage('de');
import * as o from '../frontend/js/overview-model.js';

const NOW = Date.parse('2026-10-16T12:00:00Z');
const TZ = { timeZone: 'Europe/Berlin' };
const iso = (deltaSec) => new Date(NOW + deltaSec * 1000).toISOString();

const paired = (over = {}, backup = {}) => ({
  paired: true, online: true, state: 'idle', platform: 'windows', sync: [], restores: [],
  backup: { running: false, lastSuccessAt: iso(-3600), lastRunAt: iso(-3600), lastRunStatus: 'success', nextDueAt: iso(3600), failures: 0, ...backup },
  ...over,
});

test('hero: Kopplung', () => {
  assert.equal(o.hero({ paired: false }, NOW).icon, 'link');
  const r = o.hero({ paired: false, revoked: true }, NOW);
  assert.equal(r.tone, 'warn');
  assert.match(r.title, /entfernt/);
});

test('hero: Zustände', () => {
  assert.deepEqual(o.hero(paired({ state: 'backing_up' }), NOW), { icon: 'upload', tone: 'busy', title: 'Sicherung läuft', sub: 'Automatische Sicherung' });
  assert.equal(o.hero(paired({ state: 'backing_up', backup: { manual: true } }), NOW).sub, 'Manuell gestartet');
  assert.equal(o.hero(paired({ state: 'restoring' }), NOW).title, 'Wiederherstellung läuft');
  assert.equal(o.hero(paired({ state: 'syncing' }), NOW).title, 'Synchronisierung läuft');
  const e = o.hero(paired({ state: 'error', message: 'Repository gesperrt' }), NOW);
  assert.equal(e.tone, 'bad');
  assert.equal(e.sub, 'Repository gesperrt');
  assert.equal(o.hero(paired({ online: false, error: 'keine Verbindung' }), NOW).tone, 'offline');
});

test('hero: ruhiger Zustand', () => {
  assert.equal(o.hero(paired(), NOW).title, 'Alles gesichert');
  assert.equal(o.hero(paired(), NOW).sub, 'Letzte Sicherung vor 1 Std.');
  assert.equal(o.hero(paired({}, { paused: true }), NOW).title, 'Sicherung pausiert');
  assert.equal(o.hero(paired({}, { lastRunStatus: 'error', lastError: 'x kaputt' }), NOW).sub, 'x kaputt');
  assert.equal(o.hero(paired({}, { lastRunStatus: 'warning' }), NOW).tone, 'warn');
  assert.equal(o.hero(paired({}, { lastSuccessAt: null, lastRunAt: null, lastRunStatus: '' }), NOW).title, 'Bereit');
});

test('nextBackup', () => {
  assert.deepEqual(o.nextBackup({ paired: false }, NOW), { main: '–', sub: '' });
  assert.equal(o.nextBackup(paired({}, { running: true }), NOW).main, 'läuft gerade');
  assert.equal(o.nextBackup(paired({}, { paused: true }), NOW).main, 'pausiert');
  const n = o.nextBackup(paired(), NOW, TZ);
  assert.equal(n.main, 'in 1 Std.');
  assert.equal(n.sub, '16.10.2026, 15:00');
  assert.equal(o.nextBackup(paired({}, { nextDueAt: iso(-60) }), NOW).main, 'jetzt fällig');
  const w = o.nextBackup(paired({}, { nextDueAt: iso(7200), nextDueReason: 'wartet auf Netzteil' }), NOW);
  assert.equal(w.sub, 'wartet auf Netzteil');
  assert.equal(o.nextBackup(paired({}, { nextDueAt: null, nextDueReason: 'wartet auf Server' }), NOW).main, 'sobald möglich');
});

test('lastBackup', () => {
  assert.equal(o.lastBackup(paired({}, { lastSuccessAt: null, lastRunAt: null }), NOW).main, 'noch keine');
  const l = o.lastBackup(paired(), NOW, TZ);
  assert.equal(l.main, 'vor 1 Std.');
  assert.equal(l.sub, '16.10.2026, 13:00');
  assert.equal(l.tone, 'ok');
  const w = o.lastBackup(paired({}, { lastRunStatus: 'warning' }), NOW, TZ);
  assert.equal(w.tone, 'warn');
  assert.match(w.sub, /Mit Warnungen/);
});

test('hints', () => {
  assert.deepEqual(o.hints({ paired: false }), []);
  assert.deepEqual(o.hints(paired()), []);
  const ids = (st, opts) => o.hints(st, opts).map((h) => h.id);
  assert.deepEqual(ids(paired({ online: false })), ['offline']);
  assert.deepEqual(ids(paired({}, { passwordMissing: true })), ['password']);
  assert.deepEqual(o.hints(paired({}, { passwordMissing: true }))[0].actions, ['web-password']);
  assert.deepEqual(ids(paired({ restic: { error: 'restic nicht gefunden' } })), ['restic']);
  assert.deepEqual(ids(paired({}, { lastRunStatus: 'error', lastError: 'kaputt', failures: 3 })), ['last-error', 'failures']);
  assert.deepEqual(ids(paired({ state: 'backing_up' }, { lastRunStatus: 'error', lastError: 'kaputt', failures: 3 })), []);
});

test('hints: Festplattenvollzugriff nur auf macOS', () => {
  const ids = (st, opts) => o.hints(st, opts).map((h) => h.id);
  assert.deepEqual(ids(paired({ platform: 'macos' }, { lastSuccessAt: null })), ['fda']);
  assert.deepEqual(ids(paired({ platform: 'macos' }, { lastRunStatus: 'warning' })), ['fda']);
  assert.deepEqual(ids(paired({ platform: 'macos' })), []); // läuft fehlerfrei → kein Hinweis
  assert.deepEqual(ids(paired({ platform: 'macos' }, { lastSuccessAt: null }), { fdaDismissed: true }), []);
  assert.deepEqual(ids(paired({ platform: 'windows' }, { lastSuccessAt: null })), []);
  assert.deepEqual(o.hints(paired({ platform: 'macos' }, { lastSuccessAt: null }))[0].actions, ['fda', 'fda-dismiss']);
});

test('syncSummary und runningRestore', () => {
  assert.deepEqual(o.syncSummary(paired()), { count: 0, text: 'Keine Ordner eingerichtet', tone: 'neutral' });
  assert.equal(o.syncSummary(paired({ sync: [{ state: 'idle' }] })).text, '1 Ordner · aktuell');
  assert.equal(o.syncSummary(paired({ sync: [{ state: 'idle' }, { state: 'syncing' }] })).text, '2 Ordner · synchronisiert …');
  const bad = o.syncSummary(paired({ sync: [{ state: 'error' }, { state: 'idle' }] }));
  assert.equal(bad.text, '2 Ordner · 1 Fehler');
  assert.equal(bad.tone, 'bad');
  assert.equal(o.runningRestore(paired()), null);
  const r = o.runningRestore(paired({ restores: [{ id: 'a', state: 'success' }, { id: 'b', state: 'running' }] }));
  assert.equal(r.id, 'b');
});

test('Module des Servers: ohne Angabe alles aktiv, Backups aus wird im Kopf und im Zeitplan genannt', () => {
  assert.equal(o.hasModule({}, 'backup'), true);
  assert.equal(o.hasModule({ modules: ['drive'] }, 'backup'), false);
  assert.equal(o.hasModule({ modules: ['drive'] }, 'drive'), true);
  assert.equal(o.hero(paired({ modules: ['backup', 'drive'] }), NOW).title, 'Alles gesichert');
  const off = o.hero(paired({ modules: ['drive', 'dashboard'] }), NOW);
  assert.equal(off.title, 'Backups nicht aktiviert');
  assert.equal(off.tone, 'warn');
  assert.equal(o.nextBackup(paired({ modules: ['drive'] }), NOW).main, 'nicht aktiviert');
  assert.notEqual(o.nextBackup(paired({}), NOW).main, 'nicht aktiviert');
});
