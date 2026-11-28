// Wiederherstellen: Backup-Passwort → Gerät → Zeitpunkt → Dateien/Ordner → Ziel → Start → Fortschritt.

import { ApiError, ServiceUnavailable, errorText, get, native, post, seg } from '../api.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { closeAction, field, openModal } from '../dialogs.js';
import { RESTORE_STATE, countdown, describeRestoreProgress, formatBytes, formatClock, formatDateTime, formatLongDate, plural, relativeTime } from '../format.js';
import * as model from '../restore-model.js';
import { deletedNote, versionDetails, versionSpan } from '../history-model.js';
import { t, tn } from '../i18n/index.js';
import { badge, banner, button, busy, card, emptyState, pageBody, pageHeader, progressBar, setChildren, spinner } from '../ui.js';

export function restoreView(ctx) {
  const lockBtn = button(t('rs.lock'), { kind: 'tonal', small: true, iconName: 'lock', onclick: () => lock() });
  const chip = h('span', { class: 'chip hidden' });
  const header = pageHeader(t('rs.title'), t('rs.sub'), [chip, lockBtn]);
  lockBtn.classList.add('hidden');
  const content = h('div', { class: 'stack' });
  const el = h('div', { class: 'view' }, header, pageBody(content));

  let unlocked = false;
  let unlockedUntil = null;
  let wizard = null;
  let tickTimer = null;
  let destroyed = false;

  const history = restoreHistory(ctx);

  function showLocked() {
    wizard = null;
    setChildren(content, unlockCard(), history.el);
  }

  function showWizard() {
    wizard = restoreWizard(ctx, { onLocked: () => { unlocked = false; ctx.refresh(); render(); } });
    setChildren(content, wizard.el, history.el);
  }

  function render() {
    chip.classList.toggle('hidden', !unlocked);
    lockBtn.classList.toggle('hidden', !unlocked);
    if (unlocked) showWizard();
    else showLocked();
    updateChip();
  }

  function updateChip() {
    if (unlocked && unlockedUntil) {
      chip.textContent = t('rs.unlockedChip', { time: countdown(unlockedUntil) });
    }
  }

  async function lock() {
    try {
      await post('/v1/backup/lock');
    } catch (e) {
      toast(errorText(e), { error: true });
    }
    unlocked = false;
    ctx.refresh();
    render();
  }

  function unlockCard() {
    const input = h('input', { type: 'password', class: 'field-input', autocomplete: 'current-password', spellcheck: 'false', 'aria-label': t('rs.password') });
    const f = field(t('rs.password'), input);
    const note = h('div', { class: 'hidden' });
    const submit = button(t('rs.unlock'), { iconName: 'lockOpen', type: 'submit' });
    const form = h('form', { class: 'unlock-form', onsubmit: async (e) => {
      e.preventDefault();
      if (!input.value) return f.setError(t('rs.enterPassword'));
      f.setError('');
      note.classList.add('hidden');
      await busy(submit, async () => {
        try {
          await post('/v1/backup/unlock', { password: input.value });
          input.value = '';
          unlocked = true;
          unlockedUntil = new Date(Date.now() + 15 * 60_000).toISOString();
          ctx.refresh();
          render();
        } catch (err) {
          if (err instanceof ApiError && err.code === 'wrong_password') f.setError(t('rs.wrongPassword'));
          else if (err instanceof ApiError && err.code === 'rate_limited') f.setError(t('api.rateLimited', { n: Math.max(1, Math.ceil((err.retryAfter || 60) / 60)) }));
          else if (err instanceof ApiError && err.status === 422) {
            f.setError(err.message);
            setChildren(note, button(t('rs.setInWeb'), { kind: 'text', small: true, iconName: 'openNew', onclick: () => {
              const base = ctx.getStatus()?.serverUrl;
              if (base) native.openUrl(`${base.replace(/\/+$/, '')}/#/einstellungen`).catch(() => {});
            } }));
            note.classList.remove('hidden');
          } else f.setError(errorText(err));
          input.select();
        }
      });
    } },
    f, note, h('div', { class: 'card-actions' }, submit));
    return card(null,
      h('div', { class: 'unlock' },
        icon('lock', 'unlock-icon'),
        h('h2', null, t('rs.lockedTitle')),
        h('p', { class: 'lead' }, t('rs.lockedLead')),
        form));
  }

  function update(state) {
    const st = ctx.getStatus();
    if (!st) return;
    const nowUnlocked = !!st.backupUnlocked;
    unlockedUntil = st.backupUnlockedUntil || unlockedUntil;
    if (nowUnlocked !== unlocked) {
      const was = unlocked;
      unlocked = nowUnlocked;
      if (was && !unlocked) toast(t('rs.relocked'));
      render();
    }
    history.update(st);
  }

  // Anfangszustand
  const st0 = ctx.getStatus();
  unlocked = !!st0?.backupUnlocked;
  unlockedUntil = st0?.backupUnlockedUntil || null;
  render();
  history.update(st0 || {});
  tickTimer = setInterval(updateChip, 1000);

  return { el, update, destroy: () => { destroyed = true; clearInterval(tickTimer); wizard?.destroy?.(); history.destroy(); void destroyed; } };
}

