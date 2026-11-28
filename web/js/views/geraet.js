// Gerätedetail: Status, „Jetzt sichern“, Einstellungen (alle Felder aus Konzept 5.3), Läufe,
// Snapshots (nach Eingabe des Backup-Passworts), Umbenennen und Entfernen.

import { api, ApiError } from '../api.js';
import { dateTime, parseIso } from '../dates.js';
import { countKinds, dbSnapshotFolder, dbSnapshotInfo, dumpTitle, filterByKind, snapshotKind } from '../dbdumps.js';
import { settingsForm } from '../devform.js';
import { openModal, promptDialog, replaceChildren } from '../dialogs.js';
import { h, icon, iconButton, popupMenu, toast } from '../dom.js';
import { RUN_STATUS_LABELS, describeSummary, formatBytes, formatDuration, formatLimit, relativeTime, secondsBetween } from '../fmt.js';
import { number, t } from '../i18n.js';
import { poll } from '../poll.js';
import { routeToUrl, snapshotRoute } from '../routes.js';
import { UnlockCancelled, isUnlocked, withUnlock, withUnlockIfNeeded } from '../unlock.js';
import { describeSchedule } from '../devsettings.js';
import { dbBackupsPanel } from './dbbackups.js';
import { databasesPanel } from './dbpanel.js';
import { backupFacts, isRevoked, onlineDot, platformLabel, progressBlock } from './devparts.js';
import { awaitingConfirmation, firstBackupHint } from '../firstbackup.js';
import { setupBanner } from './setupbanner.js';
import { retentionBlocked, uiAbilities } from '../perms.js';

const POLL_MS = 10_000;
const SNAP_PAGE = 40;

