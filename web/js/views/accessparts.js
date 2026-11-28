// Bausteine für Rollen und Konten: Rechtebaum mit Häkchen (eingerückt, Kinder ohne Eltern gesperrt), Überschreibungen
// (erben / erlauben / verbieten) und Limit-Felder mit Einheiten. Die Logik steht in access.js (getestet).

import { accountEffective, canCheck, effectiveSet, formToLimit, formatLimit, limitToForm, overrideState, toggleKey, unitChoices, usageState } from '../access.js';
import { h } from '../dom.js';
import { labels, t } from '../i18n.js';

const INDENT = 22;

/** Kennzeichnung für reservierte Rechte (Katalog: reserved) – sie sind vergebbar, bewirken aber noch nichts. */
function reservedBadge(p) {
  return p.reserved ? h('span', { class: 'badge', title: t('admin.perm.reserved_hint') }, t('admin.perm.reserved')) : null;
}

/**
 * Rechtebaum einer Rolle: Häkchen, eingerückt nach Tiefe; ein Kind ist gesperrt, solange sein Eltern-Recht fehlt, und wird
 * mit dem Eltern-Recht abgehakt.
 * @returns {{el: HTMLElement, get: () => Set<string>}}
 */
export function permissionTree(catalog, initial, { onChange = null, readonly = false } = {}) {
  let granted = effectiveSet(catalog, initial);
  const boxes = new Map();
  const el = h('div', { class: 'perm-tree', role: 'group', 'aria-label': t('admin.roles.permissions') });
  for (const p of catalog) {
    const box = h('input', { type: 'checkbox', id: `perm-${p.key}`, dataset: { key: p.key } });
    box.addEventListener('change', () => {
      granted = toggleKey(catalog, granted, p.key, box.checked);
      sync();
      onChange?.(new Set(granted));
    });
    boxes.set(p.key, box);
    el.append(h('div', { class: `perm-row${p.depth ? ' perm-child' : ''}`, style: { paddingLeft: `${p.depth * INDENT}px` } },
      h('label', { class: 'perm-label', for: box.id }, box, h('span', { class: 'perm-text' }, h('span', { class: 'perm-name' }, p.label, reservedBadge(p)), h('span', { class: 'field-hint' }, p.description)))));
  }
  function sync() {
    for (const p of catalog) {
      const box = boxes.get(p.key);
      box.checked = granted.has(p.key);
      box.disabled = readonly || !canCheck(catalog, granted, p.key);
    }
  }
  sync();
  return { el, get: () => new Set(granted) };
}

const OVERRIDE_LABEL = labels('admin.override', ['inherit', 'allow', 'deny']);

/**
 * Rechte eines Kontos: je Recht „erbt / erlauben / verbieten“ und die wirksame Folge (Rolle + Überschreibung + Hierarchie).
 * @param {string[]} roleKeys Rechte der gewählten Rolle
 * @param {Record<string, boolean>} overrides Überschreibungen (true erlauben, false verbieten, fehlend erbt)
 * @returns {{el: HTMLElement, get: () => Record<string, boolean>, setRole: (keys: string[]) => void}}
 */
export function overrideTree(catalog, roleKeys, overrides, { onChange = null } = {}) {
  let role = roleKeys;
  const state = { ...overrides };
  const el = h('div', { class: 'perm-tree', role: 'group', 'aria-label': t('admin.perm.account_perms') });
  const rows = new Map();
  for (const p of catalog) {
    const sel = h('select', { class: 'field-input perm-select', 'aria-label': t('admin.perm.override_label', { label: p.label }), dataset: { key: p.key } },
      Object.entries(OVERRIDE_LABEL).map(([v, l]) => h('option', { value: v }, l)));
    sel.value = overrideState(state, p.key);
    const result = h('span', { class: 'badge perm-result' });
    sel.addEventListener('change', () => {
      if (sel.value === 'inherit') delete state[p.key];
      else state[p.key] = sel.value === 'allow';
      refresh();
      onChange?.({ ...state });
    });
    rows.set(p.key, { sel, result });
    el.append(h('div', { class: `perm-row perm-ovr${p.depth ? ' perm-child' : ''}`, style: { paddingLeft: `${p.depth * INDENT}px` } },
      h('span', { class: 'perm-text' }, h('span', { class: 'perm-name' }, p.label, reservedBadge(p)), h('span', { class: 'field-hint' }, p.description)), result, sel));
  }
  function refresh() {
    const eff = accountEffective(catalog, role, state);
    const roleEff = effectiveSet(catalog, role);
    for (const p of catalog) {
      const r = rows.get(p.key);
      const on = eff.has(p.key);
      const wanted = overrideState(state, p.key) === 'allow' || (overrideState(state, p.key) === 'inherit' && roleEff.has(p.key));
      r.result.textContent = on ? t('admin.perm.applies') : wanted && p.parent ? t('admin.perm.ineffective') : t('admin.perm.not_applies');
      r.result.classList.toggle('ok', on);
      r.sel.value = overrideState(state, p.key);
    }
  }
  refresh();
  return { el, get: () => ({ ...state }), setRole(keys) { role = keys; refresh(); } };
}

