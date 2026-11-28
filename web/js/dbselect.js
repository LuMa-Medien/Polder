// Datenbank-Auswahl eines Servers (docs/API.md „Datenbanken“) – reine Logik ohne DOM.
//
// `settings.databases` = { enabled, defaultMode, instances: { <id>: { enabled } }, rules: [ { instance, database, table, mode, contentEveryDays } ] }.
// Auflösung je Tabelle: Regel für die Tabelle → Regel für die Datenbank (table: null) → defaultMode.
// Neue Datenbanken und Tabellen fallen automatisch unter defaultMode. Polder liest nur; hier steckt nur,
// WAS gesichert wird – nie ein Schreibzugriff auf die Datenbank.
//
// Intervall: Die Datenbank hat ein wirksames Inhalts-Intervall D (Datenbankregel, sonst 1 = jedes Backup; ist ihr Modus nicht
// `full`, ebenfalls 1). Eine Tabelle mit „Struktur + Inhalt“ darf nur „Immer“ (null, mit der Datenbank) oder ein Vielfaches
// von D größer D haben (höchstens 365). Passt ein Wert nach einer Änderung von D nicht mehr, markiert die Oberfläche ihn und
// validateDbSettings() verhindert das Speichern; „Passend runden“ (withRoundedTableIntervals) rundet auf das nächste Vielfache auf.
//
// Die Oberfläche arbeitet auf einer Kopie dieses Objekts (immer neue Objekte, nie Änderung am Ort) und
// erzeugt vor dem Speichern mit buildApiDbSettings() die minimale Fassung: keine Regel, die nur den
// geerbten Wert wiederholt.

import { locale, number, labels, t } from './i18n.js';

export const MODES = Object.freeze(['full', 'structure', 'skip']);
export const MODE_LABELS = labels('backup.dbsel.mode', ['full', 'structure', 'skip']);
export const MAX_RULES = 2000;
export const CONTENT_DAYS = Object.freeze([1, 365]);
/** Auswahl für das Intervall einer Datenbank (zusätzlich „Bei jedem Backup“ und „Anderer Wert …“). */
export const DB_DAY_PRESETS = Object.freeze([2, 3, 7, 14, 30, 60, 90, 180, 365]);
const DAY_LIST_1 = Object.freeze([2, 3, 4, 5, 6, 7, 14, 21, 30, 60, 90, 180, 365]);
const DAY_MS = 86_400_000;
/** Wert der Auswahl „wie übergeordnet“ (keine eigene Regel). */
export const INHERIT = 'inherit';

const SEP = '\u0000';

export const isMode = (m) => typeof m === 'string' && MODES.includes(m);

/** Zugangsquellen des Agents (credentialSource) für die Anzeige. */
export const CREDENTIAL_LABELS = Object.freeze({
  get socket() { return t('backup.dbsel.cred_socket'); },
  'debian.cnf': '/etc/mysql/debian.cnf',
  plesk: 'Plesk (/etc/psa/.psa.shadow)',
  'my.cnf': '/root/.my.cnf',
  get peer() { return t('backup.dbsel.cred_peer'); },
  get manual() { return t('backup.dbsel.cred_manual'); },
  get none() { return t('backup.dbsel.cred_none'); },
});

export const ENGINE_LABELS = Object.freeze({ mysql: 'MySQL', mariadb: 'MariaDB', postgresql: 'PostgreSQL' });

// --- Einstellungen lesen -----------------------------------------------------------------------

export function defaultDbSettings() {
  return { enabled: true, defaultMode: 'full', instances: {}, rules: [] };
}

/** Schlüssel einer Regel bzw. eines Knotens (instance, database, table|null). */
export function nodeKey(ref) {
  return [ref.instance, ref.database ?? '', ref.table ?? ''].join(SEP);
}

function cleanDays(mode, days) {
  if (mode !== 'full') return null;
  if (days === undefined || days === null || days === '') return null;
  return days;
}

/**
 * Einstellungen des Servers (`settings.databases` bzw. `settings` aus GET …/databases) vervollständigen.
 * Unbekannte Felder bleiben erhalten; unbrauchbare Regeln entfallen; bei doppelten Regeln gilt die letzte.
 */
