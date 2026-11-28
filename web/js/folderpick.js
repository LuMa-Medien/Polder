// Ordnerauswahl „Was wird gesichert?“ (docs/API.md „Ordnerauswahl“, Konzept 5.3) – reine Logik ohne DOM.
//
// Modell: Die Auswahl besteht nur aus den drei Feldern der Geräte-Einstellungen
//   scope ('computer' | 'folders'), includePaths, excludePaths.
// Der Zustand eines Ordners wird daraus berechnet (nicht gespeichert), auch für Ordner, die noch
// nicht geladen sind – deshalb genügen Pfadpräfixe. Regeln, wie der Agent sie anwendet (API.md):
//   - excludePaths (und alles darunter) wird nie gesichert; ein Ausschluss schlägt jeden Einschluss.
//   - scope=computer sichert alle Wurzeln, scope=folders nur includePaths (und alles darunter).
//   - „Systemordner“ (defaultExcluded) und Mountpunkte sind standardmäßig ausgeschlossen („Marker“).
//     Ein ausdrücklicher Einschluss, der im Marker-Ordner oder darunter liegt, hebt das für seinen
//     Teilbaum auf. Ein Einschluss oberhalb eines Markers tut das nicht.
//
// Pfade: Windows (`C:\Users`, ohne Beachtung der Groß-/Kleinschreibung, `\` und `/` gleich),
// UNC (`\\server\freigabe\ordner`) und POSIX (`/home/max`, Groß-/Kleinschreibung zählt).

import { labels, locale, t } from './i18n.js';

export const MAX_INCLUDE_PATHS = 100; // API: höchstens 100 Pfade
export const MAX_EXCLUDE_PATHS = 500; // API: höchstens 500 Ausschlüsse
export const MAX_PATH_LENGTH = 4096;

// --- Pfade -----------------------------------------------------------------------------------

/**
 * @typedef {object} ParsedPath
 * @property {'win'|'unc'|'posix'} kind
 * @property {string} display normalisierte Schreibweise (Windows mit `\`, ohne abschließendes `\`; Wurzel `C:\`)
 * @property {string} key Vergleichsschlüssel (Windows kleingeschrieben, Trenner `/`)
 */

function splitParts(rest) {
  const parts = [];
  for (const p of rest.split(/[\\/]+/)) {
    if (!p || p === '.') continue;
    if (p === '..') parts.pop();
    else parts.push(p);
  }
  return parts;
}

/**
 * Pfad zerlegen und normalisieren. Doppelte Trenner, `.` und `..` entfallen; relative Pfade sind ungültig.
 * @param {string} input
 * @returns {ParsedPath|null} null, wenn kein absoluter Pfad
 */
export function parsePath(input) {
  if (typeof input !== 'string') return null;
  let s = input.trim();
  if (!s || s.length > MAX_PATH_LENGTH || s.includes('\u0000')) return null;
  // Lange Windows-Schreibweise `\\?\C:\…` bzw. `\\?\UNC\server\share\…`
  if (s.startsWith('\\\\?\\')) {
    s = /^\\\\\?\\UNC\\/i.test(s) ? `\\\\${s.slice(8)}` : s.slice(4);
  }
  let m = /^([A-Za-z]):(?:[\\/]|$)(.*)$/s.exec(s);
  if (m) {
    const letter = m[1];
    const parts = splitParts(m[2]);
    return {
      kind: 'win',
      display: `${letter.toUpperCase()}:\\${parts.join('\\')}`,
      key: `${letter.toLowerCase()}:${parts.map((p) => `/${p.toLowerCase()}`).join('')}`,
    };
  }
  m = /^\\\\([^\\/]+)[\\/]+([^\\/]+)(?:[\\/]+(.*))?$/s.exec(s);
  if (m) {
    const parts = splitParts(m[3] || '');
    return {
      kind: 'unc',
      display: `\\\\${m[1]}\\${m[2]}${parts.map((p) => `\\${p}`).join('')}`,
      key: `unc:/${m[1].toLowerCase()}/${m[2].toLowerCase()}${parts.map((p) => `/${p.toLowerCase()}`).join('')}`,
    };
  }
  if (s.startsWith('/')) {
    const parts = splitParts(s);
    const display = parts.length ? parts.map((p) => `/${p}`).join('') : '/';
    return { kind: 'posix', display, key: display };
  }
  return null;
}

