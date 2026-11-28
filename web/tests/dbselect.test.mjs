import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests der Datenbank-Auswahl (Vererbung, minimale Regeln, Mehrfachaktionen, Prüfung): node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  CONTENT_DAYS, DB_DAY_PRESETS, INHERIT, MAX_RULES, buildApiDbSettings, contentKey, daysToText, dbSettingsEqual, defaultDbSettings, describeResolution, describeSource,
  effectiveMode, indexRules, instanceEnabled, isNewerScan, makeNameFilter, mapServerFields, mergeDbIntoSettings, minimizeRules, nextContentDue,
  nodeKey, normalizeDbSettings, offReason, orphanRules, parseDaysInput, resolveDatabase, resolveTable, sortedDatabases, sortedTables,
  summarizeDatabase, summarizeInstance, validateDbSettings, withBulkRules, withDefaultMode, withEnabled, withInstanceEnabled, withRule, withoutRules,
  checkTableDays, commonTableDayOptions, dbLastContent, effectiveDbInterval, intervalText, nextTableContent, roundToInterval, tableDayOptions,
  tableIntervalProblems, withRoundedTableIntervals,
} from '../js/dbselect.js';
import { fromForm, toForm, withDefaults } from '../js/devsettings.js';

const I = 'mysql-default';
const rule = (database, table, mode, contentEveryDays = null, instance = I) => ({ instance, database, table, mode, contentEveryDays });
const res = (s, db, table) => resolveTable(s, indexRules(s), I, db, table);

const INV_INSTANCE = {
  id: I, engine: 'mariadb', version: '10.11.6', endpoint: '/run/mysqld/mysqld.sock', credentialSource: 'socket', error: null,
  databases: [
    { name: 'wordpress', sizeBytes: 3000, tables: [
      { name: 'wp_posts', kind: 'table', engine: 'InnoDB', rows: 100, sizeBytes: 1000 },
      { name: 'wp_options', kind: 'table', engine: 'InnoDB', rows: 10, sizeBytes: 500 },
      { name: 'wp_view', kind: 'view', engine: null, rows: null, sizeBytes: 0 },
    ] },
    { name: 'logs', sizeBytes: 9000, tables: [
      { name: 'log_access', kind: 'table', engine: 'InnoDB', rows: 9000, sizeBytes: 5000 },
      { name: 'log_error', kind: 'table', engine: 'InnoDB', rows: 100, sizeBytes: 2000 },
      { name: 'users', kind: 'table', engine: 'InnoDB', rows: 5, sizeBytes: 100 },
    ] },
    { name: 'information_schema', system: true, sizeBytes: 0, tables: [] },
    { name: 'Archiv', sizeBytes: 1, tables: [{ name: 't10', kind: 'table', sizeBytes: 1 }, { name: 't2', kind: 'table', sizeBytes: 1 }, { name: 'T1', kind: 'table', sizeBytes: 1 }] },
  ],
};

// --- Lesen --------------------------------------------------------------------------------------------

test('Vorgaben: ohne Angaben gilt „Struktur + Inhalt“, alles an, keine Regeln', () => {
  assert.deepEqual(defaultDbSettings(), { enabled: true, defaultMode: 'full', instances: {}, rules: [] });
  assert.deepEqual(normalizeDbSettings(undefined), defaultDbSettings());
  assert.deepEqual(normalizeDbSettings(null), defaultDbSettings());
  assert.deepEqual(normalizeDbSettings([]), defaultDbSettings());
  assert.deepEqual(normalizeDbSettings({}), defaultDbSettings());
});

test('Lesen: Unbekanntes bleibt, Kaputtes entfällt, Doppelte: die letzte gilt', () => {
  const s = normalizeDbSettings({
    enabled: false, defaultMode: 'structure', zukunft: 1,
    instances: { a: { enabled: false, x: 1 }, b: { enabled: true }, c: 'kaputt', d: {} },
    rules: [
      rule('w', null, 'skip'),
      rule('w', null, 'full', 7),
      { instance: I, database: 'w', table: 't', mode: 'unbekannt' },
      { instance: '', database: 'w', table: null, mode: 'full' },
      { instance: I, database: '', table: null, mode: 'full' },
      { instance: I, database: 'w', table: '', mode: 'full' },
      { instance: I, database: 'w', table: 5, mode: 'full' },
      null, 'text',
      { instance: I, database: 'w', mode: 'structure', contentEveryDays: 3 }, // table fehlt = Datenbankregel; Tage nur bei full
    ],
  });
  assert.equal(s.enabled, false);
  assert.equal(s.defaultMode, 'structure');
  assert.equal(s.zukunft, 1);
  assert.deepEqual(s.instances, { a: { enabled: false, x: 1 }, b: { enabled: true }, d: { enabled: true } });
  // Die letzte Datenbankregel (ohne table) überschreibt die frühere derselben Datenbank
  assert.deepEqual(s.rules, [rule('w', null, 'structure', null)]);
  assert.equal(normalizeDbSettings({ defaultMode: 'kaputt' }).defaultMode, 'full');
  assert.equal(normalizeDbSettings({ enabled: 0 }).enabled, true, 'nur ausdrückliches false schaltet aus');
});

test('Lesen: Tage nur bei „Struktur + Inhalt“', () => {
  const s = normalizeDbSettings({ rules: [rule('a', null, 'structure', 5), rule('b', 't', 'skip', 5), rule('c', null, 'full', 5), rule('d', null, 'full', undefined)] });
  assert.deepEqual(s.rules.map((r) => r.contentEveryDays), [null, null, 5, null]);
});

// --- Vererbung ------------------------------------------------------------------------------------------

