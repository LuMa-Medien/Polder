// Gemeinsame Bausteine der Seiten (nur DOM, keine Logik): Kopfzeile, Karten, Kennzeichen, Fortschritt.

import { h, icon } from './dom.js';

/** Seitenkopf wie in der Web-Oberfläche: großer Titel, Untertitel, Aktionen rechts. */
export function pageHeader(title, sub = '', actions = []) {
  const subEl = h('div', { class: 'tb-sub' }, sub);
  const actionsEl = h('div', { class: 'tb-actions' }, actions);
  const el = h('div', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, title), subEl), actionsEl);
  el.setSub = (t) => { subEl.textContent = t || ''; };
  el.actionsEl = actionsEl;
  return el;
}

/** Scrollbarer Seitenkörper. */
export function pageBody(...children) {
  return h('div', { class: 'page-scroll' }, h('div', { class: 'page-body' }, children));
}

/** Karte mit optionalem Titel. */
export function card(title, ...children) {
  return h('section', { class: 'card' }, title ? h('h2', { class: 'card-title' }, title) : null, children);
}

/** Kennzeichen („Erfolgreich“, „Fehler“ …). tone: ok | warn | bad | info | neutral */
export function badge(label, tone = 'neutral') {
  return h('span', { class: `badge ${tone}` }, label);
}

/** Fortschrittsbalken; percent = null → unbestimmt. */
export function progressBar(percent, tone = 'ok') {
  const fill = h('div', { class: `progress-fill ${tone}` });
  const bar = h('div', { class: `progress${percent === null || percent === undefined ? ' indeterminate' : ''}`, role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100' }, fill);
  bar.set = (p) => {
    const unknown = p === null || p === undefined;
    bar.classList.toggle('indeterminate', unknown);
    fill.style.width = unknown ? '' : `${Math.max(0, Math.min(100, p))}%`;
    if (unknown) bar.removeAttribute('aria-valuenow');
    else bar.setAttribute('aria-valuenow', String(Math.round(p)));
  };
  bar.set(percent);
  return bar;
}

/** Kachel mit großer Zahl/Text (wie .stat der Web-Oberfläche). */
export function statTile(label, main, sub = '', tone = '') {
  const mainEl = h('div', { class: 'stat-n' }, main);
  const subEl = h('div', { class: 'stat-h' }, sub);
  const el = h('div', { class: `stat ${tone}`.trim() }, h('div', { class: 'stat-l' }, label), mainEl, subEl);
  el.set = (m, s, t = '') => {
    mainEl.textContent = m;
    subEl.textContent = s || '';
    el.className = `stat ${t}`.trim();
  };
  return el;
}

/** Zeile „Beschriftung … Wert“. */
export function kv(label, value) {
  const v = value instanceof Node ? value : h('strong', null, value ?? '–');
  return h('div', { class: 'kv' }, h('span', null, label), v);
}

/** Hinweisbox (gelb/rot/blau) mit Symbol, Titel, Text und Knöpfen. */
export function banner({ tone = 'info', title, text = '', actions = [] }) {
  const symbol = tone === 'info' ? 'info' : 'warning';
  return h('div', { class: `banner ${tone}`, role: tone === 'bad' ? 'alert' : 'note' },
    icon(symbol),
    h('div', { class: 'banner-text' }, h('strong', null, title), text ? h('p', null, text) : null),
    actions.length ? h('div', { class: 'banner-actions' }, actions) : null);
}

/** Leerer Zustand mit großem Symbol. */
export function emptyState(iconName, title, text = '', actions = []) {
  return h('div', { class: 'empty' }, icon(iconName, 'empty-icon'), h('div', { class: 'empty-title' }, title), text ? h('div', { class: 'empty-text' }, text) : null, actions.length ? h('div', { class: 'empty-actions' }, actions) : null);
}

/** Textknopf mit Symbol. kind: '' (primär) | tonal | text | danger-text */
export function button(label, { kind = '', iconName = '', onclick, small = false, title = '', type = 'button' } = {}) {
  const cls = ['btn', kind ? `btn-${kind}` : '', small ? 'btn-small' : ''].filter(Boolean).join(' ');
  return h('button', { type, class: cls, onclick, title: title || null }, iconName ? icon(iconName) : null, label);
}

/** Ladeanzeige. */
export function spinner(text = '') {
  return h('div', { class: 'loading' }, h('div', { class: 'spinner' }), text ? h('div', { class: 'loading-text' }, text) : null);
}

/** Inhalt eines Containers ersetzen. */
export function setChildren(el, ...children) {
  el.replaceChildren(...children.flat().filter(Boolean));
  return el;
}

/** Schaltet einen Knopf während einer asynchronen Aktion; gibt das Ergebnis weiter. */
export async function busy(btn, fn) {
  btn.disabled = true;
  btn.classList.add('is-busy');
  try {
    return await fn();
  } finally {
    btn.disabled = false;
    btn.classList.remove('is-busy');
  }
}

/** Einfache Auswahl (Select) mit Optionen [{value,label}]. */
export function select(options, value, onchange) {
  const el = h('select', { class: 'field-input field-select', onchange: () => onchange?.(el.value) },
    options.map((o) => h('option', { value: o.value, selected: o.value === value }, o.label)));
  return el;
}
