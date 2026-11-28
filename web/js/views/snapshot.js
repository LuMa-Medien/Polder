// Snapshot-Browser: Ordner eines gespeicherten Stands durchklicken, Dateien herunterladen,
// Ordner (oder den ganzen Stand) als ZIP, Versionen einer Datei über alle Stände. Verlangt das Entsperr-Token des Backup-Passworts
// (X-Backup-Unlock); fehlt es oder ist es abgelaufen, fragt die Seite das Passwort ab.
//
// Schnelles Durchsuchen (docs/API.md „Ordnerbaum-Zwischenspeicher“): `ls` mit depth=2, bekannte Unterordner
// erscheinen sofort (ohne Ladeanzeige), die nächste Ebene des sichtbaren Ordners wird im Hintergrund vorausgeladen
// (backuptree.js). Alles nur im Arbeitsspeicher; verworfen beim Sperren, Abmelden, Ablauf der Freischaltung und
// beim Verlassen des Backup-Browsers (forgetBackupBrowser).

import { api, ApiError } from '../api.js';
import { BackupTreeCache, lsUrl, TreePrefetcher } from '../backuptree.js';
import { deletedNote, parentOf, versionDetails, versionSpan, versionsUrl } from '../backupversions.js';
import { dateTime, parseIso } from '../dates.js';
import { openModal, replaceChildren } from '../dialogs.js';
import { h, icon, iconButton, toast } from '../dom.js';
import { DB_ROOT, snapshotKind } from '../dbdumps.js';
import { downloadSnapshotPath } from '../filedl.js';
import { formatBytes } from '../fmt.js';
import { t } from '../i18n.js';
import { sortNodes } from '../names.js';
import { deviceRoute, parentSnapshotPath, routeToUrl, snapshotCrumbs, snapshotRoute } from '../routes.js';
import { uiAbilities } from '../perms.js';
import { clearUnlock, onLock, touchUnlock, UnlockCancelled, unlockHeaders, unlockToken, withUnlock } from '../unlock.js';

const snapCache = new Map(); // „Gerät/Snapshot“ → Snapshot-Objekt (für den Titel)
const tree = new BackupTreeCache();
let current = { id: null, snapshotId: null }; // Stand, für den der Baum gerade gilt (Hintergrund-Anfragen)
const prefetcher = new TreePrefetcher(tree, async (path, signal) => {
  const { id, snapshotId } = current;
  try {
    const res = await api(lsUrl(id, snapshotId, path), { headers: unlockHeaders(), signal, retries: 0 });
    touchUnlock();
    return res;
  } catch (e) {
    if (e instanceof ApiError && e.code === 'backup_locked') clearUnlock(); // Hintergrund: kein Passwortdialog
    throw e;
  }
});

/** Zwischengespeicherte Backup-Inhalte verwerfen und Vorausladen beenden (Sperren, Abmelden, Bereich verlassen). */
export function forgetBackupBrowser() {
  prefetcher.stop();
  tree.clear();
  snapCache.clear();
  current = { id: null, snapshotId: null };
}

onLock(forgetBackupBrowser);

