import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests der Ordnerauswahl (Pfade, Dreifach-Zustand, Ableitung der Einstellungen, Abfrage über den Agent):
// node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  checkSelection, createSelection, deriveSettings, describeSelection, entryHint, isAbsolutePath, isBuiltinExcluded, isMarkerEntry,
  isSameOrInside, isStrictlyInside, normalizeEntries, normalizeList, normalizePath, parentPath, parsePath, pathKey, pathName,
  setFolder, setScope, stateOf, triState,
} from '../js/folderpick.js';
import { BROWSE_POLL_MS, BrowseError, browseDevice, createLimiter, describeBrowseError } from '../js/folderbrowse.js';
import { ApiError } from '../js/api.js';
import { fromForm, toForm, withDefaults } from '../js/devsettings.js';

// --- Pfade ---------------------------------------------------------------------------------------

test('Pfade: Windows-, UNC- und POSIX-Schreibweisen werden normalisiert', () => {
  assert.equal(normalizePath('C:\\Users\\Max'), 'C:\\Users\\Max');
  assert.equal(normalizePath('c:/users//Max/'), 'C:\\users\\Max');
  assert.equal(normalizePath('C:'), 'C:\\');
  assert.equal(normalizePath('c:\\'), 'C:\\');
  assert.equal(normalizePath('C:\\a\\.\\b\\..\\c'), 'C:\\a\\c');
  assert.equal(normalizePath('\\\\Server\\Freigabe\\Ordner\\'), '\\\\Server\\Freigabe\\Ordner');
  assert.equal(normalizePath('\\\\server\\share'), '\\\\server\\share');
  assert.equal(normalizePath('\\\\?\\C:\\Temp'), 'C:\\Temp');
  assert.equal(normalizePath('\\\\?\\UNC\\srv\\s\\x'), '\\\\srv\\s\\x');
  assert.equal(normalizePath('/'), '/');
  assert.equal(normalizePath('//home///max/'), '/home/max');
  assert.equal(normalizePath('/home/max/../lisa/./x'), '/home/lisa/x');
  assert.equal(normalizePath('/..'), '/');
  assert.equal(normalizePath('  /srv/data  '), '/srv/data');
});

test('Pfade: relative und unbrauchbare Angaben sind keine absoluten Pfade', () => {
  for (const bad of ['', '  ', 'home/max', './x', '..', 'C:foo', '*.iso', 'node_modules', '\\\\server', '\\Users', 'C', '/a\u0000b', null, undefined, 5]) {
    assert.equal(parsePath(bad), null, String(bad));
    assert.equal(isAbsolutePath(bad), false);
  }
  assert.equal(isAbsolutePath('/x'), true);
  assert.equal(isAbsolutePath('D:\\'), true);
  assert.equal(parsePath('/' + 'a'.repeat(5000)), null);
});

test('Pfade: Windows ignoriert Groß-/Kleinschreibung und Trenner, POSIX nicht', () => {
  assert.equal(pathKey('C:\\Users\\Max'), pathKey('c:/USERS/max/'));
  assert.equal(pathKey('\\\\SRV\\Share\\A'), pathKey('\\\\srv\\share\\a'));
  assert.notEqual(pathKey('/Home/Max'), pathKey('/home/max'));
  assert.notEqual(pathKey('C:\\a'), pathKey('D:\\a'));
});

test('Pfade: Präfixprüfung nach Ordnergrenzen, nicht nach Zeichen', () => {
  assert.equal(isSameOrInside('C:\\Users', 'C:\\Users\\Max'), true);
  assert.equal(isSameOrInside('C:\\Users', 'c:\\users'), true);
  assert.equal(isStrictlyInside('C:\\Users', 'c:\\users'), false);
  assert.equal(isStrictlyInside('C:\\Users', 'C:\\Users\\Max'), true);
  assert.equal(isSameOrInside('C:\\Users', 'C:\\Users2'), false);
  assert.equal(isSameOrInside('C:\\Users\\Max', 'C:\\Users'), false);
  assert.equal(isSameOrInside('C:\\', 'C:\\Temp'), true);
  assert.equal(isSameOrInside('C:\\', 'D:\\Temp'), false);
  assert.equal(isSameOrInside('/', '/home'), true);
  assert.equal(isSameOrInside('/', '/'), true);
  assert.equal(isSameOrInside('/home', '/home2'), false);
  assert.equal(isSameOrInside('/home', '/Home/max'), false);
  assert.equal(isSameOrInside('/', '\\\\srv\\share'), false);
  assert.equal(isSameOrInside('/', 'C:\\x'), false);
  assert.equal(isSameOrInside('\\\\srv\\share', '\\\\SRV\\share\\dir'), true);
  assert.equal(isSameOrInside('\\\\srv\\share', '\\\\srv\\share2'), false);
  assert.equal(isSameOrInside('relativ', '/x'), false);
});

test('Pfade: Elternordner und Anzeigename', () => {
  assert.equal(parentPath('C:\\Users\\Max'), 'C:\\Users');
  assert.equal(parentPath('C:\\Users'), 'C:\\');
  assert.equal(parentPath('C:\\'), null);
  assert.equal(parentPath('/home/max'), '/home');
  assert.equal(parentPath('/home'), '/');
  assert.equal(parentPath('/'), null);
  assert.equal(parentPath('\\\\srv\\share\\a\\b'), '\\\\srv\\share\\a');
  assert.equal(parentPath('\\\\srv\\share\\a'), '\\\\srv\\share');
  assert.equal(parentPath('\\\\srv\\share'), null);
  assert.equal(parentPath('nix'), null);
  assert.equal(pathName('C:\\Users\\Max'), 'Max');
  assert.equal(pathName('C:\\'), 'C:\\');
  assert.equal(pathName('/home/max'), 'max');
  assert.equal(pathName('/'), '/');
});

