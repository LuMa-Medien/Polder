// Dashboard: Auslastung aller Server (Agent-Geräte, PCs zuschaltbar) und Storage Boxen
// (GET /dashboard, docs/API.md) auf genau einer Bildschirmseite (Kachel-Raster, views/dashtiles.js).
// Aktualisiert sich alle 30 Sekunden, solange die Seite sichtbar ist. Ein Klick auf eine Kachel öffnet
// die Verlaufsdiagramme (views/dashdetail.js); der Stift an einer Storage Box ändert ihren Namen.
// „Anordnen“ ändert die Reihenfolge der Server-Kacheln (Ziehen oder Pfeile); gespeichert wird sie beim Nutzer
// (PUT /dashboard/server-order) und gilt damit auf allen Geräten und für seine Display-Links.

import { t } from '../i18n.js';
import { api } from '../api.js';
import { REFRESH_MS, applyOrder, mergeStorageBoxes, sameOrder, serverKey, sortBoxes, sortServers } from '../dashboard.js';
import { promptDialog, replaceChildren } from '../dialogs.js';
import { h, icon, iconButton, toast } from '../dom.js';
import { relativeTime } from '../fmt.js';
import { uiAbilities } from '../perms.js';
import { poll } from '../poll.js';
import { dashboardBoxRoute, dashboardDisplaysRoute, dashboardServerRoute, pairRoute, routeToUrl } from '../routes.js';
import { tileBoard } from './dashtiles.js';
import { openOpsDetail } from './opsdetail.js';

const PREF_KEY = 'polder.dash.desktops';

function readPref() {
  try {
    return localStorage.getItem(PREF_KEY) === '1';
  } catch {
    return false;
  }
}

function writePref(on) {
  try {
    localStorage.setItem(PREF_KEY, on ? '1' : '0');
  } catch {
    /* Einstellung geht nur verloren */
  }
}

/** Neuer Name einer Storage Box (leer = Standardname); PATCH /dashboard/storage-boxes/{id}. */
export async function renameBoxDialog(box) {
  return promptDialog({
    title: t('dash.rename_box'),
    label: t('dash.name'),
    value: box.name || '',
    confirm: t('common.save'),
    hint: t('dash.rename_hint'),
    validate: (v) => (v.trim().length > 100 ? t('dash.max_100') : null),
    action: async (v) => {
      await api(`/dashboard/storage-boxes/${encodeURIComponent(box.id)}`, { method: 'PATCH', json: { name: v.trim() || null } });
      return v.trim();
    },
  });
}

