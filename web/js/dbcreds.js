// Zugangsdaten einer Datenbank-Instanz hinterlegen (docs/API.md „Datenbanken“):
//   PUT    /devices/{id}/databases/credentials            { instance, user, password } → 204
//   DELETE /devices/{id}/databases/credentials?instance=… → 204
// Der Server speichert sie verschlüsselt; der Agent bekommt sie über /agent/config. Empfohlen wird ein Benutzer,
// der nur lesen darf – Polder schreibt nie in eine Datenbank.

import { api, ApiError } from './api.js';
import { ENGINE_LABELS } from './dbselect.js';
import { copyText, field, openModal } from './dialogs.js';
import { h, icon, toast } from './dom.js';
import { t } from './i18n.js';

const mysqlSql = () => `CREATE USER 'polder_backup'@'localhost' IDENTIFIED BY '<${t('backup.creds.strong_password')}>';
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT, LOCK TABLES, PROCESS ON *.* TO 'polder_backup'@'localhost';`;

const pgSql = () => `CREATE ROLE polder_backup LOGIN PASSWORD '<${t('backup.creds.strong_password')}>';
GRANT pg_read_all_data TO polder_backup;  -- ${t('backup.creds.pg_from')}`;

/** Beispiel für einen nur lesenden Benutzer (Text, nichts wird ausgeführt). */
export function readOnlyUserExample(engine) {
  return engine === 'postgresql' ? pgSql() : mysqlSql();
}

/** Zugangsdaten sind in der Praxis ein Benutzer mit Passwort; Leerzeichen im Passwort sind erlaubt. */
export function checkCredentials({ user, password }) {
  const errors = {};
  if (!String(user ?? '').trim()) errors.user = t('backup.creds.err_user');
  else if (String(user).trim().length > 256) errors.user = t('backup.creds.err_user_long');
  if (!password) errors.password = t('backup.creds.err_password');
  else if (password.length > 1024) errors.password = t('backup.creds.err_password_long');
  return errors;
}

export async function saveCredentials(deviceId, instance, user, password) {
  await api(`/devices/${deviceId}/databases/credentials`, { method: 'PUT', json: { instance, user: user.trim(), password }, retries: 0 });
}

export async function deleteCredentials(deviceId, instance) {
  await api(`/devices/${deviceId}/databases/credentials?instance=${encodeURIComponent(instance)}`, { method: 'DELETE', retries: 0 });
}

/**
 * Dialog „Zugangsdaten eingeben“. onSaved läuft nach dem Speichern (der Dialog ist dann schon zu).
 * @param {{deviceId: string, instance: {id: string, engine?: string, version?: string}, onSaved?: () => void}} o
 */
export function openCredentialsDialog({ deviceId, instance, onSaved }) {
  const user = h('input', { type: 'text', class: 'field-input', autocomplete: 'off', spellcheck: 'false', 'aria-label': t('backup.creds.user'), placeholder: 'polder_backup' });
  const password = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password', spellcheck: 'false', 'aria-label': t('backup.creds.password') });
  const userF = field(t('backup.creds.user'), user);
  const passF = field(t('backup.creds.password'), password, t('backup.creds.password_hint'));
  const general = h('div', { class: 'field-error hidden', role: 'alert' });
  const ok = h('button', { type: 'submit', class: 'dlg-btn' }, t('common.save'));
  const sql = readOnlyUserExample(instance.engine);
  const engineName = ENGINE_LABELS[instance.engine] || t('backup.creds.database');
  const recommend = h('details', { class: 'adv db-howto' },
    h('summary', null, t('backup.creds.example_summary')),
    h('p', { class: 'field-hint' }, t('backup.creds.example_hint', { engine: engineName })),
    h('pre', { class: 'cmd db-sql' }, sql),
    h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: async () => toast((await copyText(sql)) ? t('backup.creds.copied') : t('backup.creds.copy_failed'), { error: false }) }, icon('copy'), h('span', null, t('backup.creds.copy'))));

  const form = h('form', { class: 'dlg-form', novalidate: true, onsubmit: async (e) => {
    e.preventDefault();
    userF.setError('');
    passF.setError('');
    general.classList.add('hidden');
    const errors = checkCredentials({ user: user.value, password: password.value });
    if (errors.user || errors.password) {
      userF.setError(errors.user || '');
      passF.setError(errors.password || '');
      (errors.user ? user : password).focus();
      return;
    }
    ok.disabled = true;
    m.setBusy(true);
    try {
      await saveCredentials(deviceId, instance.id, user.value, password.value);
      password.value = '';
      m.setBusy(false);
      m.close();
      toast(t('backup.creds.saved'));
      onSaved?.();
    } catch (err) {
      m.setBusy(false);
      ok.disabled = false;
      const f = err instanceof ApiError && err.status === 422 ? err.extra?.fields : null;
      if (f && (f.user || f.password || f.instance)) {
        userF.setError(f.user || '');
        passF.setError(f.password || '');
        if (f.instance) {
          general.textContent = f.instance;
          general.classList.remove('hidden');
        }
      } else {
        general.textContent = err?.message || t('backup.creds.save_failed');
        general.classList.remove('hidden');
      }
    }
  } },
  h('p', { class: 'dlg-text left' }, t('backup.creds.intro')),
  userF, passF, general, recommend,
  h('div', { class: 'dlg-actions' }, h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel')), ok));
  const m = openModal({ title: t('backup.creds.title', { name: `${engineName}${instance.version ? ` ${instance.version}` : ''}` }), content: form, wide: true, label: t('backup.creds.title', { name: instance.id }) });
  return m;
}