/** Normalisierte Schreibweise oder null (kein absoluter Pfad). */
export function normalizePath(input) {
  return parsePath(input)?.display ?? null;
}

/** Vergleichsschlüssel (Windows ohne Groß-/Kleinschreibung) oder null. */
export function pathKey(input) {
  return parsePath(input)?.key ?? null;
}

/** Liste normalisieren (gleiche Ordner nur einmal, Reihenfolge bleibt); nicht absolute Einträge bleiben unverändert. */
export function normalizeList(list) {
  const out = [];
  const seen = new Set();
  for (const raw of Array.isArray(list) ? list : []) {
    const p = parsePath(String(raw ?? ''));
    const key = p ? p.key : `raw:${raw}`;
    if (seen.has(key)) continue;
    seen.add(key);
    out.push(p ? p.display : raw);
  }
  return out;
}

export function isAbsolutePath(input) {
  return parsePath(input) !== null;
}

const asKey = (p) => (typeof p === 'string' ? pathKey(p) : p?.key ?? null);

/** Ist `ancestor` gleich `path` oder ein übergeordneter Ordner davon? (Schlüssel oder Pfade) */
export function isSameOrInside(ancestor, path) {
  const a = asKey(ancestor);
  const b = asKey(path);
  if (a === null || b === null) return false;
  return keyInside(a, b);
}

/** Wie isSameOrInside, aber echt übergeordnet (nicht derselbe Pfad). */
export function isStrictlyInside(ancestor, path) {
  const a = asKey(ancestor);
  const b = asKey(path);
  return a !== null && b !== null && a !== b && keyInside(a, b);
}

/** Ist der Schlüssel `a` gleich `b` oder ein Oberpfad davon? (Schlüssel aus pathKey/parsePath) */
export function keyInside(a, b) {
  if (a === b) return true;
  // Wurzeln enden auf `/` (POSIX) bzw. haben keinen Trenner (`c:`); Unterpfade trennt immer `/`
  const prefix = a.endsWith('/') ? a : `${a}/`;
  return b.startsWith(prefix);
}

/** Übergeordneter Ordner (normalisiert) oder null bei einer Wurzel bzw. ungültigem Pfad. */
export function parentPath(input) {
  const p = parsePath(input);
  if (!p) return null;
  if (p.kind === 'posix') {
    if (p.display === '/') return null;
    const i = p.display.lastIndexOf('/');
    return i <= 0 ? '/' : p.display.slice(0, i);
  }
  const i = p.display.lastIndexOf('\\');
  if (p.kind === 'win') {
    if (p.display.length <= 3) return null;
    return i <= 2 ? p.display.slice(0, 3) : p.display.slice(0, i);
  }
  // UNC: `\\server\share` ist die Wurzel
  const rest = p.display.slice(2).split('\\');
  if (rest.length <= 2) return null;
  return p.display.slice(0, i);
}

/** Letzter Namensteil für die Anzeige (`C:\Users\Max` → `Max`, `C:\` → `C:\`). */
export function pathName(input) {
  const p = parsePath(input);
  if (!p) return String(input ?? '');
  if (p.kind === 'posix') return p.display === '/' ? '/' : p.display.slice(p.display.lastIndexOf('/') + 1);
  if (parentPath(p.display) === null) return p.display;
  return p.display.slice(p.display.lastIndexOf('\\') + 1);
}

// --- Auswahl ---------------------------------------------------------------------------------

/**
 * @typedef {{display: string, key: string}} Rule
 * @typedef {{scope: 'computer'|'folders', includes: Rule[], excludes: Rule[], invalid: string[]}} Selection
 * @typedef {Rule[]} Markers Oberste Marker-Ordner (standardmäßig ausgeschlossen); Unterordner erben das
 */

const byKey = (a, b) => (a.key < b.key ? -1 : a.key > b.key ? 1 : 0);

function toRules(list, invalid) {
  const out = [];
  for (const raw of Array.isArray(list) ? list : []) {
    const p = parsePath(String(raw ?? ''));
    if (!p) {
      if (String(raw ?? '').trim()) invalid.push(String(raw).trim());
      continue;
    }
    out.push({ display: p.display, key: p.key });
  }
  return out;
}

