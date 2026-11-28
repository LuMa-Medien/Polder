// Geräte: alle Geräte des Kontos (Computer und Server mit polder-agent, Handys, Browser)
// mit Online-Punkt, letztem Backup, Belegung und Status. Aktualisiert sich alle 10 Sekunden,
// solange die Seite sichtbar ist.

import { api } from '../api.js';
import { t, intlTag, number } from '../i18n.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, iconButton } from '../dom.js';
import { deviceIcon, relativeTime } from '../fmt.js';
import { abilities } from '../perms.js';
import { poll } from '../poll.js';
import { deviceRoute, pairRoute, routeToUrl } from '../routes.js';
import { backupFacts, isRevoked, onlineDot, platformLabel, progressBlock } from './devparts.js';
import { awaitingConfirmation } from '../firstbackup.js';

const POLL_MS = 10_000;

export function devicesOverview(ctx) {
  // Backup-Angaben (letztes Backup, überfällig, Backup-Passwort) nur, solange das Modul Backups aktiv ist
  const backups = ctx.hasModule?.('backup') ?? true;
  const canPair = !ctx.session?.user || abilities(ctx.session.user).devicesPair; // ohne devices.pair kein „Gerät hinzufügen“
  const banner = h('div', { class: 'warn-box hidden', role: 'note' });
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('nav.devices')), h('div', { class: 'tb-sub' }, t('devices.subtitle'))),
      h('div', { class: 'tb-actions' },
        iconButton('refresh', t('common.refresh'), () => load()),
        canPair ? h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate(pairRoute()) }, icon('add'), h('span', null, t('devices.add'))) : null)),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body' }, banner), body));
  let devices = null;
  let error = null;
  let destroyed = false;
  let lastSig = '';

  function card(d) {
    const agent = d.type === 'agent';
    const facts = agent && backups ? backupFacts(d) : [t('devices.last_active', { when: relativeTime(d.lastSeenAt) })];
    const overdue = agent && backups && d.backup?.overdue;
    const removed = isRevoked(d);
    return h('a', { class: 'device-card', href: routeToUrl(deviceRoute(d.id)), onclick: (e) => { e.preventDefault(); ctx.navigate(deviceRoute(d.id)); } },
      icon(deviceIcon(d), 'device-icon big'),
      h('div', { class: 'device-text' },
        h('div', { class: 'device-name' }, d.name, onlineDot(d),
          overdue ? h('span', { class: 'badge warn', title: t('devices.overdue_title') }, t('devices.overdue')) : null,
          removed ? h('span', { class: 'badge', title: t('devices.removed_title') }, t('devices.removed')) : null,
          agent && backups && !removed && d.settings?.paused ? h('span', { class: 'badge' }, t('devices.paused')) : null,
          backups && awaitingConfirmation(d) ? h('span', { class: 'badge warn', title: t('devices.setup_open_title') }, t('devices.setup_open')) : null,
          backups && d.status?.state === 'error' && !removed ? h('span', { class: 'badge bad' }, t('state.error')) : null),
        h('div', { class: 'device-sub' }, platformLabel(d), d.agentVersion ? ` · ${t('devices.version', { v: d.agentVersion })}` : ''),
        h('div', { class: 'device-sub' }, facts.join(' · ')),
        progressBlock(d)),
      icon('chevronRight', 'device-go'));
  }

  function render() {
    if (error && !devices) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, error.message || t('devices.load_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    if (!devices) {
      replaceChildren(body, h('div', { class: 'spinner' }));
      return;
    }
    const agents = devices.filter((d) => d.type === 'agent');
    const apps = devices.filter((d) => d.type !== 'agent');
    const online = devices.filter((d) => d.online).length;
    replaceChildren(body,
      h('h2', { class: 'section-title' }, t('devices.computers_servers')),
      agents.length ? h('div', { class: 'device-list' }, agents.map(card))
        : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('devices.none_paired') + (backups ? ` ${t('devices.none_paired_backup')}` : '')),
          canPair ? h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate(pairRoute()) }, icon('add'), h('span', null, t('devices.add')))) : null),
      h('h2', { class: 'section-title' }, t('devices.phones_browsers')),
      apps.length ? h('div', { class: 'device-list' }, apps.map(card)) : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('devices.none_apps'))),
      h('p', { class: 'card-note' }, t('devices.online_count', { online: number(online), total: number(devices.length) })));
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
      if (sig === lastSig && !error) return; // nichts geändert: Fokus und Scrollstand bleiben
      lastSig = sig;
      devices = fresh;
      devices.sort((a, b) => (isRevoked(a) ? 1 : 0) - (isRevoked(b) ? 1 : 0) || (b.online ? 1 : 0) - (a.online ? 1 : 0) || a.name.localeCompare(b.name, intlTag()));
      error = null;
    } catch (e) {
      if (destroyed) return;
      error = e;
    }
    render();
  }

  render();
  load();
  if (backups) renderBanner();
  const stop = poll(load, POLL_MS);
  return { el, destroy() { destroyed = true; stop(); } };
}
