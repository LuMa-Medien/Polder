// Dialoge zu „Dateien“: Zielordner wählen, Teilen (Mitglieder), Versionen.

import { ApiError } from './api.js';
import { field, openModal, replaceChildren } from './dialogs.js';
import { confirmDialog, h, icon, iconButton, toast } from './dom.js';
import { downloadNode } from './filedl.js';
import * as fapi from './filesapi.js';
import { dateTime, parseIso } from './dates.js';
import { formatBytes, relativeTime } from './fmt.js';
import { t } from './i18n.js';
import { buildCrumbs, ROLE_LABELS } from './names.js';

const errText = (e, fallback = t('files.dlg.action_failed')) => e?.message || fallback;

// --- Zielordner wählen ----------------------------------------------------------------

/**
 * Ordnerauswahl (Verschieben, Sync-Ziel). Zeigt nur Ordner; `excludeIds` (z. B. die verschobenen
 * Ordner) sind nicht auswählbar und nicht zu öffnen.
 * @returns {Promise<{id: string|null, name: string}|null>} null bei Abbruch; id null = eigene Wurzel
 */
export function pickFolderDialog({ title = t('files.dlg.pick_title'), confirm = t('files.dlg.pick_confirm'), excludeIds = [], startId = null, note = '' }) {
  return new Promise((resolve) => {
    const exclude = new Set(excludeIds);
    let currentId = startId;
    let current = null; // FileNode des aktuellen Ordners
    let result = null;
    let seq = 0;
    const crumbsEl = h('nav', { class: 'pick-crumbs', 'aria-label': t('files.dlg.path') });
    const list = h('div', { class: 'pick-list', role: 'listbox', 'aria-label': t('files.dlg.folders') });
    const status = h('div', { class: 'pick-status' });
    const more = h('button', { type: 'button', class: 'btn btn-text hidden' }, t('files.dlg.load_more'));
    const ok = h('button', { type: 'button', class: 'dlg-btn', onclick: () => { result = { id: currentId, name: current?.name || t('files.dlg.my_files') }; m.close(); } }, confirm);
    const content = [note ? h('p', { class: 'dlg-text left' }, note) : null, crumbsEl, list, status, more];
    const m = openModal({
      title, content, wide: true,
      actions: [h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('files.dlg.cancel')), ok],
      onClose: () => resolve(result),
    });
    let cursor = null;

    async function open(id, append = false) {
      const my = ++seq;
      if (!append) {
        replaceChildren(list);
        status.textContent = t('files.dlg.loading');
      }
      try {
        const res = await fapi.listChildren(id, { cursor: append ? cursor : undefined, limit: 200 });
        if (my !== seq) return;
        currentId = id;
        if (!append) current = res.folder;
        cursor = res.nextCursor || null;
        more.classList.toggle('hidden', !cursor);
        if (!append) renderCrumbs(res);
        const folders = res.items.filter((n) => n.kind === 'folder' && !exclude.has(n.id));
        for (const f of folders) {
          list.append(h('button', { type: 'button', class: 'pick-item', role: 'option', onclick: () => open(f.id) },
            icon(f.shared ? 'folderShared' : 'folder'), h('span', null, f.name), icon('chevronRight', 'pick-go')));
        }
        status.textContent = list.children.length ? '' : t('files.dlg.no_subfolders');
        if (!append) ok.disabled = false;
      } catch (e) {
        if (my !== seq) return;
        status.textContent = errText(e, t('files.dlg.folders_failed'));
        ok.disabled = true;
      }
    }

    function renderCrumbs(res) {
      const crumbs = buildCrumbs(res.path, res.folder);
      const root = res.folder && res.folder.role && res.folder.role !== 'owner' ? null : t('files.dlg.my_files');
      replaceChildren(crumbsEl);
      const add = (label, id, last) => {
        crumbsEl.append(last ? h('span', { class: 'crumb current', 'aria-current': 'page' }, label) : h('button', { type: 'button', class: 'crumb', onclick: () => open(id) }, label));
        if (!last) crumbsEl.append(icon('chevronRight', 'crumb-sep'));
      };
      if (root) add(root, null, crumbs.length === 0);
      crumbs.forEach((c, i) => add(c.name, c.id, i === crumbs.length - 1));
    }

    more.addEventListener('click', () => open(currentId, true));
    open(currentId);
  });
}

