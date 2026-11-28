// Dateien → Workspaces: öffentliche Links zu einem eigenen Ordner (docs/API.md „Workspaces“).
// Liste der Workspaces, Anlegen (neuer Ordner unter „Workspaces“ oder vorhandener Ordner), Umbenennen,
// Zielordner ändern, Löschen (der Ordner bleibt). Detailansicht: Links mit „Hochladen erlauben“ /
// „Inhalt ansehen“, Passwort, Ablauf, Größengrenze, Kopieren, Widerrufen, Statistik und Aktivität.
// Alle Namen (Dateien, Hochladende) kommen von Fremden: nur als Text einsetzen.

import { ApiError } from '../api.js';
import { copyText, field, openModal, promptDialog, replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, iconButton, popupMenu, toast } from '../dom.js';
import { pickFolderDialog } from '../filedialogs.js';
import * as fapi from '../filesapi.js';
import { dateTime, parseIso } from '../dates.js';
import { quote, t } from '../i18n.js';
import { filesRoute, workspaceRoute, workspacesRoute } from '../routes.js';
import {
  accessHint, activityText, DEFAULT_FILE_BYTES, isWorkspaceLinkUrl, linkLimits, linkState, linkStats, MAX_LINK_LABEL,
  MAX_WORKSPACE_NAME, splitSize, toLocalInput, validateLinkForm, validateWorkspaceForm, workspaceNameError,
} from '../workspaces.js';
import { activityConsent, consentSummary, workspaceCsvName, workspaceCsvPath } from '../wsconsent.js';
import { downloadApi } from '../filedl.js';
import { passwordInput } from './backuppw.js';
import { filesTabs } from './filetabs.js';
import { linkConsentFields } from './wsconsentui.js';

/** Nach dem Anlegen eines Workspace öffnet dessen Detailansicht gleich den Dialog „Neuer Link“. */
let openLinkDialogFor = null;

const errText = (e, fallback) => {
  if (e instanceof ApiError && e.code === 'validation_failed') return (e.extra?.fields && Object.values(e.extra.fields)[0]) || e.message || fallback;
  if (e instanceof ApiError && e.status === 409) return e.message || t('files.wsv.conflict');
  return e?.message || fallback;
};

const when = (iso) => {
  const ts = parseIso(iso);
  return ts === null ? '–' : dateTime(ts);
};

function folderLine(ws) {
  return ws.folder ? ws.folder.path || ws.folder.name : t('files.wsv.folder_deleted');
}

// --- Anlegen -----------------------------------------------------------------------------

/**
 * Dialog „Neuer Workspace“. `folder` (aus „Dateien“): vorhandener Ordner ist vorausgewählt.
 * @returns {Promise<object|null>} angelegter Workspace oder null
 */
