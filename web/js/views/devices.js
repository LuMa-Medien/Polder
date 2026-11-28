// Konto, Sicherungsstand und angemeldete Geräte (GET /me, GET /sessions, DELETE /sessions/{id}).

import { api } from '../api.js';
import { dateTime, parseIso } from '../dates.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { t, number } from '../i18n.js';
import { formatBytes } from '../media.js';

export function devicesView(ctx) {
  const { store, session } = ctx;
  const account = h('div', { class: 'card' });
  const backup = h('div', { class: 'card' });
  const devices = h('div', { class: 'card' });
  const browser = h('div', { class: 'card' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('photos.devices.title')))),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body' },
      h('h2', { class: 'section-title' }, t('photos.devices.account')), account,
      h('h2', { class: 'section-title' }, t('photos.devices.backup')), backup,
      h('h2', { class: 'section-title' }, t('photos.devices.signed_in')), devices,
      h('h2', { class: 'section-title' }, t('photos.devices.this_browser')), browser)));

  function renderAccount(user) {
    while (account.firstChild) account.firstChild.remove();
    const name = user?.displayName || user?.email || t('photos.devices.account_fallback');
    account.append(
      h('div', { class: 'acct' },
        h('div', { class: 'avatar big' }, name.trim().charAt(0).toUpperCase()),
        h('div', { class: 'acct-text' },
          h('div', { class: 'acct-name' }, name),
          h('div', { class: 'acct-mail' }, user?.email || ''),
          h('div', { class: 'acct-badges' },
            h('span', { class: 'badge ok' }, user?.status === 'active' ? t('photos.devices.approved') : user?.status || ''),
            user?.isAdmin ? h('span', { class: 'badge' }, t('photos.devices.admin')) : null)),
        h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.logout() }, icon('logout'), h('span', null, t('photos.devices.sign_out')))),
    );
  }

  function renderBackup() {
    while (backup.firstChild) backup.firstChild.remove();
    const counts = { verified: 0, stored: 0, pending: 0, failed: 0 };
    let bytes = 0;
    let images = 0;
    let videos = 0;
    for (const r of store.items.values()) {
      counts[r.backup] = (counts[r.backup] || 0) + 1;
      bytes += r.size;
      if (r.video) videos++;
      else images++;
    }
    const total = store.items.size;
    const pct = total ? Math.round((counts.verified / total) * 1000) / 10 : 100;
    const stat = (cls, label, n, hint) => h('div', { class: `stat ${cls}` }, h('div', { class: 'stat-n' }, number(n)), h('div', { class: 'stat-l' }, label), hint ? h('div', { class: 'stat-h' }, hint) : null);
    backup.append(
      h('div', { class: 'backup-head' },
        icon(counts.failed ? 'warning' : 'cloudDone', `backup-icon${counts.failed ? ' warn' : ''}`),
        h('div', null,
          h('div', { class: 'backup-title' }, store.loaded ? t('photos.devices.pct_backed_up', { pct: number(pct) }) : t('photos.devices.loading')),
          h('div', { class: 'backup-sub' }, t('photos.devices.media_summary', { images, videos, size: formatBytes(bytes) }))),
        h('div', { class: 'backup-actions' },
          h('button', { type: 'button', class: 'btn', onclick: () => ctx.uploader.pickFiles() }, icon('upload'), h('span', null, t('photos.devices.upload_files'))),
          h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.uploader.pickFolder() }, icon('folder'), h('span', null, t('photos.devices.folder'))))),
      h('div', { class: 'progress' }, h('div', { class: 'progress-fill', style: { width: `${pct}%` } })),
      h('div', { class: 'stats' },
        stat('ok', t('photos.devices.stat_verified'), counts.verified, t('photos.devices.stat_verified_hint')),
        stat('', t('photos.devices.stat_stored'), counts.stored, t('photos.devices.stat_stored_hint')),
        stat('', t('photos.devices.stat_pending'), counts.pending, t('photos.devices.stat_pending_hint')),
        stat(counts.failed ? 'bad' : '', t('photos.devices.stat_failed'), counts.failed, counts.failed ? t('photos.devices.stat_failed_hint') : null)),
      h('p', { class: 'card-note' }, t('photos.devices.note')),
    );
  }

  async function renderDevices() {
    while (devices.firstChild) devices.firstChild.remove();
    devices.append(h('div', { class: 'spinner' }));
    let list;
    try {
      list = (await api('/sessions')).sessions;
    } catch (e) {
      devices.textContent = e?.message || t('photos.devices.load_failed');
      return;
    }
    while (devices.firstChild) devices.firstChild.remove();
    list.sort((a, b) => (b.current ? 1 : 0) - (a.current ? 1 : 0) || (parseIso(b.lastUsedAt) ?? 0) - (parseIso(a.lastUsedAt) ?? 0));
    for (const s of list) {
      const isBrowser = /^Browser/.test(s.deviceName || '') || /^web-/.test(s.appVersion || '');
      const revoke = async () => {
        if (s.current) return ctx.logout();
        const ok = await confirmDialog({ title: t('photos.devices.revoke_title', { name: s.deviceName || t('photos.devices.device') }), text: t('photos.devices.revoke_text'), confirm: t('photos.devices.sign_out'), danger: true });
        if (!ok) return;
        try {
          await api(`/sessions/${s.id}`, { method: 'DELETE' });
          toast(t('photos.devices.revoked'));
          renderDevices();
        } catch (e) {
          toast(e?.message || t('photos.devices.revoke_failed'), { error: true });
        }
      };
      devices.append(h('div', { class: 'device' },
        icon(isBrowser ? 'devices' : 'camera', 'device-icon'),
        h('div', { class: 'device-text' },
          h('div', { class: 'device-name' }, s.deviceName || t('photos.devices.unknown_device'), s.current ? h('span', { class: 'badge ok' }, t('photos.devices.this_browser')) : null),
          h('div', { class: 'device-sub' }, [s.deviceModel, s.appVersion ? t('photos.devices.version', { v: s.appVersion }) : null].filter(Boolean).join(' · ')),
          h('div', { class: 'device-sub' }, t('photos.devices.last_active', { last: dateTime(parseIso(s.lastUsedAt)), since: dateTime(parseIso(s.createdAt)) }))),
        h('button', { type: 'button', class: 'btn btn-text danger', onclick: revoke }, s.current ? t('photos.devices.sign_out') : t('photos.devices.remove'))));
    }
    if (!list.length) devices.append(h('div', { class: 'card-note' }, t('photos.devices.no_sessions')));
  }

  function renderBrowser() {
    while (browser.firstChild) browser.firstChild.remove();
    browser.append(
      h('div', { class: 'kv' }, h('span', null, t('photos.devices.stay_signed_in')), h('strong', null, session.persistent ? t('photos.devices.persist_yes') : t('photos.devices.persist_no'))),
      h('div', { class: 'kv' }, h('span', null, t('photos.devices.local_list')), h('strong', null, store.db ? t('photos.devices.local_entries', { n: store.items.size }) : t('photos.devices.memory_only'))),
      h('div', { class: 'kv' }, h('span', null, t('photos.devices.streaming')), h('strong', null, navigator.serviceWorker?.controller ? t('photos.devices.streaming_on') : t('photos.devices.streaming_off'))),
      h('p', { class: 'card-note' }, t('photos.devices.signout_note')),
    );
  }

  const onChange = () => {
    renderBackup();
    renderBrowser();
  };
  store.addEventListener('change', onChange);
  renderAccount(session.user);
  renderBackup();
  renderDevices();
  renderBrowser();
  api('/me').then((u) => { session.setUser(u); renderAccount(u); }).catch(() => {});

  return {
    el,
    destroy() {
      store.removeEventListener('change', onChange);
    },
  };
}
