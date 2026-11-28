// Oberflächenteile für Urhebernennung und Nutzungsrechte bei Workspace-Link-Uploads (Logik: wsconsent.js):
// - consentForm(): Formular über dem Ablagebereich der öffentlichen Seite (Name, Urhebernennung mit
//   Benutzernamen, Nutzungsrechtstext mit Pflicht-Ankreuzfeld),
// - linkConsentFields(): Schalter und Vorgabetext im Link-Dialog der Verwaltung,
// - workspaceUploadDialog(): Datei-Details „Über Workspace-Link hochgeladen“ im Dateien-Bereich,
// - creditBlock(): Urhebernennung im Viewer der öffentlichen Seite.
// Alles von Fremden (Name, Benutzernamen) und der Nutzungsrechtstext wird nur als Text eingesetzt (h(), nie
// innerHTML); Profil-Links entstehen nur aus geprüften Benutzernamen.

import { field, openModal, replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { t } from '../i18n.js';
import * as fapi from '../filesapi.js';
import {
  OTHER_MAX, consentFormState, consentRequirements, creditLine, defaultUsageText, linkConsentPayload,
  MAX_UPLOADER_NAME, socialLinks, textParagraphs, USAGE_TEXT_MAX, usageTextError, workspaceUploadInfo,
} from '../wsconsent.js';

/** Text als Absätze mit Zeilenumbrüchen (Textknoten). */
export function usageTextBlock(text, cls = 'ws-terms') {
  return h('div', { class: cls, tabindex: '0', role: 'document', 'aria-label': t('files.cui.terms_aria') },
    textParagraphs(text).map((lines) => h('p', null, lines.flatMap((l, i) => (i ? [h('br'), l] : [l])))));
}

function socialList(socials) {
  return socials.map((s) => h('span', { class: 'ws-social' }, `${s.label} `,
    s.href ? h('a', { href: s.href, target: '_blank', rel: 'noopener noreferrer nofollow' }, s.text) : h('span', null, s.text)));
}

// --- Öffentliche Seite --------------------------------------------------------------------

/**
 * Formular über dem Ablagebereich. `state()` liefert den aktuellen Zustand (consentFormState), `onChange` meldet
 * Änderungen (Ablagebereich sperren/freigeben).
 * @param {object} info GET /public/workspace
 * @param {{name?: string, onChange?: () => void, onName?: (v: string) => void, owner?: string}} o
 */
export function consentForm(info, { name = '', onChange, onName, owner = t('files.cui.recipient') } = {}) {
  let req = consentRequirements(info);
  const touched = new Set();
  const input = (props) => h('input', { type: 'text', class: 'field-input', autocomplete: 'off', spellcheck: 'false', ...props });

  const nameInput = input({ maxlength: String(MAX_UPLOADER_NAME), value: name, autocomplete: 'name', spellcheck: 'true', placeholder: t('files.cui.name_placeholder'), 'aria-label': t('files.cui.your_name') });
  const nameField = field(t('files.cui.your_name'), nameInput, t('files.cui.name_hint', { owner }));

  const credit = h('input', { type: 'checkbox' });
  const creditError = h('div', { class: 'field-error hidden', role: 'alert' });
  const handleField = (kind, label, prefix, max) => {
    const el = input({ maxlength: String(max + 1), placeholder: prefix ? t('files.cui.username_ph_lower') : t('files.cui.username_ph'), 'aria-label': t('files.cui.handle_aria', { label }) });
    const wrap = prefix ? h('div', { class: 'ws-handle' }, h('span', { class: 'ws-handle-at', 'aria-hidden': 'true' }, '@'), el) : el;
    const f = field(label, wrap);
    return { kind, el, field: f };
  };
  const handles = [
    handleField('instagram', 'Instagram', true, 30),
    handleField('tiktok', 'TikTok', true, 24),
    handleField('other', t('files.consent.other_platform'), false, OTHER_MAX),
  ];
  const attributionBox = h('fieldset', { class: 'ws-consent-box' },
    h('legend', { class: 'field-label' }, t('files.cui.credit')),
    h('label', { class: 'check-row' }, credit, h('span', null, h('strong', null, t('files.cui.credit_only')),
      h('span', { class: 'field-hint block' }, t('files.cui.credit_only_hint')))),
    creditError,
    h('div', { class: 'ws-handles' }, handles.map((x) => x.field)));

  const accept = h('input', { type: 'checkbox', required: true });
  const termsHolder = h('div');
  const usageBox = h('fieldset', { class: 'ws-consent-box' },
    h('legend', { class: 'field-label' }, t('files.cui.usage')),
    termsHolder,
    h('label', { class: 'check-row ws-accept' }, accept, h('span', null, h('strong', null, t('files.cui.accept')), t('files.cui.required'))));
  const notice = h('div', { class: 'ws-consent-notice hidden', role: 'status', 'aria-live': 'polite' });

  const el = h('div', { class: 'ws-consent' }, nameField, attributionBox, usageBox, notice);

  function values() {
    const v = { name: nameInput.value, credit: credit.checked, accepted: accept.checked };
    for (const x of handles) v[x.kind] = x.el.value;
    return v;
  }

  function state() {
    return consentFormState(values(), req);
  }

  function showErrors(all = false) {
    const s = state();
    const show = (k) => all || touched.has(k);
    nameField.setError(show('name') ? s.errors.name || '' : '');
    for (const x of handles) x.field.setError(show(x.kind) ? s.errors[x.kind] || '' : '');
    creditError.textContent = show('credit') ? s.errors.credit || '' : '';
    creditError.classList.toggle('hidden', !creditError.textContent);
    return s;
  }

  function changed(key) {
    if (key) touched.add(key);
    showErrors();
    onChange?.();
  }

  nameInput.addEventListener('input', () => { onName?.(nameInput.value.trim()); changed('name'); });
  for (const x of handles) {
    x.el.addEventListener('input', () => changed(x.kind));
    x.el.addEventListener('blur', () => changed(x.kind));
  }
  credit.addEventListener('change', () => changed('credit'));
  accept.addEventListener('change', () => changed());

  function apply(nextInfo, { message = '' } = {}) {
    const before = req.textId;
    req = consentRequirements(nextInfo);
    attributionBox.classList.toggle('hidden', !req.attribution);
    usageBox.classList.toggle('hidden', !req.usage);
    if (req.usage) replaceChildren(termsHolder, usageTextBlock(req.text));
    // Neuer Text: erneut bestätigen lassen
    if (before && before !== req.textId) accept.checked = false;
    notice.textContent = message;
    notice.classList.toggle('hidden', !message);
    showErrors();
  }
  apply(info);

  return {
    el,
    state,
    /** Alle Fehler zeigen und das erste fehlerhafte Feld fokussieren; true = bereit. */
    check() {
      const s = showErrors(true);
      if (!s.ready) {
        const first = s.errors.name ? nameInput : handles.find((x) => s.errors[x.kind])?.el || (s.errors.credit ? credit : !accept.checked && req.usage ? accept : null);
        first?.focus();
      }
      return s.ready;
    },
    /** Neue Info (z. B. nach 422 wegen geändertem Text). */
    update(nextInfo, o) {
      apply(nextInfo, o);
      onChange?.();
    },
  };
}

// --- Verwaltung: Link-Dialog --------------------------------------------------------------

/**
 * Schalter „Urhebernennung abfragen“ und „Nutzungsrecht einholen“ (mit editierbarem Vorgabetext).
 * @returns {{el: HTMLElement, setUpload: (on: boolean) => void, result: () => ReturnType<typeof linkConsentPayload>, showError: (msg: string) => void}}
 */
export function linkConsentFields(link, ownerName) {
  const attribution = h('input', { type: 'checkbox', checked: !!link?.attributionEnabled });
  const usage = h('input', { type: 'checkbox', checked: !!link?.usageRights?.enabled });
  const text = h('textarea', { class: 'field-input ws-terms-input', rows: 7, maxlength: String(USAGE_TEXT_MAX + 200), 'aria-label': t('files.cui.terms_aria') });
  text.value = link?.usageRights?.text || defaultUsageText(ownerName);
  const reset = h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { text.value = defaultUsageText(ownerName); check(); } }, t('files.cui.insert_default'));
  const textField = field(t('files.cui.confirm_text'), text, t('files.cui.confirm_text_hint'));
  const textWrap = h('div', null, textField, h('div', { class: 'inline-fields' }, reset));
  const box = h('div', { class: 'field ws-consent-admin' },
    h('span', { class: 'field-label' }, t('files.cui.on_upload')),
    h('label', { class: 'check-row' }, attribution, h('span', null, h('strong', null, t('files.cui.ask_credit')),
      h('span', { class: 'field-hint block' }, t('files.cui.ask_credit_hint')))),
    h('label', { class: 'check-row' }, usage, h('span', null, h('strong', null, t('files.cui.get_usage')),
      h('span', { class: 'field-hint block' }, t('files.cui.get_usage_hint')))),
    textWrap);

  function check() {
    textField.setError(usage.checked ? usageTextError(text.value) || '' : '');
  }
  function update() {
    textWrap.classList.toggle('hidden', !usage.checked);
    check();
  }
  usage.addEventListener('change', update);
  text.addEventListener('input', check);
  update();
  return {
    el: box,
    setUpload(on) {
      box.classList.toggle('hidden', !on);
    },
    result: () => linkConsentPayload({ attribution: attribution.checked, usage: usage.checked, text: text.value }, link),
    showError: (msg) => textField.setError(msg || ''),
  };
}