export function normalizeDbSettings(raw) {
  const r = raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : {};
  const instances = {};
  if (r.instances && typeof r.instances === 'object' && !Array.isArray(r.instances)) {
    for (const [id, v] of Object.entries(r.instances)) if (v && typeof v === 'object') instances[id] = { ...v, enabled: v.enabled !== false };
  }
  const byKey = new Map();
  for (const x of Array.isArray(r.rules) ? r.rules : []) {
    if (!x || typeof x !== 'object' || typeof x.instance !== 'string' || typeof x.database !== 'string' || !x.instance || !x.database) continue;
    if (!isMode(x.mode)) continue;
    if (x.table !== null && x.table !== undefined && (typeof x.table !== 'string' || x.table === '')) continue;
    const rule = { instance: x.instance, database: x.database, table: x.table ?? null, mode: x.mode, contentEveryDays: cleanDays(x.mode, x.contentEveryDays) };
    byKey.set(nodeKey(rule), rule);
  }
  return { ...r, enabled: r.enabled !== false, defaultMode: isMode(r.defaultMode) ? r.defaultMode : 'full', instances, rules: [...byKey.values()] };
}

/** Regeln nach Datenbank bzw. Tabelle nachschlagbar machen. */
export function indexRules(settings) {
  const db = new Map();
  const table = new Map();
  for (const r of settings.rules) (r.table === null ? db : table).set(nodeKey(r), r);
  return { db, table };
}

export function instanceEnabled(settings, instanceId) {
  return settings.instances?.[instanceId]?.enabled !== false;
}

/** Warum wird (gerade) nichts gesichert? 'disabled' = Datenbanken ganz aus, 'instance' = Instanz aus, sonst null. */
export function offReason(settings, instanceId) {
  if (!settings.enabled) return 'disabled';
  if (!instanceEnabled(settings, instanceId)) return 'instance';
  return null;
}

/**
 * Wirksamer Modus einer Datenbank (für Tabellen ohne eigene Regel).
 * @returns {{mode: string, contentEveryDays: number|string|null, source: 'database'|'default', rule: object|null}}
 */
export function resolveDatabase(settings, idx, instance, database) {
  const rule = idx.db.get(nodeKey({ instance, database })) ?? null;
  if (rule) return { mode: rule.mode, contentEveryDays: rule.contentEveryDays ?? null, source: 'database', rule };
  return { mode: settings.defaultMode, contentEveryDays: null, source: 'default', rule: null };
}

/**
 * Wirksamer Modus einer Tabelle laut Regelkette. `source` sagt, woher er kommt; `off` ist gesetzt, wenn
 * die Instanz bzw. alle Datenbanken ausgeschaltet sind (dann wird trotz Modus nichts gesichert).
 * @returns {{mode: string, contentEveryDays: number|string|null, source: 'table'|'database'|'default', rule: object|null, off: 'disabled'|'instance'|null}}
 */
export function resolveTable(settings, idx, instance, database, table) {
  const off = offReason(settings, instance);
  const own = idx.table.get(nodeKey({ instance, database, table })) ?? null;
  if (own) return { mode: own.mode, contentEveryDays: own.contentEveryDays ?? null, source: 'table', rule: own, off };
  const d = resolveDatabase(settings, idx, instance, database);
  return { mode: d.mode, contentEveryDays: d.contentEveryDays, source: d.source, rule: d.rule, off };
}

/** Modus, der tatsächlich gilt (aus, wenn Instanz/Datenbanken ausgeschaltet sind). */
export const effectiveMode = (res) => (res.off ? 'skip' : res.mode);

/** Kurztext zur Auflösung: „Struktur + Inhalt, Inhalt alle 7 Tage“ bzw. „Nicht gesichert (Instanz aus)“. */
export function describeResolution(res) {
  if (res.off === 'disabled') return t('backup.dbsel.off_disabled');
  if (res.off === 'instance') return t('backup.dbsel.off_instance');
  let text = MODE_LABELS[res.mode] ?? res.mode;
  if (res.mode === 'full' && Number.isInteger(res.contentEveryDays)) text += `, ${t('backup.dbsel.content_every', { n: res.contentEveryDays })}`;
  return text;
}

