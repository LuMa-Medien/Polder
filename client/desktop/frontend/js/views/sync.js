// Synchronisierung: Paare „lokaler Ordner ↔ Ordner in Dateien“ anlegen, beobachten, entfernen.

import { ApiError, call, errorText, get, native, post, seg } from '../api.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { field, openModal } from '../dialogs.js';
import { SYNC_STATE, baseName, describeSyncStats, formatCount, relativeTime } from '../format.js';
import { banner, button, busy, emptyState, pageBody, pageHeader, setChildren, spinner } from '../ui.js';
import { t } from '../i18n/index.js';

/** Pfad eines Cloud-Ordners als Text („/Laptop/Projekte“). */
function remotePathText(path) {
  return '/' + (path || []).map((p) => p.name).join('/');
}

export function syncView(ctx) {
  const syncNow = button(t('sy.syncNow'), { kind: 'tonal', iconName: 'sync', onclick: (e) => run(e.currentTarget) });
  const addBtn = button(t('sy.addFolder'), { iconName: 'add', onclick: () => addDialog() });
  const header = pageHeader(t('sy.title'), t('sy.sub'), [syncNow, addBtn]);
  const list = h('div', { class: 'stack' });
  const note = h('p', { class: 'card-note' }, t('sy.note'));
  const el = h('div', { class: 'view' }, header, pageBody(list, note));

  let folders = []; // GET /v1/sync/folders → folders
  let loaded = false;
  let loadError = '';
  const remoteNames = new Map(); // remoteFolderId → Text | null (fehlt)
  const rows = new Map(); // id → { el, update }
  let destroyed = false;

  async function run(btn) {
    await busy(btn, async () => {
      try {
        await post('/v1/sync/now');
        toast(t('sy.started'));
      } catch (e) {
        toast(errorText(e), { error: true });
      }
    });
  }

  async function load() {
    try {
      const res = await get('/v1/sync/folders');
      if (destroyed) return;
      folders = res.folders || [];
      loadError = '';
    } catch (e) {
      if (destroyed) return;
      loadError = errorText(e);
    }
    loaded = true;
    render();
    for (const f of folders) resolveRemote(f.remoteFolderId);
  }

  async function resolveRemote(id) {
    if (!id || remoteNames.has(id)) return;
    remoteNames.set(id, undefined);
    try {
      const res = await get(`/v1/remote/folders/${seg(id)}`);
      remoteNames.set(id, res.path?.length ? remotePathText(res.path) : res.folder?.name ? `/${res.folder.name}` : '/');
    } catch (e) {
      remoteNames.set(id, e instanceof ApiError && (e.status === 404 || e.status === 422) ? null : undefined);
      if (!(e instanceof ApiError)) remoteNames.delete(id);
    }
    if (!destroyed) rows.get(folders.find((f) => f.remoteFolderId === id)?.id)?.update(ctx.getStatus());
  }

  function statusOf(st, id) {
    return (st?.sync || []).find((s) => s.id === id) || null;
  }

  function render() {
    rows.clear();
    if (!loaded) return setChildren(list, spinner());
    if (loadError) return setChildren(list, banner({ tone: 'bad', title: t('sy.loadFailed'), text: loadError, actions: [button(t('common.retry'), { small: true, onclick: load })] }));
    syncNow.disabled = folders.length === 0;
    if (!folders.length) {
      return setChildren(list, emptyState('sync', t('sy.empty.title'), t('sy.empty.text'), [button(t('sy.addFolder'), { iconName: 'add', onclick: () => addDialog() })]));
    }
    setChildren(list, folders.map((f) => {
      const row = pairRow(f);
      rows.set(f.id, row);
      return row.el;
    }));
    const st = ctx.getStatus();
    for (const f of folders) rows.get(f.id).update(st);
  }

  function pairRow(f) {
    const stateBadge = h('span');
    const remote = h('span', { class: 'mono' });
    const info = h('div', { class: 'pair-info' });
    const currentFile = h('div', { class: 'pair-file mono hidden' });
    const errBox = h('div', { class: 'hidden' });
    const syncOne = button(t('sy.syncOne'), { kind: 'tonal', small: true, iconName: 'sync', onclick: (e) => run(e.currentTarget) });
    const removeBtn = button(t('sy.remove'), { kind: 'text', small: true, iconName: 'remove', onclick: () => remove(f) });
    const rowEl = h('section', { class: 'card pair' },
      h('div', { class: 'pair-head' }, icon('folder', 'pair-icon'),
        h('div', { class: 'pair-paths' },
          h('div', { class: 'pair-local mono', title: f.localPath }, f.localPath),
          h('div', { class: 'pair-remote' }, icon('sync', 'inline-icon'), t('sy.polder'), remote)),
        stateBadge),
      info, currentFile, errBox,
      h('div', { class: 'card-actions' }, syncOne, removeBtn));

    function update(st) {
      const s = statusOf(st, f.id);
      const state = f.paused ? 'paused' : s?.state || 'starting';
      if (f.approved === false) {
        // Paar kommt nur vom Server (z. B. im Web eingetragen): der Agent gleicht es nicht ab
        stateBadge.className = 'badge warn';
        stateBadge.textContent = t('sy.notApproved');
        const rn = remoteNames.get(f.remoteFolderId);
        remote.textContent = rn === undefined ? '…' : rn === null ? t('sy.gone') : rn;
        info.textContent = '';
        currentFile.classList.add('hidden');
        syncOne.disabled = true;
        setChildren(errBox, banner({ tone: 'warn', title: t('sy.notHere.title'), text: t('sy.notHere.text') }));
        errBox.classList.remove('hidden');
        return;
      }
      const meta = SYNC_STATE[state] || { label: state, tone: 'neutral' };
      stateBadge.className = `badge ${meta.tone}`;
      stateBadge.textContent = meta.label;
      const name = remoteNames.get(f.remoteFolderId);
      remote.textContent = name === undefined ? '…' : name === null ? t('sy.gone') : name;
      const parts = [];
      if (s?.lastSyncAt) parts.push(t('sy.lastSync', { when: relativeTime(s.lastSyncAt) }));
      if (s) parts.push(t('sy.entries', { n: formatCount(s.trackedItems ?? 0) }));
      if (s?.pending) parts.push(t('sy.waiting', { n: formatCount(s.pending) }));
      if (s?.conflicts) parts.push(t('sy.conflictCopies', { n: formatCount(s.conflicts) }));
      const stats = describeSyncStats(s?.lastStats);
      if (stats) parts.push(t('sy.lastRun', { stats }));
      info.textContent = parts.join(' · ');
      currentFile.textContent = s?.currentFile || '';
      currentFile.classList.toggle('hidden', !s?.currentFile || state !== 'syncing');
      const msgs = [];
      if (s?.lastError) msgs.push(s.lastError);
      for (const w of s?.lastStats?.warnings || []) msgs.push(w);
      if (msgs.length) {
        setChildren(errBox, banner({ tone: s?.lastError ? 'bad' : 'warn', title: s?.lastError ? t('common.error') : t('sy.notes'), text: msgs.slice(0, 5).join('\n') }));
        errBox.classList.remove('hidden');
      } else {
        errBox.classList.add('hidden');
      }
    }
    return { el: rowEl, update };
  }

  async function remove(f) {
    const ok = await confirmDialog({
      title: t('sy.stop.title'),
      text: t('sy.stop.text', { name: baseName(f.localPath) }),
      confirm: t('sy.remove'), danger: true,
    });
    if (!ok) return;
    try {
      await call('DELETE', `/v1/sync/folders/${seg(f.id)}`);
      toast(t('sy.removed'));
      await load();
      ctx.refresh();
    } catch (e) {
      toast(errorText(e), { error: true });
    }
  }

  // ---------- Hinzufügen
  function addDialog() {
    const S = { local: '', mode: 'pick', remoteId: '', remoteText: '', remotePath: '' };
    const localText = h('div', { class: 'target-path mono' }, t('sy.noneChosen'));
    const pickLocal = button(t('sy.chooseFolder'), { kind: 'tonal', iconName: 'folderOpen', onclick: async () => {
      try {
        const dir = await native.pickFolder(t('sy.pickLocalTitle'), S.local);
        if (!dir) return;
        S.local = dir;
        localText.textContent = dir;
        if (!S.remotePath) S.remotePath = `/Sync/${baseName(dir)}`;
        pathInput.value = S.remotePath;
        sync();
      } catch (e) { toast(errorText(e), { error: true }); }
    } });
    const remoteText = h('div', { class: 'target-path mono' }, t('sy.noneChosen'));
    const pickRemote = button(t('sy.chooseFolder'), { kind: 'tonal', iconName: 'folderOpen', onclick: async () => {
      const r = await pickRemoteFolder();
      if (!r) return;
      S.remoteId = r.id;
      S.remoteText = r.text;
      remoteText.textContent = r.text;
      sync();
    } });
    const pathInput = h('input', { type: 'text', class: 'field-input mono', placeholder: '/Sync/Mein Ordner', 'aria-label': t('sy.pathLabel'), oninput: () => { S.remotePath = pathInput.value; sync(); } });
    const pathField = field(t('sy.pathField'), pathInput, t('sy.pathHint'));
    const error = h('div', { class: 'field-error hidden', role: 'alert' });

    const modeBtn = (value, title, text) => h('button', { type: 'button', role: 'radio', 'aria-checked': 'false', class: 'choice', 'data-mode': value, onclick: () => { S.mode = value; sync(); } },
      icon('radioOff', 'choice-icon'), h('span', { class: 'choice-text' }, h('span', { class: 'choice-title' }, title), h('span', { class: 'choice-sub' }, text)));
    const pickMode = modeBtn('pick', t('sy.mode.pick'), t('sy.mode.pickSub'));
    const pathMode = modeBtn('path', t('sy.mode.path'), t('sy.mode.pathSub'));
    const remoteSection = h('div', { class: 'remote-pick' });
    const add = h('button', { type: 'button', class: 'dlg-btn', onclick: submit }, t('sy.add'));

    function sync() {
      for (const b of [pickMode, pathMode]) {
        const on = b.dataset.mode === S.mode;
        b.classList.toggle('selected', on);
        b.setAttribute('aria-checked', String(on));
        setChildren(b, icon(on ? 'radioOn' : 'radioOff', 'choice-icon'), ...[...b.querySelectorAll('.choice-text')]);
      }
      setChildren(remoteSection, S.mode === 'pick' ? h('div', { class: 'target-row' }, remoteText, pickRemote) : pathField);
      add.disabled = !S.local || (S.mode === 'pick' ? !S.remoteId : !S.remotePath.trim().startsWith('/'));
    }

    const content = h('div', { class: 'add-sync' },
      h('div', { class: 'dlg-sub' }, t('sy.step1')),
      h('div', { class: 'target-row' }, localText, pickLocal),
      h('div', { class: 'dlg-sub' }, t('sy.step2')),
      h('div', { class: 'choice-list' }, pickMode, pathMode),
      remoteSection, error,
      h('p', { class: 'card-note' }, t('sy.firstSyncNote')));
    const cancel = h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel'));
    const m = openModal({ title: t('sy.addTitle'), content, wide: true, actions: [cancel, add] });
    sync();

    async function submit() {
      error.classList.add('hidden');
      add.disabled = true;
      m.setBusy(true);
      try {
        const body = { localPath: S.local, ...(S.mode === 'pick' ? { remoteFolderId: S.remoteId } : { remotePath: S.remotePath.trim() }) };
        await post('/v1/sync/folders', body);
        m.setBusy(false);
        m.close();
        toast(t('sy.added'));
        await load();
        ctx.refresh();
      } catch (e) {
        m.setBusy(false);
        add.disabled = false;
        error.textContent = errorText(e);
        error.classList.remove('hidden');
      }
    }
  }

  function update() {
    const st = ctx.getStatus();
    if (!loaded) return;
    // Wurde die Liste anderswo geändert (z. B. im Web), neu laden
    const ids = (st?.sync || []).map((s) => s.id).sort().join(',');
    const have = folders.map((f) => f.id).sort().join(',');
    if (ids !== have && !reloading) {
      reloading = true;
      load().finally(() => { reloading = false; });
      return;
    }
    for (const f of folders) rows.get(f.id)?.update(st);
  }
  let reloading = false;

  load();
  return { el, update, destroy: () => { destroyed = true; } };
}

