// Allgemeine Dialoge und Formularhelfer (ergänzt dom.js): beliebiger Inhalt, Texteingabe, Zwischenablage.
// Gleiche Optik und Bedienung wie confirmDialog: Esc und Klick daneben schließen, Fokus bleibt im Dialog.

import { native } from './api.js';
import { h } from './dom.js';
import { t } from './i18n/index.js';

/**
 * Dialog im One-UI-Stil mit beliebigem Inhalt. Esc und Klick daneben schließen (außer während busy).
 * @param {{title: string, content: Node|Node[], wide?: boolean, actions?: Node[]|null, onClose?: (() => void)|null, label?: string|null}} o
 * @returns {{el: HTMLElement, body: HTMLElement, close: () => void, setBusy: (b: boolean) => void}}
 */
export function openModal({ title, content, wide = false, actions = null, onClose = null, label = null }) {
  const prevFocus = document.activeElement;
  let busy = false;
  let closed = false;
  const close = () => {
    if (closed) return;
    closed = true;
    overlay.remove();
    document.removeEventListener('keydown', onKey, true);
    if (prevFocus instanceof HTMLElement && document.contains(prevFocus)) prevFocus.focus();
    onClose?.();
  };
  const onKey = (e) => {
    if (e.key === 'Escape') {
      // Liegt ein weiteres Overlay (Menü, Bestätigung) darüber, gehört Esc diesem
      const overlays = document.querySelectorAll('.dlg-overlay, .menu-overlay');
      if (overlays[overlays.length - 1] !== overlay) return;
      e.stopPropagation();
      e.preventDefault();
      if (!busy) close();
    } else if (e.key === 'Tab') {
      const overlays = document.querySelectorAll('.dlg-overlay');
      if (overlays[overlays.length - 1] !== overlay) return;
      const items = [...dlg.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href]')].filter((n) => n.offsetParent !== null);
      if (!items.length) return;
      const first = items[0];
      const last = items[items.length - 1];
      if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    }
  };
  const body = h('div', { class: 'dlg-content' }, content);
  const dlg = h('div', { class: `dlg${wide ? ' dlg-wide' : ''}`, role: 'dialog', 'aria-modal': 'true', 'aria-label': label || title },
    h('h2', { class: 'dlg-title' }, title), body, actions ? h('div', { class: 'dlg-actions' }, actions) : null);
  const overlay = h('div', { class: 'dlg-overlay', onclick: (e) => { if (e.target === overlay && !busy) close(); } }, dlg);
  document.addEventListener('keydown', onKey, true);
  document.body.appendChild(overlay);
  const firstField = dlg.querySelector('input:not([type=hidden]):not([type=checkbox]), textarea, select');
  (firstField || dlg.querySelector('button'))?.focus();
  return { el: dlg, body, close, setBusy: (b) => { busy = b; dlg.classList.toggle('busy', b); } };
}

/** Knopfzeile mit einem einzelnen „Schließen“ (die Dialog-Aktionen sind sonst ein Zweierraster). */
export function closeAction(modalRef, label = t('common.close')) {
  return h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => modalRef().close() }, label);
}

/**
 * Eingabedialog für einen Text (Umbenennen, Neuer Ordner …). `action` darf asynchron sein und bei
 * Fehlern eine Meldung werfen (wird im Dialog angezeigt); sein Ergebnis ist das Ergebnis des Promise.
 * @returns {Promise<any|null>} null bei Abbruch
 */
export function promptDialog({ title, label, value = '', confirm = t('common.ok'), hint = '', placeholder = '', validate = null, action = null, type = 'text', autocomplete = 'off' }) {
  return new Promise((resolve) => {
    let settled = false;
    const done = (v) => {
      if (settled) return;
      settled = true;
      resolve(v);
    };
    const input = h('input', { type, class: 'field-input', value, placeholder, autocomplete, spellcheck: 'false', 'aria-label': label });
    const error = h('div', { class: 'field-error hidden', role: 'alert' });
    const ok = h('button', { type: 'submit', class: 'dlg-btn' }, confirm);
    const cancel = h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel'));
    const form = h('form', { class: 'dlg-form', onsubmit: (e) => { e.preventDefault(); submit(); } },
      h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), input),
      hint ? h('p', { class: 'field-hint' }, hint) : null, error,
      h('div', { class: 'dlg-actions' }, cancel, ok));
    const m = openModal({ title, content: form, onClose: () => done(null) });
    const showError = (msg) => {
      error.textContent = msg || '';
      error.classList.toggle('hidden', !msg);
      input.setAttribute('aria-invalid', msg ? 'true' : 'false');
    };
    async function submit() {
      const v = input.value;
      const problem = validate?.(v);
      if (problem) {
        showError(problem);
        input.focus();
        return;
      }
      showError('');
      ok.disabled = true;
      m.setBusy(true);
      try {
        const result = action ? await action(v) : v;
        done(result ?? v);
        m.setBusy(false);
        m.close();
      } catch (e) {
        showError(e?.message || t('common.actionFailed'));
        ok.disabled = false;
        m.setBusy(false);
        input.focus();
      }
    }
    input.select();
  });
}

/** Text in die Zwischenablage; true bei Erfolg. */
export async function copyText(text) {
  try {
    await native.copy(text); // Zwischenablage über die Go-Seite (funktioniert in jeder Webansicht)
    return true;
  } catch {
    // weiter mit dem Browser-Weg
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      // letzter Ausweg unten
    }
    const ta = h('textarea', { class: 'sr-only', 'aria-hidden': 'true', tabindex: '-1' });
    ta.value = text;
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try {
      ok = document.execCommand('copy');
    } catch {
      ok = false;
    }
    ta.remove();
    return ok;
  }
}

/** Beschriftetes Formularfeld: field('Name', input, 'Hinweis'). Fehler anzeigen mit el.setError('Text'). */
export function field(label, control, hint = '') {
  const error = h('div', { class: 'field-error hidden', role: 'alert' });
  const el = h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), control, hint ? h('span', { class: 'field-hint' }, hint) : null, error);
  el.setError = (msg) => {
    error.textContent = msg || '';
    error.classList.toggle('hidden', !msg);
    control.setAttribute?.('aria-invalid', msg ? 'true' : 'false');
  };
  return el;
}

/** Hilfsfunktion: Elemente eines Containers ersetzen. */
export function replaceChildren(el, ...children) {
  while (el.firstChild) el.firstChild.remove();
  for (const c of children.flat()) if (c) el.append(c);
  return el;
}