export function snapshotView(ctx, { id, snapshotId, path }) {
  const canRestore = uiAbilities(ctx.session?.user).backupRestore; // ohne „Wiederherstellen“ nur ansehen, nichts herunterladen
  const titleEl = h('h1', { class: 'tb-title' }, t('backup.snap.title'));
  const subEl = h('div', { class: 'tb-sub' });
  const crumbsEl = h('nav', { class: 'crumbs', 'aria-label': t('backup.snap.path_label') });
  const filter = h('input', { type: 'search', class: 'tb-search-input', placeholder: t('backup.snap.filter'), 'aria-label': t('backup.snap.filter'), autocomplete: 'off' });
  const content = h('div', { class: 'snap-content' });
  const dbNote = h('div', { class: 'view-note hidden' }, icon('lock'), h('span', null, t('backup.snap.db_note')));
  const zipBtn = h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => dl({ name: path === '/' ? t('backup.snap.backup') : path.split('/').pop(), path, type: 'dir' }) }, icon('zip'), h('span', null, path === '/' ? t('backup.snap.zip_all') : t('backup.snap.zip_folder')));
  const el = h('section', { class: 'view settings snapshot-view' },
    h('header', { class: 'toolbar' }, iconButton('back', path === '/' ? t('backup.snap.back_device') : t('backup.snap.up'), () => ctx.navigate(path === '/' ? deviceRoute(id) : snapshotRoute(id, snapshotId, parentSnapshotPath(path))), 'tb-back'),
      h('div', { class: 'tb-titles' }, titleEl, subEl), h('form', { class: 'tb-search', role: 'search', onsubmit: (e) => e.preventDefault() }, icon('search'), filter), h('div', { class: 'tb-actions' }, canRestore ? zipBtn : null)),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body wide' }, crumbsEl, dbNote, content)));
  let entries = [];
  let destroyed = false;
  const key = `${id}/${snapshotId}`;
  const owner = {}; // kennzeichnet das Vorausladen dieser Ansicht

  function renderCrumbs() {
    replaceChildren(crumbsEl);
    const parts = [{ name: t('backup.device.title'), to: deviceRoute(id) }, ...snapshotCrumbs(path).map((c, i) => ({ name: i === 0 ? t('backup.snap.crumb_version') : c.name, to: snapshotRoute(id, snapshotId, c.path), last: c.path === path }))];
    parts.forEach((p, i) => {
      if (p.last) crumbsEl.append(h('span', { class: 'crumb current', 'aria-current': 'page' }, p.name));
      else crumbsEl.append(h('a', { class: 'crumb', href: routeToUrl(p.to), onclick: (e) => { e.preventDefault(); ctx.navigate(p.to); } }, p.name), i < parts.length - 1 ? icon('chevronRight', 'crumb-sep') : null);
    });
  }

  async function dl(entry) {
    try {
      await downloadSnapshotPath(id, snapshotId, entry);
      toast(entry.type === 'dir' ? t('backup.snap.zip_downloading') : t('backup.dbdumps.download_started'));
    } catch (e) {
      if (e instanceof UnlockCancelled) return;
      toast(e?.message || t('backup.dbdumps.download_failed'), { error: true });
    }
  }

  function render() {
    const q = filter.value.trim().toLowerCase();
    const mapped = entries.map((e) => ({ kind: e.type === 'dir' ? 'folder' : 'file', name: e.name, size: e.size ?? 0, modifiedAt: e.mtime, raw: e }));
    const shown = sortNodes(mapped, 'name', 'asc').filter((n) => !q || n.name.toLowerCase().includes(q));
    if (!shown.length) {
      replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('folder', 'empty-icon'), h('div', { class: 'empty-title' }, q ? t('backup.snap.no_hits') : t('backup.snap.empty_folder'))));
      return;
    }
    replaceChildren(content, h('div', { class: 'snap-list', role: 'table', 'aria-label': t('backup.snap.folder_content') },
      h('div', { class: 'snap-row head', role: 'row' }, h('span', { role: 'columnheader' }, t('backup.dbtree.col_name')), h('span', { role: 'columnheader' }, t('backup.snap.col_changed')), h('span', { role: 'columnheader' }, t('backup.dbtree.col_size')), h('span')),
      ...shown.map((n) => {
        const e = n.raw;
        const isDir = e.type === 'dir';
        const name = isDir
          ? h('a', { class: 'snap-name', href: routeToUrl(snapshotRoute(id, snapshotId, e.path)), onclick: (ev) => { ev.preventDefault(); ctx.navigate(snapshotRoute(id, snapshotId, e.path)); } }, icon('folder', 'snap-icon'), h('span', null, e.name))
          : h('span', { class: 'snap-name' }, icon('file', 'snap-icon'), h('span', null, e.name), e.type === 'symlink' ? h('small', { class: 'field-hint' }, ` (${t('backup.snap.symlink')})`) : null);
        return h('div', { class: 'snap-row', role: 'row' }, name,
          h('span', { role: 'cell' }, e.mtime ? dateTime(parseIso(e.mtime)) : '–'),
          h('span', { role: 'cell' }, isDir ? '' : formatBytes(e.size ?? 0)),
          e.type === 'symlink' ? h('span') : h('span', { class: 'snap-actions', role: 'cell' },
            isDir ? null : iconButton('history', t('backup.snap.versions_of', { name: e.name }), () => backupVersionsDialog(ctx, id, e)),
            canRestore ? iconButton('download', t(isDir ? 'backup.snap.download_zip' : 'backup.snap.download', { name: e.name }), () => dl(e)) : null));
      })));
  }

  function show(list) {
    entries = list;
    const s = snapCache.get(key);
    const isDb = s ? snapshotKind(s) === 'db' : path === DB_ROOT || path.startsWith(`${DB_ROOT}/`);
    dbNote.classList.toggle('hidden', !isDb);
    titleEl.textContent = s ? t(isDb ? 'backup.snap.title_db' : 'backup.snap.title_version', { when: dateTime(parseIso(s.time)) }) : t('backup.snap.title_short', { id: snapshotId.slice(0, 8) });
    subEl.textContent = `${path} · ${t('backup.snap.entries', { n: entries.length })}${s?.hostname ? ` · ${s.hostname}` : ''}`;
    document.title = `${titleEl.textContent} – Polder`;
    render();
    // Nächste Ebene in Anzeigereihenfolge vorausladen (nur bei cached: true, höchstens 2 gleichzeitig)
    const dirs = sortNodes(entries.filter((e) => e.type === 'dir').map((e) => ({ kind: 'folder', name: e.name, raw: e })), 'name', 'asc').map((n) => n.raw.path);
    prefetcher.schedule(tree.scope, tree.prefetchTargets(dirs), owner);
  }

  async function load() {
    renderCrumbs();
    current = { id, snapshotId };
    const scope = tree.bind(id, snapshotId, unlockToken());
    if (prefetcher.scope !== scope) prefetcher.stop(); // anderer Stand oder neue Freischaltung: alte Anfragen enden
    const known = scope ? tree.get(path) : null;
    if (known) {
      show(known); // bereits bekannt: sofort, ohne Ladeanzeige
      return;
    }
    const pending = scope ? prefetcher.claim(path, scope) : null; // wird gerade vorausgeladen: auf diese Anfrage warten
    replaceChildren(content, h('div', { class: 'grid-empty static' }, h('div', { class: 'spinner' })));
    try {
      let list = null;
      if (pending) {
        try {
          list = await pending;
        } catch {
          list = null; // abgebrochen oder fehlgeschlagen: normal laden
        }
      }
      if (!list) {
        const res = await withUnlock(async (headers) => {
          const ls = await api(lsUrl(id, snapshotId, path), { headers });
          if (!snapCache.has(key)) {
            try {
              const snaps = (await api(`/devices/${id}/snapshots`, { headers })).snapshots || [];
              for (const s of snaps) snapCache.set(`${id}/${s.id}`, s);
            } catch {
              /* Titel fällt auf die Kurz-ID zurück */
            }
          }
          return ls;
        });
        if (destroyed) return;
        list = tree.ingest(tree.bind(id, snapshotId, unlockToken()), path, res);
      }
      if (destroyed) return;
      show(list);
    } catch (e) {
      if (destroyed) return;
      const cancelled = e instanceof UnlockCancelled;
      const gone = e instanceof ApiError && e.status === 404;
      replaceChildren(content, h('div', { class: 'grid-empty static' }, icon(cancelled ? 'lock' : 'warning', 'empty-icon'),
        h('div', { class: 'empty-title' }, cancelled ? t('backup.device.protected_title') : gone ? t('backup.snap.not_found') : t('backup.snap.load_failed')),
        h('div', { class: 'empty-text' }, cancelled ? t('backup.snap.password_needed') : gone ? t('backup.snap.path_missing') : (e?.message || '')),
        h('div', { class: 'empty-actions' },
          h('button', { type: 'button', class: 'btn', onclick: () => (gone ? ctx.navigate(snapshotRoute(id, snapshotId, '/')) : load()) }, cancelled ? t('backup.snap.enter_password') : gone ? t('backup.snap.to_start') : t('common.retry')),
          h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.navigate(deviceRoute(id)) }, t('backup.snap.to_device')))));
    }
  }

  filter.addEventListener('input', render);
  load();
  return { el, destroy() { destroyed = true; prefetcher.cancel(owner); } };
}

