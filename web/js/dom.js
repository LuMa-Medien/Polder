// Kleine DOM-Helfer. Texte werden immer als Textknoten gesetzt (kein innerHTML mit Daten),
// Stile nur über CSSOM (el.style.x), damit die strikte CSP ohne 'unsafe-inline' auskommt.

import { intlTag, t } from './i18n.js';
import { ICONS } from './icons.js';

const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * h('div', {class: 'x', onclick: fn, dataset: {id}}, 'Text', child, [children])
 */
export function h(tag, props = null, ...children) {
  const el = document.createElement(tag);
  if (props) {
    for (const [k, v] of Object.entries(props)) {
      if (v === null || v === undefined || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (k === 'style') Object.assign(el.style, v);
      else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
      else if (k in el && typeof v !== 'string') el[k] = v;
      else el.setAttribute(k, v === true ? '' : String(v));
    }
  }
  append(el, children);
  return el;
}

function append(el, children) {
  for (const c of children) {
    if (c === null || c === undefined || c === false) continue;
    if (Array.isArray(c)) append(el, c);
    else if (c instanceof Node) el.appendChild(c);
    else el.appendChild(document.createTextNode(String(c)));
  }
}

export function icon(name, cls = '') {
  const svg = document.createElementNS(SVG_NS, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('class', `icon ${cls}`.trim());
  const path = document.createElementNS(SVG_NS, 'path');
  path.setAttribute('d', ICONS[name] || '');
  svg.appendChild(path);
  return svg;
}

export function iconButton(name, title, onclick, cls = '') {
  return h('button', { type: 'button', class: `icon-btn ${cls}`.trim(), title, 'aria-label': title, onclick }, icon(name));
}

export function clear(el) {
  while (el.firstChild) el.removeChild(el.firstChild);
  return el;
}

// --- Hinweise (Toast) --------------------------------------------------------------

let toastHost = null;

export function toast(message, { action = null, onAction = null, timeout = 4500, error = false } = {}) {
  if (!toastHost) {
    toastHost = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' });
    document.body.appendChild(toastHost);
  }
  const el = h('div', { class: `toast${error ? ' toast-error' : ''}` }, h('span', null, message));
  if (action && onAction) {
    el.appendChild(h('button', { type: 'button', class: 'toast-action', onclick: () => { onAction(); el.remove(); } }, action));
  }
  toastHost.appendChild(el);
  setTimeout(() => el.classList.add('out'), timeout);
  setTimeout(() => el.remove(), timeout + 400);
  return el;
}

// --- Dialoge ----------------------------------------------------------------------

/** Bestätigungsdialog im One-UI-Stil (unten mittig, zwei Textknöpfe). */
export function confirmDialog({ title, text = '', confirm = 'OK', cancel = t('common.cancel'), danger = false }) {
  return new Promise((resolve) => {
    const prevFocus = document.activeElement;
    const close = (result) => {
      overlay.remove();
      document.removeEventListener('keydown', onKey, true);
      if (prevFocus instanceof HTMLElement) prevFocus.focus();
      resolve(result);
    };
    const onKey = (e) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        e.preventDefault();
        close(false);
      }
    };
    const ok = h('button', { type: 'button', class: `dlg-btn${danger ? ' danger' : ''}`, onclick: () => close(true) }, confirm);
    const overlay = h(
      'div',
      { class: 'dlg-overlay', onclick: (e) => { if (e.target === overlay) close(false); } },
      h(
        'div',
        { class: 'dlg', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
        h('h2', { class: 'dlg-title' }, title),
        text ? h('p', { class: 'dlg-text' }, text) : null,
        h('div', { class: 'dlg-actions' }, h('button', { type: 'button', class: 'dlg-btn', onclick: () => close(false) }, cancel), ok),
      ),
    );
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(overlay);
    ok.focus();
  });
}

/** Kleines Menü an einem Element (z. B. „Mehr“). items: [{label, icon, onClick, danger}] */
export function popupMenu(anchor, items) {
  const r = anchor.getBoundingClientRect();
  const menu = h(
    'div',
    { class: 'menu', role: 'menu' },
    items.map((it) =>
      h('button', { type: 'button', role: 'menuitem', class: `menu-item${it.danger ? ' danger' : ''}`, onclick: () => { close(); it.onClick(); } },
        it.icon ? icon(it.icon) : null, h('span', null, it.label)),
    ),
  );
  const overlay = h('div', { class: 'menu-overlay', onclick: () => close() }, menu);
  const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
  function close() {
    overlay.remove();
    document.removeEventListener('keydown', onKey, true);
  }
  document.addEventListener('keydown', onKey, true);
  document.body.appendChild(overlay);
  const mw = menu.offsetWidth;
  const mh = menu.offsetHeight;
  menu.style.left = `${Math.max(8, Math.min(window.innerWidth - mw - 8, r.right - mw))}px`;
  menu.style.top = `${r.bottom + mh + 8 > window.innerHeight ? Math.max(8, r.top - mh - 4) : r.bottom + 4}px`;
  menu.querySelector('button')?.focus();
}

export function plural(n, one, many) {
  return `${n.toLocaleString(intlTag())} ${n === 1 ? one : many}`;
}