test('Auflösung: Tabelle → Datenbank → Standard', () => {
  const s = normalizeDbSettings({
    defaultMode: 'full',
    rules: [rule('logs', null, 'structure'), rule('logs', 'users', 'full', 30), rule('wordpress', 'wp_options', 'skip')],
  });
  assert.deepEqual(pick(res(s, 'logs', 'log_access')), { mode: 'structure', days: null, source: 'database' });
  assert.deepEqual(pick(res(s, 'logs', 'users')), { mode: 'full', days: 30, source: 'table' });
  assert.deepEqual(pick(res(s, 'wordpress', 'wp_posts')), { mode: 'full', days: null, source: 'default' });
  assert.deepEqual(pick(res(s, 'wordpress', 'wp_options')), { mode: 'skip', days: null, source: 'table' });
  // Unbekannte (neue) Datenbanken und Tabellen fallen unter den Standard
  assert.deepEqual(pick(res(s, 'neu', 'neu_tabelle')), { mode: 'full', days: null, source: 'default' });
  const s2 = withDefaultMode(s, 'structure');
  assert.deepEqual(pick(res(s2, 'neu', 'neu_tabelle')), { mode: 'structure', days: null, source: 'default' });
  assert.deepEqual(pick(res(s2, 'logs', 'users')), { mode: 'full', days: 30, source: 'table' });
});

function pick(r) {
  return { mode: r.mode, days: r.contentEveryDays, source: r.source };
}

test('Auflösung: eine Tabellenregel schlägt auch eine übergeordnete Regel „Nicht sichern“', () => {
  const s = normalizeDbSettings({ rules: [rule('logs', null, 'skip'), rule('logs', 'users', 'full')] });
  assert.equal(res(s, 'logs', 'users').mode, 'full');
  assert.equal(res(s, 'logs', 'log_access').mode, 'skip');
  assert.equal(resolveDatabase(s, indexRules(s), I, 'logs').mode, 'skip');
  assert.equal(resolveDatabase(s, indexRules(s), I, 'andere').source, 'default');
});

test('Auflösung: Regeln gelten nur für ihre Instanz und Datenbank (gleiche Namen anderswo)', () => {
  const s = normalizeDbSettings({ rules: [rule('logs', 'users', 'skip', null, 'postgresql-main'), rule('wp', null, 'structure')] });
  const idx = indexRules(s);
  assert.equal(resolveTable(s, idx, I, 'logs', 'users').mode, 'full');
  assert.equal(resolveTable(s, idx, 'postgresql-main', 'logs', 'users').mode, 'skip');
  assert.equal(resolveTable(s, idx, I, 'wp', 'users').mode, 'structure');
  assert.equal(resolveTable(s, idx, I, 'logs', 'wp').mode, 'full');
});

test('Auflösung: Namen mit Sonderzeichen und dem Trenner kollidieren nicht', () => {
  const s = normalizeDbSettings({ rules: [rule('a', 'b/c', 'skip'), rule('a/b', 'c', 'structure')] });
  assert.equal(res(s, 'a', 'b/c').mode, 'skip');
  assert.equal(res(s, 'a/b', 'c').mode, 'structure');
  assert.equal(res(s, 'a', 'c').mode, 'full');
  assert.notEqual(nodeKey({ instance: 'i', database: 'a', table: 'b' }), nodeKey({ instance: 'i', database: 'a', table: null }));
});

test('Auflösung: Instanz aus bzw. Datenbanken ganz aus → nichts wird gesichert', () => {
  let s = normalizeDbSettings({ rules: [rule('logs', 'users', 'full')] });
  assert.equal(instanceEnabled(s, I), true);
  assert.equal(offReason(s, I), null);
  s = withInstanceEnabled(s, I, false);
  assert.equal(instanceEnabled(s, I), false);
  assert.equal(offReason(s, I), 'instance');
  assert.equal(offReason(s, 'andere'), null);
  let r = res(s, 'logs', 'users');
  assert.equal(r.off, 'instance');
  assert.equal(r.mode, 'full', 'die Regelkette bleibt sichtbar');
  assert.equal(effectiveMode(r), 'skip');
  assert.match(describeResolution(r), /Instanz aus/);
  s = withEnabled(withInstanceEnabled(s, I, true), false);
  r = res(s, 'logs', 'users');
  assert.equal(r.off, 'disabled');
  assert.equal(effectiveMode(r), 'skip');
  assert.match(describeResolution(r), /Datenbanken aus/);
});

test('Texte: Auflösung und Quelle', () => {
  const s = normalizeDbSettings({ rules: [rule('logs', null, 'full', 7), rule('logs', 'users', 'structure'), rule('w', 'x', 'full', 1)] });
  assert.equal(describeResolution(res(s, 'logs', 'log_access')), 'Struktur + Inhalt, Inhalt alle 7 Tage');
  assert.equal(describeResolution(res(s, 'logs', 'users')), 'Nur Struktur');
  assert.equal(describeResolution(res(s, 'w', 'x')), 'Struktur + Inhalt, Inhalt alle 1 Tag');
  assert.equal(describeResolution(res(s, 'andere', 'x')), 'Struktur + Inhalt');
  assert.equal(describeSource(res(s, 'logs', 'users'), { database: 'logs' }), 'eigene Regel');
  assert.equal(describeSource(res(s, 'logs', 'log_access'), { database: 'logs' }), 'von Datenbank logs');
  assert.equal(describeSource(res(s, 'andere', 'x'), { database: 'andere' }), 'Standard');
});

// --- Ändern und minimale Regeln ----------------------------------------------------------------------

