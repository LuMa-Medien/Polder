// Bereich „Datenbanken“ im Gerät (Server mit polder-agent, docs/API.md „Datenbanken“): Inventar anzeigen (Instanzen,
// Datenbanken, Tabellen), auswählen, was gesichert wird, und speichern. Grundsatz: Polder liest Datenbanken nur.
//
// Laden:      GET  /devices/{id}/databases           → { inventory, settings, lastContentDump }
// Einlesen:   POST /devices/{id}/databases/scan      → 202; danach nachladen, bis inventory.scannedAt neuer ist
// Speichern:  PATCH /devices/{id}                    mit vollständigen Einstellungen inkl. databases (minimale Regeln)
// Zugangsdaten: PUT/DELETE /devices/{id}/databases/credentials (dbcreds.js)

import { api, apiFetch, ApiError } from '../api.js';
import { dateTime, parseIso } from '../dates.js';
import { CREDENTIAL_LABELS, ENGINE_LABELS, buildApiDbSettings, dbSettingsEqual, defaultDbSettings, instanceEnabled, mapServerFields, mergeDbIntoSettings,
  MODES, MODE_LABELS, isNewerScan, normalizeDbSettings, nodeKey, orphanRules, summarizeInstance, validateDbSettings, withBulkRules, withDefaultMode,
  withEnabled, withInstanceEnabled, withRoundedTableIntervals, withRule, withoutRules } from '../dbselect.js';
import { deleteCredentials, openCredentialsDialog } from '../dbcreds.js';
import { createInstanceTree, describeCounts, newTreeState } from '../dbtree.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { replaceChildren } from '../dialogs.js';
import { formatBytes, relativeTime } from '../fmt.js';
import { t } from '../i18n.js';
import { poll } from '../poll.js';

const POLL_MS = 30_000;
const SCAN_POLL_MS = 3000;
const SCAN_TIMEOUT_MS = 150_000;

/** Grundsatz [E] – an mehreren Stellen gleich formuliert. */
export const readOnlyNote = () => t('backup.dbdumps.principle');

/**
 * @param {{device: object, onSaved: (device: object) => void}} o  onSaved bekommt das gespeicherte Gerät (neue Einstellungen)
 * @returns {{el: HTMLElement, setDevice: (d: object) => void, isDirty: () => boolean, destroy: () => void}}
 */