export function createWorkspaceDialog(ctx, { folder = null } = {}) {
  return new Promise((resolve) => {
    let picked = folder ? { id: folder.id, name: folder.name } : null;
    let created = null;
    const name = h('input', { type: 'text', class: 'field-input', maxlength: String(MAX_WORKSPACE_NAME * 2), value: folder?.name || '', placeholder: t('files.wsv.name_placeholder'), autocomplete: 'off', 'aria-label': t('files.wsv.name') });
    const nameField = field(t('files.wsv.name'), name, t('files.wsv.name_hint'));
    const rNew = h('input', { type: 'radio', name: 'ws-target', value: 'new', checked: !folder });
    const rOld = h('input', { type: 'radio', name: 'ws-target', value: 'existing', checked: !!folder });
    const pickedText = h('span', { class: 'ws-picked' });
    const pickBtn = h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: pick }, icon('folder'), h('span', null, t('files.wsv.pick_folder')));
    const folderError = h('div', { class: 'field-error hidden', role: 'alert' });
    const newHint = h('span', { class: 'field-hint block' });
    const formError = h('div', { class: 'field-error hidden', role: 'alert' });
    const ok = h('button', { type: 'submit', class: 'dlg-btn' }, t('files.wsv.create'));
    const form = h('form', { class: 'dlg-form', novalidate: true, onsubmit: (e) => { e.preventDefault(); submit(); } },
      nameField,
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, t('files.wsv.target_folder')),
        h('div', { class: 'radio-group', role: 'radiogroup', 'aria-label': t('files.wsv.target_folder') },
          h('label', { class: 'check-row' }, rNew, h('span', null, t('files.wsv.new_folder_opt'), newHint)),
          h('label', { class: 'check-row' }, rOld, h('span', null, t('files.wsv.existing_opt')))),
        h('div', { class: 'inline-fields ws-pick-row' }, pickBtn, pickedText), folderError),
      h('p', { class: 'field-hint' }, t('files.wsv.create_hint')),
      formError,
      h('div', { class: 'dlg-actions' }, h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('files.wsv.cancel')), ok));
    const m = openModal({ title: t('files.wsv.new_workspace'), content: form, onClose: () => resolve(created) });

    function update() {
      const existing = rOld.checked;
      pickBtn.parentElement.classList.toggle('disabled', !existing);
      pickBtn.disabled = !existing;
      pickedText.textContent = picked ? quote(picked.name) : t('files.wsv.no_folder_yet');
      const n = name.value.trim() || t('files.wsv.name_token');
      newHint.textContent = t('files.wsv.will_create', { name: n });
    }
    async function pick() {
      const res = await pickFolderDialog({ title: t('files.wsv.pick_title'), confirm: t('files.wsv.pick_confirm'), startId: picked?.id || null, note: t('files.wsv.pick_note') });
      if (!res) return;
      picked = res;
      rOld.checked = true;
      if (!name.value.trim() && res.id) name.value = res.name;
      update();
    }
    rNew.addEventListener('change', update);
    rOld.addEventListener('change', update);
    name.addEventListener('input', update);

    async function submit() {
      const target = rOld.checked ? 'existing' : 'new';
      const { errors, payload } = validateWorkspaceForm({ name: name.value, target, folder: picked });
      nameField.setError(errors.name || '');
      folderError.textContent = errors.folder || '';
      folderError.classList.toggle('hidden', !errors.folder);
      formError.classList.add('hidden');
      if (!payload) return;
      ok.disabled = true;
      m.setBusy(true);
      try {
        created = await fapi.createWorkspace(payload.name, payload.folderId);
        m.setBusy(false);
        m.close();
        openLinkDialogFor = created.id;
        toast(t('files.wsv.created', { name: created.name }));
        ctx.navigate(workspaceRoute(created.id));
      } catch (e) {
        m.setBusy(false);
        ok.disabled = false;
        formError.textContent = e instanceof ApiError && e.status === 404 ? t('files.wsv.folder_missing') : errText(e, t('files.wsv.create_failed'));
        formError.classList.remove('hidden');
      }
    }
    update();
  });
}

// --- Liste ------------------------------------------------------------------------------

