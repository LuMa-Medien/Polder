// Verwaltung → Protokoll (GET /admin/audit): Änderungen an Konten, Rollen, Rechten, Limits und Organisationen.

import { api } from '../api.js';
import { replaceChildren } from '../dialogs.js';
import { h } from '../dom.js';
import { has, intlTag, t } from '../i18n.js';

/** Lesbare Beschriftung eines Ereignisses (unbekannte zeigen den Schlüssel). */
export function eventLabel(event) {
  return has(`admin.audit.ev.${event}`) ? t(`admin.audit.ev.${event}`) : event;
}

export function adminAuditView() {
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.audit.title')), h('div', { class: 'tb-sub' }, t('admin.audit.subtitle')))),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;
  let last = null;
  const list = h('div', { class: 'audit-list' });
  const more = h('button', { type: 'button', class: 'btn btn-tonal hidden' }, t('admin.audit.load_older'));

  function row(e) {
    const details = Object.entries(e.details || {}).filter(([k]) => k !== 'target').map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ');
    return h('div', { class: 'card audit-row' },
      h('div', { class: 'device-name' }, eventLabel(e.event)),
      h('div', { class: 'device-sub' }, `${new Date(e.createdAt).toLocaleString(intlTag())} · ${e.email || t('admin.audit.system')}${e.details?.target ? ` · ${t('admin.audit.account', { target: e.details.target })}` : ''}`),
      details ? h('div', { class: 'field-hint audit-details' }, details) : null);
  }

  async function load(before) {
    try {
      const { entries } = await api(`/admin/audit?limit=50${before ? `&before=${before}` : ''}`);
      if (destroyed) return;
      for (const e of entries) list.append(row(e));
      last = entries.length ? entries[entries.length - 1].id : last;
      more.classList.toggle('hidden', entries.length < 50);
      if (!before && !entries.length) replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('admin.audit.none'))));
    } catch (e) {
      if (!destroyed) replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e?.status === 404 ? t('admin.admins_only') : (e?.message || t('admin.error')))));
    }
  }

  more.onclick = () => load(last);
  replaceChildren(body, list, more);
  load();
  return { el, destroy() { destroyed = true; } };
}