export function deviceView(ctx, { id }) {
  // Backups (Einstellungen, Läufe, Stände) nur mit dem Modul Backups; sonst bleibt Name, Status und Entfernen
  const backups = ctx.hasModule?.('backup') ?? true;
  const drive = ctx.hasModule?.('drive') ?? true;
  // Rechte aus /me: ohne backup.configure keine Einstellungen/Befehle, ohne devices.remove kein Entfernen (der Server prüft ebenfalls)
  const can = uiAbilities(ctx.session?.user);
  const canConfigure = can.backupConfigure;
  const canRemove = can.devicesRemove;
  const canRestore = can.backupRestore; // Dateien und Datenbank-Dumps herunterladen
  let device = null;
  let destroyed = false;
  let form = null;
  let settingsVersion = null;
  let lastSig = '';
  let snapshots = null;
  let snapShown = SNAP_PAGE;
  let snapKind = 'all'; // all | files | db (Filter der Snapshot-Liste)
  let dbPanel = null; // Bereich „Datenbanken“ (nur Server bzw. Geräte mit gemeldeten Datenbanken)
  let dumpsPanel = null; // Bereich „Datenbank-Sicherungen“

  const titleEl = h('h1', { class: 'tb-title' }, t('backup.device.title'));
  const subEl = h('div', { class: 'tb-sub' });
  const actionsEl = h('div', { class: 'tb-actions' });
  const statusCard = h('div', { class: 'card' });
  const setupHost = h('div'); // „Einrichtung offen“: erste Sicherung erst nach Bestätigung (setupbanner.js)
  let setupBusy = false;
  const stale = h('div', { class: 'view-note hidden' }, icon('info'), h('span', null, t('backup.device.stale')));
  const settingsHost = h('div', { class: 'settings-host' });
  const runsCard = h('div', { class: 'card' });
  const snapsCard = h('div', { class: 'card' });
  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings device-view' },
    h('header', { class: 'toolbar' }, iconButton('back', t('backup.device.to_devices'), () => ctx.navigate('/geraete'), 'tb-back'), h('div', { class: 'tb-titles' }, titleEl, subEl), actionsEl),
    h('div', { class: 'settings-scroll' }, body));

  const noRight = (text) => h('div', { class: 'view-note' }, icon('lock'), h('span', null, text));
  // --- Laden ----------------------------------------------------------------------------
  async function load(first = false) {
    let d;
    try {
      d = await api(`/devices/${id}`);
    } catch (e) {
      if (destroyed) return;
      if (first) renderError(e);
      return;
    }
    if (destroyed) return;
    const runs = d.type === 'agent' && backups ? await api(`/devices/${id}/runs?limit=50`).then((r) => r.runs || []).catch(() => null) : [];
    if (destroyed) return;
    const sig = JSON.stringify([d, runs]);
    const changedSettings = settingsVersion !== null && d.settingsVersion !== settingsVersion;
    if (first || sig !== lastSig) {
      lastSig = sig;
      device = d;
      renderHead();
      renderStatus();
      if (runs) renderRuns(runs);
    }
    if (first) buildBody();
    if (changedSettings && form) {
      if (form.isDirty()) stale.classList.remove('hidden');
      else form.load(d);
    }
    form?.setOnline(d.online);
    dbPanel?.setDevice(d);
    dumpsPanel?.setDevice(d);
    settingsVersion = d.settingsVersion ?? null;
  }

  function renderError(e) {
    const gone = e instanceof ApiError && e.status === 404;
    replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, gone ? t('backup.device.gone') : (e?.message || t('backup.device.load_failed'))),
      h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate('/geraete') }, t('backup.device.to_devices')))));
  }

  function buildBody() {
    const agent = device.type === 'agent';
    replaceChildren(body, setupHost, statusCard);
    if (agent && !backups) {
      body.append(h('div', { class: 'view-note' }, icon('info'), h('span', null, t('backup.device.module_off'))));
    } else if (agent && isRevoked(device)) {
      // Entfernter Agent: keine Einstellungen mehr, die Backups bleiben aber durchsuchbar
      body.append(h('div', { class: 'view-note' }, icon('info'), h('span', null, t('backup.device.revoked_note'))),
        h('h2', { class: 'section-title' }, t('backup.device.recent_runs')), runsCard,
        h('h2', { class: 'section-title' }, t('backup.device.snapshots_title')), snapsCard);
      if (device.kind === 'server') {
        if (canRestore) {
          dumpsPanel = dbBackupsPanel({ device });
          body.append(dumpsPanel.el);
        } else body.append(h('h2', { class: 'section-title' }, t('backup.device.dumps_title')), noRight(t('backup.device.dumps_no_right')));
      }
      renderSnapshots();
    } else if (agent) {
      form = settingsForm({
        device,
        readOnly: !canConfigure,
        onSave: async (settings) => {
          const blocked = retentionBlocked(ctx.session?.user, device.settings?.retention, settings.retention);
          if (blocked) throw new Error(blocked);
          // Kürzere Aufbewahrung verlangt das Backup-Passwort (403 backup_locked → Abfrage, erneut senden)
          const updated = await withUnlockIfNeeded((headers) => api(`/devices/${id}`, { method: 'PATCH', json: { settings, confirmBackup: false }, headers, retries: 0 }),
            { reason: t('backup.device.retention_reason') });
          toast(awaitingConfirmation(updated) ? t('backup.device.saved_awaiting') : t('backup.device.saved'));
          device = updated;
          settingsVersion = updated.settingsVersion ?? settingsVersion;
          stale.classList.add('hidden');
          renderHead();
          renderStatus();
          return updated;
        },
      });
      replaceChildren(settingsHost, !canConfigure ? noRight(t('backup.device.settings_readonly')) : null, stale, form.el);
      dbPanel = !canConfigure ? null : databasesPanel({
        device,
        // Die Datenbank-Auswahl speichert die vollständigen Einstellungen: Gerät, Version und Formular auf den neuen Stand bringen
        onSaved: (updated) => {
          device = updated;
          settingsVersion = updated.settingsVersion ?? settingsVersion;
          form?.rebase(updated);
          stale.classList.add('hidden');
          renderHead();
          renderStatus();
        },
      });
      body.append(h('h2', { class: 'section-title' }, t('backup.device.settings_title')), settingsHost, dbPanel ? dbPanel.el : noRight(t('backup.device.db_no_right')),
        h('h2', { class: 'section-title' }, t('backup.device.recent_runs')), runsCard,
        h('h2', { class: 'section-title' }, t('backup.device.snapshots_title')), snapsCard);
      if (device.kind === 'server') {
        if (canRestore) {
          dumpsPanel = dbBackupsPanel({ device });
          body.append(dumpsPanel.el);
        } else body.append(h('h2', { class: 'section-title' }, t('backup.device.dumps_title')), noRight(t('backup.device.dumps_no_right')));
      }
      renderSnapshots();
    } else {
      body.append(h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('backup.device.app_note'))));
    }
  }

  // --- Kopf und Status ------------------------------------------------------------------
  function renderHead() {
    titleEl.replaceChildren(device.name, onlineDot(device));
    subEl.textContent = [platformLabel(device), device.hostname, device.online ? t('dev.online_lc') : t('backup.device.last_seen_lc', { when: relativeTime(device.lastSeenAt) })].filter(Boolean).join(' · ');
    document.title = `${device.name} – Polder`;
    const agent = device.type === 'agent';
    const revoked = isRevoked(device);
    const busy = ['backing_up', 'syncing', 'restoring'].includes(device.status?.state);
    replaceChildren(actionsEl);
    if (agent && !revoked && backups && canConfigure) {
      if (busy) actionsEl.append(h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => command('cancel', t('backup.device.cancel_requested')) }, icon('stop'), h('span', null, t('backup.device.cancel'))));
      else actionsEl.append(h('button', { type: 'button', class: 'btn', disabled: !device.online, title: device.online ? '' : t('backup.device.is_offline'), onclick: () => command('backup_now', t('backup.device.backup_requested')) }, icon('cloudDone'), h('span', null, t('backup.device.backup_now'))));
      if (drive && device.kind !== 'server' && (device.settings?.syncFolders || []).length) actionsEl.append(h('button', { type: 'button', class: 'btn btn-tonal', disabled: !device.online, onclick: () => command('sync_now', t('backup.device.sync_requested')) }, icon('refresh'), h('span', null, t('backup.device.sync_now'))));
    }
    const items = revoked
      ? [can.backupDeleteRepo ? { label: t('backup.device.delete_backups_menu'), icon: 'deleteForever', danger: true, onClick: remove } : null]
      : [
        canConfigure ? { label: t('backup.device.rename'), icon: 'edit', onClick: rename } : null,
        canRemove ? { label: t('backup.device.remove_menu'), icon: 'trash', danger: true, onClick: remove } : null,
      ];
    const menu = items.filter(Boolean);
    if (menu.length) actionsEl.append(iconButton('more', t('backup.device.more'), (e) => popupMenu(e.currentTarget, menu)));
  }

  async function command(type, message) {
    try {
      await api(`/devices/${id}/commands`, { method: 'POST', json: { type }, retries: 0 });
      toast(message);
      setTimeout(() => load(), 1500);
    } catch (e) {
      toast(e?.message || t('backup.device.command_failed'), { error: true });
    }
  }

  function renderStatus() {
    const d = device;
    const agent = d.type === 'agent';
    const s = d.settings;
    const rows = [];
    const kv = (k, v) => rows.push(h('div', { class: 'kv' }, h('span', null, k), h('strong', null, v)));
    kv(t('backup.device.kv_status'), isRevoked(d) ? t('backup.device.st_removed') : d.online ? t('dev.online') : t('backup.device.st_offline'));
    kv(t('backup.device.kv_last_seen'), relativeTime(d.lastSeenAt));
    if (d.osVersion) kv(t('backup.device.kv_system'), d.osVersion);
    if (d.agentVersion) kv(agent ? t('backup.device.kv_program_version') : t('backup.device.kv_app_version'), d.agentVersion);
    if (agent && backups) {
      kv(t('backup.device.kv_last_backup'), d.backup?.lastSuccessAt ? `${relativeTime(d.backup.lastSuccessAt)} (${dateTime(parseIso(d.backup.lastSuccessAt))})` : t('backup.device.none_yet'));
      if (d.backup?.nextDueAt && !s?.paused && !isRevoked(d)) kv(t('backup.device.kv_next_due'), dateTime(parseIso(d.backup.nextDueAt)));
      if (d.backup) kv(t('backup.device.kv_usage'), `${formatBytes(d.backup.sizeBytes ?? 0)} · ${t('backup.device.versions_n', { n: d.backup.snapshotCount ?? 0 })}`);
      if (s && !isRevoked(d)) kv(t('backup.device.kv_schedule'), t('backup.device.schedule_upload', { schedule: describeSchedule(s), limit: formatLimit(s.uploadLimitKBps) }));
    }
    kv(t('backup.device.kv_paired_since'), dateTime(parseIso(d.createdAt)));
    renderSetup();
    replaceChildren(statusCard,
      backups && d.backup?.overdue ? h('div', { class: 'warn-box inline', role: 'alert' }, icon('warning'), h('div', null, h('strong', null, t('backup.device.overdue_title')), h('p', null, t('backup.device.overdue_text', { fact: backupFacts(d)[0] })))) : null,
      progressBlock(d), ...rows);
  }

  // --- Einrichtung offen ------------------------------------------------------------------
  function renderSetup() {
    if (!backups || !awaitingConfirmation(device)) {
      replaceChildren(setupHost);
      return;
    }
    replaceChildren(setupHost, setupBanner({
      device,
      busy: setupBusy,
      onJump: (key) => (key === 'databases' && dbPanel ? dbPanel.el : settingsHost).scrollIntoView({ behavior: 'smooth', block: 'start' }),
      onConfirm: () => activate(false),
      onStartNow: () => activate(true),
    }));
  }

  /** Sicherung aktivieren (POST …/confirm-backup) bzw. gleich starten („Jetzt sichern“ bestätigt mit). */
  async function activate(startNow) {
    const unsaved = form?.isDirty() ? settingsHost : dbPanel?.isDirty?.() ? dbPanel.el : null;
    if (unsaved) {
      toast(t('backup.device.unsaved'), { error: true });
      unsaved.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return;
    }
    setupBusy = true;
    renderSetup();
    try {
      if (startNow) {
        await api(`/devices/${id}/commands`, { method: 'POST', json: { type: 'backup_now' }, retries: 0 });
        toast(t('backup.device.activated'));
        await load();
      } else {
        const updated = await api(`/devices/${id}/confirm-backup`, { method: 'POST', retries: 0 });
        device = updated;
        settingsVersion = updated.settingsVersion ?? settingsVersion;
        form?.rebase(updated);
        toast(firstBackupHint(updated));
      }
    } catch (e) {
      toast(e?.message || t('backup.device.activate_failed'), { error: true });
    } finally {
      setupBusy = false;
      renderHead();
      renderStatus();
    }
  }

  // --- Läufe ----------------------------------------------------------------------------
  function renderRuns(runs) {
    if (!runs.length) {
      replaceChildren(runsCard, h('p', { class: 'card-note flush' }, t('backup.device.no_runs')));
      return;
    }
    replaceChildren(runsCard, h('div', { class: 'runs', role: 'table', 'aria-label': t('backup.device.runs_label') },
      ...runs.map((r) => {
        const secs = secondsBetween(r.startedAt, r.finishedAt);
        const sum = describeSummary(r.summary);
        return h('div', { class: 'run-row', role: 'row' },
          h('span', { class: `badge run-${r.status}`, role: 'cell' }, RUN_STATUS_LABELS[r.status] || r.status),
          h('div', { class: 'run-main', role: 'cell' },
            h('div', { class: 'run-when' }, dateTime(parseIso(r.startedAt)), secs !== null ? ` · ${formatDuration(secs)}` : (r.status === 'running' ? ` · ${t('backup.device.running_lc')}` : '')),
            sum ? h('div', { class: 'run-sum' }, sum) : null,
            r.error ? h('div', { class: 'run-error' }, r.error) : null),
          r.snapshotId ? h('code', { class: 'run-snap', title: r.snapshotId, role: 'cell' }, r.snapshotId.slice(0, 8)) : null);
      })));
  }

  // --- Snapshots ------------------------------------------------------------------------
  async function loadSnapshots() {
    try {
      const res = await withUnlock((headers) => api(`/devices/${id}/snapshots`, { headers }), { reason: t('backup.device.browse_reason') });
      snapshots = res.snapshots || [];
      snapShown = SNAP_PAGE;
    } catch (e) {
      if (e instanceof UnlockCancelled) return;
      snapshots = null;
      toast(e?.message || t('backup.device.snapshots_load_failed'), { error: true });
    }
    renderSnapshots();
  }

  function renderSnapshots() {
    if (!snapshots) {
      replaceChildren(snapsCard, h('div', { class: 'lock-box' }, icon('lock', 'login-state-icon'),
        h('div', null, h('h3', { class: 'card-title' }, t('backup.device.protected_title')),
          h('p', { class: 'card-note flush' }, t('backup.device.protected_text'))),
        h('button', { type: 'button', class: 'btn', onclick: loadSnapshots }, icon('key'), h('span', null, isUnlocked() ? t('backup.device.load_snapshots') : t('backup.device.unlock')))));
      return;
    }
    if (!snapshots.length) {
      replaceChildren(snapsCard, h('p', { class: 'card-note flush' }, t('backup.device.no_snapshots')));
      return;
    }
    const kinds = countKinds(snapshots);
    const list = filterByKind(snapshots, snapKind);
    const shown = list.slice(0, snapShown);
    const groups = [];
    for (const s of shown) {
      const day = dateTime(parseIso(s.time)).split(',')[0];
      const last = groups[groups.length - 1];
      if (last && last.day === day) last.items.push(s);
      else groups.push({ day, items: [s] });
    }
    replaceChildren(snapsCard,
      h('div', { class: 'snap-head' }, h('p', { class: 'card-note flush' }, t(canRestore ? 'backup.device.snap_intro' : 'backup.device.snap_intro_norestore', { n: snapshots.length })),
        iconButton('refresh', t('backup.device.reload'), loadSnapshots)),
      kinds.files && kinds.db ? kindFilter(kinds) : null,
      !list.length ? h('p', { class: 'card-note flush' }, t('backup.device.no_snapshots_kind')) : null,
      h('div', { class: 'timeline' }, groups.map((g) => h('div', { class: 'tl-day' },
        h('div', { class: 'tl-date' }, g.day),
        h('div', { class: 'tl-items' }, g.items.map((s) => snapshotRow(s)))))),
      list.length > snapShown ? h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => { snapShown += SNAP_PAGE; renderSnapshots(); } }, t('backup.device.show_older'))) : null);
  }

  /** Umschalter „Alle · Dateien · Datenbanken“ (nur, wenn es beide Arten gibt). */
  function kindFilter(kinds) {
    const opts = [['all', t('backup.device.kind_all'), kinds.files + kinds.db], ['files', t('backup.device.kind_files'), kinds.files], ['db', t('backup.device.kind_db'), kinds.db]];
    return h('div', { class: 'seg', role: 'group', 'aria-label': t('backup.device.kind_label') }, opts.map(([value, label, n]) =>
      h('button', { type: 'button', class: `seg-btn${snapKind === value ? ' on' : ''}`, 'aria-pressed': String(snapKind === value), onclick: () => { snapKind = value; snapShown = SNAP_PAGE; renderSnapshots(); } },
        `${label} `, h('span', { class: 'seg-n' }, number(n)))));
  }

  function snapshotRow(s) {
    const time = dateTime(parseIso(s.time)).split(', ')[1] || '';
    const sum = s.summary || {};
    const facts = [];
    if (Number.isFinite(sum.totalFilesProcessed)) facts.push(t('backup.device.n_files', { n: sum.totalFilesProcessed }));
    if (Number.isFinite(sum.totalBytesProcessed)) facts.push(formatBytes(sum.totalBytesProcessed));
    if (Number.isFinite(sum.dataAdded)) facts.push(t('backup.device.new_size', { size: formatBytes(sum.dataAdded) }));
    const isDb = snapshotKind(s) === 'db';
    const info = isDb ? dbSnapshotInfo(s) : null;
    const target = snapshotRoute(id, s.id, isDb ? dbSnapshotFolder(s) : '/');
    return h('a', { class: 'tl-item', href: routeToUrl(target), onclick: (e) => { e.preventDefault(); ctx.navigate(target); } },
      h('span', { class: 'tl-time' }, time),
      h('span', { class: 'tl-text' },
        isDb
          ? h('span', { class: 'tl-paths', title: (s.paths || []).join('\n') }, h('span', { class: 'badge db-badge' }, t('backup.device.kind_db_one')), info ? `${dumpTitle(info.database)} · ${info.instance}` : t('backup.device.db_dump'))
          : h('span', { class: 'tl-paths', title: (s.paths || []).join('\n') }, (s.paths || []).slice(0, 3).join(', ') || s.hostname || t('backup.device.snapshot'), (s.paths || []).length > 3 ? ` … (+${s.paths.length - 3})` : ''),
        h('span', { class: 'tl-facts' }, facts.join(' · '))),
      h('code', { class: 'run-snap' }, s.shortId || s.id.slice(0, 8)),
      icon('chevronRight', 'device-go'));
  }

  // --- Umbenennen / Entfernen ------------------------------------------------------------
  async function rename() {
    const res = await promptDialog({
      title: t('backup.device.rename_title'), label: t('backup.device.name'), value: device.name, confirm: t('backup.device.rename'),
      validate: (v) => (v.trim() ? (v.trim().length > 100 ? t('backup.device.name_too_long') : null) : t('backup.device.name_empty')),
      action: async (v) => {
        try {
          return await api(`/devices/${id}`, { method: 'PATCH', json: { name: v.trim() }, retries: 0 });
        } catch (e) {
          const f = e instanceof ApiError ? e.extra?.fields : null;
          throw new Error((f && Object.values(f)[0]) || e?.message || t('backup.device.rename_failed'));
        }
      },
    });
    if (res && typeof res === 'object') {
      device = res;
      renderHead();
      toast(t('backup.device.renamed'));
    }
  }

  function remove() {
    const agent = device.type === 'agent';
    const revoked = isRevoked(device); // schon entfernt: es bleibt nur, die Backups zu löschen
    const delBackups = h('input', { type: 'checkbox', id: 'dev-del-backups' });
    delBackups.checked = revoked;
    const confirmBtn = h('button', { type: 'button', class: 'dlg-btn danger', onclick: async () => {
      confirmBtn.disabled = true;
      m.setBusy(true);
      try {
        const del = (headers = {}) => api(`/devices/${id}?deleteBackups=${delBackups.checked}`, { method: 'DELETE', headers, retries: 0 });
        // Backups löschen nur nach Eingabe des Backup-Passworts (Server: 403 backup_locked)
        if (delBackups.checked) await withUnlockIfNeeded(del, { reason: t('backup.device.delete_reason') });
        else await del();
        m.setBusy(false);
        m.close();
        toast(revoked || delBackups.checked ? t('backup.device.deleting_toast', { name: device.name }) : t('backup.device.removed_toast', { name: device.name }));
        ctx.navigate('/geraete');
      } catch (e) {
        m.setBusy(false);
        confirmBtn.disabled = false;
        if (e instanceof UnlockCancelled) return;
        toast(e?.message || t('backup.device.remove_failed'), { error: true });
      }
    } }, revoked ? t('backup.device.delete_backups') : t('backup.device.remove'));
    const m = openModal({
      title: revoked ? t('backup.device.delete_q', { name: device.name }) : t('backup.device.remove_q', { name: device.name }),
      content: [
        h('p', { class: 'dlg-text left' }, revoked
          ? t('backup.device.delete_text')
          : agent
            ? t('backup.device.remove_text_agent')
            : t('backup.device.remove_text_session')),
        agent && !revoked ? h('label', { class: 'check-row', for: 'dev-del-backups' }, delBackups, h('span', null, t('backup.device.also_delete'), h('small', { class: 'field-hint block' }, t('backup.device.also_delete_hint')))) : null,
      ],
      actions: [h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel')), confirmBtn],
    });
  }

  load(true);
  const stop = poll(() => load(), POLL_MS);
  return {
    el,
    destroy() {
      destroyed = true;
      dbPanel?.destroy();
      dumpsPanel?.destroy();
      stop();
    },
  };
}