export function workspacesView(ctx) {
  let items = null;
  let error = null;
  let destroyed = false;

  const body = h('div', { class: 'settings-body ws-admin' });
  const el = h('section', { class: 'view settings ws-view' },
    h('header', { class: 'toolbar files-toolbar' },
      h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('files.wsv.title')), h('div', { class: 'tb-sub' }, t('files.wsv.subtitle'))),
      h('div', { class: 'tb-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => createWorkspaceDialog(ctx) }, icon('add'), h('span', null, t('files.wsv.new_workspace'))))),
    filesTabs(ctx, 'workspaces'),
    h('div', { class: 'settings-scroll' }, body));

  function row(ws) {
    const n = ws.activeLinks ?? 0;
    return h('li', null, h('a', { class: 'dd-item ws-row', href: `/#${workspaceRoute(ws.id)}`, onclick: (e) => { e.preventDefault(); ctx.navigate(workspaceRoute(ws.id)); } },
      icon(ws.folder ? 'folderShared' : 'warning', `ws-row-icon${ws.folder ? '' : ' warn'}`),
      h('div', { class: 'dd-item-text' },
        h('div', { class: 'dd-item-name' }, ws.name, h('span', { class: `badge${n ? ' ok' : ''}` }, n ? t('files.wsv.badge_links', { n }) : t('files.wsv.badge_none'))),
        h('div', { class: 'dd-item-sub' }, t('files.wsv.created_when', { folder: folderLine(ws), when: when(ws.createdAt) }))),
      icon('chevronRight', 'ws-row-go')));
  }

  function render() {
    if (error && !items) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, errText(error, t('files.wsv.list_failed'))),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: load }, t('files.wsv.retry')))));
      return;
    }
    if (!items) {
      replaceChildren(body, h('div', { class: 'spinner' }));
      return;
    }
    if (!items.length) {
      replaceChildren(body, h('div', { class: 'grid-empty static' }, icon('folderShared', 'empty-icon'),
        h('div', { class: 'empty-title' }, t('files.wsv.empty_title')),
        h('div', { class: 'empty-text' }, t('files.wsv.empty_text')),
        h('div', { class: 'empty-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => createWorkspaceDialog(ctx) }, icon('add'), h('span', null, t('files.wsv.new_workspace'))))));
      return;
    }
    replaceChildren(body, h('ul', { class: 'card dd-list ws-list' }, items.map(row)),
      h('p', { class: 'card-note' }, t('files.wsv.delete_note')));
  }

  async function load() {
    try {
      const res = await fapi.listWorkspaces();
      if (destroyed) return;
      items = Array.isArray(res?.workspaces) ? res.workspaces : [];
      error = null;
    } catch (e) {
      if (destroyed) return;
      error = e;
    }
    render();
  }

  render();
  load();
  return { el, destroy() { destroyed = true; } };
}

// --- Link-Dialog --------------------------------------------------------------------------

/**
 * Dialog „Neuer Link“ / „Link bearbeiten“.
 * @returns {Promise<object|null>} angelegter bzw. geänderter WorkspaceLink oder null
 */
function linkDialog(ws, link = null, ownerName = '') {
  return new Promise((resolve) => {
    let result = null;
    const editing = !!link;
    const label = h('input', { type: 'text', class: 'field-input', maxlength: String(MAX_LINK_LABEL * 2), value: link?.label || (editing ? '' : t('files.wsv.default_label')), autocomplete: 'off', 'aria-label': t('files.wsv.label') });
    const labelField = field(t('files.wsv.label'), label, t('files.wsv.label_hint'));
    const up = h('input', { type: 'checkbox', checked: editing ? !!link.canUpload : true });
    const view = h('input', { type: 'checkbox', checked: editing ? !!link.canView : false });
    const hint = h('p', { class: 'ws-hint', 'aria-live': 'polite' });
    const accessError = h('div', { class: 'field-error hidden', role: 'alert' });

    const size = splitSize(link?.maxFileBytes ?? DEFAULT_FILE_BYTES);
    const maxSize = h('input', { type: 'text', inputmode: 'decimal', class: 'field-input narrow', value: size.value, 'aria-label': t('files.wsv.max_file') });
    const maxUnit = h('select', { class: 'field-input field-select compact', 'aria-label': t('files.wsv.unit') }, h('option', { value: 'MB' }, 'MB'), h('option', { value: 'GB' }, 'GB'));
    maxUnit.value = size.unit;
    const sizeError = h('div', { class: 'field-error hidden', role: 'alert' });
    const sizeRow = h('div', { class: 'field' }, h('span', { class: 'field-label' }, t('files.wsv.max_file')), h('div', { class: 'inline-fields' }, maxSize, maxUnit),
      h('span', { class: 'field-hint' }, t('files.wsv.max_file_hint')), sizeError);

    const expires = h('input', { type: 'datetime-local', class: 'field-input', value: toLocalInput(link?.expiresAt), 'aria-label': t('files.wsv.expires_aria') });
    const quick = (labelText, days) => h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => {
      expires.value = days ? toLocalInput(new Date(Date.now() + days * 86_400_000).toISOString()) : '';
    } }, labelText);
    const expiresField = field(t('files.wsv.expires'), expires, t('files.wsv.expires_hint'));
    expiresField.insertBefore(h('div', { class: 'inline-fields ws-quick' }, quick(t('files.wsv.in_1'), 1), quick(t('files.wsv.in_7'), 7), quick(t('files.wsv.in_30'), 30), quick(t('files.wsv.never'), 0)), expiresField.lastChild);

    const protect = h('input', { type: 'checkbox', checked: !!link?.passwordProtected });
    const pw = passwordInput(editing && link.passwordProtected ? t('files.wsv.new_password') : t('files.wsv.password'));
    pw.field.querySelector('.field-label').after(h('span', { class: 'field-hint' }, editing && link.passwordProtected
      ? t('files.wsv.pw_keep')
      : t('files.wsv.pw_new')));

    // Urhebernennung und Nutzungsrecht (nur mit „Hochladen erlauben“)
    const consent = linkConsentFields(link, ownerName);

    const formError = h('div', { class: 'field-error hidden', role: 'alert' });
    const ok = h('button', { type: 'submit', class: 'dlg-btn' }, editing ? t('files.wsv.save') : t('files.wsv.create_link'));
    const form = h('form', { class: 'dlg-form', novalidate: true, onsubmit: (e) => { e.preventDefault(); submit(); } },
      labelField,
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, t('files.wsv.what_guests')),
        h('label', { class: 'check-row' }, up, h('span', null, h('strong', null, t('files.wsv.allow_upload')), h('span', { class: 'field-hint block' }, t('files.wsv.allow_upload_hint')))),
        h('label', { class: 'check-row' }, view, h('span', null, h('strong', null, t('files.wsv.allow_view')), h('span', { class: 'field-hint block' }, t('files.wsv.allow_view_hint')))),
        hint, accessError),
      sizeRow,
      consent.el,
      expiresField,
      h('div', { class: 'field' }, h('label', { class: 'check-row' }, protect, h('span', null, h('strong', null, t('files.wsv.protect')))), pw.field),
      formError,
      h('div', { class: 'dlg-actions' }, h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('files.wsv.cancel')), ok));
    const m = openModal({ title: editing ? t('files.wsv.edit_link_title', { label: link.label }) : t('files.wsv.new_link_title', { name: ws.name }), content: form, wide: true, onClose: () => resolve(result) });

    function update() {
      hint.textContent = accessHint(up.checked, view.checked);
      hint.classList.toggle('warn', !up.checked && !view.checked);
      maxSize.disabled = !up.checked;
      maxUnit.disabled = !up.checked;
      sizeRow.classList.toggle('disabled', !up.checked);
      consent.setUpload(up.checked);
      pw.field.classList.toggle('hidden', !protect.checked);
    }
    for (const c of [up, view, protect]) c.addEventListener('change', update);
    protect.addEventListener('change', () => { if (protect.checked) pw.input.focus(); });

    const showErr = (target, msg) => {
      if (typeof target.setError === 'function') target.setError(msg || '');
      else {
        target.textContent = msg || '';
        target.classList.toggle('hidden', !msg);
      }
    };

    async function submit() {
      const f = { label: label.value, canUpload: up.checked, canView: view.checked, protect: protect.checked, password: pw.input.value, expires: expires.value, maxSize: maxSize.value, maxUnit: maxUnit.value };
      const { errors, payload: base } = validateLinkForm(f, { link });
      // ohne „Hochladen erlauben“ bleiben die Einstellungen unverändert (und unsichtbar)
      const c = up.checked ? consent.result() : { errors: {}, payload: {} };
      consent.showError(c.errors.usageText);
      const payload = base && !c.errors.usageText ? { ...base, ...c.payload } : null;
      showErr(labelField, errors.label);
      showErr(accessError, errors.access);
      showErr(sizeError, errors.maxSize);
      showErr(expiresField, errors.expires);
      pw.field.setError(errors.password || '');
      showErr(formError, '');
      if (!payload) return;
      if (editing && !Object.keys(payload).length) {
        m.close();
        return;
      }
      ok.disabled = true;
      m.setBusy(true);
      try {
        result = editing ? await fapi.updateWorkspaceLink(link.id, payload) : await fapi.createWorkspaceLink(ws.id, payload);
        m.setBusy(false);
        m.close();
      } catch (e) {
        m.setBusy(false);
        ok.disabled = false;
        const fields = e instanceof ApiError ? e.extra?.fields || {} : {};
        if (fields.label) showErr(labelField, fields.label);
        if (fields.password) pw.field.setError(fields.password);
        if (fields.expiresAt) showErr(expiresField, fields.expiresAt);
        if (fields.maxFileBytes) showErr(sizeError, fields.maxFileBytes);
        if (fields.canUpload || fields.canView) showErr(accessError, fields.canUpload || fields.canView);
        if (fields['usageRights.text'] || fields.usageRights) consent.showError(fields['usageRights.text'] || fields.usageRights);
        if (!Object.keys(fields).length) showErr(formError, e instanceof ApiError && e.status === 404 ? t('files.wsv.link_inactive') : errText(e, t('files.wsv.save_failed')));
      }
    }
    update();
  });
}

