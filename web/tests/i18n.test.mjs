import { test } from 'node:test';
Object.defineProperty(globalThis, 'navigator', { value: { languages: [] }, configurable: true });
import assert from 'node:assert/strict';
import en from '../js/i18n/en.js';
import de from '../js/i18n/de.js';
import { t, formatMessage, normalizeLocale, pickLocale, setInstanceDefault, setAccountLocale, chooseLocale, locale, _reset } from '../js/i18n.js';

const names = (s) => [...new Set([...s.matchAll(/\{\s*(\w+)\s*[,}]/g)].map((m) => m[1]))].sort();

test('en und de haben dieselben Schlüssel und Platzhalter', () => {
  assert.deepEqual(Object.keys(en).sort(), Object.keys(de).sort());
  for (const k of Object.keys(en)) assert.deepEqual(names(en[k]), names(de[k]), k);
});

test('Sprachen erkennen und wählen', () => {
  assert.equal(normalizeLocale('de-AT'), 'de');
  assert.equal(normalizeLocale('fr'), null);
  assert.equal(pickLocale(['fr-FR', 'de-DE', 'en']), 'de');
  assert.equal(pickLocale(['fr']), null);
});

test('Vorrang: Konto vor Instanz-Standard, Rückfall Englisch', () => {
  _reset();
  setInstanceDefault('de');
  assert.equal(locale(), 'de');
  setAccountLocale('en');
  assert.equal(locale(), 'en');
  setAccountLocale(null);
  assert.equal(locale(), 'de');
  chooseLocale('en');
  assert.equal(locale(), 'en');
});

test('Platzhalter, Plural, Zahlen, fehlende Schlüssel', () => {
  assert.equal(formatMessage('{n, plural, one {# file} other {# files}}', { n: 1 }, 'en'), '1 file');
  assert.equal(formatMessage('{n, plural, one {# Datei} other {# Dateien}}', { n: 1234 }, 'de'), '1.234 Dateien');
  assert.equal(formatMessage('{x, number, 1} GB', { x: 2.5 }, 'de'), '2,5 GB');
  assert.equal(t('nope.key'), 'nope.key');
  assert.equal(t('login.submit', undefined, 'de'), 'Anmelden');
  assert.equal(t('login.google_blocked', { error: 'X' }, 'en'), 'X. Is an ad blocker blocking accounts.google.com?');
});