test('Pfade: Listen werden normalisiert und ohne Doppelte geführt', () => {
  assert.deepEqual(normalizeList(['c:/x/', 'C:\\X', '/a/', 'muster*', 'muster*']), ['C:\\x', '/a', 'muster*']);
  assert.deepEqual(normalizeList(null), []);
});

// --- Auswahl: Zustand ---------------------------------------------------------------------------------

const mk = (...paths) => paths.map((p) => ({ display: normalizePath(p), key: pathKey(p) }));
const sel = (scope, includePaths = [], excludePaths = []) => createSelection({ scope, includePaths, excludePaths });

test('Auswahl: gespeicherte Einstellungen → bereinigte Regeln, Ungültiges getrennt', () => {
  const s = createSelection({ scope: 'folders', includePaths: ['/a', '/a', '/b/c', 'relativ', '', '/x/y'], excludePaths: ['/b', '/b/d', '/b', 'C:\\Temp', 'C:/temp/', '*.tmp'] });
  assert.equal(s.scope, 'folders');
  assert.deepEqual(s.includes.map((r) => r.display), ['/a', '/x/y']); // /b/c liegt unter dem Ausschluss /b: wirkungslos
  assert.deepEqual(s.excludes.map((r) => r.display), ['/b', 'C:\\Temp']);
  assert.deepEqual(s.invalid, ['relativ', '*.tmp']);
  assert.equal(createSelection(null).scope, 'computer');
  assert.equal(createSelection({ scope: 'unsinn' }).scope, 'computer');
});

test('Zustand: Ganzer Computer – alles an, Ausschlüsse und Systemordner aus', () => {
  const markers = mk('C:\\Windows', 'E:\\');
  const s = sel('computer', [], ['C:\\Users\\Max\\Videos']);
  assert.equal(stateOf(s, markers, 'C:\\'), 'on');
  assert.equal(stateOf(s, markers, 'C:\\Users\\Max'), 'on');
  assert.equal(stateOf(s, markers, 'C:\\Users\\Max\\Videos'), 'off');
  assert.equal(stateOf(s, markers, 'c:\\users\\max\\VIDEOS\\Urlaub'), 'off');
  assert.equal(stateOf(s, markers, 'C:\\Users\\Max\\Videos2'), 'on');
  assert.equal(stateOf(s, markers, 'C:\\Windows'), 'off');
  assert.equal(stateOf(s, markers, 'C:\\Windows\\System32'), 'off');
  assert.equal(stateOf(s, markers, 'E:\\Daten'), 'off');
  assert.equal(stateOf(s, markers, 'D:\\'), 'on');
  assert.equal(stateOf(s, markers, 'kaputt'), 'off');
});

test('Zustand: ausdrücklicher Einschluss hebt den Systemordner nur im eigenen Teilbaum auf', () => {
  const markers = mk('/var/lib/postgresql', '/mnt');
  const s = sel('computer', ['/var/lib/postgresql/16/main', '/mnt'], []);
  assert.equal(stateOf(s, markers, '/var/lib/postgresql'), 'off'); // Einschluss liegt darunter, nicht im Ordner selbst
  assert.equal(stateOf(s, markers, '/var/lib/postgresql/16/main'), 'on');
  assert.equal(stateOf(s, markers, '/var/lib/postgresql/16/main/base'), 'on');
  assert.equal(stateOf(s, markers, '/var/lib/postgresql/16/other'), 'off');
  assert.equal(stateOf(s, markers, '/mnt'), 'on');
  assert.equal(stateOf(s, markers, '/mnt/usb/x'), 'on');
  // Einschluss oberhalb des Markers genügt nicht
  const above = sel('folders', ['/var'], []);
  assert.equal(stateOf(above, mk('/var/cache'), '/var'), 'on');
  assert.equal(stateOf(above, mk('/var/cache'), '/var/cache'), 'off');
  assert.equal(isBuiltinExcluded(above, mk('/var/cache'), pathKey('/var/cache/apt')), true);
  assert.equal(isBuiltinExcluded(above, mk('/var/cache'), pathKey('/var/log')), false);
});

test('Zustand: ein Ausschluss schlägt jeden Einschluss darüber und darunter', () => {
  const s = { ...sel('folders', ['/data'], ['/data/privat']), includes: mk('/data', '/data/privat/ok') }; // unbereinigt von Hand gebaut
  assert.equal(stateOf(s, [], '/data/privat/ok'), 'off');
  assert.equal(stateOf(s, [], '/data/oeffentlich'), 'on');
});

test('Zustand: Nur ausgewählte Ordner – ohne Einschluss nichts', () => {
  const s = sel('folders', ['D:\\Projekte', '/home/max/Dokumente'], ['D:\\Projekte\\alt']);
  assert.equal(stateOf(s, [], 'C:\\'), 'off');
  assert.equal(stateOf(s, [], 'D:\\'), 'off');
  assert.equal(stateOf(s, [], 'd:\\projekte'), 'on');
  assert.equal(stateOf(s, [], 'D:\\Projekte\\neu\\x'), 'on');
  assert.equal(stateOf(s, [], 'D:\\Projekte\\ALT\\x'), 'off');
  assert.equal(stateOf(s, [], '/home/max/Dokumente/a'), 'on');
  assert.equal(stateOf(s, [], '/home/max'), 'off');
});