// --- Teilen ---------------------------------------------------------------------------

const stateLabel = (s) => (['invited', 'accepted', 'declined', 'revoked'].includes(s) ? t(`files.dlg.state_${s}`) : s);

/** Dialog „Teilen“ für einen Ordner: Mitglieder, Rolle ändern, entfernen, per E-Mail einladen. */
export function shareDialog(node, { onChange } = {}) {
  const listEl = h('div', { class: 'share-list' });
  const email = h('input', { type: 'email', class: 'field-input', placeholder: 'name@example.org', autocomplete: 'off', spellcheck: 'false', required: true, 'aria-label': t('files.dlg.email') });
  const role = h('select', { class: 'field-input field-select', 'aria-label': t('files.dlg.role') },
    h('option', { value: 'viewer' }, t('files.dlg.role_viewer')),
    h('option', { value: 'editor' }, t('files.dlg.role_editor')));
  const message = h('input', { type: 'text', class: 'field-input', placeholder: t('files.dlg.message_optional'), maxlength: 500, 'aria-label': t('files.dlg.message') });
  const emailField = field(t('files.dlg.email'), email);
  const inviteBtn = h('button', { type: 'submit', class: 'btn' }, icon('personAdd'), h('span', null, t('files.dlg.invite')));
  const form = h('form', { class: 'share-form', novalidate: true, onsubmit: async (e) => {
    e.preventDefault();
    const addr = email.value.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(addr)) return emailField.setError(t('files.dlg.email_invalid'));
    emailField.setError('');
    inviteBtn.disabled = true;
    try {
      await fapi.inviteMember(node.id, addr, role.value, message.value.trim());
      toast(t('files.dlg.invite_sent', { addr }));
      email.value = '';
      message.value = '';
      changed = true;
      await load();
    } catch (err) {
      emailField.setError(err instanceof ApiError && err.code === 'validation_failed' ? (err.extra?.fields && Object.values(err.extra.fields)[0]) || err.message : errText(err));
    } finally {
      inviteBtn.disabled = false;
    }
  } }, emailField, field(t('files.dlg.role'), role), field(t('files.dlg.message'), message), h('div', { class: 'share-actions' }, inviteBtn));
  let changed = false;
  const m = openModal({
    title: t('files.dlg.share_title', { name: node.name }), wide: true,
    content: [h('h3', { class: 'dlg-sub' }, t('files.dlg.people_with_access')), listEl, h('h3', { class: 'dlg-sub' }, t('files.dlg.invite_person')), form,
      h('p', { class: 'field-hint' }, t('files.dlg.share_hint'))],
    actions: [h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => m.close() }, t('files.dlg.done'))],
    onClose: () => { if (changed) onChange?.(); },
  });

  async function load() {
    replaceChildren(listEl, h('div', { class: 'spinner' }));
    let members;
    try {
      members = (await fapi.listMembers(node.id)).members || [];
    } catch (e) {
      replaceChildren(listEl, h('div', { class: 'field-error' }, errText(e, t('files.dlg.members_failed'))));
      return;
    }
    members = members.filter((x) => x.state !== 'revoked');
    replaceChildren(listEl);
    listEl.append(h('div', { class: 'share-row owner' },
      h('div', { class: 'avatar small' }, t('files.dlg.me')), h('div', { class: 'share-who' }, h('div', { class: 'share-name' }, t('files.dlg.you_owner')))));
    for (const mem of members) listEl.append(memberRow(mem));
    if (!members.length) listEl.append(h('div', { class: 'card-note' }, t('files.dlg.not_shared')));
  }

  function memberRow(mem) {
    const name = mem.user?.displayName || mem.email;
    const sel = h('select', { class: 'field-input field-select compact', 'aria-label': t('files.dlg.role_of', { name }), onchange: async () => {
      const prev = mem.role;
      try {
        await fapi.changeRole(mem.id, sel.value);
        mem.role = sel.value;
        changed = true;
        toast(t('files.dlg.role_changed'));
      } catch (e) {
        sel.value = prev;
        toast(errText(e), { error: true });
      }
    } }, h('option', { value: 'viewer' }, ROLE_LABELS.viewer), h('option', { value: 'editor' }, ROLE_LABELS.editor));
    sel.value = mem.role;
    sel.disabled = mem.state === 'declined'; // PATCH gilt nur für offene oder angenommene Mitgliedschaften
    const remove = iconButton('close', t('files.dlg.remove_aria', { name }), async () => {
      const ok = await confirmDialog({ title: t('files.dlg.remove_title', { name }), text: t('files.dlg.remove_text'), confirm: t('files.dlg.remove'), danger: true });
      if (!ok) return;
      try {
        await fapi.removeMember(mem.id);
        changed = true;
        toast(t('files.dlg.access_revoked'));
        load();
      } catch (e) {
        toast(errText(e), { error: true });
      }
    });
    return h('div', { class: 'share-row' },
      h('div', { class: 'avatar small' }, (name || '?').trim().charAt(0).toUpperCase()),
      h('div', { class: 'share-who' },
        h('div', { class: 'share-name' }, name),
        mem.user && mem.email ? h('div', { class: 'share-mail' }, mem.email) : null,
        h('div', { class: `share-state ${mem.state}` }, stateLabel(mem.state), mem.state === 'invited' && mem.invitedAt ? ` · ${relativeTime(mem.invitedAt)}` : '')),
      sel, remove);
  }

  load();
  return m;
}

