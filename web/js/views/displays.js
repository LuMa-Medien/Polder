// Einstellungen → Dashboard-Displays: geheime Links, die das Dashboard ohne Anmeldung zeigen (z. B. auf einem
// Monitor im Büro). Anlegen (Link erscheint genau einmal), Link kopieren, bearbeiten (Bezeichnung, Auswahl der
// Server/PCs/Storage Boxen, Kacheln je Seite und Rotation – der Link bleibt gleich), widerrufen.
// API: GET/POST /dashboard/displays, PATCH/DELETE /dashboard/displays/{id} (docs/API.md „Dashboard-Anzeige ohne Anmeldung“).

import { api } from '../api.js';
import { copyText, field, replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, iconButton, toast } from '../dom.js';
import { dateTime, parseIso } from '../dates.js';
import { relativeTime } from '../fmt.js';
import { t } from '../i18n.js';
import { uiAbilities } from '../perms.js';
import { dashboardRoute } from '../routes.js';

export function dashboardDisplaysView(ctx) {
  let displays = null;
  let error = null;
  let created = null; // { id, url, label } – nur bis zum Verlassen der Seite
  let destroyed = false;

  const body = h('div', { class: 'settings-body' });
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' },
      iconButton('back', t('dashboard.detail.to_dashboard'), () => ctx.navigate(dashboardRoute()), 'tb-back'),
      h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('dashboard.dd.title')), h('div', { class: 'tb-sub' }, t('dashboard.dd.subtitle')))),
    h('div', { class: 'settings-scroll' }, body));

  /** Server, PCs und Storage Boxen zur Auswahl (Sicht des Nutzers, mit PCs) – einmal geladen, für alle Formulare. */
  let objects = null;
  let objectsError = null;
  const objectsReady = (async () => {
    try {
      const res = await api('/dashboard?includeDesktops=1');
      objects = {
        servers: (res?.servers || []).map((x) => x?.device).filter((d) => d?.id).map((d) => ({ key: `device:${d.id}`, name: d.name || t('dashboard.dd.device'), kind: d.kind })),
        boxes: (res?.storageBoxes || []).filter((b) => b?.id).map((b) => ({ key: `box:${b.id}`, name: b.name || b.id })),
      };
    } catch (e) {
      objectsError = e;
    }
  })();

  const createForm = settingsForm({
    title: t('dashboard.dd.new_title'),
    submitText: t('dashboard.dd.create'),
    initial: { label: '', includeDesktops: false, items: null, perPage: null, rotateSeconds: 30 },
    onSubmit: async (v) => {
      const res = await api('/dashboard/displays', { method: 'POST', json: v, retries: 0 });
      if (destroyed) return;
      created = { id: res.id, url: res.url, label: v.label };
      createForm.reset();
      renderCreated();
      await load();
    },
  });
  const form = createForm.el;

  /**
   * Formular für Bezeichnung, Auswahl und Rotation (Anlegen und Bearbeiten).
   * @param {{title: string, submitText: string, initial: object, onSubmit: (v: object) => Promise<void>, onCancel?: () => void}} o
   */
  function settingsForm(o) {
    const label = h('input', { type: 'text', class: 'field-input', maxlength: '100', placeholder: t('dashboard.dd.placeholder'), autocomplete: 'off' });
    const labelField = field(t('dashboard.dd.label'), label, t('dashboard.dd.label_hint'));
    const uid = Math.random().toString(36).slice(2, 8);
    const modeAll = h('input', { type: 'radio', name: `dd-mode-${uid}`, value: 'all' });
    const modeSel = h('input', { type: 'radio', name: `dd-mode-${uid}`, value: 'sel' });
    const desktops = h('input', { type: 'checkbox' });
    const pickHost = h('div', { class: 'dd-pick' });
    const pickError = h('div', { class: 'field-error hidden', role: 'alert' });
    const perPage = h('input', { type: 'number', class: 'field-input dd-num', min: '1', max: '50', step: '1', placeholder: 'alle', inputmode: 'numeric' });
    const seconds = h('input', { type: 'number', class: 'field-input dd-num', min: '5', max: '3600', step: '1', inputmode: 'numeric' });
    const perField = field(t('dashboard.dd.per_page'), perPage, t('dashboard.dd.per_page_hint'));
    const secField = field(t('dashboard.dd.seconds'), seconds, t('dashboard.dd.seconds_hint'));
    const summary = h('p', { class: 'card-note dd-summary', 'aria-live': 'polite' });
    const submit = h('button', { type: 'submit', class: 'btn' }, icon(o.onCancel ? 'check' : 'add'), h('span', null, o.submitText));
    let selected = new Set();

    function pickList() {
      if (objectsError) return h('p', { class: 'card-note flush' }, t('dashboard.dd.load_objects_failed'));
      if (!objects) return h('div', { class: 'spinner' });
      const groups = [
        [t('dashboard.dd.g_servers'), objects.servers.filter((x) => x.kind === 'server')],
        [t('dashboard.dd.g_pcs'), objects.servers.filter((x) => x.kind !== 'server')],
        [t('dashboard.dd.g_boxes'), objects.boxes],
      ].filter(([, list]) => list.length);
      if (!groups.length) return h('p', { class: 'card-note flush' }, t('dashboard.dd.none_yet'));
      return groups.map(([title, list]) => h('fieldset', { class: 'dd-group' },
        h('legend', null, title,
          h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { list.forEach((x) => selected.add(x.key)); renderPick(); } }, t('dashboard.dd.all')),
          h('button', { type: 'button', class: 'btn btn-text btn-small', onclick: () => { list.forEach((x) => selected.delete(x.key)); renderPick(); } }, t('dashboard.dd.none'))),
        list.map((x) => h('label', { class: 'check-row' },
          h('input', { type: 'checkbox', checked: selected.has(x.key), onchange: (e) => { if (e.target.checked) selected.add(x.key); else selected.delete(x.key); updateSummary(); } }),
          h('span', null, x.name)))));
    }

    function renderPick() {
      const sel = modeSel.checked;
      desktops.closest('label').classList.toggle('hidden', sel);
      pickHost.classList.toggle('hidden', !sel);
      if (sel) replaceChildren(pickHost, pickList());
      updateSummary();
    }

    function count() {
      if (!objects) return null;
      if (modeSel.checked) return [...objects.servers, ...objects.boxes].filter((x) => selected.has(x.key)).length;
      return objects.servers.filter((x) => desktops.checked || x.kind === 'server').length + objects.boxes.length;
    }

    function updateSummary() {
      const n = count();
      const per = Number.parseInt(perPage.value, 10);
      secField.classList.toggle('hidden', !(per > 0));
      if (n === null) {
        summary.textContent = '';
        return;
      }
      const tiles = t('dashboard.dd.tiles', { n });
      summary.textContent = per > 0 && n > per
        ? t('dashboard.dd.pages', { tiles, pages: Math.ceil(n / per), per, secs: Number.parseInt(seconds.value, 10) || 30 })
        : t('dashboard.dd.one_page', { tiles });
    }

    function reset(v = o.initial) {
      label.value = v.label || '';
      desktops.checked = !!v.includeDesktops;
      modeAll.checked = v.items === null || v.items === undefined;
      modeSel.checked = !modeAll.checked;
      selected = new Set(Array.isArray(v.items) ? v.items : []);
      perPage.value = v.perPage ? String(v.perPage) : '';
      seconds.value = String(v.rotateSeconds || 30);
      labelField.setError('');
      perField.setError('');
      secField.setError('');
      pickError.classList.add('hidden');
      renderPick();
    }

    function values() {
      const text = label.value.trim();
      let ok = true;
      labelField.setError(text ? '' : t('dashboard.dd.err_label'));
      if (!text) ok = false;
      const perRaw = perPage.value.trim();
      const per = perRaw === '' ? null : Number(perRaw);
      const perOk = per === null || (Number.isInteger(per) && per >= 1 && per <= 50);
      perField.setError(perOk ? '' : t('dashboard.dd.err_per'));
      const secs = Number(seconds.value);
      const secOk = per === null || (Number.isInteger(secs) && secs >= 5 && secs <= 3600);
      secField.setError(secOk ? '' : t('dashboard.dd.err_secs'));
      let items = null;
      if (modeSel.checked) {
        // Reihenfolge wie im Dashboard; nicht mehr vorhandene Objekte fallen weg
        items = objects ? [...objects.servers, ...objects.boxes].map((x) => x.key).filter((k) => selected.has(k)) : [...selected];
        pickError.textContent = items.length ? '' : t('dashboard.dd.err_pick');
        pickError.classList.toggle('hidden', items.length > 0);
        if (!items.length) ok = false;
      }
      if (!perOk || !secOk) ok = false;
      if (!ok) return null;
      return { label: text, includeDesktops: desktops.checked, items, perPage: per, rotateSeconds: per === null ? (Number.isInteger(secs) && secs >= 5 && secs <= 3600 ? secs : 30) : secs };
    }

    const el = h('form', { class: 'card form-card', onsubmit: async (e) => {
      e.preventDefault();
      const v = values();
      if (!v) return;
      submit.disabled = true;
      try {
        await o.onSubmit(v);
      } catch (err) {
        labelField.setError(err?.message || t('dashboard.dd.save_failed'));
      } finally {
        submit.disabled = false;
      }
    } },
    h('h2', { class: 'card-title' }, o.title),
    labelField,
    h('fieldset', { class: 'dd-group dd-mode' }, h('legend', null, t('dashboard.dd.what')),
      h('label', { class: 'check-row' }, modeAll, h('span', null, t('dashboard.dd.mode_all'))),
      h('label', { class: 'check-row dd-indent' }, desktops, h('span', null, t('dashboard.dd.mode_pcs'))),
      h('label', { class: 'check-row' }, modeSel, h('span', null, t('dashboard.dd.mode_sel')))),
    pickHost,
    pickError,
    h('div', { class: 'dd-rot' }, perField, secField),
    summary,
    h('p', { class: 'card-note' }, ctx.session.user?.isAdmin
      ? t('dashboard.dd.note_admin')
      : t('dashboard.dd.note_user')),
    h('div', { class: 'card-actions' }, submit,
      o.onCancel ? h('button', { type: 'button', class: 'btn btn-text', onclick: () => o.onCancel() }, t('common.cancel')) : null));
    for (const r of [modeAll, modeSel]) r.addEventListener('change', renderPick);
    desktops.addEventListener('change', updateSummary);
    perPage.addEventListener('input', updateSummary);
    seconds.addEventListener('input', updateSummary);
    objectsReady.then(() => { if (!destroyed) renderPick(); });
    reset();
    return { el, reset, focus: () => label.focus() };
  }

  const createdHost = h('div');
  const listHost = h('div');

  function renderCreated() {
    if (!created) {
      replaceChildren(createdHost);
      return;
    }
    const url = h('input', { type: 'text', class: 'field-input mono', readonly: true, value: created.url, 'aria-label': t('dashboard.dd.link_aria'), onfocus: (e) => e.target.select() });
    replaceChildren(createdHost, h('div', { class: 'card form-card dd-created', role: 'status' },
      h('h2', { class: 'card-title' }, t('dashboard.dd.link_for', { label: created.label })),
      h('p', { class: 'card-note flush' }, h('strong', null, t('dashboard.dd.shown_once')), t('dashboard.dd.shown_once_text')),
      url,
      h('div', { class: 'card-actions' },
        h('button', { type: 'button', class: 'btn', onclick: async () => toast((await copyText(created.url)) ? t('dashboard.dd.link_copied') : t('dashboard.copy_failed'), { error: false }) }, icon('copy'), h('span', null, t('dashboard.dd.copy_link'))),
        h('a', { class: 'btn btn-tonal', href: created.url, target: '_blank', rel: 'noopener noreferrer' }, icon('openNew'), h('span', null, t('dashboard.dd.open'))),
        h('button', { type: 'button', class: 'btn btn-text', onclick: () => { created = null; renderCreated(); } }, t('dashboard.dd.hide')))));
    url.focus();
  }

  const when = (iso) => {
    const ms = parseIso(iso);
    return ms === null ? '–' : dateTime(ms);
  };

  let editing = null; // ID des Links, der gerade bearbeitet wird

  function settingsText(d) {
    const what = Array.isArray(d.items)
      ? t('dashboard.dd.sel_count', { n: d.items.length })
      : (d.includeDesktops ? t('dashboard.dd.what_all_pcs') : t('dashboard.dd.what_all'));
    const rot = d.perPage ? t('dashboard.dd.rot', { per: d.perPage, secs: d.rotateSeconds }) : t('dashboard.dd.rot_none');
    return `${what} · ${rot}`;
  }

  function row(d) {
    const revoked = !!d.revokedAt;
    const now = Date.now();
    if (editing === d.id && !revoked) {
      const f = settingsForm({
        title: t('dashboard.dd.edit_title', { label: d.label }),
        submitText: t('common.save'),
        initial: d,
        onCancel: () => { editing = null; renderList(); },
        onSubmit: async (v) => {
          await api(`/dashboard/displays/${encodeURIComponent(d.id)}`, { method: 'PATCH', json: v, retries: 0 });
          if (destroyed) return;
          editing = null;
          toast(t('dashboard.dd.saved'));
          await load();
        },
      });
      queueMicrotask(() => f.focus());
      return h('li', { class: 'dd-item dd-editing' }, f.el);
    }
    return h('li', { class: `dd-item${revoked ? ' revoked' : ''}` },
      h('div', { class: 'dd-item-text' },
        h('div', { class: 'dd-item-name' }, d.label, h('span', { class: `badge ${revoked ? '' : 'ok'}` }, revoked ? t('dashboard.dd.revoked') : t('dashboard.dd.active'))),
        h('div', { class: 'dd-item-sub' }, settingsText(d)),
        h('div', { class: 'dd-item-sub' }, [
          t('dashboard.dd.created_at', { when: when(d.createdAt) }),
          d.updatedAt ? t('dashboard.dd.changed_at', { when: when(d.updatedAt) }) : null,
          revoked ? t('dashboard.dd.revoked_at', { when: when(d.revokedAt) }) : (d.lastUsedAt ? t('dashboard.dd.last_used', { when: relativeTime(d.lastUsedAt, now) }) : t('dashboard.dd.never_used')),
        ].filter(Boolean).join(' · '))),
      revoked ? null : h('div', { class: 'dd-item-actions' },
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => { editing = d.id; renderList(); } }, t('dashboard.dd.edit')),
        h('button', { type: 'button', class: 'btn btn-tonal btn-small danger', onclick: () => revoke(d) }, t('dashboard.dd.revoke'))));
  }

  async function revoke(d) {
    const ok = await confirmDialog({ title: t('dashboard.dd.revoke_title'), text: t('dashboard.dd.revoke_text', { label: d.label }), confirm: t('dashboard.dd.revoke'), danger: true });
    if (!ok) return;
    try {
      await api(`/dashboard/displays/${encodeURIComponent(d.id)}`, { method: 'DELETE', retries: 0 });
      if (created?.id === d.id) {
        created = null;
        renderCreated();
      }
      toast(t('dashboard.dd.revoked_toast'));
      await load();
    } catch (e) {
      toast(e?.message || t('dashboard.dd.revoke_failed'), { error: true });
    }
  }

  function renderList() {
    if (error && !displays) {
      replaceChildren(listHost, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, error.message || t('dashboard.dd.list_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    if (!displays) {
      replaceChildren(listHost, h('div', { class: 'spinner' }));
      return;
    }
    replaceChildren(listHost,
      h('h2', { class: 'section-title' }, t('dashboard.dd.links')),
      displays.length
        ? h('ul', { class: 'card dd-list' }, displays.map(row))
        : h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, t('dashboard.dd.no_links'))));
  }

  async function load() {
    try {
      const res = await api('/dashboard/displays');
      if (destroyed) return;
      displays = Array.isArray(res?.displays) ? res.displays : [];
      error = null;
    } catch (e) {
      if (destroyed) return;
      error = e;
    }
    renderList();
  }

  if (!uiAbilities(ctx.session?.user).dashboardDisplays) {
    // ohne dashboard.displays liefert der Server überall 403: nichts anbieten
    replaceChildren(body, h('div', { class: 'view-note' }, icon('lock'), h('span', null, t('dashboard.dd.no_right'))));
    return { el, destroy() { destroyed = true; } };
  }
  replaceChildren(body, form, createdHost, listHost);
  renderList();
  load();
  return { el, destroy() { destroyed = true; } };
}
