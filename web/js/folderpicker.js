// Ordnerauswahl „Was wird gesichert?“ für ein Agent-Gerät: Baumansicht der Ordner (live über den Agent,
// docs/API.md „Ordnerauswahl“) mit Dreifach-Kästchen. Die Rechenlogik steckt in folderpick.js; hier nur
// Darstellung, Laden und Tastaturbedienung.
//
// Der Dialog arbeitet auf einer Kopie der Auswahl und gibt sie mit „Übernehmen“ als
// { scope, includePaths, excludePaths } zurück; gespeichert wird über das Geräte-Formular.

import { openModal, replaceChildren } from './dialogs.js';
import { h, icon } from './dom.js';
import { t } from './i18n.js';
import { BrowseError, browseDevice, createLimiter } from './folderbrowse.js';
import {
  checkSelection, createSelection, deriveSettings, describeSelection, entryHint, isBuiltinExcluded,
  isMarkerEntry, keyInside, pathKey, setFolder, setScope, triState,
} from './folderpick.js';

const INDENT = 20;
const SLOW_MS = 8000;

/**
 * @param {{device: {id: string, name?: string, platform?: string}, settings: {scope?: string, includePaths?: string[], excludePaths?: string[]},
 *          onApply: (s: {scope: string, includePaths: string[], excludePaths: string[]}) => void,
 *          browse?: typeof browseDevice}} o
 * @returns {{close: () => void, el: HTMLElement}}
 */