test('Dreifach-Zustand: teilweise, wenn darunter etwas abweicht – auch für nicht geladene Pfade', () => {
  const markers = mk('C:\\Windows');
  const c = sel('computer', [], ['C:\\Users\\Max\\AppData']);
  assert.equal(triState(c, markers, 'C:\\'), 'partial');
  assert.equal(triState(c, markers, 'C:\\Users'), 'partial');
  assert.equal(triState(c, markers, 'C:\\Users\\Max'), 'partial');
  assert.equal(triState(c, markers, 'C:\\Users\\Max\\AppData'), 'off');
  assert.equal(triState(c, markers, 'C:\\Users\\Max\\AppData\\Local'), 'off');
  assert.equal(triState(c, markers, 'C:\\Users\\Lisa'), 'on');
  assert.equal(triState(c, markers, 'D:\\'), 'on');
  // Systemordner allein zählen nicht als Abweichung (Normalfall bei „Ganzer Computer“)
  assert.equal(triState(sel('computer'), markers, 'C:\\'), 'on');
  assert.equal(triState(sel('computer'), markers, 'C:\\Windows'), 'off');
  // Ein Ausschluss in einem Systemordner ist keine Abweichung
  assert.equal(triState(sel('computer', [], ['C:\\Windows\\Temp']), markers, 'C:\\'), 'on');
  // Systemordner ausdrücklich eingeschlossen: darüber weiterhin „an“, er selbst „an“
  const lifted = sel('computer', ['C:\\Windows'], []);
  assert.equal(triState(lifted, markers, 'C:\\'), 'on');
  assert.equal(triState(lifted, markers, 'C:\\Windows'), 'on');
  // Systemordner aus, darunter ausdrücklich etwas an → teilweise
  const inner = sel('computer', ['C:\\Windows\\Fonts'], []);
  assert.equal(triState(inner, markers, 'C:\\Windows'), 'partial');
  assert.equal(triState(inner, markers, 'C:\\Windows\\Fonts'), 'on');
  assert.equal(triState(inner, markers, 'C:\\Windows\\System32'), 'off');

  const f = sel('folders', ['/home/max/Dokumente'], ['/home/max/Dokumente/privat']);
  assert.equal(triState(f, [], '/'), 'partial');
  assert.equal(triState(f, [], '/home'), 'partial');
  assert.equal(triState(f, [], '/home/max/Dokumente'), 'partial');
  assert.equal(triState(f, [], '/home/max/Dokumente/privat'), 'off');
  assert.equal(triState(f, [], '/home/max/Dokumente/arbeit'), 'on');
  assert.equal(triState(f, [], '/srv'), 'off');
  assert.equal(triState(sel('folders', ['/home/max']), [], '/home/max'), 'on');
  assert.equal(triState(sel('folders'), [], '/'), 'off');
});

// --- Auswahl: An- und Abwählen -----------------------------------------------------------------------------

const apply = (s, markers, path, on, ctx) => {
  const r = setFolder(s, markers, path, on, ctx);
  assert.equal(r.error, null, r.error);
  return r;
};
const out = (s, ctx) => deriveSettings(s, ctx);

test('Abwählen bei „Ganzer Computer“ → excludePaths, erneutes Anhaken entfernt ihn wieder', () => {
  const markers = mk('C:\\Windows');
  let s = sel('computer');
  s = apply(s, markers, 'C:\\Users\\Max\\Videos', false).sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: [], excludePaths: ['C:\\Users\\Max\\Videos'] });
  assert.equal(triState(s, markers, 'C:\\Users'), 'partial');
  s = apply(s, markers, 'C:\\Users\\Max\\Videos', true).sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: [], excludePaths: [] });
  assert.equal(triState(s, markers, 'C:\\Users'), 'on');
});

test('Abwählen eines Oberordners ersetzt die Ausschlüsse darunter (keine redundanten Unterpfade)', () => {
  const markers = [];
  let s = sel('computer', [], ['/home/max/a', '/home/max/b/c', '/srv']);
  s = apply(s, markers, '/home/max', false).sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: [], excludePaths: ['/home/max', '/srv'] });
  // Wieder anhaken: alles darunter wieder an
  s = apply(s, markers, '/home/max', true).sel;
  assert.deepEqual(out(s).excludePaths, ['/srv']);
});

test('Anhaken eines Systemordners/Mountpunkts bei „Ganzer Computer“ → includePaths', () => {
  const markers = mk('C:\\Windows', 'E:\\');
  let s = sel('computer');
  s = apply(s, markers, 'C:\\Windows', true).sel;
  assert.deepEqual(out(s).includePaths, ['C:\\Windows']);
  assert.equal(stateOf(s, markers, 'C:\\Windows\\System32'), 'on');
  s = apply(s, markers, 'E:\\', true).sel;
  assert.deepEqual(out(s).includePaths, ['C:\\Windows', 'E:\\']);
  // Abwählen nimmt den Einschluss wieder zurück – kein Ausschluss nötig, weil der Ordner dann standardmäßig aus ist
  s = apply(s, markers, 'C:\\Windows', false).sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: ['E:\\'], excludePaths: [] });
  // Unterordner eines eingeschlossenen Systemordners abwählen → Ausschluss
  s = apply(s, markers, 'E:\\Privat', false).sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: ['E:\\'], excludePaths: ['E:\\Privat'] });
});

