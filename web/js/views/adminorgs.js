// Verwaltung → Organisationen (/admin/orgs): anlegen, umbenennen, löschen; Mitglieder mit Rolle in der Organisation.
// Geräte gehören einem Konto und optional einer Organisation; Eigentümer und Administratoren der Organisation verwalten
// ihre Geräte, Betrachter sehen sie nur, Mitglieder sehen nur ihre eigenen.

import { api, ApiError } from '../api.js';
import { t } from '../i18n.js';
import { ORG_ROLES } from '../access.js';
import { field, openModal, replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, toast } from '../dom.js';

export function orgErrorText(e) {
  if (e instanceof ApiError) {
    if (e.code === 'last_owner') return t('admin.orgs.err_last_owner');
    if (e.status === 422 && e.extra?.fields) return Object.values(e.extra.fields).join(' · ');
  }
  return e?.message || t('admin.error');
}

export function adminOrgsView() {
  const body = h('div', { class: 'settings-body' });
  const addBtn = h('button', { type: 'button', class: 'btn btn-small' }, icon('add'), t('admin.orgs.create'));
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.orgs.title')), h('div', { class: 'tb-sub' }, t('admin.orgs.subtitle'))), h('div', { class: 'tb-actions' }, addBtn)),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  function nameDialog(org) {
    const input = h('input', { type: 'text', class: 'field-input', maxlength: '100', value: org?.name ?? '', autocomplete: 'off' });
    const f = field(t('admin.roles.name'), input);
    const ok = h('button', { type: 'button', class: 'btn' }, org ? t('admin.orgs.rename') : t('admin.roles.create_submit'));
    const m = openModal({ title: org ? t('admin.orgs.rename_title') : t('admin.orgs.create'), content: h('div', null, f), actions: [ok] });
    ok.onclick = async () => {
      try {
        if (org) await api(`/admin/orgs/${org.id}`, { method: 'PATCH', json: { name: input.value.trim() }, retries: 0 });
        else await api('/admin/orgs', { method: 'POST', json: { name: input.value.trim() }, retries: 0 });
        m.close();
        load();
      } catch (e) {
        f.setError(orgErrorText(e));
      }
    };
  }

  async function membersDialog(org) {
    const host = h('div', { class: 'org-members' }, h('div', { class: 'spinner' }));
    const m = openModal({ title: t('admin.orgs.members_title', { name: org.name }), wide: true, content: host });
    let users = [];
    try {
      users = (await api('/admin/users')).users;
    } catch { /* ohne Konten-Recht: Mitglieder lassen sich trotzdem ändern, nur nicht hinzufügen */ }

    async function render() {
      let members;
      try {
        members = (await api(`/admin/orgs/${org.id}/members`)).members;
      } catch (e) {
        replaceChildren(host, h('p', { class: 'card-note flush' }, orgErrorText(e)));
        return;
      }
      const roleSelect = (cur, onchange) => {
        const sel = h('select', { class: 'field-input', 'aria-label': t('admin.orgs.role_in_org') }, Object.entries(ORG_ROLES).map(([v, r]) => h('option', { value: v, selected: v === cur }, r.label)));
        sel.onchange = () => onchange(sel.value, sel);
        return sel;
      };
      const rows = members.map((mem) => h('div', { class: 'org-member' },
        h('div', { class: 'device-text' }, h('div', { class: 'device-name' }, mem.displayName || mem.email), h('div', { class: 'device-sub' }, mem.email)),
        roleSelect(mem.role, async (role, sel) => {
          try {
            await api(`/admin/orgs/${org.id}/members/${mem.userId}`, { method: 'PUT', json: { role }, retries: 0 });
            toast(t('admin.orgs.role_changed'));
          } catch (e) {
            sel.value = mem.role;
            toast(orgErrorText(e), { error: true, timeout: 8000 });
          }
        }),
        h('button', { type: 'button', class: 'btn btn-small btn-text danger', onclick: async () => {
          try {
            await api(`/admin/orgs/${org.id}/members/${mem.userId}`, { method: 'DELETE', retries: 0 });
            render();
            load();
          } catch (e) {
            toast(orgErrorText(e), { error: true, timeout: 8000 });
          }
        } }, t('admin.orgs.remove'))));
      const free = users.filter((u) => u.status === 'active' && !members.some((x) => x.userId === u.id));
      const pick = h('select', { class: 'field-input', 'aria-label': t('admin.orgs.add_account') }, h('option', { value: '' }, t('admin.orgs.pick_account')), free.map((u) => h('option', { value: String(u.id) }, u.displayName ? `${u.displayName} (${u.email})` : u.email)));
      let newRole = 'member';
      const roleSel = roleSelect('member', (r) => { newRole = r; });
      const add = h('button', { type: 'button', class: 'btn btn-small', onclick: async () => {
        if (!pick.value) return;
        try {
          await api(`/admin/orgs/${org.id}/members/${pick.value}`, { method: 'PUT', json: { role: newRole }, retries: 0 });
          render();
          load();
        } catch (e) {
          toast(orgErrorText(e), { error: true, timeout: 8000 });
        }
      } }, t('admin.orgs.add'));
      replaceChildren(host,
        members.length ? h('div', null, ...rows) : h('p', { class: 'card-note flush' }, t('admin.orgs.no_members')),
        users.length ? h('div', { class: 'org-add' }, pick, roleSel, add) : null,
        h('ul', { class: 'org-role-help' }, ...Object.values(ORG_ROLES).map((r) => h('li', null, h('strong', null, r.label), `: ${r.hint}`))));
    }
    render();
    return m;
  }

  async function remove(org) {
    if (!await confirmDialog({ title: t('admin.orgs.delete_title', { name: org.name }), text: t('admin.orgs.delete_text'), confirm: t('admin.delete'), danger: true })) return;
    try {
      await api(`/admin/orgs/${org.id}`, { method: 'DELETE', retries: 0 });
      load();
    } catch (e) {
      toast(orgErrorText(e), { error: true, timeout: 8000 });
    }
  }

  function card(org) {
    return h('div', { class: 'card org-card' },
      h('div', { class: 'box-head' }, icon('apps', 'device-icon'),
        h('div', { class: 'device-text' }, h('div', { class: 'device-name' }, org.name), h('div', { class: 'device-sub' }, `${t('admin.orgs.member_count', { n: org.members })} · ${t('admin.orgs.device_count', { n: org.devices })}`))),
      h('div', { class: 'card-actions' },
        h('button', { type: 'button', class: 'btn btn-small', onclick: () => membersDialog(org) }, t('admin.orgs.members')),
        h('button', { type: 'button', class: 'btn btn-small btn-tonal', onclick: () => nameDialog(org) }, t('admin.orgs.rename')),
        h('button', { type: 'button', class: 'btn btn-small btn-tonal danger', onclick: () => remove(org) }, t('admin.delete'))));
  }

  async function load() {
    try {
      const { orgs } = await api('/admin/orgs');
      if (destroyed) return;
      replaceChildren(body, orgs.length ? orgs.map(card) : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('admin.orgs.none'))));
    } catch (e) {
      if (!destroyed) replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : orgErrorText(e))));
    }
  }

  addBtn.onclick = () => nameDialog(null);
  replaceChildren(body, h('div', { class: 'spinner' }));
  load();
  return { el, destroy() { destroyed = true; } };
}