/**
 * Versionen einer Datei über alle Datei-Stände des Geräts (wie die Dateiversionen unter „Dateien“): je Eintrag
 * Herunterladen und „Stand öffnen“ (Ordner der Datei in diesem Stand). Wiederherstellen gibt es im Web für
 * Backups nicht – heruntergeladen wird die Datei.
 */
export function backupVersionsDialog(ctx, deviceId, entry) {
  const listEl = h('div', { class: 'ver-list' }, h('div', { class: 'spinner' }));
  const noteEl = h('div', { class: 'view-note hidden' });
  const m = openModal({
    title: t('backup.snap.versions_title', { name: entry.name }), wide: true,
    content: [noteEl, listEl, h('p', { class: 'field-hint' }, t('backup.snap.versions_hint'))],
    actions: [h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => m.close() }, t('common.close'))],
  });

  async function load() {
    let res;
    try {
      res = await withUnlock((headers) => api(versionsUrl(deviceId, entry.path), { headers }));
    } catch (e) {
      if (e instanceof UnlockCancelled) return m.close();
      const gone = e instanceof ApiError && e.status === 404;
      replaceChildren(listEl, h('div', { class: 'field-error' }, gone ? t('backup.snap.no_version_found') : (e?.message || t('backup.snap.versions_load_failed'))));
      return;
    }
    const note = deletedNote(res);
    if (note) {
      replaceChildren(noteEl, icon('info'), h('span', null, note));
      noteEl.classList.remove('hidden');
    }
    const versions = res.versions || [];
    replaceChildren(listEl);
    for (const v of versions) {
      listEl.append(h('div', { class: `ver-row${v.current ? ' current' : ''}` },
        h('div', { class: 'ver-main' },
          h('div', { class: 'ver-title' }, versionSpan(v), v.current ? h('span', { class: 'badge ok' }, t('backup.snap.current')) : null),
          h('div', { class: 'ver-sub' }, versionDetails(v))),
        iconButton('folder', t('backup.snap.open_folder'), () => { m.close(); ctx.navigate(snapshotRoute(deviceId, v.snapshotId, parentOf(entry.path))); }),
        !uiAbilities(ctx.session?.user).backupRestore ? null : iconButton('download', t('backup.snap.download_version'), async () => {
          try {
            await downloadSnapshotPath(deviceId, v.snapshotId, { name: entry.name, path: entry.path, type: 'file' });
            toast(t('backup.dbdumps.download_started'));
          } catch (e) {
            if (!(e instanceof UnlockCancelled)) toast(e?.message || t('backup.dbdumps.download_failed'), { error: true });
          }
        })));
    }
    if (res.truncated) listEl.append(h('div', { class: 'card-note' }, t('backup.snap.newest_shown', { n: versions.length })));
    if (!versions.length) listEl.append(h('div', { class: 'card-note' }, t('backup.snap.no_versions')));
  }
  load();
  return m;
}
