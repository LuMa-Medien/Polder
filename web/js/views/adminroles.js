// Verwaltung → Rollen und Rechte (/admin/roles, GET /admin/access): Rollen sind Vorlagen mit Rechtebaum und Limits.
// Mitgelieferte Rollen (Standard, Betrachter, Administrator) lassen sich anpassen, aber nicht löschen.

import { api, ApiError } from '../api.js';
import { t } from '../i18n.js';
import { orderedKeys } from '../access.js';
import { openModal, replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { limitFields, permissionTree } from './accessparts.js';

export function roleErrorText(e) {
  if (e instanceof ApiError) {
    if (e.code === 'builtin_role') return t('admin.roles.err_builtin');
    if (e.code === 'role_in_use') return t('admin.roles.err_in_use');
    if (e.code === 'permission_denied') return t('admin.roles.err_permission');
    if (e.status === 422 && e.extra?.fields) return Object.values(e.extra.fields).join(' · ');
  }
  return e?.message || t('admin.error');
}

export function adminRolesView() {
  const body = h('div', { class: 'settings-body' });
  const addBtn = h('button', { type: 'button', class: 'btn btn-small' }, icon('add'), t('admin.roles.create'));
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.roles.title')), h('div', { class: 'tb-sub' }, t('admin.roles.subtitle'))), h('div', { class: 'tb-actions' }, addBtn)),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;
  let catalog = null;

  function editor(role) {
    const nameIn = h('input', { type: 'text', class: 'field-input', maxlength: '100', value: role?.name ?? '', 'aria-label': t('admin.roles.name') });
    const descIn = h('input', { type: 'text', class: 'field-input', maxlength: '500', value: role?.description ?? '', 'aria-label': t('admin.roles.description') });
    const tree = permissionTree(catalog.permissions, role?.permissions ?? []);
    const limits = limitFields(catalog.limits, { ...(role?.limits ?? {}) }, { mode: 'role' });
    const err = h('div', { class: 'field-error hidden', role: 'alert' });
    const save = h('button', { type: 'button', class: 'btn' }, role ? t('common.save') : t('admin.roles.create_submit'));
    const m = openModal({
      title: role ? t('admin.roles.edit_title', { name: role.name }) : t('admin.roles.create'), wide: true, actions: [save],
      content: h('div', { class: 'role-editor' },
        h('label', { class: 'field' }, h('span', { class: 'field-label' }, t('admin.roles.name')), nameIn),
        h('label', { class: 'field' }, h('span', { class: 'field-label' }, t('admin.roles.description')), descIn),
        h('h3', { class: 'card-title' }, t('admin.roles.permissions')),
        h('p', { class: 'card-note flush' }, t('admin.roles.permissions_hint')),
        tree.el,
        h('h3', { class: 'card-title' }, t('admin.roles.limits')),
        h('p', { class: 'card-note flush' }, t('admin.roles.limits_hint')),
        limits.el, err),
    });
    save.onclick = async () => {
      if (limits.errors().length) return;
      const json = { name: nameIn.value.trim(), description: descIn.value.trim(), permissions: orderedKeys(catalog.permissions, tree.get()), limits: limits.get() };
      save.disabled = true;
      try {
        if (role) await api(`/admin/roles/${role.id}`, { method: 'PATCH', json, retries: 0 });
        else await api('/admin/roles', { method: 'POST', json, retries: 0 });
        m.close();
        toast(t('admin.saved'));
        load();
      } catch (e) {
        err.textContent = roleErrorText(e);
        err.classList.remove('hidden');
        save.disabled = false;
      }
    };
  }

  async function remove(role) {
    if (!await confirmDialog({ title: t('admin.roles.delete_title', { name: role.name }), text: t('admin.roles.delete_text'), confirm: t('admin.delete'), danger: true })) return;
    try {
      await api(`/admin/roles/${role.id}`, { method: 'DELETE', retries: 0 });
      toast(t('admin.roles.deleted'));
      load();
    } catch (e) {
      toast(roleErrorText(e), { error: true, timeout: 8000 });
    }
  }

  function card(role) {
    const limited = Object.values(role.limits || {}).filter((v) => v !== null).length;
    return h('div', { class: 'card role-card' },
      h('div', { class: 'box-head' }, icon('person', 'device-icon'),
        h('div', { class: 'device-text' },
          h('div', { class: 'device-name' }, role.name, role.builtin ? h('span', { class: 'badge' }, t('admin.roles.builtin')) : null),
          h('div', { class: 'device-sub' }, `${role.description || t('admin.roles.no_description')} · ${t('admin.roles.perm_count', { n: role.permissions.length })} · ${limited ? t('admin.roles.limit_count', { n: limited }) : t('admin.roles.no_limits')} · ${t('admin.users.count', { n: role.users })}`))),
      h('div', { class: 'card-actions' },
        h('button', { type: 'button', class: 'btn btn-small btn-tonal', onclick: () => editor(role) }, t('admin.edit')),
        role.builtin ? null : h('button', { type: 'button', class: 'btn btn-small btn-tonal danger', onclick: () => remove(role) }, t('admin.delete'))));
  }

  async function load() {
    try {
      const [cat, { roles }] = await Promise.all([catalog ? Promise.resolve(catalog) : api('/admin/access'), api('/admin/roles')]);
      catalog = cat;
      if (destroyed) return;
      replaceChildren(body, ...roles.map(card));
    } catch (e) {
      if (!destroyed) replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : roleErrorText(e))));
    }
  }

  addBtn.onclick = () => catalog && editor(null);
  replaceChildren(body, h('div', { class: 'spinner' }));
  load();
  return { el, destroy() { destroyed = true; } };
}