// --- Assistent -------------------------------------------------------------------------------------

function restoreWizard(ctx, { onLocked }) {
  const S = {
    devices: [], currentDeviceId: '', device: null,
    snapshots: [], snapshot: null, month: null, day: '',
    path: '/', entries: [], filter: '', selection: new model.Selection(),
    mode: 'folder', target: '', overwrite: 'if-changed',
  };
  const caches = new Map(); // "<snapshot>|<pfad>" → Einträge
  let gen = 0; // verwirft veraltete Antworten

  const step1 = h('section', { class: 'card step' });
  const step2 = h('section', { class: 'card step' });
  const step3 = h('section', { class: 'card step' });
  const step4 = h('section', { class: 'card step' });
  const el = h('div', { class: 'stack' }, step1, step2, step3, step4);

  const locked = (e) => {
    if (e instanceof ApiError && e.code === 'backup_locked') {
      onLocked();
      return true;
    }
    return false;
  };
  const fail = (e) => {
    if (locked(e) || e instanceof ServiceUnavailable) return;
    toast(errorText(e), { error: true });
  };

  const platform = () => S.device?.platform || '';

  // ---------- 1 Gerät
  function renderStep1(loading = false, error = '') {
    const body = [];
    if (loading) body.push(spinner(t('rs.loadingDevices')));
    else if (error) body.push(banner({ tone: 'bad', title: t('rs.devicesFailed'), text: error, actions: [button(t('common.retry'), { small: true, onclick: loadDevices })] }));
    else if (S.devices.length === 0) body.push(emptyState('devices', t('rs.noBackups.title'), t('rs.noBackups.text')));
    else {
      body.push(h('div', { class: 'choice-list', role: 'radiogroup', 'aria-label': t('rs.device') }, S.devices.map((d) => {
        const selected = S.device?.id === d.id;
        const sub = [
          { windows: 'Windows', macos: 'macOS', linux: 'Linux' }[d.platform] || d.platform,
          d.backup?.lastSuccessAt ? t('rs.lastBackup', { when: relativeTime(d.backup.lastSuccessAt) }) : d.restorable ? '' : t('rs.noBackupYet'),
          d.backup?.snapshotCount ? plural(d.backup.snapshotCount, 'unit.snapshot') : '',
        ].filter(Boolean).join(' · ');
        return h('button', { type: 'button', role: 'radio', 'aria-checked': String(selected), disabled: !d.restorable, class: `choice${selected ? ' selected' : ''}`, onclick: () => selectDevice(d) },
          icon(d.kind === 'server' ? 'server' : 'computer', 'choice-icon'),
          h('span', { class: 'choice-text' }, h('span', { class: 'choice-title' }, d.name, d.current ? badge(t('rs.thisDevice'), 'info') : null, d.revokedAt ? badge(t('rs.removed'), 'neutral') : null), h('span', { class: 'choice-sub' }, sub)),
          selected ? icon('check', 'choice-check') : null);
      })));
    }
    setChildren(step1, stepHead(1, t('rs.step1'), t('rs.step1Sub')), body);
  }

  async function loadDevices() {
    renderStep1(true);
    try {
      const res = await get('/v1/devices');
      S.currentDeviceId = res.currentDeviceId || '';
      S.devices = model.sortDevices(res.devices, S.currentDeviceId);
      const first = S.devices.find((d) => d.current && d.restorable) || S.devices.find((d) => d.restorable);
      renderStep1();
      if (first) await selectDevice(first);
      else renderRest();
    } catch (e) {
      if (locked(e)) return;
      renderStep1(false, errorText(e));
    }
  }

  async function selectDevice(d) {
    if (S.device?.id === d.id && S.snapshots.length) return;
    S.device = d;
    S.snapshots = [];
    S.snapshot = null;
    S.selection.clear();
    S.path = '/';
    S.entries = [];
    renderStep1();
    renderStep2(true);
    renderStep3();
    renderStep4();
    const g = ++gen;
    try {
      const res = await get(`/v1/devices/${seg(d.id)}/snapshots`);
      if (g !== gen) return;
      S.snapshots = model.sortSnapshots(res.snapshots);
      if (S.snapshots.length) {
        S.month = model.monthOf(model.dayKey(S.snapshots[0].time));
        await selectSnapshot(S.snapshots[0], true);
      } else {
        renderStep2();
      }
    } catch (e) {
      if (g !== gen) return;
      if (locked(e)) return;
      renderStep2(false, errorText(e));
    }
  }

  // ---------- 2 Zeitpunkt
  function renderStep2(loading = false, error = '') {
    const head = stepHead(2, t('rs.step2'), t('rs.step2Sub'));
    if (!S.device) return setChildren(step2, head, h('p', { class: 'muted' }, t('rs.chooseDeviceFirst')));
    if (loading) return setChildren(step2, head, spinner(t('rs.loadingSnapshots')));
    if (error) return setChildren(step2, head, banner({ tone: 'bad', title: t('rs.snapshotsFailed'), text: error, actions: [button(t('common.retry'), { small: true, onclick: () => { S.device && selectDevice({ ...S.device, id: S.device.id }); } })] }));
    if (!S.snapshots.length) return setChildren(step2, head, emptyState('history', t('rs.noSnapshots.title'), t('rs.noSnapshots.text')));

    const byDay = model.groupByDay(S.snapshots);
    const days = new Set(byDay.keys());
    const m = S.month || model.monthOf([...days][0]);
    const weeks = model.buildMonth(m.year, m.month0, days);
    const cal = h('div', { class: 'cal' },
      h('div', { class: 'cal-head' },
        h('button', { type: 'button', class: 'icon-btn', title: t('rs.prevMonth'), 'aria-label': t('rs.prevMonth'), onclick: () => { S.month = model.shiftMonth(m, -1); renderStep2(); } }, icon('chevronLeft')),
        h('div', { class: 'cal-title' }, model.monthTitle(m.year, m.month0)),
        h('button', { type: 'button', class: 'icon-btn', title: t('rs.nextMonth'), 'aria-label': t('rs.nextMonth'), onclick: () => { S.month = model.shiftMonth(m, 1); renderStep2(); } }, icon('chevronRight'))),
      h('div', { class: 'cal-grid cal-dow' }, ['mo', 'tu', 'we', 'th', 'fr', 'sa', 'su'].map((d) => h('span', null, t(`rs.dow.${d}`)))),
      h('div', { class: 'cal-grid' }, weeks.flat().map((c) => h('button', {
        type: 'button', disabled: !c.has, class: `cal-day${c.inMonth ? '' : ' other'}${c.has ? ' has' : ''}${c.key === S.day ? ' selected' : ''}`,
        'aria-label': c.has ? t('rs.dayLabel', { day: c.key, n: byDay.get(c.key).length }) : c.key,
        onclick: () => { S.day = c.key; const first = byDay.get(c.key)[0]; selectSnapshot(first); },
      }, String(c.day)))));

    const list = byDay.get(S.day) || [];
    const dayList = h('div', { class: 'choice-list snap-list', role: 'radiogroup', 'aria-label': t('rs.snapshotLabel') }, list.length ? list.map((s) => {
      const selected = S.snapshot?.id === s.id;
      const sum = s.summary;
      const sub = [sum?.totalFilesProcessed ? plural(sum.totalFilesProcessed, 'unit.file') : '', sum?.totalBytesProcessed ? formatBytes(sum.totalBytesProcessed) : '', s.shortId].filter(Boolean).join(' · ');
      return h('button', { type: 'button', role: 'radio', 'aria-checked': String(selected), class: `choice compact${selected ? ' selected' : ''}`, onclick: () => selectSnapshot(s) },
        icon('history', 'choice-icon'),
        h('span', { class: 'choice-text' }, h('span', { class: 'choice-title' }, t('rs.clock', { time: formatClock(s.time) })), h('span', { class: 'choice-sub' }, sub)),
        selected ? icon('check', 'choice-check') : null);
    }) : [h('p', { class: 'muted' }, t('rs.pickDay'))]);

    setChildren(step2, head, h('div', { class: 'snap-layout' }, cal, h('div', null, h('div', { class: 'snap-day' }, S.day ? formatLongDate(`${S.day}T12:00:00`) : ''), dayList)),
      h('p', { class: 'card-note' }, t('rs.newest', { count: plural(S.snapshots.length, 'unit.snapshot'), when: formatDateTime(S.snapshots[0].time) })));
  }

  async function selectSnapshot(s, initial = false) {
    S.snapshot = s;
    S.day = model.dayKey(s.time);
    if (!initial) S.month = model.monthOf(S.day);
    S.selection.clear();
    S.path = '/';
    renderStep2();
    renderStep4();
    await browse('/');
  }

  // ---------- 3 Auswahl
  function renderStep3(loading = false, error = '') {
    const head = stepHead(3, t('rs.step3'), t('rs.step3Sub'));
    if (!S.snapshot) return setChildren(step3, head, h('p', { class: 'muted' }, t('rs.chooseSnapshotFirst')));
    const crumbs = h('div', { class: 'crumbs' }, model.crumbs(S.path, platform(), t('rm.wholeBackup')).flatMap((c, i, arr) => {
      const last = i === arr.length - 1;
      return [last ? h('span', { class: 'crumb current' }, c.name) : h('button', { type: 'button', class: 'crumb', onclick: () => browse(c.path) }, c.name), last ? null : icon('chevronRight', 'crumb-sep')];
    }));
    const filter = h('input', { type: 'search', class: 'field-input compact filter', placeholder: t('rs.filter'), value: S.filter, 'aria-label': t('rs.filterLabel'), oninput: (e) => { S.filter = e.target.value; renderList(); } });
    const bar = h('div', { class: 'browse-bar' }, crumbs, filter);

    const listHost = h('div', { class: 'browse-list', role: 'list' });
    function renderList() {
      if (loading) return setChildren(listHost, spinner());
      if (error) return setChildren(listHost, banner({ tone: 'bad', title: t('rs.folderFailed'), text: error, actions: [button(t('common.retry'), { small: true, onclick: () => browse(S.path, true) })] }));
      const q = S.filter.trim().toLowerCase();
      const rows = S.entries.filter((e) => !q || e.name.toLowerCase().includes(q));
      if (!rows.length) return setChildren(listHost, h('p', { class: 'muted pad' }, S.entries.length ? t('rs.nothingFound') : t('rs.emptyFolder')));
      setChildren(listHost, rows.map((e) => {
        const covered = S.selection.coveredByParent(e.path);
        const checked = covered || S.selection.has(e.path);
        const isDir = e.type === 'dir';
        const cb = h('input', { type: 'checkbox', checked, disabled: covered, 'aria-label': t('rs.select', { name: e.name }), onchange: () => { S.selection.toggle(e); renderSelection(); renderList(); renderStep4(); } });
        return h('div', { class: `brow${checked ? ' selected' : ''}`, role: 'listitem' },
          cb,
          isDir ? h('button', { type: 'button', class: 'brow-name dir', onclick: () => browse(e.path) }, icon('folder', 'brow-icon'), model.entryLabel(e, platform(), S.path === '/')) : h('span', { class: 'brow-name' }, icon('file', 'brow-icon'), e.name),
          h('span', { class: 'brow-size' }, isDir ? '' : formatBytes(e.size)),
          h('span', { class: 'brow-time' }, e.mtime ? formatDateTime(e.mtime) : ''),
          isDir || e.type !== 'file' ? h('span') : h('button', { type: 'button', class: 'icon-btn brow-ver', title: t('rs.versions'), 'aria-label': t('rs.versionsOf', { name: e.name }), onclick: () => showVersions(e) }, icon('history')));
      }));
    }
    renderList();

    const sel = h('div', { class: 'sel-summary' });
    function renderSelection() {
      const n = S.selection.size;
      if (!n) return setChildren(sel, h('span', { class: 'muted' }, t('rs.nothingSelected')));
      setChildren(sel,
        h('div', { class: 'chips' }, S.selection.list().map((it) => h('span', { class: 'chip-item' }, icon(it.type === 'dir' ? 'folder' : 'file'), h('span', { class: 'chip-text', title: model.displayPath(it.path, platform()) }, model.displayPath(it.path, platform())),
          h('button', { type: 'button', class: 'chip-x', title: t('rs.remove'), 'aria-label': t('rs.remove'), onclick: () => { S.selection.remove(it.path); renderSelection(); renderList(); renderStep4(); } }, icon('close'))))),
        button(t('rs.clearSelection'), { kind: 'text', small: true, onclick: () => { S.selection.clear(); renderSelection(); renderList(); renderStep4(); } }));
    }
    renderSelection();
    setChildren(step3, head, bar, listHost, sel);
  }

  async function browse(path, force = false) {
    if (!S.snapshot || !S.device) return;
    S.path = model.normalizePath(path);
    S.filter = '';
    const key = `${S.snapshot.id}|${S.path}`;
    if (!force && caches.has(key)) {
      S.entries = caches.get(key);
      return renderStep3();
    }
    S.entries = [];
    renderStep3(true);
    const g = gen;
    const snap = S.snapshot;
    try {
      const res = await get(`/v1/devices/${seg(S.device.id)}/snapshots/${seg(snap.id)}/ls?path=${encodeURIComponent(S.path)}`);
      if (g !== gen || snap !== S.snapshot) return;
      S.entries = res.entries || [];
      caches.set(key, S.entries);
      renderStep3();
    } catch (e) {
      if (g !== gen) return;
      if (locked(e)) return;
      renderStep3(false, errorText(e));
    }
  }

  // ---------- Versionen einer Datei
  // Alle Stände über die Sicherungen dieses Geräts; „Wiederherstellen …“ wählt den Stand und die Datei aus,
  // Ziel und Überschreiben bestimmt Schritt 4 wie gewohnt.
  function showVersions(entry) {
    const device = S.device;
    if (!device) return;
    const listEl = h('div', { class: 'ver-list' }, spinner(t('rs.searchingVersions')));
    const noteEl = h('div');
    let m = null;
    m = openModal({
      title: t('rs.versionsOfTitle', { name: entry.name }), wide: true,
      content: [noteEl, listEl, h('p', { class: 'card-note' }, t('rs.versionsNote'))],
      actions: [closeAction(() => m)],
    });
    get(`/v1/devices/${seg(device.id)}/versions?path=${encodeURIComponent(entry.path)}`).then((res) => {
      const note = deletedNote(res);
      setChildren(noteEl, note ? banner({ tone: 'warn', title: t('rs.missingLatest'), text: note }) : null);
      const versions = res.versions || [];
      setChildren(listEl, versions.length ? versions.map((v) => h('div', { class: `ver-row${v.current ? ' current' : ''}` },
        h('div', { class: 'ver-main' },
          h('div', { class: 'ver-title' }, versionSpan(v), v.current ? badge(t('rs.current'), 'ok') : null),
          h('div', { class: 'ver-sub' }, versionDetails(v))),
        button(t('rs.restoreEllipsis'), { kind: 'tonal', small: true, iconName: 'history', onclick: () => { m.close(); pickVersion(entry, v.snapshotId); } }))) : h('p', { class: 'muted' }, t('rs.noVersions')),
      res.truncated ? h('p', { class: 'card-note' }, t('rs.newestVersions', { n: versions.length })) : null);
    }).catch((e) => {
      if (locked(e)) return m.close();
      const gone = e instanceof ApiError && e.status === 404;
      setChildren(listEl, banner({ tone: gone ? 'info' : 'bad', title: gone ? t('rs.noVersionsFound') : t('rs.versionsFailed'), text: gone ? t('rs.notInAnyBackup') : errorText(e) }));
    });
  }

  /** Stand einer Version wählen, nur diese Datei auswählen und zu Schritt 4 springen. */
  async function pickVersion(entry, snapshotId) {
    const snap = S.snapshots.find((x) => x.id === snapshotId);
    if (!snap) return toast(t('rs.versionGone'), { error: true });
    S.snapshot = snap;
    S.day = model.dayKey(snap.time);
    S.month = model.monthOf(S.day);
    S.selection.clear();
    renderStep2();
    await browse(model.parentPath(entry.path));
    S.selection.add({ path: entry.path, name: entry.name, type: 'file' });
    renderStep3();
    renderStep4();
    step4.scrollIntoView({ behavior: 'smooth', block: 'start' });
    toast(t('rs.versionPicked', { when: formatDateTime(snap.time) }));
  }

  // ---------- 4 Ziel
  function renderStep4() {
    const head = stepHead(4, t('rs.step4'), t('rs.step4Sub'));
    if (!S.snapshot) return setChildren(step4, head, h('p', { class: 'muted' }, t('rs.chooseFirst')));
    const hasSel = S.selection.size > 0;
    if (!hasSel && S.mode === 'original') S.mode = 'folder';

    const radio = (value, title, text, disabled = false) => h('button', { type: 'button', role: 'radio', 'aria-checked': String(S.mode === value), disabled, class: `choice${S.mode === value ? ' selected' : ''}`, onclick: () => { S.mode = value; renderStep4(); } },
      icon(S.mode === value ? 'radioOn' : 'radioOff', 'choice-icon'),
      h('span', { class: 'choice-text' }, h('span', { class: 'choice-title' }, title), h('span', { class: 'choice-sub' }, text)));

    const targetRow = h('div', { class: `target-row${S.mode === 'folder' ? '' : ' hidden'}` },
      h('div', { class: 'target-path mono', title: S.target }, S.target || t('rs.noFolderChosen')),
      button(t('rs.chooseFolder'), { kind: 'tonal', iconName: 'folderOpen', onclick: async () => {
        try {
          const dir = await native.pickFolder(t('rs.pickTargetTitle'), S.target);
          if (dir) { S.target = dir; renderStep4(); }
        } catch (e) { toast(errorText(e), { error: true }); }
      } }));

    const overwrite = h('select', { class: 'field-input field-select', 'aria-label': t('rs.existingFiles'), onchange: (e) => { S.overwrite = e.target.value; renderStep4(); } },
      model.OVERWRITE_OPTIONS.map((o) => h('option', { value: o.value, selected: o.value === S.overwrite }, o.label)));
    const hint = model.OVERWRITE_OPTIONS.find((o) => o.value === S.overwrite)?.hint || '';

    const start = button(t('rs.start'), { iconName: 'history', onclick: (e) => startRestore(e.currentTarget) });
    const check = model.buildRestoreRequest(buildArgs());
    start.disabled = !check.ok;
    if (!check.ok) start.title = check.error;

    setChildren(step4, head,
      h('div', { class: 'choice-list', role: 'radiogroup', 'aria-label': t('rs.targetAria') },
        radio('folder', t('rs.toFolder'), t('rs.toFolderSub')),
        radio('original', t('rs.toOriginal'), hasSel ? t('rs.toOriginalSub') : t('rs.toOriginalNeedSel'), !hasSel)),
      targetRow,
      h('label', { class: 'field overwrite' }, h('span', { class: 'field-label' }, t('rs.existingFiles')), overwrite, h('span', { class: 'field-hint' }, t('rs.owNote', { hint }))),
      h('div', { class: 'card-actions' }, start, !check.ok ? h('span', { class: 'muted small' }, check.error) : null));
  }

  function buildArgs() {
    return {
      deviceId: S.device?.id, currentDeviceId: S.currentDeviceId, snapshotId: S.snapshot?.id,
      paths: S.selection.paths(), toOriginal: S.mode === 'original', target: S.target, overwrite: S.overwrite,
    };
  }

  async function startRestore(btn) {
    const r = model.buildRestoreRequest(buildArgs());
    if (!r.ok) return toast(r.error, { error: true });
    const what = model.describePaths(S.selection.paths(), platform());
    const where = r.body.toOriginal ? t('rs.whereOriginal') : t('rs.whereFolder', { folder: S.target });
    const risky = r.body.toOriginal && r.body.overwrite === 'always';
    const ok = await confirmDialog({
      title: t('rs.confirm.title'),
      text: t('rs.confirm.text', { device: S.device.name, when: formatDateTime(S.snapshot.time), what, where, risky: risky ? t('rs.confirm.risky') : '' }),
      confirm: t('rs.confirm.start'), danger: risky,
    });
    if (!ok) return;
    await busy(btn, async () => {
      try {
        await post('/v1/restores', r.body);
        toast(t('rs.started'));
        ctx.refresh();
      } catch (e) {
        fail(e);
      }
    });
  }

  function renderRest() {
    renderStep2();
    renderStep3();
    renderStep4();
  }

  function stepHead(n, title, sub) {
    return h('div', { class: 'step-head' }, h('span', { class: 'step-n' }, String(n)), h('div', null, h('h2', { class: 'card-title' }, title), h('div', { class: 'muted small' }, sub)));
  }

  renderRest();
  loadDevices();
  return { el, destroy: () => { gen++; } };
}