export function dashboardView(ctx) {
  let includeDesktops = readPref();
  let data = null;
  let error = null;
  let destroyed = false;
  let lastSig = '';
  let loadSeq = 0;
  // Anordnen: { keys (Entwurf), start (Reihenfolge beim Öffnen), reset (alphabetisch = gespeicherte Anordnung löschen) }
  let arrange = null;
  // gespeicherte, aber noch nicht bestätigte Anordnung (optimistisch angezeigt): { keys } bzw. { reset: true }
  let pending = null;

  const can = uiAbilities(ctx.session?.user);
  const sub = h('div', { class: 'tb-sub' }, t('dash.subtitle'));
  const toggle = h('input', { type: 'checkbox', checked: includeDesktops, onchange: () => { includeDesktops = toggle.checked; writePref(includeDesktops); lastSig = ''; load(); } });
  const toggleLabel = h('label', { class: 'dv-switch', title: t('dashboard.view.pcs_title') }, toggle, h('span', null, t('dashboard.view.pcs')));
  const board = tileBoard({
    interactive: true,
    serverHref: (s) => routeToUrl(dashboardServerRoute(s.device.id)),
    boxHref: (b) => routeToUrl(dashboardBoxRoute(b.id)),
    onOpenServer: (s) => ctx.navigate(dashboardServerRoute(s.device.id)),
    onOpenBox: (b) => ctx.navigate(dashboardBoxRoute(b.id)),
    // Betriebsdetails (Zertifikate, Updates, Units, HTTP-Fehler); „nicht mehr überwachen“ ändert die Ampel → neu laden
    onOpsDetail: (s, tab) => openOpsDetail({ server: s, tab, user: ctx.session?.user, onChanged: () => { lastSig = ''; load(); } }),
    // Boxen umbenennen und Server anordnen: dashboard.arrange; Display-Links: dashboard.displays (der Server prüft ebenfalls)
    onRenameBox: !can.dashboardArrange ? null : async (b) => {
      const name = await renameBoxDialog(b);
      if (name === null) return;
      toast(name ? t('dash.renamed', { name }) : t('dash.name_restored'));
      lastSig = '';
      load();
    },
    loadSpark: async (s) => (await api(`/dashboard/series?device=${encodeURIComponent(s.device.id)}&metric=cpuPercent&range=24h`, { retries: 0 }))?.points || [],
    emptyText: '',
  });
  const arrangeBtn = iconButton('dragIndicator', t('dash.arrange'), () => startArrange());
  const arrangeStatus = h('span', { class: 'dv-arrange-status', role: 'status', 'aria-live': 'polite' });
  const saveBtn = h('button', { type: 'button', class: 'btn btn-small', onclick: () => saveArrange() }, icon('check'), h('span', null, t('common.save')));
  const arrangeBar = h('div', { class: 'dv-arrange', role: 'region', 'aria-label': t('dash.arrange') },
    icon('dragIndicator'),
    h('div', { class: 'dv-arrange-text' },
      h('strong', null, t('dash.arrange')),
      h('span', null, t('dash.arrange_hint')),
      arrangeStatus),
    h('div', { class: 'dv-arrange-actions' },
      h('button', { type: 'button', class: 'btn btn-text btn-small', title: t('dash.alpha_title'), onclick: () => arrangeAlphabetical() }, icon('sort'), h('span', null, t('dash.alpha'))),
      h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => stopArrange() }, t('common.cancel')),
      saveBtn));
  const notes = h('div', { class: 'dv-notes' });
  const host = h('div', { class: 'dv-board-host' }, notes, board.el);
  const el = h('section', { class: 'view dashboard dv-onepage' },
    h('header', { class: 'toolbar' },
      h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('nav.dashboard')), sub),
      h('div', { class: 'tb-actions' }, toggleLabel, can.dashboardArrange ? arrangeBtn : null,
        can.dashboardDisplays ? iconButton('openNew', t('dashboard.view.displays'), () => ctx.navigate(dashboardDisplaysRoute())) : null,
        iconButton('refresh', t('common.refresh'), () => { lastSig = ''; load(); }))),
    host);

  function setNotes(...children) {
    const had = notes.childElementCount > 0;
    replaceChildren(notes, ...children);
    if (had !== notes.childElementCount > 0) board.relayout();
  }

  function render() {
    const now = Date.now();
    if (error && !data) {
      board.el.classList.add('hidden');
      setNotes(h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, error.message || t('dash.load_failed')),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => load() }, t('common.retry')))));
      return;
    }
    if (!data) {
      board.el.classList.add('hidden');
      setNotes(h('div', { class: 'spinner' }));
      return;
    }
    board.el.classList.remove('hidden');
    // Reihenfolge der Server kommt vom Server (gespeicherte Anordnung, sonst alphabetisch)
    const servers = shownServers();
    const boxes = sortBoxes(mergeStorageBoxes(data.storageBoxes || []));
    arrangeBtn.disabled = servers.length < 2 || !!arrange;
    toggle.disabled = !!arrange;
    sub.textContent = t('dash.status_line', { when: relativeTime(data.generatedAt, now), secs: REFRESH_MS / 1000, servers: servers.length, boxes: boxes.length });
    const out = [];
    if (error) out.push(h('div', { class: 'view-note', role: 'alert' }, icon('warning'), h('span', null, t('dash.refresh_failed', { error: error.message || t('state.error'), when: relativeTime(data.generatedAt, now) }))));
    if (!servers.length) {
      out.push(h('div', { class: 'dv-hint' }, icon('info'),
        h('span', null, includeDesktops ? t('dash.none_with_pcs') : t('dash.none')),
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: () => ctx.navigate(pairRoute()) }, icon('add'), h('span', null, t('devices.add')))));
    }
    if (!boxes.length) {
      out.push(h('div', { class: 'dv-hint' }, icon('info'), h('span', null, ctx.session.user?.isAdmin
        ? t('dashboard.view.no_box_admin')
        : t('dashboard.view.no_box'))));
    }
    if (arrange) out.unshift(arrangeBar);
    setNotes(...out);
    board.update({ servers, storageBoxes: boxes });
  }

  /** Server in der angezeigten Reihenfolge: Entwurf beim Anordnen, sonst gespeicherte (ggf. noch unterwegs). */
  function shownServers() {
    const list = data?.servers || [];
    if (arrange) return applyOrder(list, arrange.keys);
    if (pending?.reset) return sortServers(list);
    if (pending) return applyOrder(list, pending.keys);
    return [...list];
  }

  function setStatus(text, bad = false) {
    arrangeStatus.textContent = text;
    arrangeStatus.classList.toggle('bad', bad);
  }

  function startArrange() {
    if (!data || arrange) return;
    const keys = (data.servers || []).map(serverKey);
    arrange = { keys, start: keys, reset: false };
    setStatus('');
    board.setArrange({ onReorder });
    render();
    board.el.querySelector('.dv-arr-handle')?.focus();
  }

  function onReorder(keys, moved) {
    if (!arrange) return;
    arrange.keys = keys;
    arrange.reset = false;
    setStatus(t('dash.moved', { name: moved.name, pos: moved.index + 1, count: moved.count }));
    render();
  }

  function arrangeAlphabetical() {
    if (!arrange) return;
    arrange.keys = sortServers(data?.servers || []).map(serverKey);
    arrange.reset = true;
    setStatus(t('dashboard.view.alpha_status'));
    render();
  }

  function stopArrange() {
    if (!arrange) return;
    arrange = null;
    board.setArrange(null);
    lastSig = '';
    render();
    arrangeBtn.focus();
    load();
  }

  /** Speichern: sofort so anzeigen, im Fehlerfall den Entwurf wieder zum Anordnen öffnen. */
  async function saveArrange() {
    const a = arrange;
    if (!a) return;
    const unchanged = sameOrder(a.keys, a.start) && (!a.reset || data?.serverOrder !== 'custom');
    arrange = null;
    board.setArrange(null);
    if (unchanged) {
      render();
      arrangeBtn.focus();
      return;
    }
    const mine = (pending = a.reset ? { reset: true } : { keys: a.keys });
    render();
    arrangeBtn.focus();
    try {
      if (a.reset) await api('/dashboard/server-order', { method: 'DELETE' });
      else await api('/dashboard/server-order', { method: 'PUT', json: { deviceIds: a.keys } });
    } catch (e) {
      if (pending === mine) pending = null;
      if (destroyed) return;
      toast(t('dash.arrange_not_saved', { error: e.message || t('state.error') }), { error: true });
      // Entwurf behalten, damit man es erneut versuchen oder abbrechen kann
      if (!arrange) {
        arrange = a;
        setStatus(t('dashboard.view.save_failed'), true);
        board.setArrange({ onReorder });
      }
      render();
      return;
    }
    if (destroyed) return;
    toast(a.reset ? t('dash.arranged_alpha') : t('dash.arrange_saved'));
    // die optimistische Reihenfolge bleibt, bis der Server die neue liefert (kein kurzes Zurückspringen)
    mine.saved = true;
    lastSig = '';
    load();
  }

  async function load() {
    const seq = ++loadSeq;
    try {
      const res = await api(`/dashboard?includeDesktops=${includeDesktops}`);
      if (destroyed || seq !== loadSeq) return;
      error = null;
      // erst nach dem Speichern angefragt: enthält die neue Anordnung
      if (pending?.saved) pending = null;
      const sig = JSON.stringify([res.servers, res.storageBoxes, res.serverOrder, includeDesktops, Math.floor(Date.now() / 60_000)]);
      if (sig === lastSig && data) return; // nichts geändert: Fokus bleibt
      lastSig = sig;
      data = res;
    } catch (e) {
      if (destroyed || seq !== loadSeq) return;
      error = e;
      lastSig = '';
    }
    render();
  }

  // Esc bricht das Anordnen ab (nicht in Dialogen)
  el.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && arrange && !e.defaultPrevented) {
      e.preventDefault();
      stopArrange();
    }
  });

  render();
  load();
  const stop = poll(load, REFRESH_MS);
  return { el, destroy() { destroyed = true; stop(); board.destroy(); } };
}