test('Regeln setzen: ersetzt die vorhandene Regel, „wie übergeordnet“ entfernt sie', () => {
  let s = defaultDbSettings();
  s = withRule(s, { instance: I, database: 'logs' }, { mode: 'structure' });
  s = withRule(s, { instance: I, database: 'logs', table: 'users' }, { mode: 'full', contentEveryDays: 7 });
  assert.equal(s.rules.length, 2);
  s = withRule(s, { instance: I, database: 'logs', table: 'users' }, { mode: 'skip', contentEveryDays: 7 });
  assert.equal(s.rules.length, 2);
  assert.deepEqual(s.rules.find((r) => r.table === 'users'), rule('logs', 'users', 'skip', null), 'Tage entfallen bei „Nicht sichern“');
  s = withRule(s, { instance: I, database: 'logs', table: 'users' }, null);
  assert.deepEqual(s.rules, [rule('logs', null, 'structure')]);
  s = withRule(s, { instance: I, database: 'logs' }, null);
  assert.deepEqual(s.rules, []);
  assert.throws(() => withRule(s, { instance: I, database: 'x' }, { mode: 'kaputt' }), TypeError);
  assert.equal(INHERIT, 'inherit');
});

test('Regeln setzen: ändert das Original nicht', () => {
  const s = defaultDbSettings();
  const copy = JSON.stringify(s);
  withRule(s, { instance: I, database: 'a' }, { mode: 'skip' });
  withInstanceEnabled(s, I, false);
  withDefaultMode(s, 'skip');
  withEnabled(s, false);
  withBulkRules(s, I, [{ database: 'a', table: 'b' }], { mode: 'skip' });
  assert.equal(JSON.stringify(s), copy);
});

test('Minimieren: keine Regel, die nur den geerbten Wert wiederholt', () => {
  const s = normalizeDbSettings({
    defaultMode: 'full',
    rules: [
      rule('a', null, 'full'), // wiederholt den Standard → weg
      rule('a', 't1', 'full'), // wiederholt den Standard (Datenbankregel selbst entfällt) → weg
      rule('b', null, 'structure'),
      rule('b', 't1', 'structure'), // wiederholt die Datenbankregel → weg
      rule('b', 't2', 'full'), // weicht von der Datenbank ab → bleibt, obwohl gleich dem Standard
      rule('c', null, 'full', 7), // anderes Intervall als der Standard → bleibt
      rule('c', 't1', 'full', 7), // wiederholt die Datenbankregel → weg
      rule('c', 't2', 'full'), // „jedes Mal“ weicht von „alle 7 Tage“ ab → bleibt
      rule('d', 't1', 'full', 3), // Intervall weicht vom Standard ab → bleibt
      rule('e', 't1', 'skip'),
    ],
  });
  const m = minimizeRules(s);
  assert.deepEqual(m.rules.map((r) => `${r.database}.${r.table}:${r.mode}:${r.contentEveryDays}`).sort(), [
    'b.null:structure:null', 'b.t2:full:null', 'c.null:full:7', 'c.t2:full:null', 'd.t1:full:3', 'e.t1:skip:null',
  ]);
});

test('Minimieren: verändert die Auflösung keiner Tabelle', () => {
  const s = normalizeDbSettings({
    defaultMode: 'structure',
    rules: [rule('a', null, 'structure'), rule('a', 't1', 'full'), rule('a', 't2', 'structure'), rule('b', null, 'full', 2), rule('b', 't1', 'full', 2), rule('b', 't2', 'skip'), rule('c', 't1', 'structure')],
  });
  const m = minimizeRules(s);
  assert.ok(m.rules.length < s.rules.length);
  for (const db of ['a', 'b', 'c', 'neu']) {
    for (const t of ['t1', 't2', 't3']) {
      const [a, b] = [res(m, db, t), res(s, db, t)]; // gleicher Modus und gleiches Intervall (die Quelle darf wechseln)
      assert.deepEqual([a.mode, a.contentEveryDays], [b.mode, b.contentEveryDays], `${db}.${t}`);
    }
  }
  assert.equal(minimizeRules(m), m, 'schon minimal → dasselbe Objekt');
});

test('Minimieren: Wechsel des Standards macht Regeln überflüssig bzw. nötig', () => {
  let s = normalizeDbSettings({ defaultMode: 'full', rules: [rule('logs', null, 'structure')] });
  assert.equal(minimizeRules(s).rules.length, 1);
  s = withDefaultMode(s, 'structure');
  assert.equal(minimizeRules(s).rules.length, 0);
  assert.equal(res(minimizeRules(s), 'logs', 'x').mode, 'structure');
});

test('API-Objekt: feste Reihenfolge, contentEveryDays immer vorhanden, Instanzen nur mit Abweichung', () => {
  let s = normalizeDbSettings({ defaultMode: 'full', instances: { a: { enabled: true }, b: { enabled: false }, c: { enabled: true, extra: 1 } } });
  s = withRule(s, { instance: I, database: 'z' }, { mode: 'skip' });
  s = withRule(s, { instance: I, database: 'a', table: 'y' }, { mode: 'full', contentEveryDays: 7 });
  s = withRule(s, { instance: I, database: 'a', table: 'x' }, { mode: 'structure' });
  s = withRule(s, { instance: I, database: 'a' }, { mode: 'full' }); // überflüssig
  const api = buildApiDbSettings(s);
  assert.deepEqual(api, {
    enabled: true, defaultMode: 'full', instances: { b: { enabled: false }, c: { enabled: true, extra: 1 } },
    rules: [
      { instance: I, database: 'a', table: 'x', mode: 'structure', contentEveryDays: null },
      { instance: I, database: 'a', table: 'y', mode: 'full', contentEveryDays: 7 },
      { instance: I, database: 'z', table: null, mode: 'skip', contentEveryDays: null },
    ],
  });
  // Roundtrip: vom Server gelesen und wieder gebaut ergibt dasselbe
  assert.deepEqual(buildApiDbSettings(normalizeDbSettings(api)), api);
});