/** Ordnerauswahl in „Dateien“ (nur Ordner). @returns {Promise<{id: string, text: string}|null>} */
function pickRemoteFolder() {
  return new Promise((resolve) => {
    let result = null;
    const crumbs = h('div', { class: 'crumbs' });
    const listEl = h('div', { class: 'pick-list' });
    const choose = h('button', { type: 'button', class: 'dlg-btn', disabled: true }, t('sy.pick.useThis'));
    const cancel = h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel'));
    const m = openModal({ title: t('sy.pick.title'), content: h('div', null, crumbs, listEl), actions: [cancel, choose], onClose: () => resolve(result) });
    let current = null;

    async function open(id) {
      setChildren(listEl, spinner());
      choose.disabled = true;
      try {
        const res = await get(`/v1/remote/folders/${seg(id || 'root')}`);
        current = res.folder ? { id: res.folder.id, text: remotePathText(res.path) } : null;
        choose.disabled = !current;
        setChildren(crumbs,
          h('button', { type: 'button', class: 'crumb', onclick: () => open('root') }, t('sy.pick.files')),
          (res.path || []).flatMap((p, i, arr) => [icon('chevronRight', 'crumb-sep'), i === arr.length - 1 ? h('span', { class: 'crumb current' }, p.name) : h('button', { type: 'button', class: 'crumb', onclick: () => open(p.id) }, p.name)]));
        const items = res.items || [];
        setChildren(listEl, items.length ? items.map((it) => h('button', { type: 'button', class: 'pick-item', onclick: () => open(it.id) }, icon('folder', 'inline-icon'), it.name)) : [h('p', { class: 'muted pad' }, t('sy.pick.none'))]);
      } catch (e) {
        setChildren(listEl, banner({ tone: 'bad', title: t('sy.pick.failed'), text: errorText(e), actions: [button(t('common.retry'), { small: true, onclick: () => open(current?.id || 'root') })] }));
      }
    }
    choose.addEventListener('click', () => {
      result = current;
      m.close();
    });
    open('root');
  });
}

