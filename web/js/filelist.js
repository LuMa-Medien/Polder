// Liste bzw. Raster von Dateien und Ordnern mit Mehrfachauswahl (Checkbox, Umschalt, Strg),
// Tastatursteuerung und Kontextmenü. Zeigt nur an; was passiert, entscheidet die Ansicht (Callbacks).
// Dateien aus Workspace-Link-Uploads tragen ein Kennzeichen zur Urhebernennung (wsconsent.js creditMark):
// Pflicht deutlich („© Nennung: @max.mtb“), sonst dezent „von Max“ (nur in der Liste). Namen kommen von
// Fremden und werden nur als Text eingesetzt.

import { h, icon } from './dom.js';
import { t } from './i18n.js';
import { formatBytes, relativeTime, shortDate } from './fmt.js';
import { nodeIcon, ROLE_LABELS } from './names.js';
import { dateTime, daysLeft, parseIso } from './dates.js';
import { clickSelect, pruneSelection, stepFocus } from './selection.js';
import { creditMark, nodeCredit } from './wsconsent.js';

/** Kennzeichen „Urhebernennung“ unter dem Namen (oder null). Tooltip und Screenreader bekommen alle Angaben. */
export function creditChip(n) {
  const m = creditMark(nodeCredit(n));
  if (!m) return null;
  return h('span', { class: `fl-credit${m.required ? ' required' : ''}`, title: m.label },
    m.required ? h('span', { class: 'fl-credit-sign', 'aria-hidden': 'true' }, '©') : null,
    h('span', { class: 'fl-credit-text', 'aria-hidden': 'true' }, m.text),
    h('span', { class: 'sr-only' }, m.label));
}

/** Spalten, die eine Ansicht wählen kann. `sort` = Sortierschlüssel der API (name | modified | size). */
export const COLUMNS = {
  owner: {
    get label() { return t('files.list.col_owner'); },
    render: (n) => {
      const mine = n.role === 'owner';
      return h('span', { class: 'fl-owner-text' },
        n.shared ? icon('folderShared', 'fl-mini') : null,
        mine ? t('files.list.me') : ROLE_LABELS[n.role] || '–');
    },
  },
  sharedBy: {
    get label() { return t('files.list.col_shared_by'); },
    render: (n) => h('span', { class: 'fl-owner-text', title: n.sharedBy?.email || '' }, n.sharedBy?.displayName || n.sharedBy?.email || '–'),
  },
  modified: {
    get label() { return t('files.list.col_modified'); },
    sort: 'modified',
    render: (n) => h('span', { title: dateTime(parseIso(n.modifiedAt)) }, n.kind === 'folder' && !n.modifiedAt ? '–' : shortDate(n.modifiedAt)),
  },
  trashed: {
    get label() { return t('files.list.col_trashed'); },
    render: (n) => h('span', { title: dateTime(parseIso(n.trashedAt)) }, relativeTime(n.trashedAt)),
  },
  purge: {
    get label() { return t('files.list.col_purge'); },
    render: (n) => {
      const d = daysLeft(parseIso(n.purgeAt));
      return h('span', null, d === null ? '–' : d === 0 ? t('files.list.today') : t('files.list.days', { n: d }));
    },
  },
  size: {
    get label() { return t('files.list.col_size'); },
    sort: 'size',
    render: (n) => (n.kind === 'folder' ? (n.childCount !== null && n.childCount !== undefined ? t('files.list.items', { n: n.childCount }) : '–') : formatBytes(n.size ?? 0)),
  },
};

export class FileList {
  /**
   * @param {{columns: string[], sortable?: boolean, onOpen: (n: object) => void, onSelection?: (nodes: object[]) => void,
   *          onMenu?: (nodes: object[], pos: {x: number, y: number, el: HTMLElement}) => void, onSort?: (key: string) => void,
   *          onKey?: (action: string, nodes: object[]) => void, subtitle?: (n: object) => string|null,
   *          selectable?: boolean, thumb?: (n: object, iconEl: HTMLElement) => void}} o
   *   selectable: false → keine Auswahl (ohne Kästchen), ein Klick öffnet (öffentliche Workspace-Seite).
   *   thumb: darf das Symbol eines Eintrags um ein Vorschaubild ergänzen.
   */
  constructor(o) {
    this.o = o;
    this.items = [];
    this.selected = new Set();
    this.anchor = null;
    this.focusId = null;
    this.sort = { sort: 'name', order: 'asc' };
    this.mode = 'list';
    this.rows = new Map();
    this.checkAll = h('button', { type: 'button', class: 'fl-check', role: 'checkbox', 'aria-checked': 'false', 'aria-label': t('files.list.select_all'), onclick: () => this.toggleAll() }, icon('check'));
    this.head = h('div', { class: 'fl-head', role: 'row' });
    this.body = h('div', { class: 'fl-body', role: 'rowgroup', onkeydown: (e) => this.onKeyDown(e) });
    this.selectable = o.selectable !== false;
    this.el = h('div', { class: `fl list${this.selectable ? '' : ' no-select'}`, role: 'table', 'aria-label': t('files.list.aria'), 'aria-multiselectable': this.selectable ? 'true' : null }, this.head, this.body);
    this.renderHead();
  }