test('Gleichheit: Reihenfolge und überflüssige Regeln spielen keine Rolle', () => {
  const a = normalizeDbSettings({ rules: [rule('a', 'x', 'skip'), rule('b', null, 'structure')] });
  const b = normalizeDbSettings({ rules: [rule('b', null, 'structure'), rule('a', 'x', 'skip'), rule('c', null, 'full')] });
  assert.ok(dbSettingsEqual(a, b));
  assert.ok(!dbSettingsEqual(a, withDefaultMode(a, 'skip')));
  assert.ok(!dbSettingsEqual(a, withEnabled(a, false)));
  assert.ok(!dbSettingsEqual(a, withInstanceEnabled(a, I, false)));
  assert.ok(dbSettingsEqual(a, withInstanceEnabled(a, I, true)), 'ausdrücklich „an“ ist der Standard');
});

test('Geräte-Einstellungen: databases ersetzt, databaseDumps zieht nur nach, wenn es vorhanden war', () => {
  const api = buildApiDbSettings(withEnabled(defaultDbSettings(), false));
  const withOld = mergeDbIntoSettings({ intervalHours: 24, databaseDumps: true, databases: { enabled: true } }, api);
  assert.equal(withOld.databaseDumps, false);
  assert.equal(withOld.databases, api);
  assert.equal(withOld.intervalHours, 24);
  const without = mergeDbIntoSettings({ intervalHours: 24 }, api);
  assert.ok(!('databaseDumps' in without));
  assert.deepEqual(mergeDbIntoSettings(null, api), { databases: api });
});

test('Geräteformular: databases.enabled gilt für das ältere Feld databaseDumps', () => {
  const base = { ...withDefaults({}), databaseDumps: true, databases: { enabled: false, defaultMode: 'full', instances: {}, rules: [] } };
  const { settings, errors } = fromForm(toForm(base), base);
  assert.deepEqual(errors, {});
  assert.equal(settings.databaseDumps, false);
  assert.deepEqual(settings.databases, base.databases, 'databases bleibt beim Speichern der übrigen Einstellungen unverändert');
  // Ohne databases (älterer Server) bleibt das Kästchen maßgeblich
  const old = { ...withDefaults({}), databaseDumps: true };
  const form = toForm(old);
  form.databaseDumps = false;
  assert.equal(fromForm(form, old).settings.databaseDumps, false);
  assert.equal(withDefaults({ databases: { enabled: false } }).databaseDumps, false);
  assert.equal(withDefaults({}).databaseDumps, true);
});

// --- Mehrfachaktionen ------------------------------------------------------------------------------------

test('Namensfilter: Teiltext, Platzhalter, Groß-/Kleinschreibung', () => {
  const f = makeNameFilter('LOG_');
  assert.ok(f('log_access') && f('my_log_x') && !f('users'));
  const prefix = makeNameFilter('log_*');
  assert.ok(prefix('log_access') && prefix('LOG_X') && !prefix('my_log_x'));
  const suffix = makeNameFilter('*_tmp');
  assert.ok(suffix('a_tmp') && !suffix('a_tmp2'));
  const one = makeNameFilter('t?');
  assert.ok(one('t1') && !one('t10') && !one('t'));
  assert.ok(makeNameFilter('')('x') && makeNameFilter('   ')('x') && makeNameFilter(undefined)('x'));
  // Zeichen mit Bedeutung im regulären Ausdruck sind gewöhnliche Zeichen
  const dots = makeNameFilter('a.b*');
  assert.ok(dots('a.b_c') && !dots('axb_c'));
  assert.ok(makeNameFilter('(x)+*')('(x)+y') && !makeNameFilter('(x)+*')('xy'));
  assert.ok(makeNameFilter('a[1]*')('a[1]z') && !makeNameFilter('a[1]*')('a1z'));
  assert.ok(makeNameFilter('$*')('$x'));
  assert.ok(makeNameFilter('a\\b*')('a\\bc'));
  assert.ok(makeNameFilter('wp_*_meta')('wp_post_meta'));
  // Zeilenumbruch im Namen (kaputt, aber möglich) bricht das Muster nicht
  assert.ok(makeNameFilter('a*')('a\nb'));
});

test('Mehrfachaktion: alle Tabellen mit Präfix „log_“ auf „Nur Struktur“', () => {
  let s = defaultDbSettings();
  const match = makeNameFilter('log_*');
  const hits = [];
  for (const db of INV_INSTANCE.databases) for (const t of db.tables) if (match(t.name)) hits.push({ database: db.name, table: t.name });
  assert.deepEqual(hits.map((h) => h.table), ['log_access', 'log_error']);
  s = withBulkRules(s, I, hits, { mode: 'structure' });
  assert.equal(s.rules.length, 2, 'Regeln je Tabelle, keine Datenbankregel');
  assert.equal(res(s, 'logs', 'log_access').mode, 'structure');
  assert.equal(res(s, 'logs', 'log_error').mode, 'structure');
  assert.equal(res(s, 'logs', 'users').mode, 'full');
  assert.equal(res(s, 'logs', 'log_neu').mode, 'full', 'später angelegte Tabellen sind nicht betroffen');
  // erneut auf „wie übergeordnet“ → Regeln weg
  s = withBulkRules(s, I, hits, null);
  assert.deepEqual(s.rules, []);
});

