import test from 'node:test';
import assert from 'node:assert/strict';
import { setLanguage } from '../frontend/js/i18n/index.js';

setLanguage('de');
import * as m from '../frontend/js/history-model.js';

const DAY = 86_400_000;
const tz = { timeZone: 'Europe/Berlin' };

test('Aufbewahrung: Voreinstellungen und Beschreibung (wie im Web)', () => {
  assert.equal(m.retentionLabel({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 }), '5 Jahre');
  assert.equal(m.retentionLabel({ keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), '30 Tage');
  assert.equal(m.retentionLabel({ keepWithinDays: 7, dailyDays: 30, weeklyDays: 0, monthlyDays: 0 }), 'Benutzerdefiniert');
  assert.equal(m.retentionLabel(null), null);
  assert.equal(m.describeRetention({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1825 }),
    'Jede Sicherung bleibt 14 Tage erhalten. Danach bleibt ein Stand pro Tag bis 90 Tage, einer pro Woche bis 1 Jahr und einer pro Monat bis 5 Jahre.');
  assert.equal(m.describeRetention({ keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), 'Jede Sicherung bleibt 30 Tage erhalten.');
  assert.equal(m.retentionHorizonDays({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 0, monthlyDays: 0 }), 90);
  assert.equal(m.retentionHorizonDays({ keepWithinDays: 0, dailyDays: 90, weeklyDays: 0, monthlyDays: 0 }), null);
});

test('Aufbewahrung: ältester wiederherstellbarer Stand', () => {
  const r = { keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 };
  const now = Date.parse('2026-10-17T12:00:00Z');
  assert.deepEqual(m.oldestRestorable({ retention: r, oldestSnapshotAt: '2026-10-01T00:00:00Z', lastSnapshotAt: '2026-10-17T10:00:00Z', now }),
    { at: Date.parse('2026-10-01T00:00:00Z'), pending: false });
  assert.deepEqual(m.oldestRestorable({ retention: r, oldestSnapshotAt: '2025-10-01T00:00:00Z', lastSnapshotAt: '2026-10-17T10:00:00Z', now }),
    { at: Date.parse('2026-10-17T10:00:00Z') - 30 * DAY, pending: true });
  assert.equal(m.oldestRestorable({ retention: r, oldestSnapshotAt: null, now }).at, null);
  assert.match(m.historyLine(r, { oldestSnapshotAt: '2026-10-01T00:00:00Z', lastSuccessAt: '2026-10-17T10:00:00Z' }, now), /^30 Tage · ältester Stand /);
  assert.equal(m.historyLine(r, null, now), '30 Tage');
});

test('Versionen: Spanne, Details, Hinweis bei gelöschter Datei', () => {
  assert.equal(m.versionSpan({ from: '2026-10-01T08:00:00Z', until: '2026-10-01T08:00:00Z' }, tz), m.versionSpan({ time: '2026-10-01T08:00:00Z' }, tz));
  assert.match(m.versionSpan({ from: '2026-10-01T08:00:00Z', until: '2026-10-03T20:00:00Z' }, tz), /^01\.10\.2026, 10:00 – 03\.10\.2026, 22:00$/);
  assert.equal(m.versionSpan({}), '–');
  assert.match(m.versionDetails({ size: 2048, mtime: '2026-09-30T06:00:00Z', snapshotCount: 3 }, tz), /^2 KB · geändert 30\.09\.2026, 08:00 · in 3 Sicherungen$/);
  assert.equal(m.versionDetails({ size: 10, snapshotCount: 1 }), '10 B');
  assert.equal(m.deletedNote({ deletedInLatest: false }), null);
  assert.match(m.deletedNote({ deletedInLatest: true, deletedSince: '2026-10-08T08:00:00Z' }, tz), /seit der Sicherung vom 08\.10\.2026, 10:00/);
});