/**
 * Nur beweisbar Überflüssiges entfernen: Doppelte, Ausschlüsse unter einem Ausschluss und
 * Einschlüsse unter einem Ausschluss (wirkungslos, der Ausschluss gewinnt).
 * Einschlüsse unter einem Einschluss bleiben (sie können einen Marker dazwischen aufheben).
 */
function cleanRules(includes, excludes) {
  const ex = [];
  for (const x of [...excludes].sort(byKey)) {
    if (!ex.some((e) => keyInside(e.key, x.key))) ex.push(x); // sortiert: Oberpfade zuerst
  }
  const inc = [];
  for (const i of [...includes].sort(byKey)) {
    if (ex.some((e) => keyInside(e.key, i.key))) continue;
    if (inc.some((e) => e.key === i.key)) continue;
    inc.push(i);
  }
  return { includes: inc, excludes: ex };
}

/**
 * Auswahl aus den gespeicherten Einstellungen. Ungültige Einträge (nicht absolut) landen in `invalid`.
 * @param {{scope?: string, includePaths?: string[], excludePaths?: string[]}} settings
 * @returns {Selection}
 */
export function createSelection(settings) {
  const s = settings || {};
  const invalid = [];
  const { includes, excludes } = cleanRules(toRules(s.includePaths, invalid), toRules(s.excludePaths, invalid));
  return { scope: s.scope === 'folders' ? 'folders' : 'computer', includes, excludes, invalid };
}

const withRules = (sel, includes, excludes, extra = {}) => ({ ...sel, ...extra, ...cleanRules(includes, excludes), invalid: sel.invalid });

/** Gibt es einen ausdrücklichen Einschluss zwischen Marker `m` und Pfad `p` (beide eingeschlossen)? */
function liftedByInclude(sel, m, p) {
  return sel.includes.some((i) => keyInside(m.key, i.key) && keyInside(i.key, p));
}

/**
 * Liegt der Pfad (ohne ausdrücklichen Einschluss) in einem standardmäßig ausgeschlossenen Bereich?
 * @param {Selection} sel
 * @param {Markers} markers
 * @param {string} key Schlüssel (pathKey)
 */
export function isBuiltinExcluded(sel, markers, key) {
  return markers.some((m) => keyInside(m.key, key) && !liftedByInclude(sel, m, key));
}

function stateByKey(sel, markers, key, ignoreExcludes = false) {
  if (!ignoreExcludes && sel.excludes.some((x) => keyInside(x.key, key))) return 'off';
  if (sel.scope === 'folders' && !sel.includes.some((i) => keyInside(i.key, key))) return 'off';
  return isBuiltinExcluded(sel, markers, key) ? 'off' : 'on';
}

/**
 * Wird der Ordner selbst (seine Dateien) gesichert?
 * @returns {'on'|'off'}
 */
export function stateOf(sel, markers, path) {
  const key = asKey(path);
  return key === null ? 'off' : stateByKey(sel, markers, key);
}

/**
 * Dreifach-Zustand für das Kästchen: 'on' (alles darunter gesichert), 'off' (nichts) oder 'partial'.
 * Standardmäßig ausgeschlossene Unterordner zählen nicht als Abweichung (das ist der Normalfall bei
 * „Ganzer Computer“); ausdrückliche Ausschlüsse bzw. Einschlüsse darunter schon.
 * @returns {'on'|'off'|'partial'}
 */
export function triState(sel, markers, path) {
  const key = asKey(path);
  if (key === null) return 'off';
  const own = stateByKey(sel, markers, key);
  if (own === 'on') {
    const deviates = sel.excludes.some((x) => x.key !== key && keyInside(key, x.key) && stateByKey(sel, markers, x.key, true) === 'on');
    return deviates ? 'partial' : 'on';
  }
  const deviates = sel.includes.some((i) => i.key !== key && keyInside(key, i.key) && stateByKey(sel, markers, i.key) === 'on');
  return deviates ? 'partial' : 'off';
}

/**
 * Ordner (samt allem darunter) an- oder abwählen und die Regeln minimal halten.
 * Ist ein übergeordneter Ordner ausgeschlossen, wird dieser Ausschluss aufgelöst: stattdessen werden
 * seine übrigen (geladenen) Unterordner entlang des Weges ausgeschlossen; Dateien direkt in diesen
 * Ordnern gehören dann nicht mehr zum Ausschluss (Hinweis in `notice`).
 *
 * @param {Selection} sel
 * @param {Markers} markers
 * @param {string} path
 * @param {boolean} wantOn
 * @param {{childrenOf?: (path: string) => string[]|null}} [ctx] liefert alle Unterordner eines Ordners
 *        (null = unbekannt/unvollständig → Auflösung nicht möglich)
 * @returns {{sel: Selection, notice: string|null, error: string|null}}
 */