test('Anhaken eines Oberordners lässt Systemordner darunter aus (Normalfall bleibt Normalfall)', () => {
  const markers = mk('/var/cache');
  let s = sel('folders');
  s = apply(s, markers, '/var', true).sel;
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/var'], excludePaths: [] });
  assert.equal(triState(s, markers, '/var'), 'on');
  assert.equal(stateOf(s, markers, '/var/cache'), 'off');
  assert.equal(triState(s, markers, '/var/cache'), 'off');
  // ausdrücklich dazunehmen: eigener Einschluss, weil der Marker dazwischen liegt
  s = apply(s, markers, '/var/cache', true).sel;
  assert.deepEqual(out(s).includePaths, ['/var', '/var/cache']);
  assert.equal(stateOf(s, markers, '/var/cache/apt'), 'on');
  // und wieder weg
  s = apply(s, markers, '/var/cache', false).sel;
  assert.deepEqual(out(s).includePaths, ['/var']);
});

test('Nur ausgewählte Ordner: Anhaken → includePaths, Abwählen darunter → excludePaths', () => {
  let s = sel('folders');
  s = apply(s, [], '/home/max/Dokumente', true).sel;
  s = apply(s, [], '/home/max/Bilder', true).sel;
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/home/max/Bilder', '/home/max/Dokumente'], excludePaths: [] });
  s = apply(s, [], '/home/max/Dokumente/privat', false).sel;
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/home/max/Bilder', '/home/max/Dokumente'], excludePaths: ['/home/max/Dokumente/privat'] });
  // Abwählen eines Ordners ohne Einschluss darüber ändert nichts
  const before = out(s);
  s = apply(s, [], '/etc', false).sel;
  assert.deepEqual(out(s), before);
  // Einen eingeschlossenen Ordner abwählen entfernt den Einschluss und die Ausschlüsse darunter
  s = apply(s, [], '/home/max/Dokumente', false).sel;
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/home/max/Bilder'], excludePaths: [] });
});

test('Nur ausgewählte Ordner: Oberordner anhaken ersetzt Einschlüsse darunter', () => {
  let s = sel('folders', ['/home/max/Dokumente', '/home/max/Bilder/2024', '/srv'], ['/home/max/Dokumente/x']);
  s = apply(s, [], '/home/max', true).sel;
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/home/max', '/srv'], excludePaths: [] });
});

test('Unterordner eines ausgeschlossenen Ordners anhaken löst den Ausschluss auf (Geschwister werden ausgeschlossen)', () => {
  const tree = {
    '/home': ['/home/max', '/home/lisa'],
    '/home/max': ['/home/max/Videos', '/home/max/Bilder', '/home/max/Musik'],
    '/home/max/Videos': ['/home/max/Videos/Familie', '/home/max/Videos/Filme', '/home/max/Videos/Tmp'],
  };
  const ctx = { childrenOf: (p) => tree[p] ?? null };
  let s = sel('computer');
  s = apply(s, [], '/home/max/Videos', false, ctx).sel;
  assert.deepEqual(out(s).excludePaths, ['/home/max/Videos']);
  const r = apply(s, [], '/home/max/Videos/Familie', true, ctx);
  s = r.sel;
  assert.deepEqual(out(s), { scope: 'computer', includePaths: [], excludePaths: ['/home/max/Videos/Filme', '/home/max/Videos/Tmp'] });
  assert.match(r.notice, /Videos/);
  assert.equal(stateOf(s, [], '/home/max/Videos/Familie/x'), 'on');
  assert.equal(stateOf(s, [], '/home/max/Videos/Filme'), 'off');
  assert.equal(triState(s, [], '/home/max/Videos'), 'partial');
  assert.equal(triState(s, [], '/home/max'), 'partial');
  // tiefer: Ausschluss ganz oben, Unterordner zwei Ebenen tiefer anhaken
  let t = sel('computer', [], ['/home/max']);
  t = apply(t, [], '/home/max/Videos/Familie', true, ctx).sel;
  assert.deepEqual(out(t).excludePaths, ['/home/max/Bilder', '/home/max/Musik', '/home/max/Videos/Filme', '/home/max/Videos/Tmp']);
  assert.equal(stateOf(t, [], '/home/max/Videos/Familie'), 'on');
  assert.equal(stateOf(t, [], '/home/lisa'), 'on');
});

test('Auflösen eines Ausschlusses: „Nur ausgewählte Ordner“ und Systemordner unter den Geschwistern', () => {
  const tree = { '/data': ['/data/a', '/data/b', '/data/cache'], '/data/a': ['/data/a/x', '/data/a/y'] };
  const ctx = { childrenOf: (p) => tree[p] ?? null };
  const markers = mk('/data/cache');
  let s = sel('folders', ['/data'], ['/data/a']);
  s = apply(s, markers, '/data/a/x', true, ctx).sel;
  // /data/cache ist ohnehin aus (Systemordner) und braucht keinen Ausschluss
  assert.deepEqual(out(s), { scope: 'folders', includePaths: ['/data'], excludePaths: ['/data/a/y'] });
  // ohne Einschluss darüber: der angehakte Unterordner wird eingeschlossen
  let t = sel('folders', ['/data/b'], ['/data/b/z']);
  const tree2 = { '/data/b': ['/data/b/z', '/data/b/q'], '/data/b/z': ['/data/b/z/1'] };
  t = apply(t, [], '/data/b/z/1', true, { childrenOf: (p) => tree2[p] ?? null }).sel;
  assert.deepEqual(out(t), { scope: 'folders', includePaths: ['/data/b'], excludePaths: [] });
  assert.equal(stateOf(t, [], '/data/b/z/1'), 'on');
});

