// Admin: Storage Boxen mit Belegung (GET /admin/storage, nur für Konten mit isAdmin).

import { api, ApiError } from '../api.js';
import { intlTag, t } from '../i18n.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, iconButton } from '../dom.js';
import { formatBytes } from '../fmt.js';

export function adminStorageView(ctx) {
  const body = h('div', { class: 'settings-body' });
  const refresh = iconButton('refresh', t('common.refresh'), () => load());
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('admin.storage.title')), h('div', { class: 'tb-sub' }, t('admin.storage.subtitle'))), h('div', { class: 'tb-actions' }, refresh)),
    h('div', { class: 'settings-scroll' }, body));
  let destroyed = false;

  function boxCard(b) {
    // capacityBytes/usedBytes sind null, solange die Box noch nie gemessen werden konnte (z. B. nicht eingebunden)
    const measured = Number.isFinite(b.capacityBytes) && Number.isFinite(b.usedBytes) && b.capacityBytes > 0;
    const pct = measured ? Math.min(100, (b.usedBytes / b.capacityBytes) * 100) : 0;
    const level = pct >= 95 ? 'bad' : pct >= 85 ? 'warn' : 'ok';
    return h('div', { class: 'card box-card' },
      h('div', { class: 'box-head' }, icon('storage', 'device-icon'),
        h('div', { class: 'device-text' },
          h('div', { class: 'device-name' }, b.name || t('admin.storage.box_n', { id: b.id }),
            h('span', { class: `status-dot ${b.online ? 'on' : 'off'}`, role: 'img', 'aria-label': b.online ? t('admin.storage.online') : t('admin.storage.offline') }),
            b.acceptsNew ? h('span', { class: 'badge ok' }, t('admin.storage.accepts_new')) : h('span', { class: 'badge' }, t('admin.storage.closed_for_new'))),
          h('div', { class: 'device-sub' }, measured ? t('admin.storage.used_of', { used: formatBytes(b.usedBytes), total: formatBytes(b.capacityBytes), pct: pct.toLocaleString(intlTag(), { maximumFractionDigits: 1 }) }) : t('admin.storage.not_measured')))),
      measured ? h('div', { class: `progress ${level}`, role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(pct)), 'aria-label': t('admin.storage.usage_of', { name: b.name }) }, h('div', { class: 'progress-fill', style: { width: `${pct}%` } })) : null,
      h('div', { class: 'kv' }, h('span', null, t('admin.storage.free')), h('strong', null, measured ? formatBytes(Math.max(0, b.capacityBytes - b.usedBytes)) : '–')),
      h('div', { class: 'kv' }, h('span', null, t('admin.storage.blobs')), h('strong', null, (b.blobCount ?? 0).toLocaleString(intlTag()))),
      h('div', { class: 'kv' }, h('span', null, t('admin.storage.repos')), h('strong', null, (b.repoCount ?? 0).toLocaleString(intlTag()))));
  }

  async function load() {
    if (!ctx.session.user?.isAdmin) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('admin.admins_only'))));
      return;
    }
    replaceChildren(body, h('div', { class: 'spinner' }));
    try {
      const { boxes } = await api('/admin/storage');
      if (destroyed) return;
      const total = boxes.reduce((s, b) => s + (b.capacityBytes || 0), 0);
      const used = boxes.reduce((s, b) => s + (b.usedBytes || 0), 0);
      const unmeasured = boxes.filter((b) => !Number.isFinite(b.capacityBytes) || !Number.isFinite(b.usedBytes)).length;
      replaceChildren(body,
        h('p', { class: 'card-note flush' }, `${t('admin.storage.box_count', { n: boxes.length })} · ${t('admin.storage.total_used', { used: formatBytes(used), total: formatBytes(total) })}${unmeasured ? ` (${t('admin.storage.unmeasured', { n: unmeasured })})` : ''}. ${t('admin.storage.placement_hint')}`),
        ...boxes.map(boxCard),
        boxes.length ? null : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('admin.storage.none'))));
    } catch (e) {
      if (destroyed) return;
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, e instanceof ApiError && e.status === 403 ? t('admin.admins_only') : (e?.message || t('admin.storage.load_failed')))));
    }
  }

  load();
  return { el, destroy() { destroyed = true; } };
}