  columns() {
    return this.o.columns.map((k) => ({ key: k, ...COLUMNS[k] }));
  }

  renderHead() {
    while (this.head.firstChild) this.head.firstChild.remove();
    const nameBtn = this.sortButton(t('files.list.col_name'), 'name');
    this.head.append(this.checkAll, h('div', { class: 'fl-name-col', role: 'columnheader' }, nameBtn));
    for (const c of this.columns()) {
      this.head.append(h('div', { class: `fl-col fl-c-${c.key}`, role: 'columnheader' }, c.sort && this.o.sortable !== false ? this.sortButton(c.label, c.sort) : c.label));
    }
    this.head.append(h('div', { class: 'fl-more-col' }));
    this.el.style.setProperty('--fl-cols', this.o.columns.length);
  }

  sortButton(label, key) {
    const active = this.sort.sort === key;
    return h('button', { type: 'button', class: `fl-sort${active ? ' active' : ''}`, onclick: () => this.o.onSort?.(key), 'aria-label': t('files.list.sort_by', { label }) },
      label, active ? icon(this.sort.order === 'asc' ? 'arrowUp' : 'arrowDown', 'fl-mini') : null);
  }

  setSort(sort, order) {
    this.sort = { sort, order };
    this.renderHead();
    this.syncHeadState();
    const state = (key) => (sort === key ? (order === 'asc' ? 'ascending' : 'descending') : 'none');
    for (const th of this.head.querySelectorAll('.fl-name-col')) th.setAttribute('aria-sort', state('name'));
  }

  setMode(mode) {
    this.mode = mode;
    this.el.classList.toggle('list', mode === 'list');
    this.el.classList.toggle('grid', mode === 'grid');
  }

  ids() {
    return this.items.map((n) => n.id);
  }

  selectedNodes() {
    return this.items.filter((n) => this.selected.has(n.id));
  }

  setItems(items) {
    this.items = items;
    this.selected = pruneSelection(this.selected, this.ids());
    if (this.anchor && !this.selected.has(this.anchor)) this.anchor = null;
    this.rows.clear();
    while (this.body.firstChild) this.body.firstChild.remove();
    for (const n of items) this.body.append(this.renderRow(n));
    this.afterChange();
  }

  appendItems(more) {
    const known = new Set(this.ids());
    for (const n of more) {
      if (known.has(n.id)) continue;
      this.items.push(n);
      this.body.append(this.renderRow(n));
    }
    this.afterChange();
  }

  renderRow(n) {
    const check = h('button', { type: 'button', class: 'fl-check', role: 'checkbox', 'aria-checked': 'false', 'aria-label': t('files.list.select', { name: n.name }), tabindex: '-1',
      onclick: (e) => { e.stopPropagation(); this.click(n.id, { shift: e.shiftKey, toggle: true }); } }, icon('check'));
    const sub = this.o.subtitle?.(n);
    const iconEl = h('span', { class: `fl-icon ${n.kind}` }, icon(nodeIcon(n)));
    this.o.thumb?.(n, iconEl);
    const nameCell = h('div', { class: 'fl-name', role: 'cell' },
      iconEl,
      h('span', { class: 'fl-name-text' },
        h('span', { class: 'fl-name-main', title: n.name }, n.name),
        sub ? h('span', { class: 'fl-sub', title: sub }, sub) : null,
        creditChip(n)),
      n.kind === 'file' && n.backupState && n.backupState !== 'verified' ? h('span', { class: `fl-state ${n.backupState}`, title: n.backupState === 'failed' ? t('files.list.backup_failed') : t('files.list.backup_pending') }, icon(n.backupState === 'failed' ? 'warning' : 'hourglass', 'fl-mini')) : null);
    const more = h('button', { type: 'button', class: 'icon-btn fl-more', tabindex: '-1', 'aria-label': t('files.list.actions_for', { name: n.name }), 'aria-haspopup': 'menu',
      onclick: (e) => { e.stopPropagation(); this.menu(n, e.currentTarget, e); } }, icon('more'));
    const row = h('div', { class: 'fl-row', role: 'row', tabindex: '-1', dataset: { id: n.id }, 'aria-selected': 'false',
      onclick: (e) => this.rowClick(e, n),
      ondblclick: (e) => { if (!this.selectable || e.target.closest('button, a')) return; this.o.onOpen(n); },
      oncontextmenu: (e) => { e.preventDefault(); this.menu(n, row, e); },
      onfocus: () => { this.focusId = n.id; } },
    check, nameCell, ...this.columns().map((c) => h('div', { class: `fl-col fl-c-${c.key}`, role: 'cell' }, c.render(n))), more);
    this.rows.set(n.id, row);
    this.paintRow(n.id);
    return row;
  }