// --- Versionen ------------------------------------------------------------------------

/** Versionen einer Datei: ältere herunterladen oder wiederherstellen (wird eine neue Version). */
export function versionsDialog(node, { onChange } = {}) {
  const listEl = h('div', { class: 'ver-list' }, h('div', { class: 'spinner' }));
  let changed = false;
  const m = openModal({
    title: t('files.dlg.versions_title', { name: node.name }), wide: true,
    content: [listEl, h('p', { class: 'field-hint' }, t('files.dlg.versions_hint'))],
    actions: [h('button', { type: 'button', class: 'dlg-btn dlg-btn-wide', onclick: () => m.close() }, t('files.dlg.close'))],
    onClose: () => { if (changed) onChange?.(); },
  });

  async function load() {
    let versions;
    try {
      versions = (await fapi.listVersions(node.id)).versions || [];
    } catch (e) {
      replaceChildren(listEl, h('div', { class: 'field-error' }, errText(e, t('files.dlg.versions_failed'))));
      return;
    }
    replaceChildren(listEl);
    for (const v of versions) {
      const who = v.createdBy?.displayName || '';
      listEl.append(h('div', { class: `ver-row${v.current ? ' current' : ''}` },
        h('div', { class: 'ver-main' },
          h('div', { class: 'ver-title' }, dateTime(parseIso(v.createdAt)), v.current ? h('span', { class: 'badge ok' }, t('files.dlg.current')) : null),
          h('div', { class: 'ver-sub' }, [formatBytes(v.size), who, v.deviceName].filter(Boolean).join(' · '))),
        iconButton('download', t('files.dlg.download_version'), () => downloadNode(node, v.id).catch((e) => toast(errText(e), { error: true }))),
        v.current ? null : iconButton('restore', t('files.dlg.restore_version'), async () => {
          const ok = await confirmDialog({ title: t('files.dlg.restore_title'), text: t('files.dlg.restore_text', { date: dateTime(parseIso(v.createdAt)) }), confirm: t('files.dlg.restore') });
          if (!ok) return;
          try {
            await fapi.restoreVersion(node.id, v.id);
            changed = true;
            toast(t('files.dlg.restored'));
            load();
          } catch (e) {
            toast(errText(e), { error: true });
          }
        })));
    }
    if (!versions.length) listEl.append(h('div', { class: 'card-note' }, t('files.dlg.no_versions')));
  }
  load();
  return m;
}