export function setFolder(sel, markers, path, wantOn, ctx = {}) {
  const p = parsePath(path);
  if (!p) return { sel, notice: null, error: t('backup.pick.err_invalid_path') };
  let includes = sel.includes.filter((i) => !keyInside(p.key, i.key));
  let excludes = sel.excludes.filter((x) => !keyInside(p.key, x.key));
  let notice = null;
  const cur = () => ({ ...sel, includes, excludes });
  if (wantOn) {
    const blocker = excludes.find((x) => keyInside(x.key, p.key));
    if (blocker) {
      const chain = chainBetween(blocker.display, p.display);
      if (!chain) return { sel, notice: null, error: t('backup.pick.err_unknown_chain') };
      includes = includes.filter((i) => !keyInside(blocker.key, i.key));
      excludes = excludes.filter((x) => x !== blocker && !keyInside(blocker.key, x.key));
      const added = [];
      for (let n = 0; n < chain.length - 1; n++) {
        const kids = ctx.childrenOf ? ctx.childrenOf(chain[n]) : null;
        if (!kids) return { sel, notice: null, error: t('backup.pick.err_not_loaded') };
        for (const kid of kids) {
          const kp = parsePath(kid);
          if (!kp || kp.key === pathKey(chain[n + 1])) continue;
          if (stateByKey(cur(), markers, kp.key) === 'on') {
            const rule = { display: kp.display, key: kp.key };
            excludes = [...excludes, rule];
            added.push(rule);
          }
        }
      }
      if (excludes.length > MAX_EXCLUDE_PATHS) return { sel, notice: null, error: t('backup.pick.err_too_many_excludes', { max: MAX_EXCLUDE_PATHS }) };
      notice = t('backup.pick.notice_was_excluded', { name: pathName(blocker.display) });
    }
    if (stateByKey(cur(), markers, p.key) === 'off') includes = [...includes, { display: p.display, key: p.key }];
  } else if (stateByKey(cur(), markers, p.key) === 'on') {
    excludes = [...excludes, { display: p.display, key: p.key }];
  }
  return { sel: withRules(sel, includes, excludes), notice, error: null };
}

/** Ordnerfolge vom Ausschluss-Ordner bis zum Ziel: [x, x/a, x/a/b, …, ziel] (normalisiert). */
function chainBetween(from, to) {
  const f = parsePath(from);
  const t = parsePath(to);
  if (!f || !t || !keyInside(f.key, t.key)) return null;
  const chain = [t.display];
  let cur = t.display;
  for (let guard = 0; guard < 512 && pathKey(cur) !== f.key; guard++) {
    cur = parentPath(cur);
    if (!cur) return null;
    chain.unshift(cur);
  }
  return chain;
}

/**
 * Umfang umschalten. Beim Wechsel zu „Ganzer Computer“ verfallen Einschlüsse, die dort nichts mehr
 * bewirken (laut `isPlain` sicher innerhalb der Wurzeln und nicht standardmäßig ausgeschlossen).
 * @param {{isPlain?: (path: string) => boolean}} [ctx]
 */
export function setScope(sel, scope, ctx = {}) {
  const next = scope === 'folders' ? 'folders' : 'computer';
  const out = { ...sel, scope: next };
  return next === 'computer' ? pruneIncludes(out, ctx) : out;
}

function pruneIncludes(sel, ctx) {
  if (sel.scope !== 'computer' || !ctx.isPlain) return sel;
  return { ...sel, includes: sel.includes.filter((i) => !ctx.isPlain(i.display)) };
}

/**
 * Felder für die Einstellungen (minimal, sortiert).
 * @param {Selection} sel
 * @param {{isPlain?: (path: string) => boolean}} [ctx]
 * @returns {{scope: string, includePaths: string[], excludePaths: string[]}}
 */