/**
 * Limit-Felder. mode 'role': Wert je Limit (leer = unbegrenzt). mode 'account': zusätzlich „Erbt von der Rolle“.
 * @param {{key: string, label: string, unit: string, description: string}[]} limits Katalog
 * @param {Record<string, number|null>} values Werte (Rolle) bzw. Überschreibungen des Kontos (fehlend = erbt)
 * @param {{mode?: 'role'|'account', roleLimits?: Record<string, number|null>, usage?: Record<string, {used: number|null}>}} o
 * @returns {{el: HTMLElement, get: () => Record<string, number|null>, errors: () => string[]}}
 */
export function limitFields(limits, values, { mode = 'role', roleLimits = {}, usage = {} } = {}) {
  const el = h('div', { class: 'limit-grid' });
  const rows = new Map();
  for (const l of limits) {
    const inherits = mode === 'account' && !(l.key in values);
    const value = l.key in values ? values[l.key] : null;
    const form = limitToForm(l.unit, value);
    const choices = unitChoices(l.unit);
    const input = h('input', { type: 'text', inputmode: 'decimal', class: 'field-input limit-input', id: `limit-${l.key}`, value: form.text, placeholder: t('common.unlimited'), 'aria-label': l.label, autocomplete: 'off' });
    const unitSel = choices.length > 1 ? h('select', { class: 'field-input limit-unit', 'aria-label': t('admin.limit.unit_label', { label: l.label }) }, choices.map((c) => h('option', { value: c.id, selected: c.id === form.unit }, c.label))) : h('span', { class: 'limit-unit-text' }, choices[0].label);
    const mod = mode === 'account' ? h('select', { class: 'field-input limit-mode', 'aria-label': t('admin.limit.source_label', { label: l.label }) },
      h('option', { value: 'inherit', selected: inherits }, t('admin.limit.inherits', { value: formatLimit(l.unit, roleLimits[l.key] ?? null) })),
      h('option', { value: 'own', selected: !inherits }, t('admin.limit.own'))) : null;
    const err = h('div', { class: 'field-error hidden', role: 'alert' });
    const u = usage[l.key];
    const used = u && u.used !== null && u.used !== undefined && !['retentionDays', 'uploadKbps'].includes(l.key)
      ? h('span', { class: 'field-hint' }, t('admin.limit.current', { value: formatLimit(l.unit, u.used) })) : null;
    const apply = () => {
      const own = !mod || mod.value === 'own';
      input.disabled = !own;
      if (unitSel.tagName === 'SELECT') unitSel.disabled = !own;
    };
    mod?.addEventListener('change', apply);
    apply();
    rows.set(l.key, { input, unitSel, mod, err, l });
    el.append(h('div', { class: 'limit-row' },
      h('label', { class: 'limit-label', for: input.id }, h('span', { class: 'perm-name' }, l.label), h('span', { class: 'field-hint' }, l.description), used),
      h('div', { class: 'limit-controls' }, mod, input, unitSel), err));
  }
  const read = () => {
    const out = {};
    const errors = [];
    for (const [key, r] of rows) {
      r.err.classList.add('hidden');
      if (r.mod && r.mod.value === 'inherit') continue;
      const res = formToLimit(r.l.unit, r.input.value, r.unitSel.value);
      if ('error' in res) {
        r.err.textContent = res.error;
        r.err.classList.remove('hidden');
        errors.push(`${r.l.label}: ${res.error}`);
      } else out[key] = res.value;
    }
    return { out, errors };
  };
  return { el, get: () => read().out, errors: () => read().errors };
}

/** Nutzung gegen Limit als Zeile mit Balken („3 von 5“ bzw. „1,2 GB von 5 GB“). */
export function usageRow(label, unit, limit, used) {
  if (used === null) {
    // Einstellung statt Belegung (Aufbewahrung, Bandbreite): nur der Höchstwert
    return h('div', { class: 'usage-row' }, h('div', { class: 'usage-head' }, h('span', { class: 'perm-name' }, label), h('span', { class: 'usage-text' }, limit === null ? t('common.unlimited') : t('admin.limit.at_most', { value: formatLimit(unit, limit) }))));
  }
  const s = usageState(limit, used ?? 0);
  const text = limit === null ? t('admin.limit.used_unlimited', { used: formatLimit(unit, used ?? 0) }) : t('admin.limit.used_of', { used: formatLimit(unit, used ?? 0), limit: formatLimit(unit, limit) });
  const bar = limit === null ? null : h('div', { class: `usage-bar usage-${s.state}`, role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.min(100, s.percent ?? 0)), 'aria-label': label },
    h('div', { class: 'usage-fill', style: { width: `${Math.min(100, s.percent ?? 0)}%` } }));
  return h('div', { class: 'usage-row' }, h('div', { class: 'usage-head' }, h('span', { class: 'perm-name' }, label), h('span', { class: `usage-text${s.state === 'over' ? ' over' : ''}` }, text, s.state === 'over' ? ` – ${t('admin.limit.over')}` : '')), bar);
}