/** Herkunft der Regel als kurzer Text („eigene Regel“, „von Datenbank wordpress“, „Standard“). */
export function describeSource(res, { database = '', own = t('backup.dbsel.own_rule') } = {}) {
  if (res.source === 'table') return own;
  if (res.source === 'database') return database ? t('backup.dbsel.from_db_named', { name: database }) : t('backup.dbsel.from_db');
  return t('backup.dbsel.default');
}

// --- Intervall: Datenbank D und Vielfache für Tabellen ------------------------------------------

/**
 * Wirksames Inhalts-Intervall D einer Datenbank in Tagen: Datenbankregel `contentEveryDays`, sonst 1 (jedes Backup).
 * Ist der wirksame Modus der Datenbank nicht `full` (auch Standard), gibt es kein Intervall: D = 1. Ein unbrauchbarer
 * Wert (Eingabefehler, wird getrennt gemeldet) zählt als 1.
 */
export function effectiveDbInterval(settings, idx, instance, database) {
  const d = resolveDatabase(settings, idx, instance, database);
  if (d.mode !== 'full') return 1;
  return Number.isInteger(d.contentEveryDays) && d.contentEveryDays >= CONTENT_DAYS[0] && d.contentEveryDays <= CONTENT_DAYS[1] ? d.contentEveryDays : 1;
}

/** „jedes Backup“ bzw. „alle 7 Tage“. */
export const intervalText = (d) => (d === 1 ? t('backup.dbsel.every_backup') : t('backup.dbsel.every_days', { n: d }));

/**
 * Wählbare Werte „Inhalt alle … Tage“ einer Tabelle bei Datenbank-Intervall D: nur Vielfache von D größer D, höchstens 365.
 * Bei D = 1 die übliche Liste (2, 3, 4, 5, 6, 7, 14, 21, 30, 60, 90, 180, 365); sonst die ersten 12 Vielfachen, die Vielfachen
 * nahe 30/60/90/180/365 Tagen und das größte Vielfache ≤ 365. Leer, wenn schon 2·D über 365 liegt (dann bleibt nur „Immer“).
 */
export function tableDayOptions(d) {
  const D = Number.isInteger(d) && d >= 1 ? d : 1;
  if (D === 1) return [...DAY_LIST_1];
  const max = CONTENT_DAYS[1];
  const out = new Set();
  for (let m = 2; m <= 12 && m * D <= max; m++) out.add(m * D);
  for (const anchor of [30, 60, 90, 180, 365]) {
    const m = Math.max(2, Math.round(anchor / D));
    if (m * D <= max) out.add(m * D);
  }
  if (Math.floor(max / D) >= 2) out.add(Math.floor(max / D) * D);
  return [...out].sort((a, b) => a - b);
}

const gcd = (a, b) => (b ? gcd(b, a % b) : a);

/**
 * Werte, die für Tabellen aus Datenbanken mit den Intervallen `ds` zugleich gültig sind (Mehrfachaktion):
 * Vielfache des kleinsten gemeinsamen Vielfachen L, größer als das größte D.
 */
export function commonTableDayOptions(ds) {
  const list = [...new Set(ds.map((d) => (Number.isInteger(d) && d >= 1 ? d : 1)))];
  if (!list.length) return [...DAY_LIST_1];
  let L = 1;
  for (const d of list) {
    L = (L / gcd(L, d)) * d;
    if (L > CONTENT_DAYS[1]) return [];
  }
  const top = Math.max(...list);
  const out = new Set(tableDayOptions(L));
  if (L > top) out.add(L);
  return [...out].filter((v) => v > top && v % L === 0).sort((a, b) => a - b);
}

/** Meldung zu „Inhalt alle … Tage“ einer Tabelle bei Datenbank-Intervall D; null, wenn in Ordnung („Immer“ = null). */
export function checkTableDays(days, d) {
  const base = checkDays(days);
  if (base || days === null || days === undefined) return base;
  if (days <= d || days % d !== 0) return t('backup.dbsel.err_interval', { interval: intervalText(d) });
  return null;
}

