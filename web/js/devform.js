// Einstellungsformular eines Geräts (docs/KONZEPT-DATEIEN-BACKUP.md 5.3): alle Felder, Umrechnung
// MB/s ↔ KB/s, Prüfung im Browser (devsettings.js) und Zuordnung der Feldfehler aus `422 fields`.

import { ApiError } from './api.js';
import { field, replaceChildren } from './dialogs.js';
import { h, icon } from './dom.js';
import { number, t } from './i18n.js';
import {
  INTERVAL_PRESETS, RETENTION_PRESETS, describeGranularity, describeRetention, fromForm, intervalPreset, linesToText, mbpsToKBps,
  oldestRestorable, parseLines, parseNumber, resolveFieldKey, retentionPreset, toForm,
} from './devsettings.js';
import { describeSelection } from './folderpick.js';
import { openFolderPicker } from './folderpicker.js';
import { getNode } from './filesapi.js';
import { formatLimit, shortDate } from './fmt.js';

function checkRow(label, hint = '') {
  const input = h('input', { type: 'checkbox' });
  const el = h('label', { class: 'check-row' }, input, h('span', null, label, hint ? h('small', { class: 'field-hint block' }, hint) : null));
  return { el, input };
}

function numberInput(opts = {}) {
  return h('input', { type: 'text', inputmode: 'decimal', class: 'field-input narrow', autocomplete: 'off', spellcheck: 'false', ...opts });
}

/**
 * @param {{device: object, onSave: (settings: object) => Promise<object>, readOnly?: boolean}} o onSave liefert das gespeicherte Gerät;
 *   readOnly: nur Ansicht (ohne backup.configure), keine Eingaben und keine Speichern-Leiste
 * @returns {{el: HTMLElement, load: (device: object) => void, isDirty: () => boolean, setOnline: (online: boolean) => void}}
 */