// --- Detail -------------------------------------------------------------------------------

export function workspaceView(ctx, { id }) {
  let ws = null;
  let activity = null;
  let error = null;
  let destroyed = false;
  let showRevoked = false;

  const titleEl = h('h1', { class: 'tb-title' }, t('files.wsv.title_one'));
  const subEl = h('div', { class: 'tb-sub' });
  const actions = h('div', { class: 'tb-actions' });
  const body = h('div', { class: 'settings-body ws-admin' });
  const el = h('section', { class: 'view settings ws-view' },
    h('header', { class: 'toolbar files-toolbar' },
      iconButton('back', t('files.wsv.back_all'), () => ctx.navigate(workspacesRoute()), 'tb-back'),
      h('div', { class: 'tb-titles' }, titleEl, subEl), actions),
    filesTabs(ctx, 'workspaces'),
    h('div', { class: 'settings-scroll' }, body));

  // --- Aktionen am Workspace ---------------------------------------------------------------
  async function rename() {
    const res = await promptDialog({
      title: t('files.wsv.rename_title'), label: t('files.wsv.name'), value: ws.name, confirm: t('files.wsv.rename'),
      hint: t('files.wsv.rename_hint'),
      validate: (v) => workspaceNameError(v),
      action: async (v) => {
        try {
          return await fapi.updateWorkspace(ws.id, { name: v.trim() });
        } catch (e) {
          throw new Error(errText(e, t('files.wsv.rename_failed')));
        }
      },
    });
    if (res && typeof res === 'object') {
      toast(t('files.wsv.renamed'));
      load();
    }
  }

  async function changeFolder() {
    const res = await pickFolderDialog({ title: t('files.wsv.new_target'), confirm: t('files.wsv.pick_confirm'), startId: ws.folder?.id || null,
      note: t('files.wsv.new_target_note') });
    if (!res) return;
    if (!res.id) return void toast(t('files.ws.root_not_allowed'), { error: true });
    try {
      await fapi.updateWorkspace(ws.id, { folderId: res.id });
      toast(t('files.wsv.target_now', { name: res.name }));
      load();
    } catch (e) {
      toast(e instanceof ApiError && e.status === 404 ? t('files.wsv.folder_missing') : errText(e, t('files.wsv.change_failed')), { error: true });
    }
  }

  async function remove() {
    const ok = await confirmDialog({
      title: t('files.wsv.delete_title', { name: ws.name }),
      text: t('files.wsv.delete_text', { keep: ws.folder ? t('files.wsv.delete_keep', { name: ws.folder.name }) : '' }).trim(),
      confirm: t('files.wsv.delete'), danger: true,
    });
    if (!ok) return;
    try {
      await fapi.deleteWorkspace(ws.id);
      toast(t('files.wsv.deleted'));
      ctx.navigate(workspacesRoute(), { replace: true });
    } catch (e) {
      toast(errText(e, t('files.wsv.delete_failed')), { error: true });
    }
  }

  async function newLink() {
    if (!ws.folder) return void toast(t('files.wsv.pick_new_first'), { error: true });
    const link = await linkDialog(ws, null, ctx.session?.user?.displayName || '');
    if (!link) return;
    toast(t('files.wsv.link_created', { label: link.label }), { action: t('files.wsv.copy_link'), onAction: () => copy(link.url) });
    load();
  }

  async function editLink(link) {
    const res = await linkDialog(ws, link, ctx.session?.user?.displayName || '');
    if (res) {
      toast(t('files.wsv.link_saved'));
      load();
    }
  }

  async function revoke(link) {
    const ok = await confirmDialog({ title: t('files.wsv.revoke_title', { label: link.label }), text: t('files.wsv.revoke_text'), confirm: t('files.wsv.revoke'), danger: true });
    if (!ok) return;
    try {
      await fapi.revokeWorkspaceLink(link.id);
      toast(t('files.wsv.revoked'));
      load();
    } catch (e) {
      toast(errText(e, t('files.wsv.revoke_failed')), { error: true });
    }
  }

  /** Schalter direkt an der Karte: sofort speichern, bei Fehler zurückstellen. */
  async function toggle(link, key, input) {
    const next = input.checked;
    const other = key === 'canUpload' ? link.canView : link.canUpload;
    if (!next && !other) {
      input.checked = true;
      toast(t('files.wsv.keep_one'), { error: true, timeout: 7000 });
      return;
    }
    input.disabled = true;
    try {
      const res = await fapi.updateWorkspaceLink(link.id, { [key]: next });
      Object.assign(link, res && typeof res === 'object' ? res : { [key]: next });
      render();
    } catch (e) {
      input.checked = !next;
      input.disabled = false;
      toast(errText(e, t('files.wsv.save_failed')), { error: true });
    }
  }

  async function copy(url) {
    toast((await copyText(url)) ? t('files.wsv.link_copied') : t('files.wsv.copy_manual'), { error: false });
  }

  // --- Darstellung ---------------------------------------------------------------------------
  function linkCard(link) {
    const now = Date.now();
    const state = linkState(link, now);
    const active = state === 'active';
    const badges = [
      h('span', { class: `badge${active ? ' ok' : ''}` }, { active: t('files.wsv.state_active'), expired: t('files.wsv.state_expired'), revoked: t('files.wsv.state_revoked') }[state]),
      link.canUpload ? h('span', { class: 'badge' }, t('files.wsv.badge_upload')) : null,
      link.canView ? h('span', { class: 'badge' }, t('files.wsv.badge_view')) : null,
      link.passwordProtected ? h('span', { class: 'badge' }, icon('key', 'fl-mini'), t('files.wsv.badge_password')) : null,
    ];
    const sw = (key, text) => {
      const input = h('input', { type: 'checkbox', checked: !!link[key], disabled: !active });
      input.addEventListener('change', () => toggle(link, key, input));
      return h('label', { class: 'dv-switch ws-switch' }, input, h('span', null, text));
    };
    const urlOk = isWorkspaceLinkUrl(link.url);
    const urlInput = h('input', { type: 'text', class: 'field-input mono', readonly: true, value: link.url || '', 'aria-label': t('files.wsv.url_aria', { label: link.label }), onfocus: (e) => e.target.select() });
    return h('article', { class: `card ws-link ${state}` },
      h('div', { class: 'ws-link-head' },
        h('h3', { class: 'ws-link-title' }, link.label),
        h('div', { class: 'ws-badges' }, badges)),
      active ? h('div', { class: 'ws-switches' }, sw('canUpload', t('files.wsv.allow_upload')), sw('canView', t('files.wsv.allow_view'))) : null,
      h('p', { class: 'ws-hint' }, active ? accessHint(link.canUpload, link.canView) : state === 'expired' ? t('files.wsv.expired_hint') : t('files.wsv.revoked_when', { when: when(link.revokedAt) })),
      active && urlOk ? h('div', { class: 'ws-url' }, urlInput,
        h('button', { type: 'button', class: 'btn', onclick: () => copy(link.url) }, icon('copy'), h('span', null, t('files.wsv.copy'))),
        h('a', { class: 'btn btn-tonal', href: link.url, target: '_blank', rel: 'noopener noreferrer' }, icon('openNew'), h('span', null, t('files.wsv.open')))) : null,
      consentSummary(link) ? h('p', { class: 'ws-consent-sum' }, icon('info', 'fl-mini'), ' ', consentSummary(link)) : null,
      h('div', { class: 'ws-meta' }, h('span', null, linkLimits(link, now)), h('span', null, linkStats(link, now))),
      state !== 'revoked' ? h('div', { class: 'card-actions' },
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => editLink(link) }, icon('edit'), h('span', null, t('files.wsv.edit'))),
        h('button', { type: 'button', class: 'btn btn-tonal btn-small danger', onclick: () => revoke(link) }, t('files.wsv.revoke'))) : null);
  }

  function activityList() {
    if (activity === null) return h('div', { class: 'spinner' });
    if (activity instanceof Error) return h('p', { class: 'card-note flush' }, errText(activity, t('files.wsv.activity_failed')));
    if (!activity.length) return h('p', { class: 'card-note flush' }, t('files.wsv.activity_empty'));
    const now = Date.now();
    return h('ul', { class: 'ws-activity' }, activity.map((item) => {
      const a = activityText(item, now);
      const extra = activityConsent(item);
      return h('li', { class: `ws-act${a.warn ? ' warn' : ''}` }, icon(a.icon, 'ws-act-icon'),
        h('div', { class: 'ws-act-text' }, h('div', { class: 'ws-act-title' }, a.title), h('div', { class: 'ws-act-sub', title: when(item.at) }, a.sub),
          extra ? h('div', { class: 'ws-act-sub ws-act-consent' }, extra) : null));
    }));
  }

  function render() {
    replaceChildren(actions);
    if (error && !ws) {
      const gone = error instanceof ApiError && error.status === 404;
      titleEl.textContent = gone ? t('files.wsv.not_found') : t('files.wsv.title_one');
      subEl.textContent = '';
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, gone ? t('files.wsv.gone') : errText(error, t('files.wsv.load_failed'))),
        h('div', { class: 'card-actions' }, gone ? h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate(workspacesRoute()) }, t('files.wsv.back_all')) : h('button', { type: 'button', class: 'btn', onclick: load }, t('files.wsv.retry')))));
      return;
    }
    if (!ws) {
      replaceChildren(body, h('div', { class: 'spinner' }));
      return;
    }
    titleEl.textContent = ws.name;
    document.title = t('files.wsv.page_title', { name: ws.name });
    subEl.textContent = t('files.wsv.target_line', { folder: folderLine(ws) });
    actions.append(
      h('button', { type: 'button', class: 'btn', disabled: !ws.folder, onclick: newLink }, icon('add'), h('span', null, t('files.wsv.new_link'))),
      iconButton('more', t('files.wsv.more_actions'), (e) => popupMenu(e.currentTarget, [
        ...(ws.folder ? [{ label: t('files.wsv.open_folder'), icon: 'folder', onClick: () => ctx.navigate(filesRoute(ws.folder.id)) }] : []),
        { label: t('files.wsv.rename'), icon: 'edit', onClick: rename },
        { label: t('files.wsv.change_folder'), icon: 'moveTo', onClick: changeFolder },
        { label: t('files.wsv.delete_ws'), icon: 'trash', danger: true, onClick: remove },
      ])));
    const links = Array.isArray(ws.links) ? ws.links : [];
    const now = Date.now();
    const current = links.filter((l) => !l.revokedAt);
    const revoked = links.filter((l) => l.revokedAt);
    const activeCount = current.filter((l) => linkState(l, now) === 'active').length;
    replaceChildren(body,
      ws.folder ? null : h('div', { class: 'warn-box' }, icon('warning'), h('div', null, h('strong', null, t('files.wsv.folder_gone_title')),
        h('p', null, t('files.wsv.folder_gone_text'))),
        h('button', { type: 'button', class: 'btn btn-tonal', onclick: changeFolder }, t('files.wsv.pick_folder'))),
      h('div', { class: 'card ws-folder' },
        icon('folder', 'ws-folder-icon'),
        h('div', { class: 'dd-item-text' }, h('div', { class: 'dd-item-name' }, ws.folder ? ws.folder.name : t('files.wsv.no_target')),
          h('div', { class: 'dd-item-sub' }, ws.folder ? t('files.wsv.folder_sub', { path: ws.folder.path || '' }) : t('files.wsv.permanently_deleted'))),
        ws.folder ? h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => ctx.navigate(filesRoute(ws.folder.id)) }, t('files.wsv.open_folder')) : null),
      h('h2', { class: 'section-title' }, current.length ? t('files.wsv.links_n', { n: activeCount }) : t('files.wsv.links')),
      current.length ? h('div', { class: 'ws-links' }, current.map(linkCard))
        : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('files.wsv.no_links')),
          ws.folder ? h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: newLink }, icon('add'), h('span', null, t('files.wsv.new_link')))) : null),
      revoked.length ? h('button', { type: 'button', class: 'btn btn-text ws-revoked-toggle', 'aria-expanded': showRevoked ? 'true' : 'false', onclick: () => { showRevoked = !showRevoked; render(); } },
        showRevoked ? t('files.wsv.hide_revoked') : t('files.wsv.show_revoked', { n: revoked.length })) : null,
      revoked.length && showRevoked ? h('div', { class: 'ws-links' }, revoked.map(linkCard)) : null,
      h('div', { class: 'ws-section-head' }, h('h2', { class: 'section-title' }, t('files.wsv.activity')),
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', title: t('files.wsv.csv_title'), onclick: downloadCsv }, icon('download'), h('span', null, t('files.wsv.csv'))),
        iconButton('refresh', t('files.wsv.refresh_activity'), loadActivity)),
      h('div', { class: 'card' }, activityList()));
  }

  async function downloadCsv() {
    const path = workspaceCsvPath(ws?.id);
    if (!path) return;
    try {
      await downloadApi(path, { filename: workspaceCsvName(ws.name) });
    } catch (e) {
      toast(errText(e, t('files.wsv.csv_failed')), { error: true });
    }
  }

  async function loadActivity() {
    try {
      const res = await fapi.workspaceActivity(id, 100);
      if (destroyed) return;
      activity = Array.isArray(res?.items) ? res.items : [];
    } catch (e) {
      if (destroyed) return;
      activity = e instanceof Error ? e : new Error(t('files.wsv.error'));
    }
    render();
  }

  async function load() {
    try {
      const res = await fapi.getWorkspace(id);
      if (destroyed) return;
      ws = res;
      error = null;
    } catch (e) {
      if (destroyed) return;
      error = e;
    }
    render();
    if (ws && openLinkDialogFor === id) {
      openLinkDialogFor = null;
      newLink();
    }
  }

  const onVisible = () => { if (!document.hidden && ws) { load(); loadActivity(); } };
  document.addEventListener('visibilitychange', onVisible);
  render();
  load();
  loadActivity();
  return {
    el,
    destroy() {
      destroyed = true;
      document.removeEventListener('visibilitychange', onVisible);
    },
  };
}