/** Auf das nächste passende Vielfache von D aufrunden (höchstens 365); ohne passenden Wert „Immer“ (null). */
export function roundToInterval(days, d) {
  if (!Number.isFinite(days) || days <= d) return null;
  let v = Math.ceil(days / d) * d;
  if (v > CONTENT_DAYS[1]) v = Math.floor(CONTENT_DAYS[1] / d) * d;
  return v > d ? v : null;
}

/**
 * Tabellenregeln (nach dem Minimieren, so wie sie gesendet würden), deren Intervall nicht zum Datenbank-Intervall passt.
 * @returns {Array<{rule: object, message: string}>}
 */
export function tableIntervalProblems(settings) {
  const idx = indexRules(settings);
  const out = [];
  for (const rule of minimizeRules(settings).rules) {
    if (rule.table === null || rule.mode !== 'full') continue;
    const message = checkTableDays(rule.contentEveryDays, effectiveDbInterval(settings, idx, rule.instance, rule.database));
    if (message) out.push({ rule, message });
  }
  return out;
}

/** Nicht passende Tabellenwerte einer Datenbank auf das nächste passende Vielfache runden („Immer“, wenn keines passt). */
export function withRoundedTableIntervals(settings, instance, database) {
  const idx = indexRules(settings);
  const d = effectiveDbInterval(settings, idx, instance, database);
  const bad = new Set(tableIntervalProblems(settings).filter((p) => p.rule.instance === instance && p.rule.database === database).map((p) => nodeKey(p.rule)));
  if (!bad.size) return settings;
  return { ...settings, rules: settings.rules.map((r) => (bad.has(nodeKey(r)) ? { ...r, contentEveryDays: roundToInterval(r.contentEveryDays, d) } : r)) };
}

// --- Einstellungen ändern (immer neue Objekte) -------------------------------------------------

export function withDefaultMode(settings, mode) {
  return isMode(mode) ? { ...settings, defaultMode: mode } : settings;
}

export function withEnabled(settings, enabled) {
  return { ...settings, enabled: !!enabled };
}

export function withInstanceEnabled(settings, instanceId, enabled) {
  return { ...settings, instances: { ...settings.instances, [instanceId]: { ...(settings.instances?.[instanceId] || {}), enabled: !!enabled } } };
}

/**
 * Regel für einen Knoten setzen oder (value = null, „wie übergeordnet“) entfernen.
 * `ref` = { instance, database, table? }; `contentEveryDays` nur bei `full`, sonst null. Eine ungültige
 * Eingabe (Text, Kommazahl, außerhalb 1…365) bleibt stehen und wird von validateDbSettings gemeldet.
 */
export function withRule(settings, ref, value) {
  const key = nodeKey(ref);
  const rules = settings.rules.filter((r) => nodeKey(r) !== key);
  if (value) {
    if (!isMode(value.mode)) throw new TypeError(`Unknown mode: ${value.mode}`);
    rules.push({ instance: ref.instance, database: ref.database, table: ref.table ?? null, mode: value.mode, contentEveryDays: cleanDays(value.mode, value.contentEveryDays) });
  }
  return { ...settings, rules };
}

const sameValue = (a, b) => a.mode === b.mode && (a.contentEveryDays ?? null) === (b.contentEveryDays ?? null);

/**
 * Regeln ohne Wirkung entfernen: eine Tabellenregel, die nur den Wert ihrer Datenbank (bzw. des Standards)
 * wiederholt, und eine Datenbankregel, die nur den Standard wiederholt. Die Auflösung aller Tabellen
 * bleibt dabei unverändert.
 */
export function minimizeRules(settings) {
  const idx = indexRules(settings);
  const base = { mode: settings.defaultMode, contentEveryDays: null };
  const rules = settings.rules.filter((r) => {
    if (r.table === null) return !sameValue(r, base);
    const parent = idx.db.get(nodeKey({ instance: r.instance, database: r.database }));
    return !sameValue(r, parent ?? base);
  });
  return rules.length === settings.rules.length ? settings : { ...settings, rules };
}

/**
 * Mehrere Tabellen auf einmal setzen (value wie bei withRule). `tables` = [{ database, table }] einer Instanz.
 * Es entstehen bewusst Regeln je Tabelle (nie eine Datenbankregel), damit später angelegte Tabellen anderer Namen
 * nicht davon erfasst werden.
 */
