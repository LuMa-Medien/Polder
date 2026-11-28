// Konto → Rolle, Rechte und Limits (GET/PATCH /admin/users/{id}/access): Rolle wählen, Rechte je Konto erlauben/verbieten/erben,
// Limits überschreiben, aktuelle Nutzung gegen Limit, Mitgliedschaften in Organisationen.

import { api } from '../api.js';
import { t } from '../i18n.js';
import { limitOverridesPatch, overridesPatch } from '../access.js';
import { openModal, replaceChildren } from '../dialogs.js';
import { h, toast } from '../dom.js';
import { ORG_ROLES } from '../access.js';
import { roleErrorText } from './adminroles.js';
import { limitFields, overrideTree, usageRow } from './accessparts.js';

export async function accessDialog(user, onSaved = () => {}) {
  const host = h('div', null, h('div', { class: 'spinner' }));
  const save = h('button', { type: 'button', class: 'btn' }, t('common.save'));
  const m = openModal({ title: t('admin.access.title', { name: user.displayName || user.email }), wide: true, content: host, actions: [save] });
  let data;
  try {
    const [catalog, roles, access] = await Promise.all([api('/admin/access'), api('/admin/roles'), api(`/admin/users/${user.id}/access`)]);
    data = { catalog, roles: roles.roles, access };
  } catch (e) {
    replaceChildren(host, h('p', { class: 'card-note flush' }, roleErrorText(e)));
    save.disabled = true;
    return m;
  }
  const { catalog, roles, access } = data;
  const roleById = new Map(roles.map((r) => [r.id, r]));
  const fallbackRole = roles.find((r) => r.key === access.roleKey) || roles[0];
  let roleId = access.roleId ?? fallbackRole?.id ?? null;
  const currentRole = () => roleById.get(roleId) || fallbackRole;

  const roleSel = h('select', { class: 'field-input', 'aria-label': t('admin.access.role') }, roles.map((r) => h('option', { value: String(r.id), selected: r.id === roleId }, r.name)));
  const roleHint = h('p', { class: 'field-hint' }, currentRole()?.description || '');
  const tree = overrideTree(catalog.permissions, currentRole()?.permissions ?? [], { ...access.permissionOverrides });
  // Überschreibungen der Limits: nur vorhandene Schlüssel (fehlend = erbt)
  const limitHost = h('div');
  let limits;
  function renderLimits() {
    limits = limitFields(catalog.limits, { ...access.limitOverrides }, { mode: 'account', roleLimits: currentRole()?.limits ?? {}, usage: access.limits });
    replaceChildren(limitHost, limits.el);
  }
  renderLimits();
  roleSel.onchange = () => {
    roleId = Number(roleSel.value);
    roleHint.textContent = currentRole()?.description || '';
    tree.setRole(currentRole()?.permissions ?? []);
    const keep = limits.get();
    access.limitOverrides = { ...keep };
    renderLimits();
  };

  const usage = catalog.limits.filter((l) => !['retentionDays', 'uploadKbps'].includes(l.key)).map((l) => usageRow(l.label, l.unit, access.limits[l.key]?.limit ?? null, access.limits[l.key]?.used ?? 0));
  const orgs = access.orgs.length
    ? h('ul', { class: 'org-role-help' }, access.orgs.map((o) => h('li', null, h('strong', null, o.name), `: ${ORG_ROLES[o.role]?.label || o.role}`)))
    : h('p', { class: 'card-note flush' }, t('admin.access.no_orgs'));

  replaceChildren(host,
    user.isAdmin ? h('div', { class: 'warn-box', role: 'note' }, h('div', null, h('strong', null, t('admin.access.instance_admin')), h('p', null, t('admin.access.instance_admin_hint')))) : null,
    h('label', { class: 'field' }, h('span', { class: 'field-label' }, t('admin.access.role')), roleSel, roleHint),
    h('h3', { class: 'card-title' }, t('admin.access.orgs')), orgs,
    h('h3', { class: 'card-title' }, t('admin.access.usage')), ...usage,
    h('h3', { class: 'card-title' }, t('admin.roles.limits')),
    h('p', { class: 'card-note flush' }, t('admin.access.limits_hint')),
    limitHost,
    h('h3', { class: 'card-title' }, t('admin.roles.permissions')),
    h('p', { class: 'card-note flush' }, t('admin.access.permissions_hint')),
    tree.el);

  save.onclick = async () => {
    if (limits.errors().length) return;
    const body = {};
    if (roleId !== null && roleId !== access.roleId) body.roleId = roleId;
    const perms = overridesPatch(access.permissionOverrides, tree.get());
    if (Object.keys(perms).length) body.permissions = perms;
    const lim = limitOverridesPatch(access.limitOverrides, limits.get());
    if (Object.keys(lim).length) body.limits = lim;
    if (!Object.keys(body).length) {
      m.close();
      return;
    }
    save.disabled = true;
    try {
      await api(`/admin/users/${user.id}/access`, { method: 'PATCH', json: body, retries: 0 });
      toast(t('admin.saved'));
      m.close();
      onSaved();
    } catch (e) {
      toast(roleErrorText(e), { error: true, timeout: 8000 });
      save.disabled = false;
    }
  };
  return m;
}