// --- laufende und letzte Wiederherstellungen -------------------------------------------------------

function restoreHistory(ctx) {
  const host = h('div', { class: 'stack' });
  const rows = new Map(); // id → { el, update }
  let key = '';

  function update(st) {
    const list = [...(st.restores || [])].sort((a, b) => Date.parse(b.startedAt || 0) - Date.parse(a.startedAt || 0));
    const k = list.map((j) => j.id).join(',');
    if (k !== key) {
      key = k;
      rows.clear();
      if (!list.length) {
        setChildren(host);
        return;
      }
      const section = card(t('rs.jobs'), h('div', { class: 'jobs' }, list.map((j) => {
        const row = jobRow(ctx, j, st.platform);
        rows.set(j.id, row);
        return row.el;
      })));
      section.classList.add('history');
      setChildren(host, section);
    }
    for (const j of list) rows.get(j.id)?.update(j);
  }

  return { el: host, update, destroy() {} };
}

function jobRow(ctx, job0, platformName) {
  const stateBadge = h('span');
  const title = h('div', { class: 'job-title' });
  const meta = h('div', { class: 'job-meta' });
  const bar = progressBar(null);
  const text = h('div', { class: 'prog-text' });
  const err = h('div', { class: 'job-errors' });
  const cancelBtn = button(t('common.cancel'), { kind: 'tonal', small: true, iconName: 'close', onclick: async (e) => {
    await busy(e.currentTarget, async () => {
      try {
        await post(`/v1/restores/${seg(job0.id)}/cancel`);
      } catch (er) {
        toast(errorText(er), { error: true });
      }
    });
  } });
  const el = h('div', { class: 'job' }, h('div', { class: 'job-head' }, h('div', { class: 'job-main' }, title, meta), stateBadge, cancelBtn), bar, text, err);

  function update(j) {
    const s = RESTORE_STATE[j.state] || { label: j.state, tone: 'neutral' };
    stateBadge.className = `badge ${s.tone}`;
    stateBadge.textContent = s.label;
    const req = j.request || {};
    const where = req.toOriginal ? t('rs.job.original') : t('rs.job.target', { target: req.target || '?' });
    title.textContent = `${model.describePaths(req.paths, req.platform || platformName)} → ${where}`;
    meta.textContent = [j.startedAt ? t('rs.job.started', { when: formatDateTime(j.startedAt) }) : '', j.finishedAt ? t('rs.job.finished', { when: formatDateTime(j.finishedAt) }) : '', req.overwrite ? t('rs.job.overwrite', { mode: req.overwrite }) : ''].filter(Boolean).join(' · ');
    const running = j.state === 'running';
    cancelBtn.classList.toggle('hidden', !running);
    bar.classList.toggle('hidden', !running && j.state !== 'success' && j.state !== 'warning');
    const d = describeRestoreProgress(j.progress);
    bar.set(running ? d.percent : 100);
    text.textContent = d.text;
    text.classList.toggle('hidden', !d.text);
    const msgs = [j.error, ...(j.errors || [])].filter(Boolean);
    if (msgs.length) {
      const shown = msgs.slice(0, 20);
      setChildren(err, h('details', { open: j.state === 'error' }, h('summary', null, j.state === 'error' ? t('common.error') : plural(msgs.length, 'unit.message')), h('ul', null, shown.map((m) => h('li', { class: 'mono' }, m)), msgs.length > 20 ? h('li', null, t('rs.job.moreMsgs', { n: msgs.length - 20 })) : null)));
    } else {
      setChildren(err);
    }
  }
  update(job0);
  return { el, update };
}