  rowClick(e, n) {
    if (e.target.closest('a, .fl-more')) return;
    if (!this.selectable) {
      this.focusId = n.id;
      this.o.onOpen(n);
      return;
    }
    this.click(n.id, { shift: e.shiftKey, toggle: e.ctrlKey || e.metaKey });
  }

  click(id, mods) {
    if (!this.selectable) return;
    const next = clickSelect({ selected: this.selected, anchor: this.anchor }, this.ids(), id, mods);
    this.selected = next.selected;
    this.anchor = next.anchor;
    this.focusId = id;
    this.afterChange();
  }

  menu(n, el, e) {
    if (!this.selectable) {
      const pos = e.type === 'contextmenu' ? { x: e.clientX, y: e.clientY, el } : { x: 0, y: 0, el };
      this.o.onMenu?.([n], pos);
      return;
    }
    if (!this.selected.has(n.id)) {
      this.selected = new Set([n.id]);
      this.anchor = n.id;
      this.afterChange();
    }
    const nodes = this.selectedNodes();
    const pos = e.type === 'contextmenu' ? { x: e.clientX, y: e.clientY, el } : { x: 0, y: 0, el };
    this.o.onMenu?.(nodes, pos);
  }

  paintRow(id) {
    const row = this.rows.get(id);
    if (!row) return;
    const on = this.selected.has(id);
    row.classList.toggle('selected', on);
    row.setAttribute('aria-selected', on ? 'true' : 'false');
    const c = row.querySelector('.fl-check');
    c.setAttribute('aria-checked', on ? 'true' : 'false');
  }

  syncHeadState() {
    const all = this.items.length > 0 && this.items.every((n) => this.selected.has(n.id));
    const some = this.selected.size > 0;
    this.checkAll.setAttribute('aria-checked', all ? 'true' : some ? 'mixed' : 'false');
    this.checkAll.classList.toggle('some', some && !all);
    this.checkAll.disabled = this.items.length === 0;
  }

  afterChange() {
    for (const id of this.rows.keys()) this.paintRow(id);
    this.syncHeadState();
    this.el.classList.toggle('selecting', this.selected.size > 0);
    this.rowsTabindex();
    this.o.onSelection?.(this.selectedNodes());
  }

  /** Nur eine Zeile ist per Tab erreichbar (rollender Tabindex), Pfeiltasten wandern weiter. */
  rowsTabindex() {
    const target = this.rows.has(this.focusId) ? this.focusId : this.items[0]?.id;
    for (const [id, row] of this.rows) row.tabIndex = id === target ? 0 : -1;
  }

  selectAll() {
    if (!this.selectable) return;
    this.selected = new Set(this.ids());
    this.afterChange();
  }

  clearSelection() {
    this.selected = new Set();
    this.anchor = null;
    this.afterChange();
  }

  toggleAll() {
    if (this.items.length && this.items.every((n) => this.selected.has(n.id))) this.clearSelection();
    else this.selectAll();
  }

  focusRow(id) {
    const row = this.rows.get(id);
    if (!row) return;
    this.focusId = id;
    this.rowsTabindex();
    row.focus();
    row.scrollIntoView({ block: 'nearest' });
  }

  onKeyDown(e) {
    const row = e.target.closest?.('.fl-row');
    if (!row || e.target !== row) return;
    const id = row.dataset.id;
    const node = this.items.find((n) => n.id === id);
    const mod = e.ctrlKey || e.metaKey;
    switch (e.key) {
      case 'ArrowDown':
      case 'ArrowUp': {
        const to = stepFocus(this.ids(), id, e.key === 'ArrowDown' ? 1 : -1);
        if (to) {
          // Pfeil bewegt nur den Fokus; mit Umschalt wächst die Auswahl, Leertaste wählt einzeln
          if (e.shiftKey) this.click(to, { shift: true });
          this.focusRow(to);
        }
        break;
      }
      case 'Home':
      case 'End': {
        const to = e.key === 'Home' ? this.items[0]?.id : this.items[this.items.length - 1]?.id;
        if (to) { this.click(to, { shift: e.shiftKey }); this.focusRow(to); }
        break;
      }
      case ' ':
        this.click(id, { shift: e.shiftKey, toggle: true });
        break;
      case 'Enter':
        if (node) this.o.onOpen(node);
        break;
      case 'ContextMenu':
        if (node) this.menu(node, row, e);
        break;
      default:
        return;
    }
    e.preventDefault();
    e.stopPropagation();
  }
}
