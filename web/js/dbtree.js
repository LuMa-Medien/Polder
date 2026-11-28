// Baum „Datenbanken und Tabellen“ einer Instanz: je Zeile Größe/Zeilen, wirksamer Modus samt Quelle und eine Auswahl
// (wie übergeordnet / Struktur + Inhalt / Nur Struktur / Nicht sichern), bei „Struktur + Inhalt“ zusätzlich das Inhalts-Intervall:
// bei der Datenbank frei wählbar (Liste oder anderer Wert), bei Tabellen nur „Immer“ oder ein Vielfaches des Datenbank-Intervalls.
// Die Rechenlogik steckt in dbselect.js; hier nur Darstellung und Bedienung.
//
// Große Datenbanken: Tabellen erscheinen in Schritten (TABLE_PAGE). Filter und Mehrfachaktion arbeiten auf allen
// Tabellen der Instanz, nicht nur auf den gerade sichtbaren.

import { dateTime } from './dates.js';
import { DB_DAY_PRESETS, INHERIT, MODES, MODE_LABELS, checkDays, commonTableDayOptions, contentKey, daysToText, dbLastContent, describeResolution,
  describeSource, effectiveDbInterval, effectiveMode, indexRules, intervalText, makeNameFilter, nextTableContent, nodeKey, parseDaysInput, resolveDatabase,
  resolveTable, sortedDatabases, sortedTables, summarizeDatabase, tableDayOptions, tableIntervalProblems } from './dbselect.js';
import { replaceChildren } from './dialogs.js';
import { h, icon } from './dom.js';
import { formatBytes, relativeTime } from './fmt.js';
import { number, t as tr } from './i18n.js';

export const TABLE_PAGE = 100;

const num = (n) => (Number.isFinite(n) ? number(n) : '–');
const sizeText = (b) => (Number.isFinite(b) ? formatBytes(b) : '–');
const dayLabel = (v) => (v === 1 ? tr('backup.dbtree.every_day') : tr('backup.dbtree.every_n_days', { n: v }));

/** Kurztext zu den Anzahlen einer Datenbank/Instanz: „9 Tabellen: 6 mit Inhalt, 2 nur Struktur, 1 nicht“. */
export function describeCounts(s) {
  if (!s.tables) return tr('backup.dbtree.no_tables_count');
  const parts = [];
  if (s.full) parts.push(tr('backup.dbtree.with_content', { n: num(s.full) }));
  if (s.structure) parts.push(tr('backup.dbtree.structure_only', { n: num(s.structure) }));
  if (s.skip) parts.push(tr('backup.dbtree.not_backed_up', { n: num(s.skip) }));
  return tr('backup.dbtree.tables_summary', { count: s.tables, n: num(s.tables), parts: parts.join(', ') });
}

/** Bedienzustand eines Baums (bleibt beim Neuzeichnen und Nachladen des Inventars erhalten). */
export function newTreeState() {
  return { expanded: new Set(), closedInFilter: new Set(), customDays: new Set(), shown: new Map(), query: '', bulkValue: { mode: 'structure', days: '' } };
}

/**
 * @param {{
 *   instance: object,                                   Instanz aus dem Inventar
 *   state?: ReturnType<typeof newTreeState>,            Bedienzustand (damit er ein Neuzeichnen übersteht)
 *   getSettings: () => object,                          aktuelle (ungespeicherte) Auswahl
 *   getLastContent: () => Record<string,string>,        lastContentDump
 *   getErrors: () => Map<string,string>,                Fehler je Knoten (nodeKey → Text)
 *   onRule: (ref: object, value: object|null) => void,  eine Regel setzen/entfernen
 *   onBulk: (hits: object[], value: object|null) => void,
 *   onRound: (ref: object) => void,                     nicht passende Tabellen-Intervalle einer Datenbank auf passende Vielfache runden
 * }} o
 */