export function deriveSettings(sel, ctx = {}) {
  const pruned = pruneIncludes(sel, ctx);
  const { includes, excludes } = cleanRules(pruned.includes, pruned.excludes);
  return { scope: sel.scope, includePaths: includes.map((r) => r.display), excludePaths: excludes.map((r) => r.display) };
}

/** Prüfung wie der Server (spart den 422): Schlüssel wie in der API. */
export function checkSelection(settings) {
  const errors = {};
  if (settings.scope === 'folders' && settings.includePaths.length === 0) errors.includePaths = t('backup.pick.err_need_folder');
  if (settings.includePaths.length > MAX_INCLUDE_PATHS) errors.includePaths = t('backup.pick.err_max_includes', { max: MAX_INCLUDE_PATHS, n: settings.includePaths.length });
  if (settings.excludePaths.length > MAX_EXCLUDE_PATHS) errors.excludePaths = t('backup.pick.err_max_excludes', { max: MAX_EXCLUDE_PATHS, n: settings.excludePaths.length });
  return errors;
}

// --- Zusammenfassung ---------------------------------------------------------------------------

function listPaths(paths, max) {
  if (paths.length <= max) return paths.join(', ');
  return t('backup.pick.and_more', { list: paths.slice(0, max).join(', '), n: paths.length - max });
}

/**
 * Kurzfassung für die Einstellungen: „Gesichert: …“ und „ausgenommen: …“ – nur aus den gespeicherten
 * Feldern, braucht kein Gerät.
 * @param {{scope?: string, includePaths?: string[], excludePaths?: string[]}} settings
 * @param {{max?: number}} [o] wie viele Pfade ausgeschrieben werden
 * @returns {{saved: string, excluded: string, text: string}}
 */
export function describeSelection(settings, { max = 3 } = {}) {
  const sel = createSelection(settings);
  const inc = sel.includes.map((r) => r.display);
  const exc = sel.excludes.map((r) => r.display);
  let saved;
  if (sel.scope === 'folders') saved = inc.length ? listPaths(inc, max) : t('backup.pick.nothing_selected');
  else saved = inc.length ? t('backup.pick.computer_extra', { list: listPaths(inc, max) }) : t('backup.pick.computer');
  const excluded = exc.length ? listPaths(exc, max) : sel.scope === 'folders' ? t('backup.pick.nothing_else') : t('backup.pick.system_caches');
  return { saved, excluded, text: t('backup.pick.summary', { saved, excluded }) };
}

// --- Hinweise zu Einträgen ----------------------------------------------------------------------

const REASONS = labels('backup.pick.reason', ['system', 'cache', 'temp', 'database', 'mount', 'other']);

/** Hinweistext zu einem Eintrag der Ordnerauswahl oder null. */
export function entryHint(entry) {
  if (!entry) return null;
  if (entry.type === 'mount') return t('backup.pick.mount_hint');
  if (!entry.defaultExcluded) return null;
  return t('backup.pick.excluded_default', { reason: REASONS[entry.excludeReason] || REASONS.other });
}

/** Ist der Eintrag ein Marker (standardmäßig ausgeschlossen)? */
export function isMarkerEntry(entry) {
  return !!entry && (entry.type === 'mount' || entry.defaultExcluded === true);
}

/**
 * Antwort des Agents bereinigen: unbrauchbare Einträge verwerfen, Pfade normalisieren, sortieren
 * (Laufwerke in der Reihenfolge des Geräts, Ordner alphabetisch ohne Beachtung der Groß-/Kleinschreibung).
 */
export function normalizeEntries(list, { keepOrder = false } = {}) {
  const out = [];
  const seen = new Set();
  for (const e of Array.isArray(list) ? list : []) {
    const p = parsePath(typeof e?.path === 'string' ? e.path : '');
    if (!p || seen.has(p.key)) continue;
    seen.add(p.key);
    const type = e.type === 'drive' || e.type === 'mount' ? e.type : 'dir';
    out.push({
      name: typeof e.name === 'string' && e.name ? e.name : pathName(p.display),
      path: p.display,
      key: p.key,
      type,
      hasChildren: e.hasChildren !== false,
      defaultExcluded: e.defaultExcluded === true,
      excludeReason: typeof e.excludeReason === 'string' ? e.excludeReason : null,
    });
  }
  if (!keepOrder) out.sort((a, b) => a.name.localeCompare(b.name, locale(), { numeric: true, sensitivity: 'base' }));
  return out;
}
