// Verwaltung → Konten (/admin/users, nur Administratoren): wartende Konten freischalten, sperren und wieder
// aktivieren, Administrator-Recht vergeben, neue Konten mit Passwort anlegen, Passwort zurücksetzen.
// Rolle, Rechte und Limits je Konto: Dialog „Rechte und Limits“ (adminuseraccess.js).

import { api, ApiError } from '../api.js';
import { intlTag, labels, t } from '../i18n.js';
import { field, openModal, replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { accessDialog } from './adminuseraccess.js';

export const STATUS_LABEL = labels('admin.status', ['pending', 'active', 'blocked']);

/** Mögliche Aktionen für ein Konto aus Sicht des angemeldeten Administrators (getestet). */
export function userActions(u, meId) {
  const self = u.id === meId;
  const out = [];
  if (u.status === 'pending') out.push({ id: 'activate', get label() { return t('admin.users.act_activate'); }, patch: { status: 'active' } });
  if (u.status === 'blocked') out.push({ id: 'unblock', get label() { return t('admin.users.act_unblock'); }, patch: { status: 'active' } });
  if (u.status !== 'blocked' && !self) out.push({ id: 'block', get label() { return t('admin.users.act_block'); }, patch: { status: 'blocked' }, danger: true });
  if (!u.isAdmin && u.status === 'active') out.push({ id: 'admin', get label() { return t('admin.users.act_make_admin'); }, patch: { isAdmin: true } });
  if (u.isAdmin && !self) out.push({ id: 'unadmin', get label() { return t('admin.users.act_revoke_admin'); }, patch: { isAdmin: false } });
  return out;
}

/** Anmeldewege eines Kontos als Text: „LDAP“, „Passwort + Google“ … (getestet in tests/ldap.test.mjs). */
export function loginLabel(u) {
  const l = u.login || {};
  return [l.ldap ? 'LDAP' : null, l.password ? t('admin.users.login_password') : null, l.google ? 'Google' : null].filter(Boolean).join(' + ');
}

/** Darf der Administrator für das Konto ein Passwort in Polder setzen? LDAP-Konten prüft das Verzeichnis. */
export const canSetPassword = (u) => u.source !== 'ldap';

function errorText(e) {
  if (e instanceof ApiError) {
    if (e.code === 'last_admin') return t('admin.users.err_last_admin');
    if (e.code === 'permission_denied') return t('admin.users.err_permission');
    if (e.code === 'self_change_forbidden') return t('admin.users.err_self');
    if (e.code === 'email_taken') return t('admin.users.err_email_taken');
    if (e.code === 'ldap_login_taken') return t('admin.users.err_ldap_taken');
    if (e.status === 422 && e.extra?.fields) return Object.values(e.extra.fields).join(' · ');
  }
  return e?.message || t('admin.error');
}

export function adminUsersView(ctx) {
  const body = h('div', { class: 'settings-body' });
  const addBtn = h('button', { type: 'button', class: 'btn btn-small', onclick: () => createDialog() }, icon('personAdd'), t('admin.users.create'));
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.users.title')), h('div', { class: 'tb-sub' }, t('admin.users.subtitle'))), h('div', { class: 'tb-actions' }, addBtn)),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;
  const meId = ctx.session.user?.id;

  async function act(u, a) {
    try {
      await api(`/admin/users/${u.id}`, { method: 'PATCH', json: a.patch });
      toast(t('admin.users.done', { email: u.email, action: a.label }));
      load();
    } catch (e) {
      toast(errorText(e), { error: true, timeout: 8000 });
    }
  }

  function passwordDialog(u) {
    const pw = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password' });
    const f = field(t('admin.users.pw_new'), pw, t('admin.users.pw_hint'));
    const ok = h('button', { type: 'button', class: 'btn' }, t('admin.users.pw_set'));
    const m = openModal({ title: t('admin.users.pw_title', { email: u.email }), content: h('div', null, f), actions: [ok] });
    ok.onclick = async () => {
      try {
        await api(`/admin/users/${u.id}/password`, { method: 'POST', json: { password: pw.value } });
        m.close?.();
        toast(t('admin.users.pw_done'));
      } catch (e) {
        f.setError(errorText(e));
      }
    };
  }

  function createDialog() {
    const kind = h('select', { class: 'field-input', 'aria-label': t('admin.users.kind_label') },
      h('option', { value: 'local' }, t('admin.users.kind_local')), h('option', { value: 'ldap' }, t('admin.users.kind_ldap')));
    const email = h('input', { type: 'email', class: 'field-input', autocomplete: 'off' });
    const name = h('input', { type: 'text', class: 'field-input', autocomplete: 'off', maxlength: '100' });
    const pw = h('input', { type: 'password', class: 'field-input', autocomplete: 'new-password' });
    const ldapLogin = h('input', { type: 'text', class: 'field-input', autocomplete: 'off', spellcheck: 'false', maxlength: '256' });
    const admin = h('input', { type: 'checkbox' });
    const err = h('div', { class: 'field-error hidden', role: 'alert' });
    const ok = h('button', { type: 'button', class: 'btn' }, t('admin.users.create_submit'));
    const pwField = field(t('admin.users.pw_min'), pw, t('admin.users.pw_local_hint'));
    const ldapField = field(t('admin.users.ldap_login'), ldapLogin, t('admin.users.ldap_login_hint'));
    const adminRow = h('label', { class: 'setting-switch' }, admin, h('span', null, t('admin.users.admin')));
    ldapField.classList.add('hidden');
    kind.onchange = () => {
      const l = kind.value === 'ldap';
      ldapField.classList.toggle('hidden', !l);
      pwField.classList.toggle('hidden', l);
      adminRow.classList.toggle('hidden', l);
    };
    const m = openModal({ title: t('admin.users.create'), content: h('div', null, field(t('admin.users.kind'), kind), field(t('admin.users.email'), email), field(t('admin.users.name_optional'), name), pwField, ldapField, adminRow, err), actions: [ok] });
    ok.onclick = async () => {
      const l = kind.value === 'ldap';
      try {
        await api('/admin/users', { method: 'POST', json: l
          ? { source: 'ldap', email: email.value.trim(), displayName: name.value.trim() || undefined, ldapLogin: ldapLogin.value.trim() }
          : { email: email.value.trim(), displayName: name.value.trim() || undefined, password: pw.value, isAdmin: admin.checked } });
        m.close?.();
        toast(t('admin.users.created'));
        load();
      } catch (e) {
        err.textContent = errorText(e);
        err.classList.remove('hidden');
      }
    };
  }

  function row(u) {
    const login = loginLabel(u);
    const actions = userActions(u, meId).map((a) => h('button', { type: 'button', class: `btn btn-small ${a.danger ? 'btn-tonal danger' : 'btn-tonal'}`, onclick: () => act(u, a) }, a.label));
    actions.push(h('button', { type: 'button', class: 'btn btn-small btn-tonal', onclick: () => accessDialog(u, load) }, t('admin.users.access')));
    if (canSetPassword(u)) actions.push(h('button', { type: 'button', class: 'btn btn-small btn-text', onclick: () => passwordDialog(u) }, u.login?.password ? t('admin.users.pw_reset') : t('admin.users.pw_define')));
    return h('div', { class: `card user-card status-${u.status}` },
      h('div', { class: 'box-head' }, icon('person', 'device-icon'),
        h('div', { class: 'device-text' },
          h('div', { class: 'device-name' }, u.displayName || u.email, u.isAdmin ? h('span', { class: 'badge ok' }, t('admin.users.admin')) : null, u.source === 'ldap' ? h('span', { class: 'badge ldap' }, 'LDAP') : null,
            h('span', { class: `badge${u.status === 'active' ? '' : ' warn'}` }, STATUS_LABEL[u.status] || u.status), u.id === meId ? h('span', { class: 'badge' }, t('admin.users.you')) : null),
          h('div', { class: 'device-sub' }, `${u.email} · ${t('admin.users.login_via', { login: login || '–' })}${u.source === 'ldap' && u.ldapLogin ? ` (${u.ldapLogin}${u.ldapLinked ? '' : `, ${t('admin.users.ldap_not_yet')}`})` : ''}${u.lastLoginAt ? ` · ${t('admin.users.last_login', { when: new Date(u.lastLoginAt).toLocaleString(intlTag()) })}` : ''}`))),
      h('div', { class: 'card-actions' }, ...actions));
  }

  async function load() {
    try {
      const { users } = await api('/admin/users');
      if (destroyed) return;
      const pending = users.filter((u) => u.status === 'pending').length;
      replaceChildren(body,
        h('p', { class: 'card-note flush' }, `${t('admin.users.count', { n: users.length })}${pending ? ` · ${t('admin.users.pending_count', { n: pending })}` : ''}. ${t('admin.users.registration_hint')}`),
        ...users.map(row));
    } catch (e) {
      if (!destroyed) replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : errorText(e))));
    }
  }

  replaceChildren(body, h('div', { class: 'spinner' }));
  load();
  return { el, destroy() { destroyed = true; } };
}
