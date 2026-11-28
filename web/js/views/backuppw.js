// Einstellungen → Backup-Passwort: ein Passwort pro Konto für alle Backups (PCs, Server).
// Festlegen (einmalig) und ändern. Anzeigen gibt es nicht: Backups durchsuchen geht nur nach
// Eingabe des Passworts (POST /backup/unlock). Ohne Passwort ist die Wiederherstellung ohne
// Polder-Server nicht möglich – deshalb die deutliche Warnung beim Festlegen.

import { api, ApiError } from '../api.js';
import { copyText, field, replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { dateTime, parseIso } from '../dates.js';
import { t } from '../i18n.js';
import { MIN_BACKUP_PASSWORD, generatePassword, passwordError, passwordStrength } from '../password.js';

/** Passwortfeld mit Auge-Schalter; Rückgabe { el, input }. */
export function passwordInput(label, { autocomplete = 'new-password', onInput = null } = {}) {
  const input = h('input', { type: 'password', class: 'field-input', autocomplete, spellcheck: 'false', 'aria-label': label });
  const toggle = h('button', { type: 'button', class: 'icon-btn pw-toggle', title: t('backup.pw.show'), 'aria-label': t('backup.pw.show'), onclick: () => {
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    toggle.title = show ? t('backup.pw.hide') : t('backup.pw.show');
    toggle.setAttribute('aria-label', toggle.title);
    toggle.replaceChildren(icon(show ? 'visibilityOff' : 'visibility'));
  } }, icon('visibility'));
  if (onInput) input.addEventListener('input', onInput);
  const wrap = h('div', { class: 'pw-wrap' }, input, toggle);
  return { wrap, input, field: field(label, wrap) };
}

function strengthMeter() {
  const bar = h('div', { class: 'meter-bar' }, h('div', { class: 'meter-fill' }));
  const text = h('div', { class: 'meter-text', 'aria-live': 'polite' });
  const tips = h('ul', { class: 'meter-tips' });
  return {
    el: h('div', { class: 'meter' }, bar, text, tips),
    update(pw) {
      const s = passwordStrength(pw);
      bar.dataset.score = String(pw ? s.score : -1);
      bar.firstChild.style.width = `${pw ? (s.score + 1) * 20 : 0}%`;
      text.textContent = pw ? t('backup.pw.strength', { label: s.label }) : '';
      replaceChildren(tips, ...s.tips.map((tip) => h('li', null, tip)));
    },
  };
}

export function backupPasswordView() {
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('backup.list.password')), h('div', { class: 'tb-sub' }, t('backup.pw.subtitle')))),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  const warning = () => h('div', { class: 'warn-box', role: 'note' }, icon('warning'),
    h('div', null,
      h('strong', null, t('backup.pw.warn_title')),
      h('p', null, t('backup.pw.warn_text'))));

  function renderSet(setup) {
    const pw1 = passwordInput(t('backup.pw.new'), { onInput: () => update() });
    const pw2 = passwordInput(t('backup.pw.repeat'), { onInput: () => update() });
    const meter = strengthMeter();
    const confirmBox = h('input', { type: 'checkbox', id: 'pw-saved' });
    const submit = h('button', { type: 'submit', class: 'btn', disabled: true }, setup ? t('devices.set_password') : t('backup.pw.change'));
    const suggest = h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => {
      const p = generatePassword();
      pw1.input.value = p;
      pw2.input.value = p;
      pw1.input.type = 'text';
      pw2.input.type = 'text';
      update();
      copyText(p).then((ok) => toast(ok ? t('backup.pw.suggested_copied') : t('backup.pw.suggested')));
    } }, icon('key'), h('span', null, t('backup.pw.suggest')));
    const status = h('div', { class: 'field-error hidden', role: 'alert' });
    let old = null;
    if (!setup) old = passwordInput(t('backup.pw.old'), { autocomplete: 'current-password' });

    function update() {
      meter.update(pw1.input.value);
      pw2.field.setError(pw2.input.value && pw1.input.value !== pw2.input.value ? t('backup.pw.err_mismatch') : '');
      submit.disabled = !(pw1.input.value.length >= MIN_BACKUP_PASSWORD && pw1.input.value === pw2.input.value && confirmBox.checked && (setup || old?.input.value));
    }
    confirmBox.addEventListener('change', update);
    old?.input.addEventListener('input', update);

    const form = h('form', { class: 'pw-form', onsubmit: async (e) => {
      e.preventDefault();
      const problem = passwordError(pw1.input.value, pw2.input.value);
      if (problem) return pw1.field.setError(problem);
      pw1.field.setError('');
      status.classList.add('hidden');
      submit.disabled = true;
      try {
        if (setup) {
          await api('/backup/password', { method: 'PUT', json: { password: pw1.input.value }, retries: 0 });
          toast(t('backup.pw.set_done'));
        } else {
          await api('/backup/password/change', { method: 'POST', json: { oldPassword: old.input.value, newPassword: pw1.input.value }, retries: 0 });
          toast(t('backup.pw.changing'));
        }
        load(!setup);
      } catch (err) {
        submit.disabled = false;
        if (err instanceof ApiError && err.status === 409 && setup) {
          toast(t('backup.pw.already_set'), { error: true });
          return load();
        }
        const fields = err instanceof ApiError ? err.extra?.fields : null;
        const msg = (fields && Object.values(fields)[0]) || (err instanceof ApiError && err.code === 'backup_password_wrong' ? t('backup.pw.old_wrong') : err?.message) || t('backup.creds.save_failed');
        status.textContent = msg;
        status.classList.remove('hidden');
      }
    } },
    old ? old.field : null,
    pw1.field, meter.el, pw2.field,
    h('div', { class: 'card-actions' }, suggest),
    h('label', { class: 'check-row', for: 'pw-saved' }, confirmBox, h('span', null, t('backup.pw.confirm_saved'))),
    status,
    h('div', { class: 'card-actions' }, submit));
    return form;
  }

  async function load(justChanged = false) {
    replaceChildren(body, h('div', { class: 'spinner' }));
    let st;
    try {
      st = await api('/backup/password');
    } catch (e) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.message || t('backup.pw.status_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    if (destroyed) return;
    if (!st.set) {
      replaceChildren(body,
        h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('backup.pw.set_title')),
          h('p', { class: 'card-note flush' }, t('backup.pw.set_note')),
          warning(), renderSet(true)));
      return;
    }
    replaceChildren(body,
      h('div', { class: 'card' }, h('div', { class: 'backup-head' }, icon('cloudDone', 'backup-icon'),
        h('div', null, h('div', { class: 'backup-title' }, t('backup.pw.is_set')),
          h('div', { class: 'backup-sub' }, st.updatedAt ? t('backup.pw.last_changed', { when: dateTime(parseIso(st.updatedAt)) }) : ''))),
      justChanged || st.changing ? h('p', { class: 'card-note' }, t('backup.pw.changing_note')) : null,
      h('p', { class: 'card-note' }, t('backup.pw.not_shown'))),
      h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('backup.pw.change')), warning(), renderSet(false)));
  }

  load();
  return { el, destroy() { destroyed = true; } };
}
