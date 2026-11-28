// Mehrsprachigkeit (Englisch = Standard und Rückfall, Deutsch). Schlüsselbasiert: t('login.submit'),
// Platzhalter {name}, Plural {n, plural, one {# Datei} other {# Dateien}}, Zahl {x, number, 1}.
// Sprachwahl: eigene Einstellung des Kontos (users.locale) > gemerkte Wahl dieses Browsers (vor der Anmeldung)
// > Browsersprache (navigator.languages) > Standard der Instanz (/auth/config) > Englisch.

import en from './i18n/en.js';
import de from './i18n/de.js';

export const LOCALES = ['en', 'de'];
export const FALLBACK = 'en';
const CATALOGS = { en, de };
const KEY = 'polder.locale';

let current = FALLBACK;
let instanceDefault = FALLBACK;
let accountLocale = null;
const listeners = new Set();

/** „de-AT“, „de_DE“ → „de“; unbekannt → null. */
export function normalizeLocale(tag) {
  if (typeof tag !== 'string') return null;
  const base = tag.trim().toLowerCase().split(/[-_.@]/)[0];
  return LOCALES.includes(base) ? base : null;
}

/** Erste unterstützte Sprache aus einer Liste (navigator.languages). */
export function pickLocale(languages) {
  for (const l of languages || []) {
    const n = normalizeLocale(l);
    if (n) return n;
  }
  return null;
}

function stored() {
  try {
    return normalizeLocale(localStorage.getItem(KEY));
  } catch {
    return null;
  }
}

function browser() {
  try {
    return pickLocale(navigator.languages?.length ? navigator.languages : [navigator.language]);
  } catch {
    return null;
  }
}

/** Wirksame Sprache bestimmen und setzen (Konto > gemerkte Wahl > Browser > Instanz > en). */
export function resolveLocale() {
  const l = accountLocale || stored() || browser() || instanceDefault || FALLBACK;
  setCurrent(l);
  return l;
}

function setCurrent(l) {
  const next = LOCALES.includes(l) ? l : FALLBACK;
  const changed = next !== current;
  current = next;
  if (typeof document !== 'undefined') document.documentElement.lang = current;
  if (changed) for (const f of listeners) f(current);
}

/** Standard der Instanz aus GET /auth/config. */
export function setInstanceDefault(l) {
  instanceDefault = normalizeLocale(l) || FALLBACK;
  resolveLocale();
}

/** Sprache des angemeldeten Kontos (null = nicht gesetzt, dann gelten Browser-/Instanzsprache). */
export function setAccountLocale(l) {
  accountLocale = normalizeLocale(l);
  resolveLocale();
}

/** Wahl auf der Anmeldeseite: dieser Browser merkt sie sich. */
export function chooseLocale(l) {
  const n = normalizeLocale(l);
  if (!n) return;
  try {
    localStorage.setItem(KEY, n);
  } catch {
    /* egal */
  }
  setCurrent(n);
}

export function locale() {
  return current;
}

export function onLocaleChange(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

/** BCP-47-Tag für Intl. */
export function intlTag(l = current) {
  return l === 'de' ? 'de-DE' : 'en-US';
}

function matchBrace(s, open) {
  let depth = 0;
  for (let i = open; i < s.length; i++) {
    if (s[i] === '{') depth++;
    else if (s[i] === '}' && --depth === 0) return i;
  }
  return -1;
}

function pluralForms(spec) {
  const forms = {};
  const re = /\s*(=?\w+)\s*\{/y;
  let i = 0;
  while (i < spec.length) {
    re.lastIndex = i;
    const m = re.exec(spec);
    if (!m) break;
    const open = i + m[0].length - 1;
    const end = matchBrace(spec, open);
    if (end < 0) break;
    forms[m[1]] = spec.slice(open + 1, end);
    i = end + 1;
  }
  return forms;
}

/** Name in typografischen Anführungszeichen der Sprache („x“ bzw. “x”). */
export function quote(s, l = current) {
  return l === 'de' ? `„${s}“` : `“${s}”`;
}

export function number(n, l = current, decimals) {
  const o = decimals === undefined ? { maximumFractionDigits: 2 } : { minimumFractionDigits: decimals, maximumFractionDigits: decimals };
  return new Intl.NumberFormat(intlTag(l), o).format(n);
}

export function formatMessage(msg, params, l = current) {
  let out = '';
  let i = 0;
  while (i < msg.length) {
    if (msg[i] !== '{') {
      out += msg[i++];
      continue;
    }
    const end = matchBrace(msg, i);
    if (end < 0) {
      out += msg.slice(i);
      break;
    }
    const inner = msg.slice(i + 1, end);
    let m;
    if ((m = /^\s*(\w+)\s*,\s*plural\s*,([\s\S]*)$/.exec(inner))) {
      const n = Number(params?.[m[1]] ?? 0);
      const forms = pluralForms(m[2]);
      const form = forms[`=${n}`] ?? forms[n === 1 ? 'one' : 'other'] ?? forms.other ?? '';
      out += formatMessage(form, params, l).replaceAll('#', number(n, l));
    } else if ((m = /^\s*(\w+)\s*,\s*number\s*(?:,\s*(\d)\s*)?$/.exec(inner))) {
      out += number(Number(params?.[m[1]] ?? 0), l, m[2] === undefined ? undefined : Number(m[2]));
    } else {
      const name = inner.trim();
      out += params && name in params ? String(params[name]) : `{${inner}}`;
    }
    i = end + 1;
  }
  return out;
}

/** Text zum Schlüssel in der aktuellen Sprache; fehlt er, gilt Englisch, sonst der Schlüssel selbst. */
export function t(key, params, l = current) {
  const msg = CATALOGS[l]?.[key] ?? CATALOGS[FALLBACK][key];
  return msg === undefined ? key : formatMessage(msg, params, l);
}

export function has(key) {
  return key in CATALOGS[FALLBACK];
}

export function catalog(l) {
  return CATALOGS[l];
}

/** Objekt mit Beschriftungen, die beim Lesen übersetzt werden: labels('state', ['idle', …]) → { idle: t('state.idle') }. */
export function labels(prefix, keys) {
  const o = {};
  for (const k of keys) Object.defineProperty(o, k, { enumerable: true, get: () => t(`${prefix}.${k}`) });
  return o;
}

/** Test: Zustand zurücksetzen. */
export function _reset() {
  current = FALLBACK;
  instanceDefault = FALLBACK;
  accountLocale = null;
  listeners.clear();
}