test('Mehrfachaktion: ersetzt vorhandene Regeln, lässt andere unberührt; Minimieren räumt auf', () => {
  let s = normalizeDbSettings({ rules: [rule('logs', 'log_access', 'skip'), rule('logs', 'users', 'skip'), rule('logs', null, 'structure')] });
  s = withBulkRules(s, I, [{ database: 'logs', table: 'log_access' }, { database: 'logs', table: 'log_error' }], { mode: 'structure' });
  assert.equal(res(s, 'logs', 'users').mode, 'skip');
  assert.equal(res(s, 'logs', 'log_access').mode, 'structure');
  // Die beiden Regeln wiederholen nur die Datenbankregel → verschwinden beim Minimieren
  assert.deepEqual(minimizeRules(s).rules.map((r) => `${r.database}.${r.table}`).sort(), ['logs.null', 'logs.users']);
  // Mit Intervall
  s = withBulkRules(defaultDbSettings(), I, [{ database: 'a', table: 'x' }], { mode: 'full', contentEveryDays: 14 });
  assert.equal(s.rules[0].contentEveryDays, 14);
  s = withBulkRules(defaultDbSettings(), I, [{ database: 'a', table: 'x' }], { mode: 'skip', contentEveryDays: 14 });
  assert.equal(s.rules[0].contentEveryDays, null);
});

// --- Inventar ----------------------------------------------------------------------------------------------

test('Sortierung: Systemdatenbanken zuletzt, Namen natürlich und ohne Beachtung der Schreibweise', () => {
  assert.deepEqual(sortedDatabases(INV_INSTANCE).map((d) => d.name), ['Archiv', 'logs', 'wordpress', 'information_schema']);
  assert.deepEqual(sortedTables(INV_INSTANCE.databases[3]).map((t) => t.name), ['T1', 't2', 't10']);
  assert.deepEqual(sortedDatabases({}), []);
  assert.deepEqual(sortedTables(null), []);
  // Das Original bleibt unverändert
  assert.equal(INV_INSTANCE.databases[0].name, 'wordpress');
});

test('Zusammenfassung: wirksame Modi und Größe der Tabellen mit Inhalt (Ansichten zählen nicht)', () => {
  const s = normalizeDbSettings({ rules: [rule('logs', null, 'structure'), rule('logs', 'users', 'full'), rule('wordpress', 'wp_options', 'skip')] });
  const idx = indexRules(s);
  const wp = summarizeDatabase(s, idx, I, INV_INSTANCE.databases[0]);
  assert.deepEqual(wp, { tables: 3, full: 2, structure: 0, skip: 1, contentBytes: 1000, rules: 1 });
  const logs = summarizeDatabase(s, idx, I, INV_INSTANCE.databases[1]);
  assert.deepEqual(logs, { tables: 3, full: 1, structure: 2, skip: 0, contentBytes: 100, rules: 1 });
  const total = summarizeInstance(s, INV_INSTANCE);
  assert.equal(total.databases, 4);
  assert.equal(total.tables, 9);
  assert.deepEqual([total.full, total.structure, total.skip], [6, 2, 1]);
  // Instanz aus → nichts gesichert
  const off = summarizeInstance(withInstanceEnabled(s, I, false), INV_INSTANCE);
  assert.equal(off.full, 0);
  assert.equal(off.skip, 9);
  assert.equal(off.contentBytes, 0);
});

test('Verwaiste Regeln: für nicht mehr vorhandene Datenbanken, Tabellen und Instanzen', () => {
  const s = normalizeDbSettings({
    rules: [rule('logs', 'users', 'skip'), rule('weg', null, 'skip'), rule('logs', 'weg', 'skip'), rule('wordpress', null, 'structure'), rule('x', 'y', 'skip', null, 'andere-instanz')],
  });
  const inv = { scannedAt: '2026-10-17T10:00:00Z', instances: [INV_INSTANCE] };
  assert.deepEqual(orphanRules(s, inv).map((r) => `${r.instance}/${r.database}/${r.table}`).sort(), ['andere-instanz/x/y', `${I}/logs/weg`, `${I}/weg/null`]);
  assert.deepEqual(orphanRules(s, null), []);
  assert.deepEqual(orphanRules(s, {}), []);
  // Instanz mit Fehler oder ohne Datenbanken: nichts anfassen
  const broken = { instances: [{ ...INV_INSTANCE, error: 'Zugriff verweigert', databases: [] }] };
  assert.deepEqual(orphanRules(s, broken).map((r) => r.instance), ['andere-instanz']);
  const gone = withoutRules(s, orphanRules(s, inv));
  assert.deepEqual(gone.rules.map((r) => `${r.database}/${r.table}`).sort(), ['logs/users', 'wordpress/null']);
});

test('Inhalts-Intervall: Schlüssel, nächster Zeitpunkt', () => {
  assert.equal(contentKey('mysql-default', 'logs', 'log_access'), 'mysql-default/logs/log_access');
  const next = nextContentDue('2026-10-10T00:00:00Z', 7);
  assert.equal(next.toISOString(), '2026-10-17T00:00:00.000Z');
  assert.equal(nextContentDue(null, 7), null);
  assert.equal(nextContentDue('kaputt', 7), null);
  assert.equal(nextContentDue('2026-10-10T00:00:00Z', null), null);
  assert.equal(nextContentDue('2026-10-10T00:00:00Z', 0), null);
  assert.equal(nextContentDue('2026-10-10T00:00:00Z', 1.5), null);
});

test('Einlesen: neuer Zeitstempel erkennt ein abgeschlossenes Einlesen', () => {
  assert.equal(isNewerScan('2026-10-17T10:00:00Z', '2026-10-17T10:05:00Z'), true);
  assert.equal(isNewerScan('2026-10-17T10:00:00Z', '2026-10-17T10:00:00Z'), false);
  assert.equal(isNewerScan('2026-10-17T10:00:00Z', '2026-10-17T09:00:00Z'), false);
  assert.equal(isNewerScan(null, '2026-10-17T10:00:00Z'), true);
  assert.equal(isNewerScan(undefined, '2026-10-17T10:00:00Z'), true);
  assert.equal(isNewerScan('2026-10-17T10:00:00Z', null), false);
  assert.equal(isNewerScan(null, null), false);
  assert.equal(isNewerScan('2026-10-17T10:00:00+02:00', '2026-10-17T09:30:00Z'), true, 'Zeitzonen werden verglichen, nicht Texte');
});

