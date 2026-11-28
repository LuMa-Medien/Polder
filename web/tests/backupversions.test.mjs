import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests zu „Versionen & Historie“: Versionen einer Datei im Backup und Aufbewahrung je Gerät: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { deletedNote, parentOf, versionDetails, versionSpan, versionsUrl } from '../js/backupversions.js';
import { dateTime } from '../js/dates.js';
import {
  DEFAULT_RETENTION, INTERVAL_PRESETS, RETENTION_PRESETS, describeGranularity, describeRetention, describeSchedule, formatDays, fromForm,
  intervalPreset, oldestRestorable, retentionHorizonDays, retentionPreset, toForm,
} from '../js/devsettings.js';

const DAY = 86_400_000;

test('Versionen: Anfrage-URL kodiert den Pfad', () => {
  assert.equal(versionsUrl('dev-1', '/C/Users/Max/Plan [v2] & #1.xlsx'), '/devices/dev-1/versions?path=%2FC%2FUsers%2FMax%2FPlan%20%5Bv2%5D%20%26%20%231.xlsx');
  assert.equal(parentOf('/C/Users/a.txt'), '/C/Users');
  assert.equal(parentOf('/a.txt'), '/');
});

test('Versionen: Spanne und Details', () => {
  const from = '2026-10-01T10:00:00Z';
  const until = '2026-10-03T22:00:00Z';
  assert.equal(versionSpan({ from, until, time: until }), `${dateTime(Date.parse(from))} – ${dateTime(Date.parse(until))}`);
  assert.equal(versionSpan({ from: until, until, time: until }), dateTime(Date.parse(until)));
  assert.equal(versionSpan({ time: until }), dateTime(Date.parse(until)));
  assert.equal(versionSpan({}), '–');
  const d = versionDetails({ size: 2048, mtime: '2026-09-30T08:00:00Z', snapshotCount: 3 });
  assert.match(d, /^2(,0)? KB · geändert /);
  assert.match(d, / · in 3 Sicherungen$/);
  assert.doesNotMatch(versionDetails({ size: 1, snapshotCount: 1 }), /Sicherungen|geändert/);
});

test('Versionen: Hinweis bei gelöschter Datei', () => {
  assert.equal(deletedNote({ deletedInLatest: false }), null);
  assert.equal(deletedNote(null), null);
  const n = deletedNote({ deletedInLatest: true, deletedSince: '2026-10-08T10:00:00Z' });
  assert.match(n, /fehlt im neuesten Stand \(seit der Sicherung vom .+\)/);
  assert.match(deletedNote({ deletedInLatest: true, deletedSince: null }), /^Die Datei fehlt im neuesten Stand – /);
});

test('Aufbewahrung: Voreinstellungen erkennen (auch Texte aus dem Formular)', () => {
  assert.equal(retentionPreset(DEFAULT_RETENTION), '5y', 'Standard = 5 Jahre');
  for (const p of RETENTION_PRESETS) assert.equal(retentionPreset(p.retention), p.key);
  assert.equal(retentionPreset({ keepWithinDays: '14', dailyDays: '90', weeklyDays: '0', monthlyDays: '0' }), '90d');
  assert.equal(retentionPreset({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 365, monthlyDays: 1826 }), 'custom');
  assert.equal(retentionPreset({ keepWithinDays: 'x', dailyDays: 90, weeklyDays: 0, monthlyDays: 0 }), 'custom');
  assert.equal(retentionPreset(null), 'custom');
  // jede Voreinstellung ist für den Server gültig
  for (const p of RETENTION_PRESETS) {
    const form = toForm({ retention: p.retention });
    const { settings, errors } = fromForm(form, {});
    assert.deepEqual(errors, {});
    assert.deepEqual(settings.retention, { ...p.retention });
  }
});

