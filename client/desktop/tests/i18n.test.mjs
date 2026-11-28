import test from 'node:test';
import assert from 'node:assert/strict';
import { DEFAULT_LANGUAGE, getLanguage, keys, locale, normalizeLanguage, placeholders, resolveLanguage, setLanguage, t, tn } from '../frontend/js/i18n/index.js';
import en from '../frontend/js/i18n/en.js';
import de from '../frontend/js/i18n/de.js';
import * as f from '../frontend/js/format.js';
import * as o from '../frontend/js/overview-model.js';

test('Standard ist Englisch', () => {
  assert.equal(DEFAULT_LANGUAGE, 'en');
  assert.equal(getLanguage(), 'en');
});

test('en und de haben dieselben Schlüssel und Platzhalter', () => {
  assert.deepEqual(keys('en').sort(), keys('de').sort());
  for (const k of Object.keys(en)) {
    assert.deepEqual(placeholders(en[k]), placeholders(de[k]), `Platzhalter von ${k}`);
    assert.ok(en[k].trim() && de[k].trim(), `leerer Text: ${k}`);
  }
  // Mehrzahlformen paarweise
  for (const lang of [en, de]) {
    for (const k of Object.keys(lang)) {
      if (k.endsWith('.one')) assert.ok(lang[`${k.slice(0, -4)}.other`], `${k} ohne .other`);
      if (k.endsWith('.other')) assert.ok(lang[`${k.slice(0, -6)}.one`], `${k} ohne .one`);
    }
  }
});

test('normalizeLanguage und resolveLanguage', () => {
  assert.equal(normalizeLanguage('de-AT'), 'de');
  assert.equal(normalizeLanguage('de_DE.UTF-8'), 'de');
  assert.equal(normalizeLanguage('EN-gb'), 'en');
  assert.equal(normalizeLanguage('fr'), null);
  assert.equal(normalizeLanguage('system'), null);
  assert.equal(normalizeLanguage(''), null);
  assert.equal(resolveLanguage('de', ['en-US']), 'de'); // Auswahl schlägt System
  assert.equal(resolveLanguage('system', ['fr-FR', 'de-DE']), 'de');
  assert.equal(resolveLanguage('', ['en-US']), 'en');
  assert.equal(resolveLanguage(undefined, ['fr']), 'en'); // nicht unterstützt → Standard
  assert.equal(resolveLanguage(undefined, undefined), 'en');
});

test('t, tn, Rückfall und Platzhalter', () => {
  setLanguage('en');
  assert.equal(t('time.minutesAgo', { n: 5 }), '5 min ago');
  assert.equal(tn('unit.file', 1), '1 file');
  assert.equal(tn('unit.file', 1500), '1,500 files');
  assert.equal(t('gibt.es.nicht'), 'gibt.es.nicht');
  assert.equal(t('time.minutesAgo'), '{n} min ago'); // fehlender Parameter bleibt sichtbar
  setLanguage('de');
  assert.equal(t('time.minutesAgo', { n: 5 }), 'vor 5 Min.');
  assert.equal(tn('unit.file', 1500), '1.500 Dateien');
  assert.equal(locale(), 'de-DE');
  setLanguage('xx');
  assert.equal(getLanguage(), 'en');
});

test('Formatierung folgt der Sprache', () => {
  const TZ = { timeZone: 'Europe/Berlin' };
  setLanguage('en');
  assert.equal(f.formatBytes(1536), '1.5 KB');
  assert.equal(f.formatDuration(7500), '2 h 5 min');
  assert.equal(f.describeInterval(48), 'every 2 days');
  assert.equal(f.describeLimit(0), 'unlimited');
  assert.match(f.formatDateTime('2026-10-16T12:05:00Z', TZ), /Oct 16, 2026/);
  const now = Date.parse('2026-10-16T12:00:00Z');
  assert.equal(f.relativeTime(new Date(now - 3 * 86400e3).toISOString(), now), '3 days ago');
  assert.equal(f.relativeTime(new Date(now - 86400e3).toISOString(), now), '1 day ago');
  assert.equal(f.BACKUP_STATUS.success.label, 'Successful');
  assert.equal(f.describeSyncStats({ uploaded: 2, conflicts: 1 }), '2 uploaded · 1 conflict');
  setLanguage('de');
  assert.equal(f.BACKUP_STATUS.success.label, 'Erfolgreich');
  assert.equal(f.formatBytes(1536), '1,5 KB');
  setLanguage('en');
});

test('Meldungen des Dienstes werden über Codes übersetzt', () => {
  setLanguage('en');
  const st = { message: 'Backup password missing - please set it in the web app', messageCode: { code: 'passwordMissing' } };
  assert.equal(o.statusMessage(st), 'Backup password missing - please set it in the web app');
  setLanguage('de');
  assert.equal(o.statusMessage(st), 'Backup-Passwort fehlt – bitte im Web festlegen');
  assert.equal(o.statusMessage({ message: 'x', messageCode: null }), 'x');
  assert.equal(o.dueReason({ nextDueCode: 'power', nextDueReason: 'waiting for AC power' }), 'Wartet auf Netzteil');
  assert.equal(o.dueReason({ nextDueCode: 'next', nextDueReason: 'next backup ...' }), '');
  setLanguage('en');
});