export function createInstanceTree({ instance, state = newTreeState(), getSettings, getLastContent, getErrors, onRule, onBulk, onRound }) {
  const { expanded, closedInFilter, customDays, shown, bulkValue } = state;
  let query = state.query;

  const filter = h('input', { type: 'search', value: state.query, class: 'field-input compact db-filter', placeholder: tr('backup.dbtree.filter_placeholder'), 'aria-label': tr('backup.dbtree.filter_label', { name: instance.id }), autocomplete: 'off', spellcheck: 'false' });
  const bulkHost = h('div', { class: 'db-bulk hidden', role: 'group', 'aria-label': tr('backup.dbtree.bulk_group') });
  const list = h('div', { class: 'db-tree', role: 'group', 'aria-label': tr('backup.dbtree.databases_of', { name: instance.id }) });
  const empty = h('p', { class: 'card-note db-empty hidden' });
  const el = h('div', { class: 'db-tree-wrap' },
    h('div', { class: 'db-tools' }, h('div', { class: 'db-filter-wrap' }, icon('search', 'db-filter-icon'), filter),
      h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => toggleAll(true) }, tr('backup.dbtree.expand_all')),
      h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => toggleAll(false) }, tr('backup.dbtree.collapse_all'))),
    bulkHost, empty, list);

  filter.addEventListener('input', () => {
    query = filter.value;
    state.query = query;
    closedInFilter.clear();
    refresh();
  });
  // Esc leert den Filter
  filter.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && filter.value) {
      e.preventDefault();
      e.stopPropagation();
      filter.value = '';
      query = '';
      state.query = '';
      closedInFilter.clear();
      refresh();
    }
  });

  function toggleAll(open) {
    for (const db of instance.databases ?? []) {
      if (query.trim()) (open ? closedInFilter.delete(db.name) : closedInFilter.add(db.name));
      else (open ? expanded.add(db.name) : expanded.delete(db.name));
    }
    refresh();
  }

  /** Sichtbare Datenbanken mit ihren Tabellen laut Filter und die Treffer für die Mehrfachaktion. */
  function visibleSet() {
    const q = query.trim();
    const match = makeNameFilter(q);
    const out = [];
    const hits = [];
    for (const db of sortedDatabases(instance)) {
      const tables = sortedTables(db);
      if (!q) {
        out.push({ db, tables, open: expanded.has(db.name), matched: 0 });
        continue;
      }
      const tabs = tables.filter((t) => match(t.name));
      for (const t of tabs) hits.push({ database: db.name, table: t.name });
      if (tabs.length) out.push({ db, tables: tabs, open: !closedInFilter.has(db.name), matched: tabs.length });
      else if (match(db.name)) out.push({ db, tables, open: expanded.has(db.name), matched: 0 });
    }
    return { out, hits, q };
  }

  // --- Bedienelemente einer Zeile ------------------------------------------------------------------

  /** Auswahl des Modus für einen Knoten. `own` = eigene Regel, `parent` = Auflösung ohne eigene Regel, `label` für die Beschriftung. */
  function modeSelect(ref, own, parent, label) {
    const fk = JSON.stringify(['sel', ref.database, ref.table ?? null]);
    const select = h('select', { class: 'field-input compact field-select db-mode', 'aria-label': tr('backup.dbtree.backup_of', { label }), dataset: { fk } },
      // Den geerbten Wert gleich mitnennen: Wählt man ihn ausdrücklich, ändert sich nichts (Speichern bleibt aus)
      h('option', { value: INHERIT, title: tr('backup.dbtree.parent_applies', { what: describeResolution({ ...parent, off: null }) }) },
        MODE_LABELS[parent?.mode] ? tr('backup.dbtree.inherit_with', { mode: MODE_LABELS[parent.mode] }) : tr('backup.dbtree.inherit')),
      MODES.map((m) => h('option', { value: m }, MODE_LABELS[m])));
    select.value = own ? own.mode : INHERIT;
    select.addEventListener('change', () => {
      const v = select.value;
      // Gleicher Wert wie übergeordnet (ohne eigenes Intervall) = keine eigene Regel → Auswahl zeigt wieder „wie übergeordnet“
      if (v === INHERIT || (v === parent?.mode && (v !== 'full' || own?.mode !== 'full'))) return onRule(ref, null);
      onRule(ref, { mode: v, contentEveryDays: v === 'full' && own?.mode === 'full' ? own.contentEveryDays : null });
    });
    return select;
  }

  /**
   * Intervall einer Tabelle mit „Struktur + Inhalt“: „Immer (mit der Datenbank)“ oder ein Vielfaches des Datenbank-Intervalls `d`.
   * Ein nicht (mehr) passender Wert bleibt als markierte Auswahl stehen, bis der Nutzer neu wählt (Speichern ist gesperrt).
   */
  function tableInterval(ref, own, d, label, problem) {
    const days = own.contentEveryDays ?? null;
    const values = tableDayOptions(d);
    if (Number.isInteger(days) && !values.includes(days)) values.push(days);
    values.sort((a, b) => a - b);
    const select = h('select', { class: 'field-input compact field-select db-interval', 'aria-label': tr('backup.dbtree.content_how_often', { label }), 'aria-invalid': problem ? 'true' : 'false',
      dataset: { fk: JSON.stringify(['days', ref.database, ref.table ?? null]) } },
    h('option', { value: '' }, d === 1 ? tr('backup.dbtree.always') : tr('backup.dbtree.always_interval', { interval: intervalText(d) })),
    values.map((v) => h('option', { value: String(v) }, `${dayLabel(v)}${problem && v === days ? ` – ${tr('backup.dbtree.does_not_fit')}` : ''}`)),
    days !== null && !Number.isInteger(days) ? h('option', { value: 'bad' }, tr('backup.dbtree.invalid_value', { value: days })) : null);
    select.value = days === null ? '' : Number.isInteger(days) ? String(days) : 'bad';
    select.addEventListener('change', () => {
      if (select.value === 'bad') return;
      onRule(ref, { mode: 'full', contentEveryDays: select.value === '' ? null : Number(select.value) });
    });
    return [h('label', { class: 'db-days-wrap' }, h('span', null, tr('backup.dbtree.content')), select),
      problem ? h('span', { class: 'field-error db-days-error', role: 'alert' }, problem) : null];
  }

  /** Intervall einer Datenbank mit „Struktur + Inhalt“: frei 1…365, als Liste (Bei jedem Backup, 2, 3, 7 …) oder „Anderer Wert …“ als Zahl. */
  function dbInterval(ref, own, label, d) {
    const days = own.contentEveryDays ?? null;
    const usable = Number.isInteger(days) && days >= 1 && days <= 365;
    const custom = customDays.has(ref.database) || (days !== null && !usable);
    const values = [...DB_DAY_PRESETS];
    if (usable && !values.includes(days)) values.push(days);
    values.sort((a, b) => a - b);
    const customFk = JSON.stringify(['custom', ref.database]);
    const select = h('select', { class: 'field-input compact field-select db-interval', 'aria-label': tr('backup.dbtree.content_how_often', { label }), dataset: { fk: JSON.stringify(['days', ref.database, null]) } },
      h('option', { value: '' }, tr('backup.dbtree.every_backup')), values.map((v) => h('option', { value: String(v) }, dayLabel(v))), h('option', { value: 'custom' }, tr('backup.form.other_value')));
    select.value = custom ? 'custom' : days === null ? '' : String(days);
    select.addEventListener('change', () => {
      if (select.value === 'custom') {
        customDays.add(ref.database);
        refresh(customFk);
        return;
      }
      customDays.delete(ref.database);
      onRule(ref, { mode: 'full', contentEveryDays: select.value === '' ? null : Number(select.value) });
    });
    const parts = [h('label', { class: 'db-days-wrap' }, h('span', null, tr('backup.dbtree.content')), select)];
    if (custom) {
      const input = h('input', { type: 'text', inputmode: 'numeric', class: 'field-input compact db-days', placeholder: '1–365', autocomplete: 'off', spellcheck: 'false', value: daysToText(days),
        'aria-label': tr('backup.dbtree.days_input', { label }), dataset: { fk: customFk } });
      const problem = h('span', { class: 'field-error db-days-error hidden', role: 'alert' });
      const apply = () => {
        const parsed = parseDaysInput(input.value);
        const msg = checkDays(parsed);
        input.setAttribute('aria-invalid', msg ? 'true' : 'false');
        problem.textContent = msg || '';
        problem.classList.toggle('hidden', !msg);
        if (msg) return;
        customDays.delete(ref.database);
        onRule(ref, { mode: 'full', contentEveryDays: parsed });
      };
      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
          e.preventDefault();
          apply();
        }
      });
      input.addEventListener('input', () => {
        input.setAttribute('aria-invalid', 'false');
        problem.classList.add('hidden');
      });
      parts.push(h('span', { class: 'db-days-wrap' }, input, h('span', null, tr('backup.dbtree.days')), h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: apply }, tr('backup.dbtree.apply'))), problem);
    }
    if (d > 1) parts.push(h('span', { class: 'field-hint db-days-hint' }, tr('backup.dbtree.multiples_hint', { n: d })));
    return parts;
  }

  function modeBadge(res) {
    const m = effectiveMode(res);
    return h('span', { class: `badge db-mode-badge m-${m}` }, MODE_LABELS[m]);
  }

  // --- Zeilen --------------------------------------------------------------------------------------------

  function tableRow(settings, idx, db, t, last, errors, d, dbLast, problems) {
    const res = resolveTable(settings, idx, instance.id, db.name, t.name);
    const own = res.source === 'table' ? res.rule : null;
    const parent = resolveDatabase(settings, idx, instance.id, db.name);
    const ref = { instance: instance.id, database: db.name, table: t.name };
    const problem = problems.byKey.get(nodeKey(ref)) ?? null;
    const saveError = errors.get(nodeKey(ref));
    const error = saveError && saveError !== problem ? saveError : null;
    const view = t.kind === 'view';
    // Tage, nach denen die Tabelle wieder Inhalt bekommt: eigener oder geerbter Wert, bei „Immer“ der Takt der Datenbank
    const days = Number.isInteger(res.contentEveryDays) ? res.contentEveryDays : (d > 1 ? d : null);
    const interval = res.mode === 'full' && days !== null && !view && !res.off;
    let lastText = null;
    if (interval) {
      const l = last[contentKey(instance.id, db.name, t.name)];
      const next = l ? nextTableContent(l, days, d, dbLast) : null;
      const again = d > 1 ? tr('backup.dbtree.again_db_run') : tr('backup.dbtree.again_backup');
      lastText = l ? tr('backup.dbtree.content_last', { when: relativeTime(l) }) + (next && next.getTime() > Date.now() ? tr('backup.dbtree.next_from', { when: dateTime(next.getTime()) }) : `, ${again}`) : tr('backup.dbtree.never_backed_up');
    }
    const intervalLine = interval ? (Number.isInteger(res.contentEveryDays) ? tr('backup.dbtree.content_every', { every: dayLabel(res.contentEveryDays) }) : tr('backup.dbtree.content_with_db', { interval: intervalText(d) })) : null;
    return h('div', { class: `db-row db-table${res.off ? ' off' : ''}`, dataset: { table: t.name } },
      h('div', { class: 'db-name' }, icon(view ? 'visibility' : 'viewList', 'db-icon'), h('span', { class: 'db-name-text', title: t.name }, t.name),
        view ? h('span', { class: 'badge db-badge', title: tr('backup.dbtree.view_title') }, tr('backup.dbtree.view')) : (t.engine ? h('span', { class: 'db-engine' }, t.engine) : null)),
      h('div', { class: 'db-num' }, view ? '–' : num(t.rows)),
      h('div', { class: 'db-num' }, sizeText(t.sizeBytes)),
      h('div', { class: 'db-eff' }, modeBadge(res),
        h('span', { class: 'db-src' }, res.off ? describeResolution(res) : describeSource(res, { database: db.name })),
        intervalLine ? h('span', { class: 'db-src' }, intervalLine) : null,
        lastText ? h('span', { class: 'db-src' }, lastText) : null),
      h('div', { class: 'db-ctl' }, modeSelect(ref, own, parent, tr('backup.dbtree.table_name', { name: t.name })), own?.mode === 'full' ? tableInterval(ref, own, d, tr('backup.dbtree.table_name', { name: t.name }), problem) : null),
      error ? h('div', { class: 'field-error db-row-error', role: 'alert' }, error) : null);
  }

  function dbRow(settings, idx, entry, last, errors, problems) {
    const { db, tables, open, matched } = entry;
    const res = resolveDatabase(settings, idx, instance.id, db.name);
    const own = res.source === 'database' ? res.rule : null;
    const parent = { mode: settings.defaultMode, contentEveryDays: null, source: 'default' };
    const ref = { instance: instance.id, database: db.name };
    const error = errors.get(nodeKey(ref));
    const sum = summarizeDatabase(settings, idx, instance.id, db);
    const d = effectiveDbInterval(settings, idx, instance.id, db.name);
    const dbLast = dbLastContent(last, instance.id, db);
    const misfits = problems.byDb.get(db.name) ?? 0;
    const sys = !!db.system;
    const fk = JSON.stringify(['toggle', db.name]);
    const bodyId = `dbt-${Math.random().toString(36).slice(2, 9)}`;
    const toggle = h('button', { type: 'button', class: 'db-toggle', 'aria-expanded': String(open), 'aria-controls': bodyId, dataset: { fk },
      'aria-label': tr(open ? 'backup.dbtree.toggle_collapse' : 'backup.dbtree.toggle_expand', { name: `${db.name}${sys ? ` (${tr('backup.dbtree.system_db')})` : ''}` }),
      onclick: () => {
        if (query.trim() && matched) (closedInFilter.has(db.name) ? closedInFilter.delete(db.name) : closedInFilter.add(db.name));
        else (expanded.has(db.name) ? expanded.delete(db.name) : expanded.add(db.name));
        refresh(fk);
      } },
    icon('chevronRight', `db-chev${open ? ' open' : ''}`), icon('storage', 'db-icon'), h('span', { class: 'db-name-text', title: db.name }, db.name),
    sys ? h('span', { class: 'badge db-badge', title: tr('backup.dbtree.system_title') }, tr('backup.dbtree.system')) : null);
    const head = h('div', { class: `db-row db-database${sys ? ' sys' : ''}` },
      h('div', { class: 'db-name' }, toggle),
      h('div', { class: 'db-num' }, matched ? tr('backup.dbtree.hits', { n: num(matched) }) : tr('backup.dbtree.tab_abbr', { n: num(sum.tables) })),
      h('div', { class: 'db-num' }, sizeText(db.sizeBytes)),
      h('div', { class: 'db-eff' }, h('span', { class: 'db-src' }, describeCounts(sum)),
        h('span', { class: 'db-src' }, own ? tr('backup.dbtree.own_rule', { what: describeResolution({ ...own, off: null }) }) : tr('backup.dbtree.default_for_new', { what: describeResolution({ ...parent, off: null }) })),
        sum.contentBytes ? h('span', { class: 'db-src' }, tr('backup.dbtree.content_approx', { size: formatBytes(sum.contentBytes) })) : null,
        misfits ? h('span', { class: 'field-error db-misfit', role: 'alert' }, tr('backup.dbtree.misfits', { count: misfits, n: num(misfits), interval: intervalText(d) })) : null,
        misfits ? h('button', { type: 'button', class: 'btn btn-text btn-small', title: tr('backup.dbtree.round_title'), onclick: () => onRound({ ...ref }) }, tr('backup.dbtree.round')) : null),
      h('div', { class: 'db-ctl' }, modeSelect(ref, own, parent, tr('backup.dbtree.database_name', { name: db.name })), own?.mode === 'full' ? dbInterval(ref, own, tr('backup.dbtree.database_name', { name: db.name }), d) : null),
      error ? h('div', { class: 'field-error db-row-error', role: 'alert' }, error) : null);
    const node = h('div', { class: 'db-node' }, head);
    if (open) {
      const limit = shown.get(db.name) ?? TABLE_PAGE;
      const rows = tables.slice(0, limit).map((t) => tableRow(settings, idx, db, t, last, errors, d, dbLast, problems));
      const body = h('div', { class: 'db-children', id: bodyId }, rows);
      if (!tables.length) body.append(h('p', { class: 'card-note db-empty' }, sys ? tr('backup.dbtree.no_tables_reported') : tr('backup.dbtree.no_tables')));
      if (tables.length > limit) {
        const rest = tables.length - limit;
        body.append(h('div', { class: 'db-more' },
          h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { shown.set(db.name, limit + TABLE_PAGE); refresh(); } }, tr('backup.dbtree.show_more', { n: num(Math.min(rest, TABLE_PAGE)) })),
          rest > TABLE_PAGE ? h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { shown.set(db.name, tables.length); refresh(); } }, tr('backup.dbtree.show_all', { n: num(tables.length) })) : null,
          h('span', { class: 'field-hint' }, tr('backup.dbtree.visible', { shown: num(limit), total: num(tables.length) }))));
      }
      node.append(body);
    }
    return node;
  }

  // --- Mehrfachaktion --------------------------------------------------------------------------------------

  function renderBulk(hits, dbCount, settings, idx) {
    if (!query.trim() || !hits.length) {
      bulkHost.classList.add('hidden');
      replaceChildren(bulkHost);
      return;
    }
    const sel = h('select', { class: 'field-input compact field-select', 'aria-label': tr('backup.dbtree.bulk_mode') },
      h('option', { value: INHERIT }, tr('backup.dbtree.inherit')), MODES.map((m) => h('option', { value: m }, MODE_LABELS[m])));
    sel.value = bulkValue.mode;
    // Nur Werte, die für die Datenbanken aller Treffer zugleich passen (Vielfache ihres gemeinsamen Vielfachen)
    const ds = [...new Set(hits.map((x) => x.database))].map((name) => effectiveDbInterval(settings, idx, instance.id, name));
    const values = commonTableDayOptions(ds);
    if (bulkValue.days !== '' && !values.includes(Number(bulkValue.days))) bulkValue.days = '';
    const days = h('select', { class: 'field-input compact field-select db-interval', 'aria-label': tr('backup.dbtree.bulk_days') },
      h('option', { value: '' }, tr('backup.dbtree.always')), values.map((v) => h('option', { value: String(v) }, dayLabel(v))));
    days.value = bulkValue.days;
    const daysWrap = h('label', { class: `db-days-wrap${bulkValue.mode === 'full' ? '' : ' hidden'}` }, h('span', null, tr('backup.dbtree.content')), days);
    sel.addEventListener('change', () => {
      bulkValue.mode = sel.value;
      daysWrap.classList.toggle('hidden', sel.value !== 'full');
    });
    days.addEventListener('change', () => { bulkValue.days = days.value; });
    const apply = h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => {
      const mode = sel.value;
      onBulk(hits, mode === INHERIT ? null : { mode, contentEveryDays: mode === 'full' && days.value !== '' ? Number(days.value) : null });
    } }, tr('backup.dbtree.apply_to', { count: hits.length, n: num(hits.length) }));
    replaceChildren(bulkHost,
      h('div', { class: 'db-bulk-text', role: 'status' }, h('strong', null, tr('backup.dbtree.n_tables', { count: hits.length, n: num(hits.length) })), ` ${tr('backup.dbtree.in_databases', { count: dbCount, n: num(dbCount) })}`),
      h('div', { class: 'db-bulk-ctl' }, sel, daysWrap, apply));
    bulkHost.classList.remove('hidden');
  }

  // --- Zeichnen ---------------------------------------------------------------------------------------------

  /** Neu zeichnen; der Fokus bleibt auf dem Element mit gleichem data-fk (oder dem übergebenen). */
  function refresh(focusFk = null) {
    const active = document.activeElement;
    const fk = focusFk ?? (active && el.contains(active) ? active.dataset?.fk : null);
    const settings = getSettings();
    const idx = indexRules(settings);
    const last = getLastContent() || {};
    const errors = getErrors();
    const { out, hits, q } = visibleSet();
    renderBulk(hits, new Set(hits.map((x) => x.database)).size, settings, idx);
    const problems = { byKey: new Map(), byDb: new Map() };
    for (const p of tableIntervalProblems(settings)) {
      if (p.rule.instance !== instance.id) continue;
      problems.byKey.set(nodeKey(p.rule), p.message);
      problems.byDb.set(p.rule.database, (problems.byDb.get(p.rule.database) ?? 0) + 1);
    }
    replaceChildren(list,
      h('div', { class: 'db-head', 'aria-hidden': 'true' }, h('div', { class: 'db-name' }, tr('backup.dbtree.col_name')), h('div', { class: 'db-num' }, tr('backup.dbtree.col_rows')), h('div', { class: 'db-num' }, tr('backup.dbtree.col_size')), h('div', { class: 'db-eff' }, tr('backup.dbtree.col_mode')), h('div', { class: 'db-ctl' }, tr('backup.dbtree.col_select'))),
      out.map((entry) => dbRow(settings, idx, entry, last, errors, problems)));
    list.classList.toggle('hidden', !out.length);
    empty.classList.toggle('hidden', !!out.length);
    empty.textContent = q ? tr('backup.dbtree.no_match', { q }) : tr('backup.dbtree.no_databases');
    if (fk) for (const n of el.querySelectorAll('[data-fk]')) if (n.dataset.fk === fk) { n.focus({ preventScroll: true }); break; }
  }

  /** Eine Tabelle (oder Datenbank) sichtbar machen, z. B. wenn sie einen Fehler hat: Filter leeren, aufklappen, weit genug anzeigen. */
  function reveal(database, table = null) {
    if (query) {
      query = '';
      state.query = '';
      filter.value = '';
    }
    expanded.add(database);
    const db = (instance.databases ?? []).find((d) => d.name === database);
    if (db && table !== null) {
      const at = sortedTables(db).findIndex((t) => t.name === table);
      if (at >= (shown.get(database) ?? TABLE_PAGE)) shown.set(database, at + 1);
    }
  }

  refresh();
  return { el, refresh, reveal, state };
}
