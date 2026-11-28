// Übersetzung der Oberfläche (Englisch und Deutsch), schlüsselbasiert, ohne Fremdbibliothek.
// Texte: en.js und de.js (Schlüssel → Text mit Platzhaltern {name}); Mehrzahl: „key.one“ / „key.other“.
// Standard und Rückfall ist Englisch.

import en from './en.js';
import de from './de.js';

export const LANGUAGES = ['en', 'de'];
export const DEFAULT_LANGUAGE = 'en';
const CATALOGS = { en, de };
const LOCALES = { en: 'en-US', de: 'de-DE' };

let current = DEFAULT_LANGUAGE;

/** „de-AT“, „de_DE.UTF-8“, „English“ → 'de' | 'en'; null, wenn leer oder nicht unterstützt. */
export function normalizeLanguage(value) {
  const s = String(value ?? '').trim().toLowerCase().replace(/[._@].*$/, '').replace(/-.*$/, '');
  if (s === 'en' || s === 'english') return 'en';
  if (s === 'de' || s === 'deutsch' || s === 'german') return 'de';
  return null;
}

/**
 * Wirksame Sprache: Auswahl der App („en“ | „de“; „system“ oder leer = Systemsprache), sonst Systemsprache
 * (Liste von Sprachcodes wie navigator.languages), sonst Englisch.
 */
export function resolveLanguage(preference, systemLanguages = []) {
  const chosen = normalizeLanguage(preference);
  if (chosen) return chosen;
  for (const l of [].concat(systemLanguages || [])) {
    const n = normalizeLanguage(l);
    if (n) return n;
  }
  return DEFAULT_LANGUAGE;
}

export function setLanguage(lang) {
  current = CATALOGS[lang] ? lang : DEFAULT_LANGUAGE;
  try {
    if (typeof document !== 'undefined') document.documentElement.lang = current;
  } catch {
    // ohne Dokument (Tests)
  }
}

export function getLanguage() {
  return current;
}

/** Locale für Zahlen und Datum („en-US“ / „de-DE“). */
export function locale() {
  return LOCALES[current];
}

function expand(text, params) {
  if (!params) return text;
  return text.replace(/\{(\w+)\}/g, (m, k) => (k in params ? String(params[k]) : m));
}

/** Text zum Schlüssel; fehlt er in der Sprache, gilt Englisch, sonst der Schlüssel. */
export function t(key, params) {
  const text = CATALOGS[current][key] ?? CATALOGS[DEFAULT_LANGUAGE][key];
  return text === undefined ? key : expand(text, params);
}

/** Mehrzahl: „key.one“ bei n = 1, sonst „key.other“; {n} (Zahl nach Landesformat) ist vorbelegt. */
export function tn(key, n, params) {
  return t(`${key}.${n === 1 ? 'one' : 'other'}`, { n: Number(n).toLocaleString(locale()), ...params });
}

/** Vorhandene Schlüssel einer Sprache (für Tests). */
export function keys(lang) {
  return Object.keys(CATALOGS[lang]);
}

export function placeholders(text) {
  return [...String(text).matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();
}