export function withBulkRules(settings, instance, tables, value) {
  const drop = new Set(tables.map((t) => nodeKey({ instance, database: t.database, table: t.table })));
  const rules = settings.rules.filter((r) => !drop.has(nodeKey(r)));
  if (value) {
    if (!isMode(value.mode)) throw new TypeError(`Unknown mode: ${value.mode}`);
    const days = cleanDays(value.mode, value.contentEveryDays);
    for (const t of tables) rules.push({ instance, database: t.database, table: t.table, mode: value.mode, contentEveryDays: days });
  }
  return { ...settings, rules };
}

// --- Inventar ------------------------------------------------------------------------------------

/** Systemdatenbank laut Agent (`system: true`). */
export const isSystemDb = (db) => !!db?.system;

/** Datenbanken einer Instanz: normale zuerst, Systemdatenbanken zuletzt, jeweils alphabetisch (de). */
export function sortedDatabases(instance) {
  const cmp = (a, b) => String(a.name).localeCompare(String(b.name), locale(), { numeric: true, sensitivity: 'base' });
  const dbs = Array.isArray(instance?.databases) ? instance.databases : [];
  return [...dbs.filter((d) => !isSystemDb(d)).sort(cmp), ...dbs.filter(isSystemDb).sort(cmp)];
}

/** Tabellen einer Datenbank alphabetisch (de, Zahlen natürlich sortiert). */
export function sortedTables(db) {
  const tables = Array.isArray(db?.tables) ? db.tables : [];
  return [...tables].sort((a, b) => String(a.name).localeCompare(String(b.name), locale(), { numeric: true, sensitivity: 'base' }));
}

/**
 * Filter für Namen: ohne Platzhalter ein Teiltext (ohne Beachtung der Groß-/Kleinschreibung); mit `*` (beliebig viele
 * Zeichen) oder `?` (ein Zeichen) das ganze Muster, z. B. „log_*“ für alle Namen mit Präfix log_.
 * @returns {(name: string) => boolean}
 */
export function makeNameFilter(query) {
  const q = String(query ?? '').trim().toLowerCase().slice(0, 200);
  if (!q) return () => true;
  if (!/[*?]/.test(q)) return (name) => String(name).toLowerCase().includes(q);
  const escaped = q.replace(/[.+^$(){}|[\]\\]/g, '\\$&');
  const re = new RegExp(`^${escaped.replace(/\*+/g, '.*').replace(/\?/g, '.')}$`, 's');
  return (name) => re.test(String(name).toLowerCase());
}

/**
 * Zählung einer Instanz nach wirksamem Modus. `contentBytes` = Größe der Tabellen mit Inhalt (ohne Ansichten),
 * ein Anhaltspunkt für die Größe der Dumps, kein genauer Wert.
 */
export function summarizeDatabase(settings, idx, instanceId, db) {
  const out = { tables: 0, full: 0, structure: 0, skip: 0, contentBytes: 0, rules: 0 };
  for (const t of Array.isArray(db?.tables) ? db.tables : []) {
    const res = resolveTable(settings, idx, instanceId, db.name, t.name);
    const mode = effectiveMode(res);
    out.tables++;
    out[mode]++;
    if (res.source === 'table') out.rules++;
    if (mode === 'full' && t.kind !== 'view') out.contentBytes += Number(t.sizeBytes) || 0;
  }
  return out;
}

export function summarizeInstance(settings, instance) {
  const idx = indexRules(settings);
  const total = { databases: 0, tables: 0, full: 0, structure: 0, skip: 0, contentBytes: 0 };
  for (const db of instance?.databases ?? []) {
    const s = summarizeDatabase(settings, idx, instance.id, db);
    total.databases++;
    for (const k of ['tables', 'full', 'structure', 'skip', 'contentBytes']) total[k] += s[k];
  }
  return total;
}

/**
 * Regeln für Instanzen, Datenbanken oder Tabellen, die das Inventar nicht (mehr) kennt, z. B. nach dem Löschen
 * einer Datenbank. Instanzen mit Fehler (leeres Inventar) zählen nicht, sonst gingen Regeln bei einem
 * vorübergehenden Zugriffsproblem verloren.
 */