test('Aufbewahrung: Dauer und Beschreibung', () => {
  assert.equal(retentionHorizonDays(DEFAULT_RETENTION), 1825);
  assert.equal(retentionHorizonDays({ keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), 30);
  assert.equal(retentionHorizonDays({ keepWithinDays: 0, dailyDays: 10, weeklyDays: 0, monthlyDays: 0 }), null, 'mindestens 1 Tag alle Stände');
  assert.equal(retentionHorizonDays({ keepWithinDays: '', dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), null);
  assert.equal(describeRetention(DEFAULT_RETENTION), 'Jede Sicherung bleibt 14 Tage erhalten. Danach bleibt ein Stand pro Tag bis 90 Tage, einer pro Woche bis 1 Jahr und einer pro Monat bis 5 Jahre.');
  assert.equal(describeRetention({ keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), 'Jede Sicherung bleibt 30 Tage erhalten.');
  assert.equal(describeRetention({ keepWithinDays: 14, dailyDays: 90, weeklyDays: 0, monthlyDays: 0 }), 'Jede Sicherung bleibt 14 Tage erhalten. Danach bleibt ein Stand pro Tag bis 90 Tage.');
  // wirkungslose Stufe (kürzer als die vorige) entfällt
  assert.equal(describeRetention({ keepWithinDays: 30, dailyDays: 7, weeklyDays: 0, monthlyDays: 400 }), 'Jede Sicherung bleibt 30 Tage erhalten. Danach bleibt ein Stand pro Monat bis 400 Tage.');
  assert.equal(describeRetention({ keepWithinDays: 0, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 }), null);
  assert.deepEqual([1, 7, 14, 28, 30, 60, 90, 180, 365, 730, 3650, 36500].map(formatDays),
    ['1 Tag', '7 Tage', '14 Tage', '28 Tage', '30 Tage', '2 Monate', '90 Tage', '6 Monate', '1 Jahr', '2 Jahre', '10 Jahre', '100 Jahre']);
});

test('Aufbewahrung: ältester wiederherstellbarer Stand', () => {
  const now = Date.parse('2026-10-17T12:00:00Z');
  const r = { keepWithinDays: 30, dailyDays: 0, weeklyDays: 0, monthlyDays: 0 };
  // ältester Snapshot innerhalb der Dauer → dieser
  assert.deepEqual(oldestRestorable({ retention: r, oldestSnapshotAt: '2026-10-01T00:00:00Z', lastSnapshotAt: '2026-10-17T10:00:00Z', now }),
    { at: Date.parse('2026-10-01T00:00:00Z'), pending: false, horizonDays: 30 });
  // ältere Stände (Dauer gerade verkürzt): Grenze ab dem neuesten Snapshot, Rest entfällt nachts
  const o = oldestRestorable({ retention: r, oldestSnapshotAt: '2025-01-01T00:00:00Z', lastSnapshotAt: '2026-10-17T10:00:00Z', now });
  assert.equal(o.at, Date.parse('2026-10-17T10:00:00Z') - 30 * DAY);
  assert.equal(o.pending, true);
  // ohne Erfolgsmeldung: ab jetzt gerechnet
  assert.equal(oldestRestorable({ retention: r, oldestSnapshotAt: '2025-01-01T00:00:00Z', lastSnapshotAt: null, now }).at, now - 30 * DAY);
  assert.equal(oldestRestorable({ retention: r, oldestSnapshotAt: null, now }).at, null);
  assert.equal(oldestRestorable({ retention: { ...r, keepWithinDays: 'x' }, oldestSnapshotAt: '2026-10-01T00:00:00Z', now }).at, null);
});

test('Sicherungstakt: stündlich angeboten, freie Werte bleiben möglich', () => {
  assert.equal(INTERVAL_PRESETS[0].hours, 1);
  assert.equal(intervalPreset(1), '1');
  assert.equal(intervalPreset('24'), '24');
  assert.equal(intervalPreset(3), 'custom');
  assert.equal(describeGranularity(1), 'ein Stand pro Stunde');
  assert.equal(describeGranularity('6'), 'ein Stand alle 6 Stunden');
  assert.equal(describeGranularity(48), 'ein Stand alle 2 Tage');
  assert.equal(describeGranularity(168), 'ein Stand pro Woche');
  assert.equal(describeGranularity(0), null);
  assert.equal(describeSchedule({ intervalHours: 1 }), 'stündlich');
  assert.equal(describeSchedule({ intervalHours: 168 }), 'wöchentlich');
  assert.equal(describeSchedule({ intervalHours: 6 }), 'alle 6 Std.');
  // 1 Stunde ist ein gültiger Wert für den Server
  const { settings, errors } = fromForm({ ...toForm({}), intervalHours: '1' }, {});
  assert.deepEqual(errors, {});
  assert.equal(settings.intervalHours, 1);
});
