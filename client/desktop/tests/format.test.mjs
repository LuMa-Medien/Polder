import test from 'node:test';
import assert from 'node:assert/strict';
import { setLanguage } from '../frontend/js/i18n/index.js';

setLanguage('de');
import * as f from '../frontend/js/format.js';

const TZ = { timeZone: 'Europe/Berlin' };

test('formatBytes', () => {
  assert.equal(f.formatBytes(0), '0 B');
  assert.equal(f.formatBytes(1023), '1023 B');
  assert.equal(f.formatBytes(1024), '1 KB');
  assert.equal(f.formatBytes(1536), '1,5 KB');
  assert.equal(f.formatBytes(12 * 1024 * 1024), '12 MB');
  assert.equal(f.formatBytes(5 * 1024 ** 3), '5 GB');
  assert.equal(f.formatBytes(2.5 * 1024 ** 4), '2,5 TB');
  assert.equal(f.formatBytes(-1), '–');
  assert.equal(f.formatBytes(NaN), '–');
  assert.equal(f.formatBytes(undefined), '–');
});

test('formatCount und plural', () => {
  assert.equal(f.formatCount(12345), '12.345');
  assert.equal(f.formatCount(undefined), '–');
  assert.equal(f.plural(1, 'unit.file'), '1 Datei');
  assert.equal(f.plural(2, 'unit.file'), '2 Dateien');
  assert.equal(f.plural(0, 'unit.file'), '0 Dateien');
  assert.equal(f.plural(1500, 'unit.file'), '1.500 Dateien');
});

test('formatDuration', () => {
  assert.equal(f.formatDuration(0), '0 s');
  assert.equal(f.formatDuration(59), '59 s');
  assert.equal(f.formatDuration(60), '1 Min.');
  assert.equal(f.formatDuration(125), '2 Min.');
  assert.equal(f.formatDuration(3600), '1 Std.');
  assert.equal(f.formatDuration(7500), '2 Std. 5 Min.');
  assert.equal(f.formatDuration(-5), '–');
  assert.equal(f.formatDuration(NaN), '–');
});

test('Datumsformate (Europe/Berlin)', () => {
  assert.equal(f.formatDateTime('2026-10-16T12:05:00Z', TZ), '16.10.2026, 14:05');
  assert.equal(f.formatDate('2026-10-16T12:05:00Z', TZ), '16.10.2026');
  assert.equal(f.formatClock('2026-10-16T12:05:00Z', TZ), '14:05');
  assert.match(f.formatLongDate('2026-10-16T12:05:00Z', TZ), /^Freitag, 16\. Oktober 2026$/);
  assert.equal(f.formatDateTime(null), '–');
  assert.equal(f.formatDateTime('kaputt'), '–');
});

test('relativeTime', () => {
  const now = Date.parse('2026-10-16T12:00:00Z');
  const ago = (s) => new Date(now - s * 1000).toISOString();
  assert.equal(f.relativeTime(ago(10), now), 'gerade eben');
  assert.equal(f.relativeTime(ago(300), now), 'vor 5 Min.');
  assert.equal(f.relativeTime(ago(3 * 3600), now), 'vor 3 Std.');
  assert.equal(f.relativeTime(ago(86400), now), 'vor 1 Tag');
  assert.equal(f.relativeTime(ago(3 * 86400), now), 'vor 3 Tagen');
  assert.equal(f.relativeTime(ago(30 * 86400), now, TZ), '16.09.2026, 14:00');
  assert.equal(f.relativeTime(null, now), 'nie');
  // Zukunft
  assert.equal(f.relativeTime(ago(-10), now), 'gleich');
  assert.equal(f.relativeTime(ago(-600), now), 'in 10 Min.');
  assert.equal(f.relativeTime(ago(-7200), now), 'in 2 Std.');
});

test('countdown', () => {
  const now = Date.parse('2026-10-16T12:00:00Z');
  assert.equal(f.countdown('2026-10-16T12:14:32Z', now), '14:32');
  assert.equal(f.countdown('2026-10-16T12:00:05Z', now), '0:05');
  assert.equal(f.countdown('2026-10-16T11:59:00Z', now), '0:00');
  assert.equal(f.countdown(null, now), '0:00');
});

test('describeProgress', () => {
  assert.deepEqual(f.describeProgress(null), { percent: null, text: '' });
  const d = f.describeProgress({ percent: 42.5, filesDone: 1200, totalFiles: 5000, bytesDone: 1024 * 1024, totalBytes: 10 * 1024 * 1024, etaSeconds: 300 });
  assert.equal(d.percent, 42.5);
  assert.equal(d.text, '42 % · 1.200 von 5.000 Dateien · 1 MB von 10 MB · noch ca. 5 Min.');
  assert.equal(f.describeProgress({ percent: 250 }).percent, 100);
  assert.equal(f.describeProgress({ percent: -3 }).percent, 0);
  assert.equal(f.describeProgress({}).percent, null);
  assert.equal(f.describeProgress({ percent: 1, totalFiles: 1, filesDone: 0 }).text, '1 % · 0 von 1 Datei');
});

test('describeRestoreProgress', () => {
  const d = f.describeRestoreProgress({ percent: 42, secondsElapsed: 12, totalFiles: 100, filesRestored: 40, filesSkipped: 2, totalBytes: 1000, bytesRestored: 400 });
  assert.equal(d.percent, 42);
  assert.equal(d.text, '42 % · 40 von 100 Dateien (2 übersprungen) · 400 B von 1000 B · seit 12 s');
});

test('describeSyncStats', () => {
  assert.equal(f.describeSyncStats(null), '');
  assert.equal(f.describeSyncStats({ uploaded: 0, downloaded: 0 }), '');
  assert.equal(f.describeSyncStats({ uploaded: 2, downloaded: 1, conflicts: 1, trashedLocal: 3 }), '2 hochgeladen · 1 heruntergeladen · 3 lokal in den Papierkorb · 1 Konflikt');
  assert.equal(f.describeSyncStats({ foldersCreated: 2, conflicts: 2 }), '2 Ordner angelegt · 2 Konflikte');
  assert.equal(f.describeSyncStats({ downloaded: 1, blocked: 2 }), '1 heruntergeladen · 2 aus Sicherheitsgründen nicht übernommen');
});

test('describeInterval und describeLimit', () => {
  assert.equal(f.describeInterval(24), 'täglich');
  assert.equal(f.describeInterval(168), 'wöchentlich');
  assert.equal(f.describeInterval(48), 'alle 2 Tage');
  assert.equal(f.describeInterval(1), 'stündlich');
  assert.equal(f.describeInterval(6), 'alle 6 Stunden');
  assert.equal(f.describeLimit(0), 'unbegrenzt');
  assert.equal(f.describeLimit(512), '512 KB/s');
  assert.equal(f.describeLimit(2048), '2 MB/s');
  assert.equal(f.describeLimit(1536), '1,5 MB/s');
});

test('baseName', () => {
  assert.equal(f.baseName('C:\\Users\\Max\\Projekte'), 'Projekte');
  assert.equal(f.baseName('/home/max/Projekte/'), 'Projekte');
  assert.equal(f.baseName(''), '');
  assert.equal(f.baseName('C:\\'), 'C:');
});