export function orphanRules(settings, inventory) {
  if (!inventory || !Array.isArray(inventory.instances)) return [];
  const byInst = new Map(inventory.instances.map((i) => [i.id, i]));
  return settings.rules.filter((r) => {
    const inst = byInst.get(r.instance);
    if (!inst) return true;
    if (inst.error || !Array.isArray(inst.databases) || !inst.databases.length) return false;
    const db = inst.databases.find((d) => d.name === r.database);
    if (!db) return true;
    if (r.table === null) return false;
    return !(db.tables || []).some((t) => t.name === r.table);
  });
}

export function withoutRules(settings, rules) {
  const drop = new Set(rules.map(nodeKey));
  return { ...settings, rules: settings.rules.filter((r) => !drop.has(nodeKey(r))) };
}

/** Schlüssel in GET …/databases → `lastContentDump`. */
export const contentKey = (instance, database, table) => `${instance}/${database}/${table}`;

/** Frühester Zeitpunkt des nächsten Dumps mit Inhalt (ISO-Zeit + Tage), oder null ohne Angabe. */
export function nextContentDue(lastIso, days) {
  const t = Date.parse(lastIso ?? '');
  if (!Number.isFinite(t) || !Number.isInteger(days) || days < 1) return null;
  return new Date(t + days * 86_400_000);
}

/** Jüngster Inhalts-Dump irgendeiner Tabelle der Datenbank (ISO-Zeit) = letzter Inhalts-Lauf der Datenbank, oder null. */
export function dbLastContent(lastContent, instance, db) {
  let best = null;
  let bestT = -Infinity;
  for (const t of Array.isArray(db?.tables) ? db.tables : []) {
    const iso = lastContent?.[contentKey(instance, db.name, t.name)];
    const ms = Date.parse(iso ?? '');
    if (Number.isFinite(ms) && ms > bestT) { best = iso; bestT = ms; }
  }
  return best;
}

/**
 * Nächster Inhalts-Dump einer Tabelle: der früheste Inhalts-Lauf der Datenbank (Takt D ab dem letzten Lauf der Datenbank bzw.
 * der Tabelle), an dem `letzter + Tage − D/2` erreicht ist. Null ohne brauchbare Angaben.
 */
export function nextTableContent(lastIso, days, d, dbLastIso = null) {
  const last = Date.parse(lastIso ?? '');
  if (!Number.isFinite(last) || !Number.isInteger(days) || days < 1) return null;
  const step = (Number.isInteger(d) && d >= 1 ? d : 1) * DAY_MS;
  const need = last + days * DAY_MS - step / 2;
  const dbLast = Date.parse(dbLastIso ?? '');
  const anchor = Number.isFinite(dbLast) && dbLast > last ? dbLast : last;
  return new Date(anchor + Math.max(0, Math.ceil((need - anchor) / step)) * step);
}

/** Ist `next` ein neueres Einlesen als `prev` (ISO-Zeiten)? Ohne bisheriges Einlesen zählt jedes. */
export function isNewerScan(prev, next) {
  const n = Date.parse(next ?? '');
  if (!Number.isFinite(n)) return false;
  const p = Date.parse(prev ?? '');
  return !Number.isFinite(p) || n > p;
}

// --- Prüfen und speichern -------------------------------------------------------------------------

/** Eingabe „Inhalt alle X Tage“ (Textfeld) → null (leer), Zahl oder der Text selbst (wird beim Prüfen gemeldet). */
export function parseDaysInput(text) {
  const s = String(text ?? '').trim();
  if (s === '') return null;
  return /^\d+$/.test(s) ? Number(s) : s;
}

/** Zahl fürs Textfeld. */
export const daysToText = (days) => (days === null || days === undefined ? '' : String(days));

/** Meldung zu einer Eingabe „Inhalt alle X Tage“ (Ergebnis von parseDaysInput oder gespeicherter Wert); null, wenn in Ordnung oder leer. */
export function checkDays(d) {
  if (d === null || d === undefined) return null;
  if (typeof d !== 'number' || !Number.isInteger(d)) return t('backup.dbsel.err_days_int');
  if (d < CONTENT_DAYS[0] || d > CONTENT_DAYS[1]) return t('backup.dbsel.err_days_range', { min: CONTENT_DAYS[0], max: CONTENT_DAYS[1] });
  return null;
}

