// Backups: Sicherungsstand aller Computer und Server mit polder-agent (letztes Backup, Belegung, überfällig),
// Backup-Passwort und Einstieg in die Sicherungen eines Geräts. Die Geräteliste selbst steht unter „Geräte“.

import { api } from '../api.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, iconButton } from '../dom.js';
import { deviceIcon } from '../fmt.js';
import { locale, t } from '../i18n.js';
import { poll } from '../poll.js';
import { awaitingConfirmation } from '../firstbackup.js';
import { deviceRoute, pairRoute, routeToUrl } from '../routes.js';
import { backupFacts, isRevoked, onlineDot, platformLabel, progressBlock } from './devparts.js';

const POLL_MS = 10_000;

/** Backup-Zeilen: nur Agents (Computer, Server), Entfernte zuletzt. */
export function backupDevices(devices) {
  return (devices || []).filter((d) => d.type === 'agent')
    .sort((a, b) => (isRevoked(a) ? 1 : 0) - (isRevoked(b) ? 1 : 0) || (b.backup?.overdue ? 1 : 0) - (a.backup?.overdue ? 1 : 0) || a.name.localeCompare(b.name, locale()));
}

export function backupsOverview(ctx) {
  const banner = h('div', { class: 'warn-box hidden', role: 'note' });
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('nav.backups')), h('div', { class: 'tb-sub' }, t('backup.list.subtitle'))),
      h('div', { class: 'tb-actions' },
        iconButton('refresh', t('common.refresh'), () => load()),
        h('a', { class: 'btn btn-tonal', href: routeToUrl('/einstellungen/backup-passwort'), onclick: (e) => { e.preventDefault(); ctx.navigate('/einstellungen/backup-passwort'); } }, icon('key'), h('span', null, t('backup.list.password'))))),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body' }, banner), body));
  let devices = null;
  let error = null;
  let destroyed = false;
  let lastSig = '';

  function row(d) {
    const removed = isRevoked(d);
    return h('a', { class: 'device-card', href: routeToUrl(deviceRoute(d.id)), onclick: (e) => { e.preventDefault(); ctx.navigate(deviceRoute(d.id)); } },
      icon(deviceIcon(d), 'device-icon big'),
      h('div', { class: 'device-text' },
        h('div', { class: 'device-name' }, d.name, onlineDot(d),
          d.backup?.overdue ? h('span', { class: 'badge warn', title: t('devices.overdue_title') }, t('devices.overdue')) : null,
          removed ? h('span', { class: 'badge' }, t('devices.removed')) : null,
          !removed && d.settings?.paused ? h('span', { class: 'badge' }, t('devices.paused')) : null,
          awaitingConfirmation(d) ? h('span', { class: 'badge warn', title: t('devices.setup_open_title') }, t('devices.setup_open')) : null,
          d.status?.state === 'error' && !removed ? h('span', { class: 'badge bad' }, t('state.error')) : null),
        h('div', { class: 'device-sub' }, platformLabel(d)),
        h('div', { class: 'device-sub' }, backupFacts(d).join(' · ')),
        progressBlock(d)),
      icon('chevronRight', 'device-go'));
  }

  function render() {
    if (error && !devices) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, error.message || t('backup.list.load_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    if (!devices) {
      replaceChildren(body, h('div', { class: 'spinner' }));
      return;
    }
    const list = backupDevices(devices);
    const overdue = list.filter((d) => d.backup?.overdue && !isRevoked(d)).length;
    replaceChildren(body,
      overdue ? h('div', { class: 'warn-box inline', role: 'alert' }, icon('warning'), h('div', null, h('strong', null, t('backup.list.overdue_n', { n: overdue })))) : null,
      list.length ? h('div', { class: 'device-list' }, list.map(row))
        : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('backup.list.none_paired')),
          h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate(pairRoute()) }, icon('add'), h('span', null, t('devices.add'))))),
      h('p', { class: 'card-note' }, t('backup.list.refresh_note')));
  }

  async function renderBanner() {
    try {
      const st = await api('/backup/password');
      if (destroyed) return;
      banner.classList.toggle('hidden', !!st.set);
      if (!st.set) {
        replaceChildren(banner, icon('key'), h('div', null, h('strong', null, t('devices.no_backup_password')),
          h('p', null, t('devices.no_backup_password_text'))),
          h('a', { class: 'btn', href: routeToUrl('/einstellungen/backup-passwort'), onclick: (e) => { e.preventDefault(); ctx.navigate('/einstellungen/backup-passwort'); } }, t('devices.set_password')));
      }
    } catch {
      /* Hinweis ist optional */
    }
  }

  async function load() {
    try {
      const res = await api('/devices');
      if (destroyed) return;
      const fresh = res.devices || [];
      const sig = JSON.stringify(fresh);
      if (sig === lastSig && !error) return;
      lastSig = sig;
      devices = fresh;
      error = null;
    } catch (e) {
      if (destroyed) return;
      error = e;
    }
    render();
  }

  render();
  load();
  renderBanner();
  const stop = poll(load, POLL_MS);
  return { el, destroy() { destroyed = true; stop(); } };
}