// --- Dateien: Details ---------------------------------------------------------------------

/** Sektion „Über Workspace-Link hochgeladen“ (für den Info-Dialog einer Datei). */
export function workspaceUploadSection(node, { onShowText } = {}) {
  const info = workspaceUploadInfo(node?.workspaceUpload);
  if (!info) return null;
  const rows = info.rows.map((r) => h('div', { class: 'ws-info-row' }, h('dt', null, r.label), h('dd', null, r.value)));
  if (info.socials.length) rows.splice(4, 0, h('div', { class: 'ws-info-row' }, h('dt', null, t('files.cui.usernames')), h('dd', null, socialList(info.socials))));
  return h('section', { class: 'ws-info', 'aria-label': t('files.cui.via_link') },
    h('h3', { class: 'ws-info-title' }, icon('upload', 'fl-mini'), ` ${t('files.cui.via_link')}`),
    h('dl', { class: 'ws-info-list' }, rows),
    info.accepted && onShowText ? h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: onShowText }, t('files.cui.show_text')) : null);
}

/** Datei-Details mit Nachweis; „Text anzeigen“ lädt den bestätigten Volltext (GET …/workspace-upload). */
export function workspaceUploadDialog(node) {
  const textHolder = h('div', { class: 'ws-info-text' });
  const section = workspaceUploadSection(node, { onShowText: () => showText() });
  const m = openModal({
    title: node.name, wide: true, label: t('files.cui.details', { name: node.name }),
    content: [section || h('p', { class: 'card-note' }, t('files.cui.none')), textHolder],
    actions: [h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => m.close() }, t('files.dlg.close'))],
  });
  async function showText() {
    replaceChildren(textHolder, h('div', { class: 'spinner' }));
    try {
      const d = await fapi.getWorkspaceUpload(node.id);
      const txt = d?.usageRights?.text;
      replaceChildren(textHolder, txt
        ? [h('div', { class: 'field-label' }, t('files.cui.confirmed_text')), usageTextBlock(txt), h('div', { class: 'field-hint mono' }, t('files.cui.text_id', { id: d.usageRights.textId || '' }))]
        : h('p', { class: 'card-note' }, t('files.cui.no_text')));
    } catch (e) {
      replaceChildren(textHolder);
      toast(e?.status === 404 ? t('files.cui.gone') : e?.message || t('files.cui.text_failed'), { error: true });
    }
  }
  return m;
}

// --- Öffentliche Seite: Viewer --------------------------------------------------------------

/** Urhebernennung einer Datei in der öffentlichen Ansicht (children.attribution) oder null. */
export function creditBlock(attribution) {
  if (!attribution) return null;
  const line = creditLine(attribution, attribution.uploaderName);
  if (!line) return null;
  const socials = socialLinks(attribution);
  const name = String(attribution.uploaderName ?? '').trim();
  return h('div', { class: 'ws-credit' }, icon(attribution.creditRequired ? 'info' : 'person', 'fl-mini'),
    h('span', null, attribution.creditRequired ? `${t('files.consent.credit_only_plain')}: ` : t('files.cui.from'),
      [name || null, ...socialList(socials)].filter(Boolean).flatMap((x, i) => (i ? [' · ', x] : [x]))));
}