export function openFolderPicker({ device, settings, onApply, browse = browseDevice }) {
  let sel = createSelection(settings);
  const markers = []; // oberste standardmäßig ausgeschlossene Ordner (aus den geladenen Einträgen)
  const nodes = new Map(); // Schlüssel → Knoten
  const rows = new Map(); // Knoten → Zeilenelement
  const limiter = createLimiter();
  const ac = new AbortController();
  let closed = false;
  let focusNode = null;
  let generation = 0; // „Neu laden“ verwirft Antworten der alten Abfragen

  /** @typedef {{isRoot?: boolean, entry?: object, path: string, key: string, name: string, parent: object|null, level: number, children: object[]|null,
   *             status: 'idle'|'loading'|'done'|'error', error: string|null, errorCode: string|null, truncated: boolean, expanded: boolean,
   *             builtin: boolean, slow: boolean, hasChildren: boolean}} Node */
  const root = { isRoot: true, path: '', key: '', name: '', parent: null, level: -1, children: null, status: 'idle', error: null, errorCode: null, truncated: false, expanded: true, builtin: false, slow: false, hasChildren: true };

  // --- Kopf ------------------------------------------------------------------------------------
  const scopeName = `fp-scope-${Math.random().toString(36).slice(2, 8)}`;
  const scopeComputer = h('input', { type: 'radio', name: scopeName, value: 'computer', onchange: () => changeScope('computer') });
  const scopeFolders = h('input', { type: 'radio', name: scopeName, value: 'folders', onchange: () => changeScope('folders') });
  const scopeInfo = h('p', { class: 'fp-info' });
  const summaryEl = h('div', { class: 'fp-summary', role: 'status', 'aria-live': 'polite' });
  const invalidEl = h('div', { class: 'warn-box inline hidden', role: 'alert' });
  const messageEl = h('div', { class: 'fp-message hidden', role: 'status', 'aria-live': 'polite' });
  const errorNote = h('div', { class: 'field-error hidden', role: 'alert' });

  const tree = h('div', { class: 'ft', role: 'tree', 'aria-label': t('backup.picker.folders_on', { name: device.name || t('backup.picker.the_device') }), tabindex: -1 });
  const reload = h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => reloadAll() }, icon('refresh'), h('span', null, t('backup.device.reload')));

  const ok = h('button', { type: 'button', class: 'dlg-btn', onclick: () => apply() }, t('backup.dbtree.apply'));
  const cancel = h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel'));

  const content = h('div', { class: 'fp' },
    h('div', { class: 'radio-group fp-scope', role: 'radiogroup', 'aria-label': t('backup.form.scope') },
      h('label', { class: 'check-row' }, scopeComputer, h('span', null, t('backup.picker.whole_computer'))),
      h('label', { class: 'check-row' }, scopeFolders, h('span', null, t('backup.form.scope_folders')))),
    scopeInfo, summaryEl, invalidEl,
    h('div', { class: 'fp-treebar' }, h('span', { class: 'fp-treetitle' }, t('backup.picker.folders_on', { name: device.name || t('backup.picker.the_device') })), reload),
    tree, messageEl, errorNote,
    h('p', { class: 'field-hint fp-foot' }, t('backup.picker.foot')));

  const m = openModal({
    title: t('backup.form.sec_what'),
    content,
    wide: true,
    actions: [cancel, ok],
    onClose: () => { closed = true; ac.abort(); },
  });
  m.el.classList.add('fp-dlg');

  // --- Hilfen zum Baum -----------------------------------------------------------------------------
  const stateOf = (node) => triState(sel, markers, node.path);
  const childrenOf = (path) => {
    const node = nodes.get(pathKey(path));
    return node && node.status === 'done' && !node.truncated && node.children ? node.children.map((c) => c.path) : null;
  };
  // Innerhalb der Wurzeln, Ahnen geladen und nicht standardmäßig ausgeschlossen → Einschluss überflüssig bei „Ganzer Computer“
  const isPlain = (path) => {
    const key = pathKey(path);
    return key !== null && nodes.has(key) && !markers.some((mk) => keyInside(mk.key, key));
  };

  function visible(node = root, out = []) {
    for (const c of node.children || []) {
      out.push(c);
      if (c.expanded) visible(c, out);
    }
    return out;
  }

  function makeChildren(parent, entries) {
    return entries.map((e) => {
      const n = {
        entry: e, path: e.path, key: e.key, name: e.name, parent: parent.isRoot ? null : parent, level: parent.level + 1,
        children: null, status: 'idle', error: null, errorCode: null, truncated: false, expanded: false,
        builtin: parent.builtin || isMarkerEntry(e), slow: false, hasChildren: e.hasChildren,
      };
      if (isMarkerEntry(e) && !parent.builtin && !markers.some((mk) => mk.key === e.key)) markers.push({ display: e.path, key: e.key });
      nodes.set(e.key, n);
      return n;
    });
  }

  async function loadNode(node) {
    if (closed || node.status === 'loading' || node.status === 'done') return;
    node.status = 'loading';
    node.error = null;
    node.slow = false;
    const gen = generation;
    renderTree();
    try {
      const res = await limiter(() => (closed ? Promise.reject(new BrowseError('aborted', t('backup.browse.aborted'))) : browse(device.id, node.isRoot ? '' : node.path, {
        signal: ac.signal,
        onWaiting: (ms) => {
          if (ms > SLOW_MS && !node.slow) {
            node.slow = true;
            renderTree();
          }
        },
      })));
      if (closed || gen !== generation) return;
      node.children = makeChildren(node, res.entries);
      node.truncated = res.truncated;
      node.status = 'done';
      // Ein einziger Eintrag auf oberster Ebene (Linux/macOS: „/“) wird gleich aufgeklappt
      if (node.isRoot && node.children.length === 1 && node.children[0].hasChildren) {
        node.children[0].expanded = true;
        focusNode = node.children[0];
        loadNode(node.children[0]);
      }
    } catch (e) {
      if (closed || gen !== generation || e?.code === 'aborted') return;
      node.status = 'error';
      node.error = e?.message || t('backup.picker.load_failed');
      node.errorCode = e?.code || null;
    }
    renderTree();
    updateAll();
  }

  function reloadAll() {
    generation++;
    markers.length = 0;
    nodes.clear();
    rows.clear();
    root.children = null;
    root.status = 'idle';
    root.error = null;
    focusNode = null;
    loadNode(root);
  }

  // --- Darstellung ------------------------------------------------------------------------------------
  function checkBox(state) {
    return h('span', { class: `ft-check ${state}`, 'aria-hidden': 'true' }, state === 'on' ? icon('check') : state === 'partial' ? icon('remove') : null);
  }

  function rowFor(node, siblings) {
    const state = stateOf(node);
    const builtinOff = node.builtin && isBuiltinExcluded(sel, markers, node.key) && state !== 'partial';
    const hint = node.entry && isMarkerEntry(node.entry) && !node.parent?.builtin ? entryHint(node.entry) : null;
    const lifted = hint && !isBuiltinExcluded(sel, markers, node.key);
    const expandable = node.hasChildren;
    const row = h('div', {
      class: `ft-row${builtinOff ? ' sys' : ''}${node === focusNode ? ' cur' : ''}`,
      role: 'treeitem',
      tabindex: node === focusNode ? 0 : -1,
      'aria-level': node.level + 1,
      'aria-setsize': siblings.length,
      'aria-posinset': siblings.indexOf(node) + 1,
      'aria-checked': state === 'on' ? 'true' : state === 'partial' ? 'mixed' : 'false',
      'aria-expanded': expandable ? String(node.expanded) : null,
      'aria-label': hint ? `${node.name}, ${lifted ? t('backup.picker.explicitly_included') : hint}` : node.name,
      dataset: { k: node.key },
    },
    h('span', { class: `ft-chev${node.expanded ? ' open' : ''}${expandable ? '' : ' none'}`, 'aria-hidden': 'true', dataset: { act: 'expand' } }, expandable ? icon('chevronRight') : null),
    h('span', { class: 'ft-box', dataset: { act: 'check' } }, checkBox(state)),
    icon(node.entry?.type === 'drive' ? 'storage' : 'folder', 'ft-icon'),
    h('span', { class: 'ft-main' },
      h('span', { class: 'ft-name' }, node.name),
      hint ? h('span', { class: 'ft-hint' }, lifted ? `${hint} – ${t('backup.picker.explicitly_included')}` : hint) : null));
    row.style.paddingLeft = `${8 + node.level * INDENT}px`;
    rows.set(node, row);
    return row;
  }

  function statusRow(node) {
    const pad = `${8 + (node.level + 1) * INDENT + 22}px`;
    let el = null;
    if (node.status === 'loading') {
      el = h('div', { class: 'ft-status', role: 'presentation' }, h('span', { class: 'ft-spin', 'aria-hidden': 'true' }),
        h('span', null, node.slow ? t('backup.picker.connecting_slow') : t('backup.picker.connecting')));
    } else if (node.status === 'error') {
      el = h('div', { class: 'ft-status error', role: 'presentation' }, icon('warning', 'ft-warn'), h('span', { class: 'ft-errtext' }, node.error),
        h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { node.status = 'idle'; loadNode(node); } }, t('common.retry')));
    } else if (node.status === 'done' && !node.children.length) {
      el = h('div', { class: 'ft-status', role: 'presentation' }, node.isRoot ? t('backup.picker.no_folders') : t('backup.picker.no_subfolders'));
    } else if (node.status === 'done' && node.truncated) {
      el = h('div', { class: 'ft-status', role: 'presentation' }, t('backup.picker.truncated'));
    }
    if (el) el.style.paddingLeft = pad;
    return el;
  }

  function renderTree() {
    if (closed) return;
    const hadFocus = tree.contains(document.activeElement);
    rows.clear();
    const frag = [];
    const walk = (parent) => {
      const kids = parent.children || [];
      for (const n of kids) {
        frag.push(rowFor(n, kids));
        if (n.expanded) {
          walk(n);
          const st = statusRow(n);
          if (st) frag.push(st);
        }
      }
    };
    walk(root);
    const top = statusRow(root);
    if (top) frag.push(top);
    // Neuaufbau (Aufklappen, nachgeladene Ordner des Geräts) darf die Scrollposition nicht verlieren:
    // beim Leeren schrumpft der Baum kurz auf 0 Höhe, manche Browser setzen scrollTop dann zurück
    const restore = keepScroll();
    replaceChildren(tree, frag);
    restore();
    if (!focusNode || !rows.has(focusNode)) focusNode = visible()[0] || null;
    const cur = focusNode ? rows.get(focusNode) : null;
    if (cur) cur.tabIndex = 0;
    if (hadFocus) cur?.focus({ preventScroll: true });
  }

  /** Scrollpositionen von Baum und Dialog merken; die Rückgabe stellt sie wieder her. */
  function keepScroll() {
    const body = tree.closest('.dlg-content');
    const t = tree.scrollTop;
    const b = body ? body.scrollTop : 0;
    return () => {
      if (tree.scrollTop !== t) tree.scrollTop = t;
      if (body && body.scrollTop !== b) body.scrollTop = b;
    };
  }

  /** Nur Zustände neu zeichnen (nach An-/Abwählen), ohne den Baum neu aufzubauen. */
  function updateAll() {
    if (closed) return;
    const restore = keepScroll();
    for (const [node, row] of rows) {
      const state = stateOf(node);
      const box = row.querySelector('.ft-box');
      box.replaceChildren(checkBox(state));
      row.setAttribute('aria-checked', state === 'on' ? 'true' : state === 'partial' ? 'mixed' : 'false');
      const off = node.builtin && isBuiltinExcluded(sel, markers, node.key) && state !== 'partial';
      row.classList.toggle('sys', off);
      const hintEl = row.querySelector('.ft-hint');
      if (hintEl && node.entry) {
        const base = entryHint(node.entry);
        const lifted = !isBuiltinExcluded(sel, markers, node.key);
        hintEl.textContent = lifted ? `${base} – ${t('backup.picker.explicitly_included')}` : base;
      }
    }
    scopeComputer.checked = sel.scope === 'computer';
    scopeFolders.checked = sel.scope === 'folders';
    scopeInfo.textContent = sel.scope === 'computer'
      ? t('backup.picker.info_computer')
      : t('backup.picker.info_folders');
    const out = deriveSettings(sel, { isPlain });
    const d = describeSelection(out, { max: 4 });
    replaceChildren(summaryEl, h('div', null, h('strong', null, t('backup.form.backed_up')), d.saved), h('div', null, h('strong', null, t('backup.form.excepted')), d.excluded));
    const errors = checkSelection(out);
    const msg = errors.includePaths || errors.excludePaths || '';
    errorNote.textContent = msg;
    errorNote.classList.toggle('hidden', !msg);
    ok.disabled = !!msg;
    if (sel.invalid.length) {
      replaceChildren(invalidEl, icon('warning'), h('div', null, h('strong', null, t('backup.picker.invalid_title')),
        h('p', null, t('backup.picker.invalid_text', { list: `${sel.invalid.slice(0, 5).join(', ')}${sel.invalid.length > 5 ? ' …' : ''}` }))));
      invalidEl.classList.remove('hidden');
    } else invalidEl.classList.add('hidden');
    restore();
  }

  function say(text, error = false) {
    messageEl.textContent = text || '';
    messageEl.classList.toggle('hidden', !text);
    messageEl.classList.toggle('error', !!error);
  }

  // --- Bedienung ------------------------------------------------------------------------------------------
  function toggleCheck(node) {
    const want = stateOf(node) !== 'on';
    const res = setFolder(sel, markers, node.path, want, { childrenOf });
    if (res.error) return say(res.error, true);
    sel = res.sel;
    say(res.notice || '');
    updateAll();
  }

  function toggleExpand(node, force) {
    if (!node.hasChildren) return;
    node.expanded = force ?? !node.expanded;
    focusNode = node;
    if (node.expanded && node.status === 'idle') loadNode(node);
    else renderTree();
  }

  function changeScope(scope) {
    sel = setScope(sel, scope, { isPlain });
    say('');
    updateAll();
  }

  const nodeOf = (el) => {
    const row = el.closest?.('.ft-row');
    return row ? nodes.get(row.dataset.k) : null;
  };

  // Kein Fokus durch den Browser beim Drücken (der scrollt ggf.); den Fokus setzt der Klick selbst ohne Scrollen
  tree.addEventListener('mousedown', (e) => {
    if (e.button === 0 && nodeOf(e.target)) e.preventDefault();
  });

  tree.addEventListener('click', (e) => {
    const node = nodeOf(e.target);
    if (!node) return;
    const act = e.target.closest('[data-act]')?.dataset.act;
    if (act === 'check') {
      focusNode = node;
      toggleCheck(node);
      rows.get(node)?.focus({ preventScroll: true });
      moveTabStop(node);
    } else if (act === 'expand') toggleExpand(node);
    else {
      focusNode = node;
      moveTabStop(node);
      rows.get(node)?.focus({ preventScroll: true });
      toggleExpand(node);
    }
  });

  function moveTabStop(node) {
    for (const [n, r] of rows) r.tabIndex = n === node ? 0 : -1;
  }

  tree.addEventListener('keydown', (e) => {
    const node = nodeOf(e.target);
    if (!node || e.target.closest('button')) return;
    const list = visible();
    const i = list.indexOf(node);
    const go = (n) => {
      if (!n) return;
      focusNode = n;
      moveTabStop(n);
      rows.get(n)?.focus();
      rows.get(n)?.scrollIntoView({ block: 'nearest' });
    };
    switch (e.key) {
      case 'ArrowDown': e.preventDefault(); go(list[i + 1]); break;
      case 'ArrowUp': e.preventDefault(); go(list[i - 1]); break;
      case 'Home': e.preventDefault(); go(list[0]); break;
      case 'End': e.preventDefault(); go(list[list.length - 1]); break;
      case 'ArrowRight':
        e.preventDefault();
        if (node.hasChildren && !node.expanded) toggleExpand(node, true);
        else if (node.expanded && node.children?.length) go(node.children[0]);
        break;
      case 'ArrowLeft':
        e.preventDefault();
        if (node.expanded && node.hasChildren) toggleExpand(node, false);
        else go(node.parent);
        break;
      case ' ':
        e.preventDefault();
        toggleCheck(node);
        break;
      case 'Enter':
        e.preventDefault();
        toggleExpand(node);
        break;
      default:
    }
  });

  function apply() {
    const out = deriveSettings(sel, { isPlain });
    if (Object.keys(checkSelection(out)).length) return;
    onApply(out);
    m.close();
  }

  updateAll();
  renderTree();
  loadNode(root);
  return { close: () => m.close(), el: m.el };
}
