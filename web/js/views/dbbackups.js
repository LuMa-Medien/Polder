// Bereich „Datenbank-Sicherungen“ im Gerät: die Dumps (.sql), gruppiert je Datenbank, zum Herunterladen.
// GET /devices/{id}/database-dumps verlangt wie die Snapshots das Entsperren mit dem Backup-Passwort (X-Backup-Unlock);
// der Download geht über den vorhandenen Snapshot-Download (Service Worker setzt den Header).
// Wiederherstellen gibt es bewusst nicht: Polder schreibt nie in eine Datenbank – der Dump wird von Hand eingespielt.

import { api } from '../api.js';
import { dateTime, parseIso } from '../dates.js';
import { dumpFileName, dumpPath, dumpTitle, engineOfInstance, groupDumps } from '../dbdumps.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, iconButton, toast } from '../dom.js';
import { downloadSnapshotPath } from '../filedl.js';
import { formatBytes, relativeTime } from '../fmt.js';
import { number, t } from '../i18n.js';
import { UnlockCancelled, isUnlocked, touchUnlock, unlockHeaders, withUnlock } from '../unlock.js';
import { ENGINE_LABELS } from '../dbselect.js';

const GROUP_PREVIEW = 5;

const RESTORE_HINTS = Object.freeze({
  mysql: () => 'mysql < dump.sql',
  mariadb: () => `mariadb < dump.sql  (${t('backup.dbdumps.or')} mysql < dump.sql)`,
  postgresql: () => `psql -f dump.sql  (${t('backup.dbdumps.pg_roles_first')})`,
});

/**
 * @param {{device: object}} o
 * @returns {{el: HTMLElement, setDevice: (d: object) => void, destroy: () => void}}
 */
export function dbBackupsPanel({ device: initialDevice }) {
  let device = initialDevice;
  let dumps = null; // null = gesperrt/noch nicht geladen
  let busy = false;
  let destroyed = false;
  const expandedGroups = new Set();

  const body = h('div', { class: 'card db-dumps' });
  const el = h('div', { class: 'db-dumps-section' }, h('h2', { class: 'section-title' }, t('backup.device.dumps_title')), body);

  async function loadDumps({ quiet = false } = {}) {
    busy = true;
    render();
    try {
      // quiet: nur mit schon vorhandener Freischaltung, ohne Passwortdialog (beim Öffnen der Seite)
      const res = quiet ? await api(`/devices/${device.id}/database-dumps`, { headers: unlockHeaders() }) : await withUnlock((headers) => api(`/devices/${device.id}/database-dumps`, { headers }), { reason: t('backup.dbdumps.reason') });
      dumps = res?.dumps || [];
      if (quiet) touchUnlock();
    } catch (e) {
      if (!quiet && !(e instanceof UnlockCancelled)) {
        dumps = null;
        toast(e?.message || t('backup.dbdumps.load_failed'), { error: true });
      }
    }
    busy = false;
    if (!destroyed) render();
  }

  async function download(d) {
    try {
      await downloadSnapshotPath(device.id, d.snapshotId, { type: 'file', name: dumpFileName(d), path: dumpPath(d.instance, d.database) });
      toast(t('backup.dbdumps.download_started'));
    } catch (e) {
      if (!(e instanceof UnlockCancelled)) toast(e?.message || t('backup.dbdumps.download_failed'), { error: true });
    }
  }

  function note() {
    return h('div', { class: 'view-note db-principle' }, icon('lock'),
      h('span', null, t('backup.dbdumps.principle')));
  }

  function restoreHelp(instances) {
    const engines = [...new Set(instances.map(engineOfInstance).filter(Boolean))];
    if (!engines.length) return null;
    return h('details', { class: 'adv db-howto' }, h('summary', null, t('backup.dbdumps.howto')),
      h('p', { class: 'field-hint' }, t('backup.dbdumps.howto_text')),
      engines.map((e) => h('div', { class: 'db-restore-line' }, h('strong', null, `${ENGINE_LABELS[e]}: `), h('code', null, RESTORE_HINTS[e]()))));
  }

  function groupBlock(g) {
    const open = expandedGroups.has(g.key);
    const items = open ? g.items : g.items.slice(0, GROUP_PREVIEW);
    const latest = g.latest;
    return h('div', { class: 'db-dump-group' },
      h('div', { class: 'db-dump-head' }, icon('storage', 'db-icon'), h('strong', { class: 'db-dump-name' }, dumpTitle(g.database)),
        h('span', { class: 'field-hint' }, `${t('backup.dbdumps.group_count', { n: g.items.length })} · ${t('backup.dbdumps.newest', { when: relativeTime(latest.time) })}${Number.isFinite(latest.bytes) ? ` · ${formatBytes(latest.bytes)}` : ''}`)),
      h('ul', { class: 'db-dump-list' }, items.map((d) => h('li', { class: 'db-dump-row' },
        h('span', { class: 'db-dump-time' }, dateTime(parseIso(d.time))),
        h('span', { class: 'db-dump-size' }, Number.isFinite(d.bytes) ? formatBytes(d.bytes) : '–'),
        h('code', { class: 'run-snap', title: d.snapshotId }, d.snapshotId.slice(0, 8)),
        iconButton('download', t('backup.dbdumps.download_dump', { name: dumpTitle(g.database), when: dateTime(parseIso(d.time)) }), () => download(d))))),
      g.items.length > GROUP_PREVIEW ? h('div', { class: 'db-more' },
        h('button', { type: 'button', class: 'btn btn-text btn-small', 'aria-expanded': String(open), onclick: () => { open ? expandedGroups.delete(g.key) : expandedGroups.add(g.key); render(); } },
          open ? t('backup.dbdumps.show_less') : t('backup.dbdumps.show_all', { n: g.items.length }))) : null);
  }

  function render() {
    if (dumps === null) {
      replaceChildren(body, note(), h('div', { class: 'lock-box' }, icon('lock', 'login-state-icon'),
        h('div', null, h('h3', { class: 'card-title' }, t('backup.dbdumps.protected')),
          h('p', { class: 'card-note flush' }, t('backup.dbdumps.protected_text'))),
        h('button', { type: 'button', class: 'btn', disabled: busy, onclick: () => loadDumps() }, icon('key'), h('span', null, isUnlocked() ? t('backup.dbdumps.load') : t('backup.device.unlock')))));
      return;
    }
    const groups = groupDumps(dumps);
    if (!groups.length) {
      replaceChildren(body, note(), h('p', { class: 'card-note flush' }, t('backup.dbdumps.none')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => loadDumps() }, icon('refresh'), h('span', null, t('backup.device.reload')))));
      return;
    }
    replaceChildren(body, note(),
      h('div', { class: 'snap-head' }, h('p', { class: 'card-note flush' }, t('backup.dbdumps.intro', { n: dumps.length })),
        iconButton('refresh', t('backup.device.reload'), () => loadDumps())),
      restoreHelp(groups.map((x) => x.instance)),
      groups.map((inst) => h('div', { class: 'db-dump-inst' },
        groups.length > 1 || inst.groups.length ? h('h3', { class: 'form-section' }, inst.instance) : null,
        inst.groups.map(groupBlock))));
  }

  render();
  // Schon entsperrt (z. B. die Snapshots wurden eben geladen): gleich anzeigen, ohne Passwortdialog
  if (isUnlocked()) loadDumps({ quiet: true });
  return {
    el,
    setDevice(d) { device = d; },
    destroy() { destroyed = true; },
  };
}
