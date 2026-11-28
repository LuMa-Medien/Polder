// Einrichtungsassistent (docs/API.md „Einrichtung“): erscheint statt der Anmeldung, solange der Server
// setupRequired meldet. Schritte: Einrichtungs-Key (von install.sh bzw. „polder setup:key“ ausgegeben) →
// Administrator (neues Konto bzw. bei Übernahme einen vorhandenen bestätigen) → Grundeinstellungen → fertig.
// Der Key bleibt nur im Speicher dieser Seite (nie in der Adresse oder im Browser-Speicher).

import { api, ApiError } from './api.js';
import { field } from './dialogs.js';
import { h, icon } from './dom.js';
import { t, locale } from './i18n.js';
import { deviceName, installationId, languageSwitch, session } from './auth.js';

/** Eingabe des Keys vereinheitlichen (wie der Server): Großbuchstaben, ohne Leerzeichen und Bindestriche, O→0, I/L→1. */
export function normalizeSetupKey(raw) {
  return String(raw || '').toUpperCase().replace(/[\s-]+/g, '').replace(/O/g, '0').replace(/[IL]/g, '1');
}

/** Key in Fünfergruppen anzeigen (beim Tippen). */
export function formatSetupKey(raw) {
  return normalizeSetupKey(raw).slice(0, 25).replace(/(.{5})(?=.)/g, '$1-');
}

/** Ablauf als reine Daten: welche Felder je Modus nötig sind (getestet in tests/setup.test.mjs). */
export function setupPayload({ key, mode, account, basics }) {
  const out = { setupKey: key, password: account.password };
  if (mode === 'adopt') out.adminId = account.adminId;
  else Object.assign(out, { name: (account.name || '').trim(), email: (account.email || '').trim() });
  if (basics.instanceName?.trim()) out.instanceName = basics.instanceName.trim();
  if (basics.publicUrl?.trim()) out.publicUrl = basics.publicUrl.trim().replace(/\/+$/, '');
  if (basics.registrationMode) out.registrationMode = basics.registrationMode;
  if (Array.isArray(basics.modules) && basics.modules.length) out.modules = basics.modules;
  return out;
}

const REG_OPTIONS = () => [
  ['approval', t('setup.reg_approval')],
  ['open', t('setup.reg_open')],
  ['closed', t('setup.reg_closed')],
];

/**
 * @param {HTMLElement} root
 * @param {{status: any, onSuccess: (user:any)=>void}} o
 */
