// Jeder im Web-Code benutzte Übersetzungsschlüssel muss in en und de vorhanden sein
// (so fallen zurückgedrehte oder vergessene Übersetzungen in der CI auf).
import { test } from 'node:test';
Object.defineProperty(globalThis, 'navigator', { value: { languages: [] }, configurable: true });
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import en from '../js/i18n/en.js';
import de from '../js/i18n/de.js';

const ROOT = new URL('../js/', import.meta.url).pathname;

function sources(dir, out = []) {
  for (const e of readdirSync(dir, { withFileTypes: true })) {
    if (e.isDirectory()) {
      if (e.name !== 'i18n' && e.name !== 'vendor') sources(join(dir, e.name), out);
    } else if (e.name.endsWith('.js')) out.push(join(dir, e.name));
  }
  return out;
}

test('alle im Code benutzten Schlüssel existieren in en und de', () => {
  const used = new Map();
  for (const f of sources(ROOT)) {
    const src = readFileSync(f, 'utf8');
    // t('a.b') bzw. t('a.b', {…}); nicht set('…'), x.t('…') o. Ä.
    for (const m of src.matchAll(/(?<![\w.$])t\(\s*'([a-z]\w*(?:\.\w+)+)'/g)) used.set(m[1], f);
    // labels('prefix', ['a', 'b']) → prefix.a, prefix.b
    for (const m of src.matchAll(/labels\(\s*'([\w.]+)'\s*,\s*\[([^\]]*)\]/g)) {
      for (const k of m[2].matchAll(/'(\w+)'/g)) used.set(`${m[1]}.${k[1]}`, f);
    }
  }
  assert.ok(used.size > 500, `zu wenige Schlüssel gefunden: ${used.size}`);
  const missing = [];
  for (const [k, f] of used) {
    if (!(k in en)) missing.push(`en fehlt: ${k} (${f})`);
    if (!(k in de)) missing.push(`de fehlt: ${k} (${f})`);
  }
  assert.deepEqual(missing, []);
});

// Beschriftungen der Einstellungen (Verwaltung → Einstellungen) kommen als dynamische Schlüssel aus
// server/src/Settings/SettingsRegistry.php (z. B. setting.FCM_SENDER_ID.label); der Server übersetzt sie mit
// server/lang/{en,de}.php. Jeder dort genannte Schlüssel muss in beiden Katalogen stehen.
test('Schlüssel der Einstellungen (SettingsRegistry) existieren in server/lang en und de', () => {
  const root = new URL('../../server/', import.meta.url).pathname;
  const reg = readFileSync(join(root, 'src/Settings/SettingsRegistry.php'), 'utf8');
  const keys = new Set([...reg.matchAll(/'((?:setting\.[A-Za-z0-9_]+\.(?:label|help))|(?:settings\.group\.[a-z_]+))'/g)].map((m) => m[1]));
  assert.ok(keys.size > 50, `zu wenige Einstellungsschlüssel gefunden: ${keys.size}`);
  const missing = [];
  for (const lang of ['en', 'de']) {
    const php = readFileSync(join(root, `lang/${lang}.php`), 'utf8');
    const have = new Set([...php.matchAll(/^\s*'([^']+)'\s*=>/gm)].map((m) => m[1]));
    for (const k of keys) if (!have.has(k)) missing.push(`${lang} fehlt: ${k}`);
  }
  assert.deepEqual(missing, []);
});