/**
 * Einstellungen prüfen (wie der Server).
 * @returns {{ok: boolean, errors: Array<{key: string, message: string, rule?: object}>}} `key`: 'defaultMode' | 'rules' | 'rule'
 */
export function validateDbSettings(settings) {
  const errors = [];
  if (!isMode(settings.defaultMode)) errors.push({ key: 'defaultMode', message: t('backup.dbsel.err_default_mode') });
  const rules = minimizeRules(settings).rules;
  const idx = indexRules(settings);
  if (rules.length > MAX_RULES) errors.push({ key: 'rules', message: t('backup.dbsel.err_rules', { n: number(rules.length), max: number(MAX_RULES) }) });
  for (const r of rules) {
    if (!isMode(r.mode)) {
      errors.push({ key: 'rule', rule: r, message: t('backup.dbsel.err_mode') });
      continue;
    }
    if (r.mode === 'full') {
      const message = r.table === null ? checkDays(r.contentEveryDays) : checkTableDays(r.contentEveryDays, effectiveDbInterval(settings, idx, r.instance, r.database));
      if (message) errors.push({ key: 'rule', rule: r, message });
    }
  }
  return { ok: errors.length === 0, errors };
}

/** Das Objekt für `settings.databases` im PATCH: minimale Regeln, feste Reihenfolge, Instanzen nur mit Abweichung vom Standard. */
export function buildApiDbSettings(settings) {
  const min = minimizeRules(settings);
  const rules = [...min.rules]
    .sort((a, b) => a.instance.localeCompare(b.instance) || a.database.localeCompare(b.database) || (a.table ?? '').localeCompare(b.table ?? ''))
    .map((r) => ({ instance: r.instance, database: r.database, table: r.table, mode: r.mode, contentEveryDays: r.mode === 'full' ? (r.contentEveryDays ?? null) : null }));
  const instances = {};
  for (const [id, v] of Object.entries(settings.instances || {})) {
    const { enabled, ...rest } = v;
    if (enabled === false || Object.keys(rest).length) instances[id] = { ...rest, enabled: enabled !== false };
  }
  return { ...min, enabled: !!settings.enabled, defaultMode: settings.defaultMode, instances, rules };
}

/** Geräte-Einstellungen mit neuer Datenbank-Auswahl; `databaseDumps` (älteres Feld) bleibt im Gleichklang mit `enabled`. */
export function mergeDbIntoSettings(deviceSettings, apiDb) {
  const base = deviceSettings && typeof deviceSettings === 'object' ? deviceSettings : {};
  const out = { ...base, databases: apiDb };
  if ('databaseDumps' in base) out.databaseDumps = !!apiDb.enabled;
  return out;
}

/** Sind zwei Auswahlen gleich (nach dem Minimieren, Reihenfolge der Regeln egal)? */
export function dbSettingsEqual(a, b) {
  return JSON.stringify(buildApiDbSettings(normalizeDbSettings(a))) === JSON.stringify(buildApiDbSettings(normalizeDbSettings(b)));
}

/**
 * `422 fields` des Servers den Knoten zuordnen. Der Index in „settings.databases.rules.3.contentEveryDays“ bezieht sich
 * auf die gesendete Liste (`sentRules` = rules aus buildApiDbSettings).
 * @param {Record<string,string>} fields
 * @param {object[]} sentRules
 * @returns {{byNode: Map<string,string>, general: string[]}}
 */
export function mapServerFields(fields, sentRules) {
  const byNode = new Map();
  const general = [];
  for (const [key, message] of Object.entries(fields || {})) {
    const m = /(?:^|\.)databases\.rules(?:\.|\[)(\d+)\]?/.exec(String(key));
    const rule = m ? sentRules[Number(m[1])] : null;
    if (rule) {
      const k = nodeKey(rule);
      byNode.set(k, byNode.has(k) ? `${byNode.get(k)} ${message}` : message);
    } else general.push(String(message));
  }
  return { byNode, general };
}