export function renderSetup(root, o) {
  root.className = 'login-root';
  const card = h('div', { class: 'login-card setup-card' });
  while (root.firstChild) root.firstChild.remove();
  root.append(card);
  document.title = `${t('setup.title')} – Polder`;
  let key = '';
  let overview = null;

  const status = h('div', { class: 'login-status hidden', role: 'status' });
  const showStatus = (text, error = true) => {
    status.textContent = text || '';
    status.classList.toggle('hidden', !text);
    status.classList.toggle('error', error);
  };
  const errorText = (e) => {
    if (e instanceof ApiError) {
      if (e.code === 'setup_key_invalid') return t('setup.err_key_invalid');
      if (e.code === 'setup_key_missing') return t('setup.err_key_missing');
      if (e.code === 'rate_limited') return t('setup.err_rate_limited');
      if (e.code === 'setup_completed') return t('setup.err_completed');
      if (e.code === 'invalid_credentials') return t('setup.err_admin_password');
      if (e.status === 422 && e.extra?.fields) return Object.values(e.extra.fields).join(' · ');
    }
    return e?.message || t('setup.err_unknown');
  };
  const frame = (title, sub, ...content) => {
    while (card.firstChild) card.firstChild.remove();
    showStatus('');
    card.append(h('img', { class: 'login-logo', src: '/favicon.svg', alt: '' }), h('h1', null, title), sub ? h('p', { class: 'login-sub' }, sub) : null, ...content, status, languageSwitch(() => renderSetup(root, o)));
  };

  // --- Schritt 1: Key ---------------------------------------------------------------------------------
  function stepKey() {
    const input = h('input', { type: 'text', class: 'field-input setup-key', autocomplete: 'off', spellcheck: 'false', autocapitalize: 'characters', maxlength: '40', placeholder: 'XXXXX-XXXXX-XXXXX-XXXXX-XXXXX', 'aria-label': t('setup.key_label') });
    input.addEventListener('input', () => {
      const pos = input.value.length;
      input.value = formatSetupKey(input.value);
      if (pos >= input.value.length) input.setSelectionRange(input.value.length, input.value.length);
    });
    const next = h('button', { type: 'submit', class: 'btn' }, t('setup.next'));
    const form = h('form', { class: 'login-form', novalidate: true }, field(t('setup.key_label'), input, t('setup.key_hint')), next);
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (normalizeSetupKey(input.value).length !== 25) {
        showStatus(t('setup.err_key_length'));
        return;
      }
      next.disabled = true;
      try {
        overview = await api('/setup/verify', { method: 'POST', auth: false, retries: 0, json: { setupKey: input.value } });
        key = input.value;
        stepAccount();
      } catch (e) {
        showStatus(errorText(e));
      } finally {
        next.disabled = false;
      }
    });
    frame(t('setup.heading'), o.status?.keyConfigured === false ? t('setup.no_key_yet') : t('setup.welcome'), form);
    input.focus();
  }

  // --- Schritt 2: Administrator -------------------------------------------------------------------------
  const account = { adminId: null, name: '', email: '', password: '' };
  function stepAccount() {
    const min = overview.passwordMinLength || 10;
    const pw = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password', minlength: String(min) });
    const pw2 = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password' });
    const next = h('button', { type: 'submit', class: 'btn' }, t('setup.next'));
    const back = h('button', { type: 'button', class: 'btn btn-text', onclick: stepKey }, t('setup.back'));
    let fields;
    let choose = null;
    if (overview.mode === 'adopt') {
      const admins = overview.admins || [];
      account.adminId ??= admins[0]?.id ?? null;
      const pwField = field(t('setup.password'), pw);
      const pw2Field = field(t('setup.password_repeat'), pw2);
      const update = () => {
        const a = admins.find((x) => x.id === account.adminId);
        const set = !!a?.hasPassword;
        pwField.querySelector('.field-label').textContent = set ? t('setup.admin_password') : t('setup.new_password', { min });
        pw.autocomplete = set ? 'current-password' : 'new-password';
        pw2Field.classList.toggle('hidden', set);
      };
      choose = h('div', { class: 'setup-admins', role: 'radiogroup', 'aria-label': t('setup.administrator') },
        admins.map((a) => {
          const radio = h('input', { type: 'radio', name: 'admin', value: String(a.id), checked: a.id === account.adminId, onchange: () => { account.adminId = a.id; update(); } });
          return h('label', { class: 'setup-admin' }, radio, h('span', null, h('strong', null, a.displayName || a.email), h('span', { class: 'login-hint' },
            `${a.email}${a.hasPassword ? '' : ` · ${t('setup.no_password_yet')}`}${a.status !== 'active' ? ` · ${a.status}` : ''}`)));
        }));
      fields = [h('p', { class: 'login-sub' }, t('setup.adopt_note')), choose, pwField, pw2Field];
      update();
    } else {
      const name = h('input', { type: 'text', class: 'field-input', autocomplete: 'name', maxlength: '100', value: account.name });
      const email = h('input', { type: 'email', class: 'field-input', autocomplete: 'username', maxlength: '254', value: account.email });
      name.addEventListener('input', () => { account.name = name.value; });
      email.addEventListener('input', () => { account.email = email.value; });
      fields = [field(t('setup.name'), name), field(t('login.id_email'), email, t('setup.email_hint')),
        field(t('setup.new_password', { min }), pw), field(t('setup.password_repeat'), pw2)];
    }
    const form = h('form', { class: 'login-form', novalidate: true }, ...fields, h('div', { class: 'setup-actions' }, back, next));
    form.addEventListener('submit', (ev) => {
      ev.preventDefault();
      const adopt = overview.mode === 'adopt';
      const a = (overview.admins || []).find((x) => x.id === account.adminId);
      if (adopt && !a) return showStatus(t('setup.err_choose_admin'));
      if (!adopt && (!account.name.trim() || !account.email.includes('@'))) return showStatus(t('setup.err_name_email'));
      const needsNew = !adopt || !a?.hasPassword;
      if (needsNew && pw.value.length < min) return showStatus(t('setup.err_password_min', { min }));
      if (needsNew && pw.value !== pw2.value) return showStatus(t('setup.err_password_mismatch'));
      if (!pw.value) return showStatus(t('setup.err_password_missing'));
      account.password = pw.value;
      stepBasics();
    });
    frame(overview.mode === 'adopt' ? t('setup.confirm_admin') : t('setup.create_admin'), overview.mode === 'adopt' ? null : t('setup.first_account_note'), form);
  }

  // --- Schritt 3: Grundeinstellungen ---------------------------------------------------------------------
  function stepBasics() {
    const s = overview.settings || {};
    const name = h('input', { type: 'text', class: 'field-input', maxlength: '60', value: s.instanceName || 'Polder' });
    const url = h('input', { type: 'url', class: 'field-input', value: s.publicUrl || location.origin });
    // Module: bisherige bzw. vorgeschlagene Auswahl (Übernahme: die mit Daten), mindestens eines
    const catalog = overview.modules?.catalog || [];
    const chosen = new Set(overview.modules?.suggested || catalog.map((m) => m.id));
    const moduleBoxes = catalog.map((m) => {
      const box = h('input', { type: 'checkbox', value: m.id, checked: chosen.has(m.id), onchange: () => { if (box.checked) chosen.add(m.id); else chosen.delete(m.id); } });
      return h('label', { class: 'setup-module' }, box, h('span', null, h('strong', null, m.label), m.hasData ? h('span', { class: 'badge' }, t('setup.has_data')) : null, h('span', { class: 'login-hint' }, m.description)));
    });
    const modulesField = catalog.length ? h('div', { class: 'field' }, h('div', { class: 'field-label' }, t('setup.modules')),
      h('div', { class: 'setup-modules', role: 'group', 'aria-label': t('setup.modules') }, moduleBoxes),
      h('p', { class: 'field-hint' }, t('setup.modules_hint'))) : null;
    const reg = h('select', { class: 'field-input' }, REG_OPTIONS().map(([v, l]) => h('option', { value: v, selected: v === (s.registrationMode || 'approval') }, l)));
    const done = h('button', { type: 'submit', class: 'btn' }, t('setup.finish'));
    const back = h('button', { type: 'button', class: 'btn btn-text', onclick: stepAccount }, t('setup.back'));
    const form = h('form', { class: 'login-form', novalidate: true },
      field(t('setup.instance_name'), name, t('setup.instance_name_hint')),
      field(t('setup.public_url'), url, t('setup.public_url_hint')),
      field(t('setup.new_accounts'), reg),
      modulesField,
      h('div', { class: 'setup-actions' }, back, done));
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      if (!/^https:\/\/[^/\s]+/.test(url.value.trim())) return showStatus(t('setup.err_https'));
      if (catalog.length && !chosen.size) return showStatus(t('setup.err_module'));
      done.disabled = true;
      showStatus(t('setup.working'), false);
      try {
        const body = setupPayload({ key, mode: overview.mode, account, basics: { instanceName: name.value, publicUrl: url.value, registrationMode: reg.value, modules: catalog.length ? catalog.map((m) => m.id).filter((id) => chosen.has(id)) : null } });
        const res = await api('/setup', { method: 'POST', auth: false, retries: 0, json: { ...body, locale: locale(), deviceName: deviceName(), installationId: installationId() } });
        key = '';
        account.password = '';
        session.save(res.token, res.user, true);
        finished(res.user);
      } catch (e) {
        showStatus(errorText(e));
        if (e instanceof ApiError && e.code === 'invalid_credentials') stepAccount();
      } finally {
        done.disabled = false;
      }
    });
    frame(t('setup.basics'), t('setup.basics_note'), form);
  }

  function finished(user) {
    const go = h('button', { type: 'button', class: 'btn', onclick: () => o.onSuccess(user) }, t('setup.go'));
    frame(t('setup.done_title'), t('setup.done_text'),
      icon('cloudDone', 'login-state-icon'), go);
  }

  stepKey();
}