test('Auflösen eines Ausschlusses scheitert verständlich, wenn Unterordner unbekannt sind oder es zu viele wären', () => {
  const s = sel('computer', [], ['/a']);
  const r = setFolder(s, [], '/a/b', true, { childrenOf: () => null });
  assert.ok(r.error);
  assert.equal(r.sel, s); // unverändert
  assert.ok(setFolder(s, [], '/a/b', true).error);
  const many = Array.from({ length: 600 }, (_, i) => `/a/k${i}`);
  const r2 = setFolder(s, [], '/a/b', true, { childrenOf: (p) => (p === '/a' ? [...many, '/a/b'] : null) });
  assert.match(r2.error, /500/);
  assert.equal(setFolder(s, [], 'kaputt', true).error, 'Ungültiger Pfad.');
});

test('Teilweise angehakten Ordner anklicken: alles darunter wird an (Ausnahmen entfallen)', () => {
  let s = sel('computer', [], ['/a/b', '/a/c/d']);
  assert.equal(triState(s, [], '/a'), 'partial');
  s = apply(s, [], '/a', true).sel;
  assert.deepEqual(out(s).excludePaths, []);
  assert.equal(triState(s, [], '/a'), 'on');
  let f = sel('folders', ['/h/x'], ['/h/x/y']);
  f = apply(f, [], '/h', true).sel;
  assert.deepEqual(out(f).includePaths, ['/h']);
});

test('Windows: Anhaken/Abwählen ignoriert Groß-/Kleinschreibung', () => {
  let s = sel('computer', [], ['C:\\Users\\Max\\Videos']);
  s = apply(s, [], 'c:\\USERS\\max\\videos', true).sel;
  assert.deepEqual(out(s).excludePaths, []);
  s = apply(s, [], 'c:/users/MAX/Bilder/', false).sel;
  assert.deepEqual(out(s).excludePaths, ['C:\\users\\MAX\\Bilder'].map(normalizePath));
});

// --- Eigenschaftstest über einen kleinen Baum ---------------------------------------------------------------------

const WORLD = {
  '': ['C:\\', 'D:\\', 'E:\\'],
  'C:\\': ['C:\\Users', 'C:\\Windows', 'C:\\Program Files', 'C:\\Daten'],
  'C:\\Users': ['C:\\Users\\Max', 'C:\\Users\\Lisa'],
  'C:\\Users\\Max': ['C:\\Users\\Max\\Dokumente', 'C:\\Users\\Max\\Videos', 'C:\\Users\\Max\\AppData'],
  'C:\\Users\\Max\\Videos': ['C:\\Users\\Max\\Videos\\Familie', 'C:\\Users\\Max\\Videos\\Filme'],
  'C:\\Users\\Max\\AppData': ['C:\\Users\\Max\\AppData\\Local'],
  'C:\\Windows': ['C:\\Windows\\System32', 'C:\\Windows\\Fonts'],
  'C:\\Daten': ['C:\\Daten\\a', 'C:\\Daten\\b'],
  'C:\\Daten\\a': ['C:\\Daten\\a\\1', 'C:\\Daten\\a\\2'],
  'D:\\': ['D:\\Projekte', 'D:\\Backup'],
  'D:\\Projekte': ['D:\\Projekte\\x', 'D:\\Projekte\\y'],
  'E:\\': ['E:\\Foto'],
};
const WORLD_MARKERS = mk('C:\\Windows', 'C:\\Program Files', 'E:\\');
const ALL = (() => {
  const out = [];
  const walk = (p) => { for (const c of WORLD[p] ?? []) { out.push(c); walk(c); } };
  walk('');
  return out;
})();
const world = { childrenOf: (p) => WORLD[p] ?? null };
const snapshot = (s) => Object.fromEntries(ALL.map((p) => [p, stateOf(s, WORLD_MARKERS, p)]));

/** Würde das Entfernen der Regel irgendeinen Zustand im Baum ändern? (sonst ist sie überflüssig) */
function redundantRules(s) {
  const base = snapshot(s);
  const found = [];
  for (const kind of ['includes', 'excludes']) {
    s[kind].forEach((r, i) => {
      const without = { ...s, [kind]: s[kind].filter((_, j) => j !== i) };
      if (JSON.stringify(snapshot(without)) === JSON.stringify(base)) found.push(`${kind}: ${r.display}`);
    });
  }
  return found;
}

function rng(seed) {
  let x = seed;
  return () => {
    x = (x * 1664525 + 1013904223) % 4294967296;
    return x / 4294967296;
  };
}