// --- Prüfen ---------------------------------------------------------------------------------------------------

test('Eingabe Tage: leer, Zahl oder Text zum Melden', () => {
  assert.equal(parseDaysInput(''), null);
  assert.equal(parseDaysInput('  '), null);
  assert.equal(parseDaysInput(undefined), null);
  assert.equal(parseDaysInput('7'), 7);
  assert.equal(parseDaysInput(' 30 '), 30);
  assert.equal(parseDaysInput('0'), 0);
  assert.equal(parseDaysInput('1,5'), '1,5');
  assert.equal(parseDaysInput('-3'), '-3');
  assert.equal(parseDaysInput('abc'), 'abc');
  assert.equal(daysToText(7), '7');
  assert.equal(daysToText(null), '');
  assert.equal(daysToText('abc'), 'abc');
});

test('Prüfung: Tage 1…365 und ganze Zahlen (Datenbank frei, Tabelle nur „Immer“ oder Vielfaches)', () => {
  const ok = (days) => validateDbSettings(withRule(defaultDbSettings(), { instance: I, database: 'a', table: 't' }, { mode: 'full', contentEveryDays: days }));
  assert.equal(ok(null).ok, true);
  assert.equal(ok(2).ok, true);
  assert.equal(ok(CONTENT_DAYS[1]).ok, true);
  for (const bad of [0, 1, 366, -1, 1.5, 'abc', '1,5', Number.NaN]) {
    const v = ok(bad);
    assert.equal(v.ok, false, String(bad));
    assert.equal(v.errors[0].key, 'rule');
    assert.deepEqual([v.errors[0].rule.database, v.errors[0].rule.table], ['a', 't']);
  }
  // Datenbankregel: frei 1…365
  const db = (days) => validateDbSettings(withRule(defaultDbSettings(), { instance: I, database: 'a' }, { mode: 'full', contentEveryDays: days }));
  for (const good of [null, 1, 2, 10, 365]) assert.equal(db(good).ok, true, String(good));
  for (const bad of [0, 366, 1.5, 'x']) assert.equal(db(bad).ok, false, String(bad));
});

// --- Intervall der Tabelle richtet sich nach der Datenbank -----------------------------------------

const withDb = (days, mode = 'full') => withRule(defaultDbSettings(), { instance: I, database: 'a' }, { mode, contentEveryDays: days });
const dOf = (s, db = 'a') => effectiveDbInterval(s, indexRules(s), I, db);

test('Datenbank-Intervall D: Datenbankregel, sonst 1; nicht „Struktur + Inhalt“ → 1', () => {
  assert.equal(dOf(defaultDbSettings()), 1, 'ohne Regel jedes Backup');
  assert.equal(dOf(withDb(7)), 7);
  assert.equal(dOf(withDb(null)), 1);
  assert.equal(dOf(withDb(7), 'b'), 1, 'andere Datenbank');
  assert.equal(dOf(withDb(7, 'structure')), 1, 'Nur Struktur: kein Intervall');
  assert.equal(dOf(withDb(7, 'skip')), 1);
  assert.equal(dOf(withDb('abc')), 1, 'Eingabefehler zählt als 1 (wird bei der Datenbank gemeldet)');
  assert.equal(dOf(withDb(400)), 1);
  assert.equal(dOf({ ...defaultDbSettings(), defaultMode: 'structure' }), 1);
  assert.equal(effectiveDbInterval(withDb(7), indexRules(withDb(7)), 'andere-instanz', 'a'), 1);
});

test('Auswahl für Tabellen: nur Vielfache von D größer D, höchstens 365', () => {
  assert.deepEqual(tableDayOptions(1), [2, 3, 4, 5, 6, 7, 14, 21, 30, 60, 90, 180, 365]);
  for (const d of [1, 2, 3, 5, 7, 10, 14, 30, 45, 60, 90, 100, 180, 182, 365]) {
    const o = tableDayOptions(d);
    assert.ok(o.every((v) => v % d === 0 && v > d && v <= 365), `D=${d}: ${o}`);
    assert.deepEqual(o, [...new Set(o)].sort((a, b) => a - b), `D=${d} sortiert und ohne Doppelte`);
    assert.ok(o.length <= 20, `D=${d} begrenzt`);
  }
  const o7 = tableDayOptions(7);
  assert.deepEqual(o7.slice(0, 12), [14, 21, 28, 35, 42, 49, 56, 63, 70, 77, 84, 91]);
  assert.equal(o7.at(-1), 364, 'größtes Vielfaches ≤ 365');
  assert.ok(o7.includes(182), 'Vielfaches nahe 180');
  assert.deepEqual(tableDayOptions(200), [], '2·D über 365: nur „Immer“');
  assert.deepEqual(tableDayOptions(365), []);
  assert.deepEqual(tableDayOptions(122), [244], '3 · 122 = 366 liegt über 365');
  assert.deepEqual(tableDayOptions(0), tableDayOptions(1), 'unbrauchbares D zählt als 1');
  assert.ok(DB_DAY_PRESETS.every((v) => v >= 2 && v <= 365));
});