export function databasesPanel({ device: initialDevice, onSaved }) {
  let device = initialDevice;
  let inv = null;
  let saved = defaultDbSettings();
  let cur = saved;
  let lastContent = {};
  let loaded = false;
  let loadError = null;
  let scan = null; // { before, started } solange das Gerät einliest
  let scanTimer = null;
  let nodeErrors = new Map();
  let generalErrors = [];
  let saving = false;
  let destroyed = false;
  let trees = new Map(); // Instanz-ID → Baum
  const treeStates = new Map(); // Instanz-ID → Bedienzustand (übersteht das Neuzeichnen)
  let invSig = '';

  /** Hat der Nutzer gerade den Fokus in einem Eingabefeld dieses Bereichs? */
  const editing = () => !!document.activeElement && el.contains(document.activeElement) && ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement.tagName);
  const applicable = () => device.kind === 'server' || (inv?.instances?.length ?? 0) > 0;
  const dirty = () => !dbSettingsEqual(cur, saved);

  const body = h('div', { class: 'db-body' });
  const el = h('div', { class: 'db-section hidden' }, h('h2', { class: 'section-title' }, t('backup.dbpanel.title')), body);
  const bar = h('div', { class: 'form-bar db-bar' });

  // --- Laden ---------------------------------------------------------------------------------------

  async function load({ quiet = false } = {}) {
    let res;
    try {
      res = await api(`/devices/${device.id}/databases`);
    } catch (e) {
      if (destroyed) return false;
      loadError = e;
      if (!quiet || !loaded) {
        loaded = true;
        render();
      }
      return false;
    }
    if (destroyed) return false;
    loadError = null;
    const newInv = res?.inventory && typeof res.inventory === 'object' ? res.inventory : null;
    const newContent = res?.lastContentDump && typeof res.lastContentDump === 'object' ? res.lastContentDump : {};
    const sig = JSON.stringify([newInv, newContent]);
    const changed = sig !== invSig;
    invSig = sig;
    inv = newInv;
    lastContent = newContent;
    let settingsChanged = false;
    if (!dirty() || !loaded) {
      const next = normalizeDbSettings(res?.settings ?? device.settings?.databases);
      settingsChanged = !dbSettingsEqual(next, saved);
      saved = next;
      cur = saved;
    }
    const first = !loaded;
    loaded = true;
    if (first || !quiet) render();
    else if (changed || settingsChanged) {
      // Im Hintergrund nachgeladen: nichts zeichnen, während der Nutzer gerade in einem Feld arbeitet
      if (editing()) invSig = '';
      else render();
    }
    return true;
  }

  // --- Neu einlesen -------------------------------------------------------------------------------------

  async function rescan() {
    if (scan) return;
    const before = inv?.scannedAt ?? null;
    try {
      await apiFetch(`/devices/${device.id}/databases/scan`, { method: 'POST', retries: 0 }); // 202, Antwort ohne Inhalt
    } catch (e) {
      toast(e?.code === 'device_offline' ? t('backup.dbpanel.device_offline') : (e?.message || t('backup.dbpanel.scan_failed')), { error: true });
      return;
    }
    scan = { before, started: Date.now() };
    renderHeader();
    waitForScan();
  }

  function waitForScan() {
    clearTimeout(scanTimer);
    scanTimer = setTimeout(async () => {
      if (destroyed || !scan) return;
      await load({ quiet: true });
      if (destroyed || !scan) return;
      if (isNewerScan(scan.before, inv?.scannedAt)) {
        scan = null;
        toast(t('backup.dbpanel.rescanned'));
        render();
      } else if (Date.now() - scan.started > SCAN_TIMEOUT_MS) {
        scan = null;
        toast(t('backup.dbpanel.no_answer'), { error: true });
        render();
      } else waitForScan();
    }, SCAN_POLL_MS);
  }

  // --- Änderungen am Modell ------------------------------------------------------------------------------------

  function setCur(next, instanceId = null) {
    cur = next;
    nodeErrors = new Map();
    generalErrors = [];
    if (instanceId) trees.get(instanceId)?.refresh();
    else refreshTrees();
    renderBar();
    renderOrphans();
    el.classList.toggle('db-off', !cur.enabled);
    for (const card of cards.values()) card.update();
  }

  function refreshTrees() {
    for (const t of trees.values()) t.refresh();
  }

  // --- Darstellung: Kopf ------------------------------------------------------------------------------------------

  const headHost = h('div', { class: 'card form-card db-head-card' });
  const orphanHost = h('div', { class: 'db-orphan-host hidden' });
  const instHost = h('div', { class: 'db-instances' });
  const cards = new Map(); // Instanz-ID → { el, update(id) }

  function renderHeader() {
    const focusKey = headHost.contains(document.activeElement) ? document.activeElement.dataset?.fk : null;
    const offline = !device.online;
    const scanning = !!scan;
    const enabled = h('input', { type: 'checkbox', checked: cur.enabled, dataset: { fk: 'enabled' }, onchange: (e) => setCur(withEnabled(cur, e.target.checked)) });
    const defMode = h('select', { class: 'field-input compact field-select', 'aria-label': t('backup.dbpanel.default_label'), dataset: { fk: 'default' }, onchange: (e) => setCur(withDefaultMode(cur, e.target.value)) },
      MODES.map((m) => h('option', { value: m }, MODE_LABELS[m])));
    defMode.value = cur.defaultMode;
    const scanBtn = h('button', { type: 'button', class: 'btn btn-tonal', disabled: offline || scanning, title: offline ? t('backup.device.is_offline') : '', dataset: { fk: 'scan' }, onclick: rescan },
      scanning ? h('span', { class: 'ft-spin', 'aria-hidden': 'true' }) : icon('refresh'), h('span', null, scanning ? t('backup.dbpanel.waiting') : t('backup.dbpanel.rescan')));
    const when = inv?.scannedAt ? t('backup.dbpanel.scanned', { rel: relativeTime(inv.scannedAt), when: dateTime(parseIso(inv.scannedAt)) }) : t('backup.dbpanel.not_scanned');
    replaceChildren(headHost,
      h('div', { class: 'view-note db-principle' }, icon('lock'), h('span', null, readOnlyNote())),
      h('label', { class: 'check-row' }, enabled, h('span', null, t('backup.dbpanel.enable'), h('small', { class: 'field-hint block' }, t('backup.dbpanel.enable_hint')))),
      h('div', { class: 'db-default' },
        h('label', { class: 'field db-default-field' }, h('span', { class: 'field-label' }, t('backup.dbpanel.default_for_new')), defMode,
          h('span', { class: 'field-hint' }, t('backup.dbpanel.default_hint')))),
      h('div', { class: 'db-scanbar' }, h('span', { class: 'db-scan-text' }, when), scanBtn),
      offline ? h('div', { class: 'warn-box inline', role: 'status' }, icon('warning'), h('div', null, h('strong', null, t('backup.dbpanel.offline_title')), h('p', null, inv ? t('backup.dbpanel.offline_inv') : t('backup.dbpanel.offline_noinv')))) : null,
      generalErrorsEl());
    renderOrphans();
    el.classList.toggle('db-off', !cur.enabled);
    if (focusKey) for (const n of headHost.querySelectorAll('[data-fk]')) if (n.dataset.fk === focusKey && !n.disabled) { n.focus({ preventScroll: true }); break; }
  }

  function renderOrphans() {
    const orphans = orphanRules(cur, inv);
    orphanHost.classList.toggle('hidden', !orphans.length);
    replaceChildren(orphanHost, orphans.length ? h('div', { class: 'view-note db-orphans' }, icon('info'),
      h('span', null, t('backup.dbpanel.orphans', { n: orphans.length })),
      h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => setCur(withoutRules(cur, orphans)) }, t('backup.dbpanel.clean_up'))) : null);
  }

  function generalErrorsEl() {
    return h('div', { class: `field-error db-general${generalErrors.length ? '' : ' hidden'}`, role: 'alert' }, generalErrors.join(' '));
  }

  // --- Darstellung: Instanzen ------------------------------------------------------------------------------------------

  function instanceCard(inst) {
    const noAccess = inst.credentialSource === 'none' || !!inst.error;
    const manual = inst.credentialSource === 'manual';
    const engine = ENGINE_LABELS[inst.engine] || inst.engine || t('backup.creds.database');
    const sourceText = CREDENTIAL_LABELS[inst.credentialSource] || inst.credentialSource || '–';
    const summaryEl = h('div', { class: 'db-inst-sum' });
    const enabledBox = h('input', { type: 'checkbox', 'aria-label': t('backup.dbpanel.back_up_instance', { name: `${engine} ${inst.version || ''}`, id: inst.id }), onchange: (e) => setCur(withInstanceEnabled(cur, inst.id, e.target.checked), inst.id) });
    const credBtn = h('button', { type: 'button', class: noAccess ? 'btn' : 'btn btn-text btn-small', onclick: () => openCredentialsDialog({ deviceId: device.id, instance: inst, onSaved: afterCredentials }) },
      icon('key'), h('span', null, noAccess ? t('backup.dbpanel.enter_creds') : manual ? t('backup.dbpanel.change_creds') : t('backup.dbpanel.own_creds')));
    const delBtn = manual ? h('button', { type: 'button', class: 'btn btn-text danger btn-small', onclick: () => removeCredentials(inst) }, icon('trash'), h('span', null, t('backup.dbpanel.delete_creds'))) : null;
    if (!treeStates.has(inst.id)) treeStates.set(inst.id, newTreeState());
    const tree = noAccess && !(inst.databases || []).length ? null : createInstanceTree({
      instance: inst,
      state: treeStates.get(inst.id),
      getSettings: () => cur,
      getLastContent: () => lastContent,
      getErrors: () => nodeErrors,
      onRule: (ref, value) => setCur(withRule(cur, ref, value), inst.id),
      onBulk: (hits, value) => {
        setCur(withBulkRules(cur, inst.id, hits, value), inst.id);
        toast(t('backup.dbpanel.tables_changed', { n: hits.length }));
      },
      onRound: (ref) => {
        setCur(withRoundedTableIntervals(cur, inst.id, ref.database), inst.id);
        toast(t('backup.dbpanel.intervals_adjusted'));
      },
    });
    if (tree) trees.set(inst.id, tree);

    function update() {
      const on = instanceEnabled(cur, inst.id);
      enabledBox.checked = on;
      card.classList.toggle('inst-off', !on || !cur.enabled);
      const s = summarizeInstance(cur, inst);
      replaceChildren(summaryEl, !on || !cur.enabled
        ? h('span', null, cur.enabled ? t('backup.dbpanel.instance_off') : t('backup.dbpanel.all_off'))
        : s.tables ? h('span', null, `${t('backup.dbpanel.n_databases', { n: s.databases })} · ${describeCounts(s)}${s.contentBytes ? ` · ${t('backup.dbpanel.content_approx', { size: formatBytes(s.contentBytes) })}` : ''}`) : null);
    }

    const card = h('div', { class: 'card form-card db-inst' },
      h('div', { class: 'db-inst-head' },
        icon('storage', 'db-inst-icon'),
        h('div', { class: 'db-inst-title' }, h('h3', { class: 'card-title' }, `${engine}${inst.version ? ` ${inst.version}` : ''}`),
          h('div', { class: 'db-inst-sub' }, h('code', null, inst.id), inst.endpoint ? h('span', null, ` · ${inst.endpoint}`) : null, h('span', null, ` · ${t('backup.dbpanel.access', { source: sourceText })}`))),
        h('label', { class: 'check-row db-inst-on' }, enabledBox, h('span', null, t('backup.dbpanel.back_up')))),
      noAccess ? h('div', { class: 'warn-box inline', role: 'alert' }, icon('warning'),
        h('div', null, h('strong', null, inst.credentialSource === 'none' ? t('backup.dbpanel.no_access') : t('backup.dbpanel.access_failed')),
          h('p', null, inst.error ? inst.error : t('backup.dbpanel.no_creds_found')),
          h('p', null, t('backup.dbpanel.enter_creds_hint')))) : null,
      h('div', { class: 'card-actions db-inst-actions' }, credBtn, delBtn),
      summaryEl,
      tree ? tree.el : null);
    cards.set(inst.id, { el: card, update });
    update();
    return card;
  }

  // --- Darstellung: Gesamt -------------------------------------------------------------------------------------------------

  function render() {
    el.classList.toggle('hidden', !applicable());
    if (!applicable()) return;
    trees = new Map();
    cards.clear();
    if (!loaded) {
      replaceChildren(body, h('div', { class: 'card' }, h('div', { class: 'spinner' })));
      return;
    }
    if (loadError && !inv) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, loadError.message || t('backup.dbpanel.load_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    renderHeader();
    const instances = Array.isArray(inv?.instances) ? inv.instances : [];
    if (!inv) {
      replaceChildren(instHost, h('div', { class: 'card db-empty-card' }, icon('storage', 'empty-icon'),
        h('div', { class: 'empty-title' }, t('backup.dbpanel.no_inventory')),
        h('p', { class: 'card-note flush' }, device.online
          ? t('backup.dbpanel.no_inventory_online')
          : t('backup.dbpanel.no_inventory_offline'))));
    } else if (!instances.length) {
      replaceChildren(instHost, h('div', { class: 'card db-empty-card' }, icon('storage', 'empty-icon'),
        h('div', { class: 'empty-title' }, t('backup.dbpanel.none_found')),
        h('p', { class: 'card-note flush' }, t('backup.dbpanel.none_found_text'))));
    } else {
      replaceChildren(instHost, instances.map(instanceCard));
    }
    replaceChildren(body, headHost, orphanHost, instHost, bar);
    renderBar();
  }

  // --- Speichern -------------------------------------------------------------------------------------------------------------------

  function renderBar() {
    const isDirty = dirty();
    replaceChildren(bar,
      isDirty ? h('span', { class: 'dirty-note' }, t('backup.form.unsaved')) : h('span', { class: 'field-hint' }, t('backup.dbpanel.all_saved')),
      h('div', { class: 'grow' }),
      h('button', { type: 'button', class: 'btn btn-tonal', disabled: !isDirty || saving, onclick: reset }, t('backup.form.reset')),
      h('button', { type: 'button', class: 'btn', disabled: !isDirty || saving, onclick: save }, t('common.save')));
  }

  function reset() {
    cur = saved;
    nodeErrors = new Map();
    generalErrors = [];
    render();
  }

  function showValidation(errors) {
    nodeErrors = new Map();
    generalErrors = [];
    for (const e of errors) {
      if (e.rule) {
        nodeErrors.set(nodeKey(e.rule), e.message);
        trees.get(e.rule.instance)?.reveal(e.rule.database, e.rule.table);
      } else generalErrors.push(e.message);
    }
    render();
    const first = el.querySelector('.db-row-error, .db-days-error:not(.hidden), .db-general:not(.hidden)');
    first?.scrollIntoView({ block: 'center', behavior: 'smooth' });
  }

  async function save() {
    const check = validateDbSettings(cur);
    if (!check.ok) {
      showValidation(check.errors);
      toast(t('backup.dbpanel.fix_inputs'), { error: true });
      return;
    }
    const payload = buildApiDbSettings(cur);
    saving = true;
    renderBar();
    try {
      const updated = await api(`/devices/${device.id}`, { method: 'PATCH', json: { settings: mergeDbIntoSettings(device.settings, payload), confirmBackup: false }, retries: 0 });
      device = updated;
      saved = normalizeDbSettings(updated?.settings?.databases ?? payload);
      cur = saved;
      nodeErrors = new Map();
      generalErrors = [];
      toast(t('backup.dbpanel.saved'));
      onSaved?.(updated);
      saving = false;
      render();
    } catch (e) {
      saving = false;
      const fields = e instanceof ApiError && e.status === 422 ? e.extra?.fields : null;
      if (fields && Object.keys(fields).length) {
        const { byNode, general } = mapServerFields(fields, payload.rules);
        nodeErrors = byNode;
        generalErrors = general;
        for (const r of payload.rules) if (byNode.has(nodeKey(r))) trees.get(r.instance)?.reveal(r.database, r.table);
        render();
        el.querySelector('.db-row-error, .db-general:not(.hidden)')?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        toast(t('backup.dbpanel.server_rejected'), { error: true });
      } else {
        generalErrors = [e?.message || t('backup.form.save_failed')];
        renderHeader();
        renderBar();
        toast(generalErrors[0], { error: true });
      }
    }
  }

  // --- Zugangsdaten ---------------------------------------------------------------------------------------------------------------

  async function afterCredentials() {
    // Der Agent holt die Zugangsdaten mit seiner Konfiguration; danach liest er ein
    if (device.online) await rescan();
    else {
      toast(t('backup.dbpanel.offline_scan'));
      load({ quiet: true });
    }
  }

  async function removeCredentials(inst) {
    const ok = await confirmDialog({
      title: t('backup.dbpanel.delete_creds_q'),
      text: t('backup.dbpanel.delete_creds_text'),
      confirm: t('backup.dbpanel.delete'), danger: true,
    });
    if (!ok) return;
    try {
      await deleteCredentials(device.id, inst.id);
      toast(t('backup.dbpanel.creds_deleted'));
      afterCredentials();
    } catch (e) {
      toast(e?.message || t('backup.dbpanel.delete_failed'), { error: true });
    }
  }

  // --- Start ----------------------------------------------------------------------------------------------------------------------------

  render();
  load();
  const stop = poll(() => (scan ? Promise.resolve() : load({ quiet: true })), POLL_MS);
  return {
    el,
    setDevice(d) {
      const wasOnline = device.online;
      device = d;
      el.classList.toggle('hidden', !applicable());
      if (loaded && wasOnline !== d.online && !editing()) renderHeader();
    },
    isDirty: dirty,
    destroy() {
      destroyed = true;
      clearTimeout(scanTimer);
      stop();
    },
  };
}