for (const scope of ['computer', 'folders']) {
  test(`Zufallsfolge von Klicks (${scope}): Wirkung stimmt, Regeln bleiben minimal und bestehen den Rundlauf`, () => {
    const rand = rng(scope === 'computer' ? 7 : 11);
    let s = sel(scope);
    for (let step = 0; step < 400; step++) {
      const p = ALL[Math.floor(rand() * ALL.length)];
      const wantOn = triState(s, WORLD_MARKERS, p) !== 'on';
      const before = snapshot(s);
      const r = setFolder(s, WORLD_MARKERS, p, wantOn, world);
      assert.equal(r.error, null, `Schritt ${step}: ${p}`);
      s = r.sel;
      const after = snapshot(s);
      for (const q of ALL) {
        if (isSameOrInside(p, q)) {
          // Der ganze Teilbaum folgt dem Klick; beim Anhaken bleiben Systemordner darunter standardmäßig aus
          const keepsOff = wantOn && WORLD_MARKERS.some((m) => isStrictlyInside(p, m.key) && isSameOrInside(m.key, q));
          assert.equal(after[q], wantOn && !keepsOff ? 'on' : 'off', `Schritt ${step}: ${q} nach ${wantOn ? 'Anhaken' : 'Abwählen'} von ${p}`);
        } else if (!isStrictlyInside(q, p) || r.notice === null) {
          // Alles außerhalb bleibt, die Oberordner nur dann, wenn kein Ausschluss aufgelöst wurde
          assert.equal(after[q], before[q], `Schritt ${step}: ${q} darf sich durch ${p} nicht ändern`);
        }
      }
      if (!wantOn) assert.equal(triState(s, WORLD_MARKERS, p), 'off');
      assert.deepEqual(redundantRules(s), [], `Schritt ${step} nach ${wantOn ? 'Anhaken' : 'Abwählen'} von ${p}`);
      // Rundlauf: Ableiten und neu einlesen ergibt dieselben Zustände (auch für nicht geladene Pfade)
      const derived = deriveSettings(s);
      assert.deepEqual(snapshot(createSelection(derived)), after, `Rundlauf Schritt ${step}`);
      assert.deepEqual(deriveSettings(createSelection(derived)), derived);
      assert.deepEqual(checkSelection({ ...derived, scope: 'computer' }), {});
    }
  });
}

// --- Umfang, Ableitung, Prüfung ---------------------------------------------------------------------------------------

test('Umfang wechseln: Einschlüsse, die bei „Ganzer Computer“ nichts bewirken, entfallen', () => {
  const isPlain = (p) => !/windows/i.test(p) && /^[CD]:/i.test(p);
  const s = sel('folders', ['D:\\Projekte', 'C:\\Windows\\Fonts', '/ausserhalb'], ['D:\\Projekte\\alt']);
  const c = setScope(s, 'computer', { isPlain });
  assert.equal(c.scope, 'computer');
  assert.deepEqual(out(c, { isPlain }), { scope: 'computer', includePaths: ['/ausserhalb', 'C:\\Windows\\Fonts'], excludePaths: ['D:\\Projekte\\alt'] });
  // ohne Wissen über den Baum bleibt alles erhalten
  assert.deepEqual(setScope(s, 'computer').includes.length, 3);
  assert.equal(setScope(c, 'folders').scope, 'folders');
  assert.equal(setScope(c, 'irgendwas').scope, 'computer');
});

test('Ableitung: sortiert, normalisiert, ohne Ungültiges', () => {
  const s = createSelection({ scope: 'folders', includePaths: ['/b', '/a/', 'x'], excludePaths: ['/a/z', '/a/y/'] });
  assert.deepEqual(deriveSettings(s), { scope: 'folders', includePaths: ['/a', '/b'], excludePaths: ['/a/y', '/a/z'] });
});

test('Prüfung wie der Server: „Nur ausgewählte Ordner“ braucht einen Ordner, Grenzen 100/500', () => {
  assert.ok(checkSelection({ scope: 'folders', includePaths: [], excludePaths: [] }).includePaths);
  assert.deepEqual(checkSelection({ scope: 'computer', includePaths: [], excludePaths: [] }), {});
  assert.deepEqual(checkSelection({ scope: 'folders', includePaths: ['/a'], excludePaths: [] }), {});
  const many = (n) => Array.from({ length: n }, (_, i) => `/p${i}`);
  assert.ok(checkSelection({ scope: 'computer', includePaths: many(101), excludePaths: [] }).includePaths);
  assert.deepEqual(checkSelection({ scope: 'computer', includePaths: many(100), excludePaths: many(500) }), {});
  assert.ok(checkSelection({ scope: 'computer', includePaths: [], excludePaths: many(501) }).excludePaths);
});

test('Zusammenfassung: „Gesichert / ausgenommen“ aus den Einstellungen, ohne Gerät', () => {
  assert.deepEqual(describeSelection({ scope: 'computer' }), { saved: 'ganzer Computer ohne Systemdateien', excluded: 'nur Systemdateien und Caches', text: 'Gesichert: ganzer Computer ohne Systemdateien, ausgenommen: nur Systemdateien und Caches' });
  const a = describeSelection({ scope: 'computer', includePaths: ['/mnt/daten'], excludePaths: ['C:\\Users\\Max\\Videos', 'D:\\Alt'] });
  assert.equal(a.saved, 'ganzer Computer ohne Systemdateien, zusätzlich /mnt/daten');
  assert.equal(a.excluded, 'C:\\Users\\Max\\Videos, D:\\Alt');
  const b = describeSelection({ scope: 'folders', includePaths: ['/a', '/b', '/c', '/d', '/e'], excludePaths: [] }, { max: 3 });
  assert.equal(b.saved, '/a, /b, /c und 2 weitere');
  assert.equal(b.excluded, 'nichts weiter');
  assert.equal(describeSelection({ scope: 'folders' }).saved, 'noch nichts ausgewählt');
  assert.equal(describeSelection(undefined).saved, 'ganzer Computer ohne Systemdateien');
  // Doppelte und Überflüssiges erscheinen nicht
  assert.equal(describeSelection({ scope: 'folders', includePaths: ['/a', '/a/'] }).saved, '/a');
});