test('Mehrfachaktion: nur Werte, die für alle betroffenen Datenbanken passen', () => {
  assert.deepEqual(commonTableDayOptions([1]), tableDayOptions(1));
  assert.deepEqual(commonTableDayOptions([7]), tableDayOptions(7));
  assert.deepEqual(commonTableDayOptions([7, 7]), tableDayOptions(7));
  const both = commonTableDayOptions([2, 3]);
  assert.ok(both.length && both.every((v) => v % 6 === 0 && v > 3), String(both));
  assert.ok(both.includes(6), 'L = 6 ist größer als das größte D und für beide ein Vielfaches');
  assert.deepEqual(commonTableDayOptions([1, 7]), tableDayOptions(7));
  assert.deepEqual(commonTableDayOptions([200, 201]), [], 'gemeinsames Vielfaches über 365');
  assert.deepEqual(commonTableDayOptions([200]), []);
});

test('Prüfung Tabellenwert: „Immer“ oder Vielfaches von D größer D', () => {
  assert.equal(checkTableDays(null, 7), null);
  assert.equal(checkTableDays(14, 7), null);
  assert.equal(checkTableDays(364, 7), null);
  assert.equal(checkTableDays(5, 1), null);
  for (const bad of [7, 10, 8, 3]) assert.match(checkTableDays(bad, 7), /Passt nicht mehr zum Datenbank-Intervall \(alle 7 Tage\) – bitte neu wählen/, String(bad));
  assert.match(checkTableDays(1, 1), /jedes Backup/);
  assert.match(checkTableDays(366, 1), /erlaubt sind 1 bis 365/);
  assert.match(checkTableDays('x', 7), /ganze Zahl/);
  assert.equal(intervalText(1), 'jedes Backup');
  assert.equal(intervalText(7), 'alle 7 Tage');
});

test('Speichern: ändert der Nutzer D, werden nicht mehr passende Tabellenwerte gemeldet und gesperrt', () => {
  const T = (table) => ({ instance: I, database: 'a', table });
  let s = withDb(7);
  s = withRule(s, T('t14'), { mode: 'full', contentEveryDays: 14 });
  s = withRule(s, T('t20'), { mode: 'full', contentEveryDays: 20 });
  s = withRule(s, T('immer'), { mode: 'full', contentEveryDays: null });
  const v = validateDbSettings(s);
  assert.deepEqual(v.errors.map((e) => e.rule.table), ['t20'], '14 und „Immer“ passen zu D = 7');
  assert.match(v.errors[0].message, /alle 7 Tage/);
  // D von 7 auf 10: 14 passt nicht mehr, 20 passt jetzt
  s = withRule(s, { instance: I, database: 'a' }, { mode: 'full', contentEveryDays: 10 });
  assert.deepEqual(validateDbSettings(s).errors.map((e) => e.rule.table).sort(), ['t14']);
  assert.deepEqual(tableIntervalProblems(s).map((p) => p.rule.table), ['t14']);
  // D weg → jedes Backup: alle Vielfache von 1 passen
  s = withRule(s, { instance: I, database: 'a' }, { mode: 'full', contentEveryDays: null });
  assert.equal(validateDbSettings(s).ok, true);
  // Datenbank nur noch „Nur Struktur“: D = 1
  s = withRule(s, { instance: I, database: 'a' }, { mode: 'full', contentEveryDays: 30 });
  assert.equal(validateDbSettings(s).ok, false);
  s = withRule(s, { instance: I, database: 'a' }, { mode: 'structure' });
  assert.equal(validateDbSettings(s).ok, true, 'ohne Inhalt der Datenbank ist D = 1');
});

test('Speichern: Tabellenregel, die nur den Wert der Datenbank wiederholt, entfällt und ist kein Fehler', () => {
  let s = withDb(7);
  s = withRule(s, { instance: I, database: 'a', table: 't' }, { mode: 'full', contentEveryDays: 7 });
  assert.deepEqual(tableIntervalProblems(s), []);
  assert.equal(validateDbSettings(s).ok, true);
  assert.equal(buildApiDbSettings(s).rules.length, 1);
});

test('Runden: nächstes passendes Vielfaches nach oben, sonst „Immer“', () => {
  assert.equal(roundToInterval(10, 7), 14);
  assert.equal(roundToInterval(14, 7), 14);
  assert.equal(roundToInterval(15, 7), 21);
  assert.equal(roundToInterval(7, 7), null, 'D selbst = Immer');
  assert.equal(roundToInterval(3, 7), null);
  assert.equal(roundToInterval(1, 1), null);
  assert.equal(roundToInterval(2, 1), 2);
  assert.equal(roundToInterval(360, 7), 364);
  assert.equal(roundToInterval(365, 7), 364, 'nie über 365');
  assert.equal(roundToInterval(365, 200), null, 'kein Vielfaches ≤ 365 größer D');
  assert.equal(roundToInterval('x', 7), null);
});

test('Runden: alle nicht passenden Tabellen einer Datenbank, übrige unberührt, Original bleibt', () => {
  const T = (db, table) => ({ instance: I, database: db, table });
  let s = withDb(7);
  s = withRule(s, T('a', 'x'), { mode: 'full', contentEveryDays: 10 });
  s = withRule(s, T('a', 'y'), { mode: 'full', contentEveryDays: 21 });
  s = withRule(s, T('a', 'z'), { mode: 'full', contentEveryDays: 3 });
  s = withRule(s, T('b', 'x'), { mode: 'full', contentEveryDays: 10 }); // andere Datenbank (D = 1) – passt
  s = withRule(s, T('a', 's'), { mode: 'structure' });
  const before = JSON.stringify(s);
  const r = withRoundedTableIntervals(s, I, 'a');
  assert.equal(JSON.stringify(s), before);
  const days = Object.fromEntries(r.rules.filter((x) => x.table).map((x) => [`${x.database}.${x.table}`, x.contentEveryDays]));
  assert.deepEqual(days, { 'a.x': 14, 'a.y': 21, 'a.z': null, 'b.x': 10, 'a.s': null });
  assert.equal(validateDbSettings(r).ok, true);
  assert.equal(withRoundedTableIntervals(r, I, 'a'), r, 'nichts zu tun → dasselbe Objekt');
});