export function settingsForm({ device, onSave, readOnly = false }) {
  let current = device;
  let online = !!device.online;
  let dirty = false;
  const fields = new Map(); // Schlüssel (wie in der API) → Feld mit setError
  const isServer = () => current.kind === 'server';
  const isDesktop = () => current.kind !== 'server';

  const reg = (key, f) => {
    fields.set(key, f);
    return f;
  };

  // --- Zeitplan ---
  const paused = checkRow(t('backup.form.pause'), t('backup.form.pause_hint'));
  // Takt: Auswahl gängiger Werte (ab stündlich), „Anderer Wert …“ zeigt das Zahlenfeld (1…168)
  const interval = numberInput({ 'aria-label': t('backup.form.interval_hours') });
  const intervalSel = h('select', { class: 'field-input field-select', 'aria-label': t('backup.form.cadence') },
    ...INTERVAL_PRESETS.map((p) => h('option', { value: String(p.hours) }, p.label)), h('option', { value: 'custom' }, t('backup.form.other_value')));
  const intervalCustom = h('span', { class: 'inline-fields' }, h('span', null, t('backup.form.every')), interval, h('span', null, t('backup.form.hours')));
  const intervalF = reg('intervalHours', field(t('backup.form.cadence'), h('div', { class: 'inline-fields' }, intervalSel, intervalCustom),
    t('backup.form.cadence_hint')));
  intervalSel.addEventListener('change', () => {
    if (intervalSel.value !== 'custom') interval.value = intervalSel.value;
    intervalCustom.classList.toggle('hidden', intervalSel.value !== 'custom');
    if (intervalSel.value === 'custom') interval.focus();
    refreshHistory();
  });
  interval.addEventListener('input', () => refreshHistory());
  const winOn = checkRow(t('backup.form.window_on'), t('backup.form.window_on_hint'));
  const winFrom = h('input', { type: 'time', class: 'field-input narrow', 'aria-label': t('backup.form.window_from') });
  const winTo = h('input', { type: 'time', class: 'field-input narrow', 'aria-label': t('backup.form.window_to') });
  const winRow = h('div', { class: 'inline-fields' }, h('span', null, t('backup.form.from')), winFrom, h('span', null, t('backup.form.to')), winTo);
  const winF = reg('window', field(t('backup.form.window'), winRow));
  const onlyAC = checkRow(t('backup.form.only_ac'), t('backup.form.only_ac_hint'));

  // --- Geschwindigkeit ---
  const up = numberInput({ 'aria-label': t('backup.form.upload_aria') });
  const down = numberInput({ 'aria-label': t('backup.form.download_aria') });
  const upHint = h('span', { class: 'field-hint' });
  const downHint = h('span', { class: 'field-hint' });
  const upF = reg('uploadLimitKBps', field(t('backup.form.upload'), h('div', { class: 'inline-fields' }, up, upHint), t('backup.form.upload_hint')));
  const downF = reg('downloadLimitKBps', field(t('backup.form.download'), h('div', { class: 'inline-fields' }, down, downHint), t('backup.form.download_hint')));
  const hintFor = (input, hint) => {
    const mb = parseNumber(input.value);
    hint.textContent = Number.isFinite(mb) && mb >= 0 ? `= ${formatLimit(mbpsToKBps(mb))}${mb > 0 ? ` (${number(mbpsToKBps(mb))} KB/s)` : ''}` : '';
  };
  up.addEventListener('input', () => hintFor(up, upHint));
  down.addEventListener('input', () => hintFor(down, downHint));

  // --- Umfang ---
  const scopeName = `scope-${Math.random().toString(36).slice(2, 8)}`;
  const scopeComputer = h('input', { type: 'radio', name: scopeName, value: 'computer' });
  const scopeFolders = h('input', { type: 'radio', name: scopeName, value: 'folders' });
  const scopeF = reg('scope', field(t('backup.form.scope'), h('div', { class: 'radio-group', role: 'radiogroup', 'aria-label': t('backup.form.scope') },
    h('label', { class: 'check-row' }, scopeComputer, h('span', null, t('backup.form.scope_computer'), h('small', { class: 'field-hint block' }, t('backup.form.scope_computer_hint')))),
    h('label', { class: 'check-row' }, scopeFolders, h('span', null, t('backup.form.scope_folders'), h('small', { class: 'field-hint block' }, t('backup.form.scope_folders_hint')))))));
  const include = h('textarea', { class: 'field-input mono', rows: 4, spellcheck: 'false', placeholder: '/home/max/Dokumente\nD:\\Projekte', 'aria-label': 'Pfade' });
  const includeF = reg('includePaths', field('', include, t('backup.form.one_path_per_line')));
  const includeLabelEl = includeF.querySelector('.field-label');
  const excludeDirs = h('textarea', { class: 'field-input mono', rows: 3, spellcheck: 'false', placeholder: '/home/max/Downloads\nD:\\Videos', 'aria-label': t('backup.form.excluded') });
  const excludeDirsF = reg('excludePaths', field(t('backup.form.excluded'), excludeDirs, t('backup.form.excluded_hint')));
  const adv = h('details', { class: 'adv' }, h('summary', null, t('backup.form.advanced')), includeF, excludeDirsF);

  // Zusammenfassung der Auswahl (aus den Feldern, braucht kein Gerät) und Ordnerauswahl
  const summary = h('div', { class: 'scope-summary', role: 'status', 'aria-live': 'polite' });
  const pickBtn = h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => openPicker() }, icon('folder'), h('span', null, t('backup.form.pick_folders')));
  const offlineNote = h('p', { class: 'field-hint scope-offline hidden' }, t('backup.form.offline_note'));
  const pickRow = h('div', { class: 'scope-pick' }, summary, h('div', { class: 'card-actions' }, pickBtn), offlineNote);
  const exclude = h('textarea', { class: 'field-input mono', rows: 3, spellcheck: 'false', placeholder: '*.iso\nnode_modules\n/home/*/Downloads', 'aria-label': t('backup.form.patterns') });
  const excludeF = reg('excludePatterns', field(t('backup.form.patterns_label'), exclude, t('backup.form.patterns_hint')));
  const larger = numberInput({ 'aria-label': t('backup.form.size_aria') });
  const largerF = reg('excludeLargerThanMB', field(t('backup.form.size_label'), larger, t('backup.form.size_hint')));
  // Datenbanken (MySQL, MariaDB, PostgreSQL) wählt der Bereich „Datenbanken“ weiter unten; `databaseDumps` zieht dort nach
  let dumpsValue = true;
  const dumpsRow = h('div', { class: 'only-server' }, h('p', { class: 'field-hint' }, t('backup.form.dumps_note')));

  // --- Versionen & Historie (Aufbewahrung) ---
  const RET = [
    ['keepWithinDays', t('backup.form.ret_keep'), t('backup.form.default_n', { n: 14 })],
    ['dailyDays', t('backup.form.ret_daily'), t('backup.form.default_n', { n: 90 })],
    ['weeklyDays', t('backup.form.ret_weekly'), t('backup.form.default_n', { n: 365 })],
    ['monthlyDays', t('backup.form.ret_monthly'), t('backup.form.default_monthly')],
  ];
  const ret = {};
  const retFields = RET.map(([k, label, hint]) => {
    ret[k] = numberInput({ 'aria-label': label });
    ret[k].addEventListener('input', () => refreshHistory());
    return reg(`retention.${k}`, field(label, ret[k], hint));
  });
  const retGrid = h('div', { class: 'form-grid' }, retFields);
  const retName = `ret-${Math.random().toString(36).slice(2, 8)}`;
  const retRadios = {};
  const retChoice = h('div', { class: 'radio-group', role: 'radiogroup', 'aria-label': t('backup.form.how_long') },
    ...[...RETENTION_PRESETS, { key: 'custom', label: t('backup.form.custom') }].map((p) => {
      const input = h('input', { type: 'radio', name: retName, value: p.key });
      retRadios[p.key] = input;
      input.addEventListener('change', () => {
        if (!input.checked) return;
        if (p.retention) for (const k of Object.keys(ret)) ret[k].value = String(p.retention[k]);
        refreshHistory();
      });
      return h('label', { class: 'check-row' }, input, h('span', null, p.label, p.retention ? h('small', { class: 'field-hint block' }, describeRetention(p.retention)) : h('small', { class: 'field-hint block' }, t('backup.form.custom_hint'))));
    }));
  const historySummary = h('div', { class: 'scope-summary', role: 'status', 'aria-live': 'polite' });

  /** Zusammenfassung aus den aktuellen Eingaben (auch ungespeichert). */
  function refreshHistory() {
    const r = Object.fromEntries(Object.keys(ret).map((k) => [k, ret[k].value]));
    const custom = retRadios.custom?.checked;
    retGrid.classList.toggle('hidden', !custom);
    const text = describeRetention(r);
    const o = oldestRestorable({ retention: r, oldestSnapshotAt: current.backup?.oldestSnapshotAt, lastSnapshotAt: current.backup?.lastSuccessAt });
    const fine = describeGranularity(intervalSel.value === 'custom' ? interval.value : intervalSel.value);
    replaceChildren(historySummary,
      h('div', null, text || t('backup.form.ret_invalid')),
      fine ? h('div', null, h('strong', null, t('backup.form.granularity')), t('backup.form.granularity_value', { fine })) : null,
      h('div', null, h('strong', null, t('backup.form.oldest')), o.at === null ? (current.backup?.oldestSnapshotAt ? '–' : t('backup.form.no_backup_yet')) : shortDate(o.at)),
      o.pending ? h('div', { class: 'field-hint' }, t('backup.form.pending_cleanup')) : null);
  }

  // --- Sync-Ordner ---
  // Angelegt werden Sync-Ordner nur am Gerät (Desktop-App „Polder“): der Agent übernimmt nur lokal freigegebene
  // Paare, der Server lehnt neue oder umgelenkte Paare aus dem Web ab. Hier: anzeigen, pausieren, entfernen.
  let rows = [];
  const nameCache = new Map(); // Ordner-ID → Name | null (nicht gefunden)
  const syncList = h('div', { class: 'sync-list' });
  const syncSection = h('div', { class: 'only-desktop' }, h('h3', { class: 'form-section' }, t('backup.form.sync_title')),
    h('p', { class: 'card-note flush' }, t('backup.form.sync_note')),
    syncList,
    h('p', { class: 'field-hint' }, icon('lock', 'inline-icon'), t('backup.form.sync_new_note')));

  async function resolveName(id) {
    if (!id || nameCache.has(id)) return;
    try {
      nameCache.set(id, (await getNode(id)).name);
    } catch {
      nameCache.set(id, null);
    }
    renderRows();
  }

  function renderRows() {
    replaceChildren(syncList);
    if (!rows.length) syncList.append(h('div', { class: 'card-note flush' }, t('backup.form.sync_none')));
    rows.forEach((r, i) => {
      const pathF = reg(`syncFolders.${i}.localPath`, field(t('backup.form.sync_local'), h('span', { class: 'mono', title: r.localPath }, r.localPath)));
      const nm = r.remoteFolderId ? nameCache.get(r.remoteFolderId) : undefined;
      if (r.remoteFolderId && nm === undefined) resolveName(r.remoteFolderId);
      const remoteF = reg(`syncFolders.${i}.remoteFolderId`, field(t('backup.form.sync_target'),
        h('span', { class: 'remote-name' }, icon('folder', 'fl-mini'), r.remoteFolderId ? (nm === undefined ? t('backup.form.loading') : nm ?? t('backup.form.folder_not_found')) : '–')));
      const pause = checkRow(t('devices.paused'));
      pause.input.checked = !!r.paused;
      pause.input.addEventListener('change', () => { r.paused = pause.input.checked; markDirty(); });
      const del = h('button', { type: 'button', class: 'btn btn-text danger btn-small', onclick: () => { rows.splice(i, 1); markDirty(); renderRows(); } }, icon('trash'), h('span', null, t('backup.form.remove')));
      const rowField = reg(`syncFolders.${i}`, field('', h('span')));
      rowField.classList.add('hidden');
      syncList.append(h('div', { class: 'sync-row' }, pathF, remoteF, h('div', { class: 'sync-row-actions' }, pause.el, del), rowField));
    });
  }

  // --- Speichern ---
  const general = h('div', { class: 'field-error hidden', role: 'alert' });
  const saveBtn = h('button', { type: 'submit', class: 'btn' }, t('common.save'));
  const resetBtn = h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => load(current) }, t('backup.form.reset'));
  const dirtyNote = h('span', { class: 'dirty-note hidden' }, t('backup.form.unsaved'));
  const bar = h('div', { class: 'form-bar' }, dirtyNote, h('div', { class: 'grow' }), resetBtn, saveBtn);

  const section = (title, ...children) => h('div', { class: 'card form-card' }, h('h3', { class: 'card-title' }, title), ...children);
  const form = h('form', { class: 'settings-form', novalidate: true, onsubmit: (e) => { e.preventDefault(); save(); } },
    section(t('backup.form.sec_schedule'), paused.el, intervalF, winOn.el, winF, onlyAC.el),
    section(t('backup.form.sec_speed'), upF, downF),
    section(t('backup.form.sec_what'), pickRow, scopeF, adv, excludeF, largerF, dumpsRow),
    section(t('backup.form.sec_versions'),
      h('p', { class: 'card-note flush' }, t('backup.form.versions_note')),
      field(t('backup.form.how_long'), retChoice), retGrid, historySummary),
    h('div', { class: 'card form-card only-desktop-card' }, syncSection),
    general, bar);

  function markDirty() {
    dirty = true;
    dirtyNote.classList.remove('hidden');
  }
  form.addEventListener('input', (e) => { if (!e.target.closest('.sync-list')) markDirty(); });
  form.addEventListener('change', (e) => { if (!e.target.closest('.sync-list')) markDirty(); });

  function syncVisibility() {
    const winOnNow = winOn.input.checked;
    winRow.classList.toggle('disabled', !winOnNow);
    winFrom.disabled = !winOnNow;
    winTo.disabled = !winOnNow;
    const folders = scopeFolders.checked;
    includeLabelEl.textContent = folders ? t('backup.form.folders_to_back_up') : t('backup.form.extra_paths');
    include.setAttribute('aria-label', includeLabelEl.textContent);
    dumpsRow.classList.toggle('hidden', !isServer());
    syncSection.parentElement.classList.toggle('hidden', !isDesktop());
  }
  winOn.input.addEventListener('change', syncVisibility);
  scopeComputer.addEventListener('change', syncVisibility);
  scopeFolders.addEventListener('change', syncVisibility);

  function currentSelection() {
    return { scope: scopeFolders.checked ? 'folders' : 'computer', includePaths: parseLines(include.value), excludePaths: parseLines(excludeDirs.value) };
  }

  function refreshSummary() {
    const d = describeSelection(currentSelection());
    replaceChildren(summary, h('div', null, h('strong', null, t('backup.form.backed_up')), d.saved), h('div', null, h('strong', null, t('backup.form.excepted')), d.excluded));
    pickBtn.disabled = !online;
    offlineNote.classList.toggle('hidden', online);
  }
  for (const el of [include, excludeDirs, scopeComputer, scopeFolders]) el.addEventListener(el.type === 'radio' ? 'change' : 'input', refreshSummary);

  function openPicker() {
    openFolderPicker({
      device: current,
      settings: currentSelection(),
      onApply: (sel) => {
        scopeComputer.checked = sel.scope === 'computer';
        scopeFolders.checked = sel.scope === 'folders';
        include.value = linesToText(sel.includePaths);
        excludeDirs.value = linesToText(sel.excludePaths);
        includeF.setError('');
        excludeDirsF.setError('');
        markDirty();
        syncVisibility();
        refreshSummary();
      },
    });
  }

  function readForm() {
    return {
      paused: paused.input.checked,
      intervalHours: interval.value,
      windowEnabled: winOn.input.checked,
      windowFrom: winFrom.value,
      windowTo: winTo.value,
      uploadLimitMB: up.value,
      downloadLimitMB: down.value,
      onlyOnAC: onlyAC.input.checked,
      scope: scopeFolders.checked ? 'folders' : 'computer',
      includePaths: include.value,
      excludePaths: excludeDirs.value,
      excludePatterns: exclude.value,
      excludeLargerThanMB: larger.value,
      databaseDumps: dumpsValue,
      retention: Object.fromEntries(Object.keys(ret).map((k) => [k, ret[k].value])),
      syncFolders: rows.map((r) => ({ ...r })),
    };
  }

  function clearErrors() {
    for (const f of fields.values()) f.setError('');
    general.classList.add('hidden');
    general.textContent = '';
  }

  /** Fehler (Schlüssel → Text) an den Feldern anzeigen; Unbekanntes landet im allgemeinen Hinweis. */
  function showErrors(errors) {
    clearErrors();
    const unknown = [];
    let first = null;
    for (const [key, msg] of Object.entries(errors)) {
      const target = resolveFieldKey(key, fields.keys());
      const f = target ? fields.get(target) : null;
      if (f) {
        const existing = f.querySelector('.field-error')?.textContent;
        f.setError(existing ? `${existing} ${msg}` : msg);
        f.classList.remove('hidden');
        if (target === 'includePaths' || target === 'excludePaths') {
          adv.open = true;
        }
        // Felder hinter einer Auswahl sichtbar machen, damit der Fehler zu sehen ist
        if (target.startsWith('retention.')) {
          retRadios.custom.checked = true;
          refreshHistory();
        }
        if (target === 'intervalHours') {
          intervalSel.value = 'custom';
          intervalCustom.classList.remove('hidden');
        }
        first ??= f;
      } else unknown.push(msg);
    }
    if (unknown.length) {
      general.textContent = unknown.join(' ');
      general.classList.remove('hidden');
      first ??= general;
    }
    first?.scrollIntoView({ block: 'center', behavior: 'smooth' });
    first?.querySelector?.('input, textarea')?.focus({ preventScroll: true });
  }

  async function save() {
    clearErrors();
    const { settings, errors } = fromForm(readForm(), current.settings);
    if (!settings) return showErrors(errors);
    saveBtn.disabled = true;
    try {
      const updated = await onSave(settings);
      if (updated) load(updated);
    } catch (e) {
      if (e?.name === 'UnlockCancelled') return showErrors({ _: t('backup.form.not_saved_password') });
      const fieldsErr = e instanceof ApiError && e.status === 422 ? e.extra?.fields : null;
      if (fieldsErr && Object.keys(fieldsErr).length) showErrors(fieldsErr);
      else showErrors({ _: e?.message || t('backup.form.save_failed') });
    } finally {
      saveBtn.disabled = false;
    }
  }

  function load(dev) {
    current = dev;
    online = !!dev.online;
    const f = toForm(dev.settings);
    paused.input.checked = f.paused;
    interval.value = f.intervalHours;
    intervalSel.value = intervalPreset(f.intervalHours);
    intervalCustom.classList.toggle('hidden', intervalSel.value !== 'custom');
    winOn.input.checked = f.windowEnabled;
    winFrom.value = f.windowFrom;
    winTo.value = f.windowTo;
    up.value = f.uploadLimitMB;
    down.value = f.downloadLimitMB;
    hintFor(up, upHint);
    hintFor(down, downHint);
    onlyAC.input.checked = f.onlyOnAC;
    scopeComputer.checked = f.scope === 'computer';
    scopeFolders.checked = f.scope === 'folders';
    include.value = f.includePaths;
    excludeDirs.value = f.excludePaths;
    exclude.value = f.excludePatterns;
    larger.value = f.excludeLargerThanMB;
    dumpsValue = f.databaseDumps;
    for (const k of Object.keys(ret)) ret[k].value = f.retention[k];
    retRadios[retentionPreset(f.retention)].checked = true;
    rows = f.syncFolders;
    // Felder der Sync-Zeilen werden beim Rendern neu registriert
    for (const k of [...fields.keys()]) if (k.startsWith('syncFolders.')) fields.delete(k);
    renderRows();
    clearErrors();
    syncVisibility();
    refreshSummary();
    refreshHistory();
    dirty = false;
    dirtyNote.classList.add('hidden');
  }

  load(device);
  if (readOnly) {
    form.inert = true;
    form.classList.add('is-readonly');
    bar.classList.add('hidden');
  }
  return {
    el: form,
    load,
    isDirty: () => dirty,
    /** Neuen Stand des Geräts übernehmen, ohne die Eingaben anzutasten (z. B. nach dem Speichern der Datenbank-Auswahl). */
    rebase: (dev) => {
      current = dev;
      dumpsValue = toForm(dev.settings).databaseDumps;
    },
    /** Online-Zustand des Geräts (die Ordnerauswahl braucht eine Verbindung); verändert keine Eingaben. */
    setOnline: (value) => {
      online = !!value;
      refreshSummary();
    },
  };
}