test('Einträge: Hinweise, Marker, Bereinigung der Agent-Antwort', () => {
  assert.equal(entryHint({ type: 'dir', defaultExcluded: false }), null);
  assert.equal(entryHint({ type: 'dir', defaultExcluded: true, excludeReason: 'system' }), 'standardmäßig ausgeschlossen (Systemordner)');
  assert.equal(entryHint({ type: 'dir', defaultExcluded: true, excludeReason: 'cache' }), 'standardmäßig ausgeschlossen (Cache)');
  assert.equal(entryHint({ type: 'dir', defaultExcluded: true, excludeReason: null }), 'standardmäßig ausgeschlossen (Systemordner/Cache/…)');
  assert.match(entryHint({ type: 'mount', defaultExcluded: false }), /anderes Laufwerk\/Netzlaufwerk/);
  assert.equal(entryHint(null), null);
  assert.equal(isMarkerEntry({ type: 'mount' }), true);
  assert.equal(isMarkerEntry({ type: 'dir', defaultExcluded: true }), true);
  assert.equal(isMarkerEntry({ type: 'drive' }), false);

  const list = normalizeEntries([
    { name: 'zeta', path: '/zeta', type: 'dir', hasChildren: false },
    { name: 'Alpha', path: '/alpha//', type: 'dir', hasChildren: true, defaultExcluded: true, excludeReason: 'system' },
    { name: 'dupe', path: '/zeta' },
    { name: 'kaputt', path: 'relativ' },
    { path: '/ohne-name', type: 'unbekannt' },
    null,
    { name: 'mnt', path: '/mnt', type: 'mount', defaultExcluded: true, excludeReason: 'mount' },
  ]);
  assert.deepEqual(list.map((e) => e.name), ['Alpha', 'mnt', 'ohne-name', 'zeta']);
  assert.equal(list[0].path, '/alpha');
  assert.equal(list[0].defaultExcluded, true);
  assert.equal(list[3].hasChildren, false);
  assert.equal(list[2].type, 'dir');
  assert.equal(list[2].hasChildren, true);
  assert.deepEqual(normalizeEntries(undefined), []);
  // Wurzeln: Reihenfolge des Geräts bleibt
  assert.deepEqual(normalizeEntries([{ name: 'D:\\', path: 'D:\\', type: 'drive' }, { name: 'C:\\', path: 'C:\\', type: 'drive' }], { keepOrder: true }).map((e) => e.path), ['D:\\', 'C:\\']);
});

// --- Einstellungen: neue Felder ----------------------------------------------------------------------------------------------

test('Einstellungen: excludePaths wird gelesen, geprüft und normalisiert gespeichert', () => {
  assert.deepEqual(withDefaults({}).excludePaths, []);
  const base = { scope: 'computer', includePaths: [], excludePaths: ['C:\\Users\\Max\\Videos'] };
  const form = toForm(base);
  assert.equal(form.excludePaths, 'C:\\Users\\Max\\Videos');
  form.excludePaths = 'c:/users/max/videos/\nC:\\Users\\Max\\VIDEOS\n/srv/x/';
  form.includePaths = '/mnt/a/\n/mnt/a';
  const { settings, errors } = fromForm(form, base);
  assert.deepEqual(errors, {});
  assert.deepEqual(settings.excludePaths, ['C:\\users\\max\\videos', '/srv/x']);
  assert.deepEqual(settings.includePaths, ['/mnt/a']);
  // relative Angaben und zu viele Einträge → Feldfehler (statt 422 vom Server)
  form.excludePaths = 'Videos\n/ok';
  assert.ok(fromForm(form, base).errors.excludePaths);
  form.excludePaths = Array.from({ length: 501 }, (_, i) => `/p${i}`).join('\n');
  assert.ok(fromForm(form, base).errors.excludePaths);
  form.excludePaths = '';
  form.includePaths = '*.iso';
  assert.ok(fromForm(form, base).errors.includePaths);
  form.includePaths = Array.from({ length: 101 }, (_, i) => `/p${i}`).join('\n');
  assert.ok(fromForm(form, base).errors.includePaths);
  // ältere Stände ohne excludePaths
  assert.deepEqual(fromForm(toForm({}), {}).settings.excludePaths, []);
});

// --- Abfrage über den Agent --------------------------------------------------------------------------------------------------

/** Falsche Uhr: sleep zählt die Zeit weiter, ohne zu warten. */
function fakeClock() {
  let t = 0;
  return { now: () => t, sleep: async (ms) => { t += ms; } };
}

const ENTRY = { name: 'Dokumente', path: 'C:\\Users\\Max\\Documents', type: 'dir', hasChildren: true, defaultExcluded: false, excludeReason: null };

test('Ordnerabfrage: POST, dann Abfrage alle 500 ms bis „done“', async () => {
  const clock = fakeClock();
  const calls = [];
  let polls = 0;
  const request = async (path, o = {}) => {
    calls.push([o.method || 'GET', path, o.json, o.retries]);
    if (o.method === 'POST') return { requestId: 'r-1', state: 'pending' };
    return ++polls < 4 ? { state: 'pending' } : { state: 'done', path: 'C:\\Users\\Max', entries: [ENTRY], truncated: true, error: null };
  };
  const waiting = [];
  const res = await browseDevice('dev 1', 'C:\\Users\\Max', { request, ...clock, onWaiting: (ms) => waiting.push(ms) });
  assert.deepEqual(calls[0], ['POST', '/devices/dev%201/browse', { path: 'C:\\Users\\Max' }, 0]);
  assert.equal(calls[1][1], '/devices/dev%201/browse/r-1');
  assert.equal(calls.length, 5);
  assert.equal(res.truncated, true);
  assert.equal(res.entries[0].name, 'Dokumente');
  assert.equal(BROWSE_POLL_MS, 500);
  assert.deepEqual(waiting, [500, 1000, 1500]);
});