test('Nächster Inhalts-Dump: frühester Lauf der Datenbank mit letzter + Tage − D/2', () => {
  const L = '2026-10-01T00:00:00Z';
  const at = (iso, days, d, dbLast) => nextTableContent(iso, days, d, dbLast)?.toISOString();
  // gleicher Takt: nach genau `Tage`
  assert.equal(at(L, 14, 7, null), '2026-10-15T00:00:00.000Z');
  assert.equal(at(L, 7, 7, L), '2026-10-08T00:00:00.000Z', '„Immer“ bei D = 7: nächster Lauf der Datenbank');
  assert.equal(at(L, 5, 1, null), '2026-10-06T00:00:00.000Z');
  // Die Datenbank lief seitdem am 08.10.: Läufe 15.10., 22.10. … – 14 Tage ab 01.10. (− 3,5) sind am 15.10. erreicht
  assert.equal(at(L, 14, 7, '2026-10-08T00:00:00Z'), '2026-10-15T00:00:00.000Z');
  // Zeitversatz wird toleriert: Lauf am 12.10. liegt nach 01.10. + 14 − 3,5 Tage (= 11.10. 12:00) → schon dabei
  assert.equal(at(L, 14, 7, '2026-10-12T00:00:00Z'), '2026-10-12T00:00:00.000Z');
  // Lauf am 11.10. 00:00 ist noch zu früh → der nächste Lauf der Datenbank
  assert.equal(at(L, 14, 7, '2026-10-11T00:00:00Z'), '2026-10-18T00:00:00.000Z');
  assert.equal(nextTableContent(null, 7, 7), null);
  assert.equal(nextTableContent('kaputt', 7, 7), null);
  assert.equal(nextTableContent(L, null, 7), null);
  assert.equal(nextTableContent(L, 1.5, 7), null);
  assert.ok(nextTableContent(L, 3, 0).getTime() > Date.parse(L), 'unbrauchbares D zählt als 1');
});

test('Letzter Inhalts-Lauf der Datenbank: jüngster Dump irgendeiner Tabelle', () => {
  const db = { name: 'logs', tables: [{ name: 'a' }, { name: 'b' }, { name: 'c' }] };
  const last = { [contentKey(I, 'logs', 'a')]: '2026-10-01T00:00:00Z', [contentKey(I, 'logs', 'b')]: '2026-10-08T00:00:00Z', [contentKey(I, 'andere', 'c')]: '2026-10-15T00:00:00Z', [contentKey(I, 'logs', 'zz')]: '2026-10-16T00:00:00Z' };
  assert.equal(dbLastContent(last, I, db), '2026-10-08T00:00:00Z', 'nur Tabellen dieser Datenbank aus dem Inventar');
  assert.equal(dbLastContent({}, I, db), null);
  assert.equal(dbLastContent(null, I, db), null);
  assert.equal(dbLastContent({ x: 'kaputt' }, I, { name: 'logs', tables: [{ name: 'a' }] }), null);
});

test('Prüfung: ungültige Tage bei einer überflüssigen Regel sind kein Fehler mehr, bei „Nur Struktur“ entfallen sie', () => {
  const s = withRule(defaultDbSettings(), { instance: I, database: 'a', table: 't' }, { mode: 'structure', contentEveryDays: 999 });
  assert.equal(validateDbSettings(s).ok, true);
});

test('Prüfung: Standardmodus und Regelgrenze', () => {
  assert.equal(validateDbSettings({ ...defaultDbSettings(), defaultMode: 'kaputt' }).errors[0].key, 'defaultMode');
  const many = [];
  for (let i = 0; i <= MAX_RULES; i++) many.push(rule('d', `t${i}`, 'skip'));
  const v = validateDbSettings({ ...defaultDbSettings(), rules: many });
  assert.equal(v.ok, false);
  assert.equal(v.errors[0].key, 'rules');
  assert.match(v.errors[0].message, /2\.000/);
  // genau 2000 sind erlaubt
  assert.equal(validateDbSettings({ ...defaultDbSettings(), rules: many.slice(0, MAX_RULES) }).ok, true);
  // überflüssige Regeln zählen nicht mit
  const redundant = many.map((r) => ({ ...r, mode: 'full' }));
  assert.equal(validateDbSettings({ ...defaultDbSettings(), rules: redundant }).ok, true);
});

test('Server-Fehler: 422 fields den Knoten zuordnen', () => {
  const sent = [rule('a', 'x', 'full', 7), rule('b', null, 'skip')];
  const { byNode, general } = mapServerFields({
    'settings.databases.rules.0.contentEveryDays': 'muss zwischen 1 und 365 liegen',
    'settings.databases.rules.0.mode': 'ungültig',
    'settings.databases.rules.1.mode': 'ungültig',
    'settings.databases.defaultMode': 'ungültig',
    'settings.databases.rules.7.mode': 'gibt es nicht',
    'settings.intervalHours': 'x',
  }, sent);
  assert.equal(byNode.get(nodeKey(sent[0])), 'muss zwischen 1 und 365 liegen ungültig');
  assert.equal(byNode.get(nodeKey(sent[1])), 'ungültig');
  assert.deepEqual(general, ['ungültig', 'gibt es nicht', 'x']);
  assert.equal(mapServerFields({ 'databases.rules[1].mode': 'z' }, sent).byNode.get(nodeKey(sent[1])), 'z', 'auch ohne „settings.“ und mit eckigen Klammern');
  assert.deepEqual(mapServerFields(null, sent), { byNode: new Map(), general: [] });
});