test('Ordnerabfrage: leerer Pfad = Wurzeln, Reihenfolge der Laufwerke bleibt', async () => {
  const clock = fakeClock();
  const request = async (path, o = {}) => (o.method === 'POST'
    ? { requestId: 'r' }
    : { state: 'done', entries: [{ name: 'D:\\', path: 'D:\\', type: 'drive' }, { name: 'C:\\', path: 'C:\\', type: 'drive' }] });
  const res = await browseDevice('d', '', { request, ...clock });
  assert.deepEqual(res.entries.map((e) => e.path), ['D:\\', 'C:\\']);
});

test('Ordnerabfrage: Zeitüberschreitung nach 60 s', async () => {
  const clock = fakeClock();
  let polls = 0;
  const request = async (path, o = {}) => {
    if (o.method === 'POST') return { requestId: 'r' };
    polls++;
    return { state: 'pending' };
  };
  await assert.rejects(browseDevice('d', '/', { request, ...clock }), (e) => e instanceof BrowseError && e.code === 'timeout' && /60 Sekunden/.test(e.message));
  assert.equal(polls, 120); // alle 500 ms, nicht über 60 s hinaus
});

test('Ordnerabfrage: Fehlerfälle werden verständlich gemeldet', async () => {
  const clock = fakeClock();
  const post = (err) => async (path, o = {}) => { if (o.method === 'POST') throw err; return {}; };
  await assert.rejects(browseDevice('d', '/', { request: post(new ApiError(409, 'device_offline', 'x')), ...clock }), (e) => e.code === 'offline' && /offline/.test(e.message));
  await assert.rejects(browseDevice('d', '/', { request: post(new ApiError(429, 'rate_limited', 'x')), ...clock }), (e) => e.code === 'busy');
  await assert.rejects(browseDevice('d', '/', { request: post(new ApiError(404, 'not_found', 'x')), ...clock }), (e) => e.code === 'gone');
  await assert.rejects(browseDevice('d', '/', { request: post(new ApiError(0, 'network', 'Keine Verbindung zum Server')), ...clock }), (e) => e.code === 'network');
  const answer = (res) => async (path, o = {}) => (o.method === 'POST' ? { requestId: 'r' } : res);
  await assert.rejects(browseDevice('d', '/x', { request: answer({ state: 'error', error: 'Zugriff verweigert' }), ...clock }), (e) => e.code === 'device' && /Zugriff verweigert/.test(e.message));
  await assert.rejects(browseDevice('d', '/x', { request: answer({ state: 'error', error: null }), ...clock }), (e) => e.code === 'device' && /unbekannter Fehler/.test(e.message));
  await assert.rejects(browseDevice('d', '/x', { request: answer({ state: 'expired' }), ...clock }), (e) => e.code === 'expired');
  await assert.rejects(browseDevice('d', '/x', { request: async (p, o = {}) => (o.method === 'POST' ? {} : {}), ...clock }), (e) => e.code === 'network');
});

test('Ordnerabfrage: kurze Netzaussetzer beim Abfragen werden überbrückt, eine unbekannte Anfrage gilt als abgelaufen', async () => {
  const clock = fakeClock();
  let n = 0;
  const flaky = async (path, o = {}) => {
    if (o.method === 'POST') return { requestId: 'r' };
    if (++n <= 2) throw new ApiError(0, 'network', 'Keine Verbindung zum Server');
    return { state: 'done', entries: [] };
  };
  assert.deepEqual((await browseDevice('d', '/', { request: flaky, ...clock })).entries, []);
  const dead = async (path, o = {}) => { if (o.method === 'POST') return { requestId: 'r' }; throw new ApiError(0, 'network', 'Keine Verbindung zum Server'); };
  await assert.rejects(browseDevice('d', '/', { request: dead, ...clock }), (e) => e.code === 'network');
  const gone = async (path, o = {}) => { if (o.method === 'POST') return { requestId: 'r' }; throw new ApiError(404, 'not_found', 'x'); };
  await assert.rejects(browseDevice('d', '/', { request: gone, ...clock }), (e) => e.code === 'expired');
});

test('Ordnerabfrage: Abbruch beendet die Abfrage sofort', async () => {
  const ac = new AbortController();
  const request = async (path, o = {}) => {
    if (o.method === 'POST') return { requestId: 'r' };
    ac.abort();
    return { state: 'pending' };
  };
  await assert.rejects(browseDevice('d', '/', { request, signal: ac.signal, sleep: async () => {}, now: () => 0 }), (e) => e.code === 'aborted');
  assert.equal(describeBrowseError(new BrowseError('x', 'y')).code, 'x');
  assert.equal(describeBrowseError(new Error('boom')).message, 'boom');
});

test('Begrenzer: höchstens n Abfragen gleichzeitig, der Rest wartet der Reihe nach', async () => {
  const limit = createLimiter(2);
  let running = 0;
  let peak = 0;
  const order = [];
  const job = (i) => limit(async () => {
    running++;
    peak = Math.max(peak, running);
    await new Promise((r) => setTimeout(r, 5));
    running--;
    order.push(i);
    return i;
  });
  const res = await Promise.all([1, 2, 3, 4, 5].map(job));
  assert.deepEqual(res, [1, 2, 3, 4, 5]);
  assert.equal(peak, 2);
  assert.deepEqual(order, [1, 2, 3, 4, 5]);
  await assert.rejects(limit(async () => { throw new Error('x'); }));
  assert.equal(await limit(async () => 'weiter'), 'weiter');
});
