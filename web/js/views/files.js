// „Dateien“: Ordner durchblättern, hochladen, herunterladen, umbenennen, verschieben, teilen,
// Versionen, Papierkorb, „Für mich freigegeben“ und Suche (docs/API.md „Dateien“, „Freigaben“).
// Dateien aus Workspace-Link-Uploads mit Pflicht zur Urhebernennung sind in Liste und Raster gekennzeichnet;
// „Nur mit Urhebernennung“ filtert die geladenen Einträge (mit „Alle laden“, solange Seiten fehlen).

import { ApiError } from '../api.js';
import { collectDropTree } from '../uploadcore.js';
import { promptDialog, replaceChildren } from '../dialogs.js';
import { confirmDialog, h, icon, iconButton, popupMenu, toast } from '../dom.js';
import { downloadEach, downloadNode, downloadZip, openInTab } from '../filedl.js';
import { isViewable } from '../filepreview.js';
import { filesSource } from '../filesources.js';
import { FileViewer } from '../fileviewer.js';
import { pickFolderDialog, shareDialog, versionsDialog } from '../filedialogs.js';
import { workspaceUploadDialog } from './wsconsentui.js';
import { anyCreditRequired, creditFilterSummary, filterCreditRequired } from '../wsconsent.js';
import * as fapi from '../filesapi.js';
import { FileList } from '../filelist.js';
import { formatBytes } from '../fmt.js';
import { buildCrumbs, can, cleanName, isOpenableImage, nameError, nextSort, ROLE_LABELS, sortNodes } from '../names.js';
import { labels, t } from '../i18n.js';
import { filesRoute, routeToUrl, searchRoute } from '../routes.js';
import { ThumbAttacher } from '../thumbui.js';
import { filesTabs } from './filetabs.js';
import { createWorkspaceDialog } from './workspaces.js';

const PREF_KEY = 'polder.files.view';
const USAGE_MIN_MS = 20_000;
const usageCache = { at: 0, text: '' }; // gilt für alle Ordneransichten
const SORT_LABELS = labels('files.sort', ['name', 'modified', 'size']);

function loadPrefs() {
  try {
    const p = JSON.parse(localStorage.getItem(PREF_KEY) || '{}');
    return {
      mode: p.mode === 'grid' ? 'grid' : 'list',
      sort: ['name', 'modified', 'size'].includes(p.sort) ? p.sort : 'name',
      order: p.order === 'desc' ? 'desc' : 'asc',
    };
  } catch {
    return { mode: 'list', sort: 'name', order: 'asc' };
  }
}

function savePrefs(p) {
  try {
    localStorage.setItem(PREF_KEY, JSON.stringify(p));
  } catch {
    /* nur eine Bequemlichkeit */
  }
}

/** Menü am Mauszeiger: popupMenu erwartet ein Element mit getBoundingClientRect. */
function pointAnchor(x, y) {
  return { getBoundingClientRect: () => ({ left: x, right: x, top: y, bottom: y, width: 0, height: 0 }) };
}

/** Meldung für typische Fehler beim Anlegen/Umbenennen/Verschieben. */
function conflictText(e, fallback) {
  if (e instanceof ApiError && e.code === 'name_exists') return t('files.v.name_exists');
  if (e instanceof ApiError && e.code === 'validation_failed') return (e.extra?.fields && Object.values(e.extra.fields)[0]) || e.message;
  return e?.message || fallback;
}

export function formatUsage(u) {
  if (!u) return '';
  const parts = [`${t('files.v.files', { n: u.files?.count ?? 0 })} · ${formatBytes(u.files?.bytes ?? 0)}`];
  if (u.versions?.bytes) parts.push(t('files.v.usage_versions', { size: formatBytes(u.versions.bytes) }));
  if (u.trash?.count) parts.push(t('files.v.usage_trash', { items: t('files.v.elements', { n: u.trash.count }), size: formatBytes(u.trash.bytes ?? 0) }));
  return parts.join(' · ');
}

/**
 * @param {object} ctx {fileUploader, fileThumbs, invites, navigate, session}
 * @param {{name: 'files'|'files-trash'|'files-shared'|'files-search', folderId?: string|null, q?: string}} route
 */
export function filesView(ctx, route) {
  const mode = { files: 'folder', 'files-trash': 'trash', 'files-shared': 'shared', 'files-search': 'search' }[route.name];
  const prefs = loadPrefs();
  let folderId = route.folderId ?? null;
  let folder = null; // FileNode des geöffneten Ordners (null = eigene Wurzel)
  let crumbs = [];
  let items = [];
  let nextCursor = null;
  let loadSeq = 0;
  let destroyed = false;
  let loaded = false;
  let usageTimer = null;
  let reloadTimer = null;
  let viewer = null; // geöffnete Einzelansicht (FileViewer)
  let creditOnly = false; // Filter „Nur mit Urhebernennung“ (gilt für die geladenen Einträge)
  let loadingAll = false;

  const role = () => (folderId ? folder?.role || 'viewer' : 'owner');
  const canWrite = () => mode === 'folder' && can(role(), 'upload');

  // --- Kopf ---------------------------------------------------------------------------
  const titleEl = h('h1', { class: 'tb-title' }, '');
  const subEl = h('div', { class: 'tb-sub' });
  const actionsEl = h('div', { class: 'tb-actions' });
  const searchInput = h('input', { type: 'search', class: 'tb-search-input', placeholder: t('files.v.search_placeholder'), value: route.q || '', 'aria-label': t('files.v.search_placeholder'), autocomplete: 'off' });
  const searchForm = h('form', { class: 'tb-search', role: 'search', onsubmit: (e) => {
    e.preventDefault();
    const q = searchInput.value.trim();
    ctx.navigate(q ? searchRoute(q) : filesRoute(null));
  } }, icon('search'), searchInput);
  const backBtn = iconButton('back', t('files.v.up'), () => ctx.navigate(parentRoute()), 'tb-back');
  const toolbar = h('header', { class: 'toolbar files-toolbar' }, backBtn, h('div', { class: 'tb-titles' }, titleEl, subEl), searchForm, actionsEl);

  const selCount = h('div', { class: 'sel-count' });
  const selActions = h('div', { class: 'sel-actions' });
  const selbar = h('header', { class: 'selbar hidden' },
    iconButton('close', t('files.v.clear_selection'), () => list.clearSelection()),
    selCount,
    h('button', { type: 'button', class: 'btn btn-text', onclick: () => list.selectAll() }, t('files.v.select_all')),
    selActions);

  const tabs = filesTabs(ctx, mode === 'search' ? 'folder' : mode);

  const banner = h('div', { class: 'files-banner hidden', role: 'status' });
  const crumbsEl = h('nav', { class: 'crumbs', 'aria-label': t('files.v.path') });
  const noteEl = h('div', { class: 'view-note hidden' }, icon('info'), h('span'));
  const content = h('div', { class: 'files-content' });
  const filterEl = h('div', { class: 'fl-filters hidden', role: 'group', 'aria-label': t('files.v.filter') });
  const moreBtn = h('button', { type: 'button', class: 'btn btn-tonal files-more hidden', onclick: () => load(false) }, t('files.v.load_more'));
  const usageEl = h('div', { class: 'files-usage' });

  const columns = mode === 'trash' ? ['trashed', 'purge', 'size'] : mode === 'shared' ? ['sharedBy', 'modified', 'size'] : ['owner', 'modified', 'size'];
  const list = new FileList({
    columns,
    sortable: mode === 'folder',
    subtitle: mode === 'search' ? (n) => n.path || null : null,
    onOpen: (n) => open(n),
    onSelection: () => updateBars(),
    onMenu: (nodes, pos) => showMenu(nodes, pos.x || pos.y ? pointAnchor(pos.x, pos.y) : pos.el),
    onSort: (key) => setSort(nextSort(prefs, key)),
    thumb: (n, iconEl) => thumbUi?.attach(n, iconEl),
  });
  list.setMode(prefs.mode);
  list.setSort(prefs.sort, prefs.order);
  const invBox = h('section', { class: 'inv-box hidden', 'aria-label': t('files.v.invitations') });
  const scroll = h('div', { class: 'files-scroll' }, banner, invBox, crumbsEl, noteEl, filterEl, content, moreBtn, usageEl);
  const el = h('section', { class: 'view files' }, toolbar, selbar, tabs, scroll);
  // Vorschaubilder nur für sichtbare Einträge (mit Vorlauf im scrollenden Bereich), Papierkorb ohne
  const thumbUi = ctx.fileThumbs && mode !== 'trash' ? new ThumbAttacher(ctx.fileThumbs, { root: scroll }) : null;

  // --- Navigation ---------------------------------------------------------------------
  function parentRoute() {
    if (mode !== 'folder') return filesRoute(null);
    return filesRoute(crumbs.length > 1 ? crumbs[crumbs.length - 2].id : null);
  }

  function open(n) {
    if (n.kind === 'folder') return ctx.navigate(filesRoute(n.id));
    if (mode !== 'trash' && isViewable(n)) return openViewer(n);
    if (isOpenableImage(n)) return openInTab(n).catch((e) => toast(e?.message || t('files.v.open_failed'), { error: true }));
    return downloadNode(n).catch((e) => toast(e?.message || t('files.v.download_failed'), { error: true }));
  }

  /** Einzelansicht für Bilder, Videos und 360°; geblättert wird zwischen den anzeigbaren Dateien dieser Liste. */
  function openViewer(n) {
    viewer?.close();
    const nodes = shownItems().filter((x) => x.kind === 'file' && isViewable(x));
    const index = Math.max(0, nodes.findIndex((x) => x.id === n.id));
    const v = new FileViewer({
      nodes,
      source: filesSource(ctx.fileThumbs),
      prefetch: 2,
      onClose: (last) => {
        if (viewer === v) viewer = null;
        if (last && !destroyed) list.focusRow(last.id);
      },
    });
    viewer = v;
    v.open(index);
  }

  function setSort(next) {
    prefs.sort = next.sort;
    prefs.order = next.order;
    savePrefs(prefs);
    list.setSort(prefs.sort, prefs.order);
    if (mode === 'folder') load(true);
    else render();
  }

  function setMode(next) {
    prefs.mode = next;
    savePrefs(prefs);
    list.setMode(next);
    renderActions();
  }

  // --- Laden --------------------------------------------------------------------------
  async function load(reset = true, { quiet = false } = {}) {
    const seq = ++loadSeq;
    if (reset && !quiet) {
      loaded = false;
      render();
    }
    try {
      let res;
      if (mode === 'folder') {
        res = await fapi.listChildren(folderId, { cursor: reset ? undefined : nextCursor, sort: prefs.sort, order: prefs.order });
        if (seq !== loadSeq) return;
        if (reset) {
          folder = res.folder || null;
          crumbs = buildCrumbs(res.path, res.folder);
        }
        nextCursor = res.nextCursor || null;
        items = reset ? res.items : items.concat(res.items);
      } else if (mode === 'trash') {
        res = await fapi.listTrash({ cursor: reset ? undefined : nextCursor });
        if (seq !== loadSeq) return;
        nextCursor = res.nextCursor || null;
        items = reset ? res.items : items.concat(res.items);
      } else if (mode === 'shared') {
        res = await fapi.listShared();
        if (seq !== loadSeq) return;
        nextCursor = null;
        items = res.items || [];
      } else {
        res = route.q ? await fapi.searchFiles(route.q, 50) : { items: [] };
        if (seq !== loadSeq) return;
        nextCursor = null;
        items = res.items || [];
      }
      loadError = null;
    } catch (e) {
      if (seq !== loadSeq) return;
      loadError = e;
      if (quiet) return;
    }
    loaded = true;
    render();
    refreshUsage();
  }
  let loadError = null;

  function scheduleReload(ms = 1200) {
    clearTimeout(reloadTimer);
    reloadTimer = setTimeout(() => !destroyed && load(true, { quiet: true }), ms);
  }

  /**
   * Belegung anzeigen. GET /files/usage summiert alle Dateien und Versionen des Kontos (bei einem
   * großen Bestand merklich teuer): höchstens alle 20 Sekunden anfragen, dazwischen den letzten Wert
   * zeigen – auch beim Wechsel zwischen Ordnern. `force` nach Löschen/Wiederherstellen.
   */
  function refreshUsage(force = false) {
    if (usageCache.text) usageEl.textContent = usageCache.text;
    if (usageTimer && !force) return; // eine Abfrage ist schon geplant
    clearTimeout(usageTimer);
    const wait = force ? 150 : Math.max(150, usageCache.at + USAGE_MIN_MS - Date.now());
    usageTimer = setTimeout(async () => {
      usageTimer = null;
      if (destroyed) return;
      try {
        usageCache.at = Date.now();
        usageCache.text = formatUsage(await fapi.filesUsage());
        usageEl.textContent = usageCache.text;
      } catch {
        /* Anzeige ist nur ein Hinweis */
      }
    }, wait);
  }

  // --- Anzeige ------------------------------------------------------------------------
  function shownItems() {
    const all = mode === 'shared' || mode === 'search' ? sortNodes(items, prefs.sort, prefs.order) : items;
    return creditOnly ? filterCreditRequired(all) : all;
  }

  function setCreditOnly(on) {
    creditOnly = on;
    list.clearSelection();
    render();
  }

  /** Alle weiteren Seiten nachladen, damit der Filter den ganzen Ordner erfasst. */
  async function loadAll() {
    if (loadingAll) return;
    loadingAll = true;
    renderFilter();
    try {
      while (nextCursor && !destroyed) {
        const before = nextCursor;
        await load(false);
        if (loadError || nextCursor === before) break;
      }
    } finally {
      loadingAll = false;
      if (!destroyed) renderFilter();
    }
  }

  /** Schnellwahl „Nur mit Urhebernennung“ – nur, wenn es unter den geladenen Dateien welche gibt (oder sie aktiv ist). */
  function renderFilter() {
    const show = mode !== 'trash' && loaded && (creditOnly || anyCreditRequired(items));
    filterEl.classList.toggle('hidden', !show);
    if (!show) return replaceChildren(filterEl);
    replaceChildren(filterEl,
      h('button', { type: 'button', class: `fl-filter${creditOnly ? ' active' : ''}`, 'aria-pressed': creditOnly ? 'true' : 'false', onclick: () => setCreditOnly(!creditOnly) },
        creditOnly ? icon('check', 'fl-mini') : h('span', { class: 'fl-credit-sign', 'aria-hidden': 'true' }, '©'),
        h('span', null, t('files.v.credit_only'))),
      creditOnly && nextCursor ? h('span', { class: 'fl-filter-note' }, t('files.v.filter_note')) : null,
      creditOnly && nextCursor ? h('button', { type: 'button', class: 'btn btn-text btn-small', disabled: loadingAll, onclick: loadAll }, loadingAll ? t('files.v.loading') : t('files.v.load_all')) : null);
  }

  function title() {
    if (mode === 'trash') return t('files.v.title_trash');
    if (mode === 'shared') return t('files.v.title_shared');
    if (mode === 'search') return route.q ? t('files.v.title_search_q', { q: route.q }) : t('files.v.title_search');
    return folder?.name || t('files.v.title_root');
  }

  function render() {
    titleEl.textContent = title();
    document.title = t('files.v.page_title', { title: title() });
    backBtn.classList.toggle('hidden', mode !== 'folder' || !folderId);
    renderCrumbs();
    renderBanner();
    renderActions();
    renderFilter();
    const note = mode === 'trash' ? t('files.v.trash_note') : null;
    noteEl.classList.toggle('hidden', !note);
    noteEl.lastChild.textContent = note || '';
    if (!loaded) {
      replaceChildren(content, h('div', { class: 'grid-empty static' }, h('div', { class: 'spinner' })));
      subEl.textContent = t('files.v.loading');
      moreBtn.classList.add('hidden');
      return;
    }
    if (loadError && !items.length) {
      const notFound = loadError instanceof ApiError && loadError.status === 404;
      replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('warning', 'empty-icon'),
        h('div', { class: 'empty-title' }, notFound ? t('files.v.folder_not_found') : t('files.v.load_error')),
        h('div', { class: 'empty-text' }, notFound ? t('files.v.folder_gone') : loadError.message),
        h('button', { type: 'button', class: 'btn', onclick: () => (notFound ? ctx.navigate(filesRoute(null)) : load(true)) }, notFound ? t('files.v.to_root') : t('files.v.retry'))));
      subEl.textContent = '';
      moreBtn.classList.add('hidden');
      return;
    }
    const shown = shownItems();
    thumbUi?.reset();
    list.setItems(shown);
    if (!shown.length && creditOnly) {
      replaceChildren(content, h('div', { class: 'grid-empty static' }, icon('info', 'empty-icon'),
        h('div', { class: 'empty-title' }, t('files.v.no_credit_files')),
        h('div', { class: 'empty-text' }, nextCursor ? t('files.v.no_credit_more') : t('files.v.no_credit_here')),
        h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => setCreditOnly(false) }, t('files.v.clear_filter'))));
    } else if (!shown.length) {
      replaceChildren(content, emptyState());
    } else {
      replaceChildren(content, list.el);
    }
    const folders = shown.filter((n) => n.kind === 'folder').length;
    const files = shown.length - folders;
    subEl.textContent = creditOnly
      ? creditFilterSummary(files, !!nextCursor)
      : [folders ? t('files.v.folders', { n: folders }) : null, files ? t('files.v.files', { n: files }) : null].filter(Boolean).join(', ') + (nextCursor ? t('files.v.more_follow') : '');
    moreBtn.classList.toggle('hidden', !nextCursor);
    updateBars();
  }

  function emptyState() {
    const text = {
      trash: [t('files.v.empty_trash_title'), t('files.v.empty_trash_text'), 'trash'],
      shared: [t('files.v.empty_shared_title'), t('files.v.empty_shared_text'), 'folderShared'],
      search: [route.q ? t('files.v.empty_search_none') : t('files.v.empty_search_ask'), route.q ? t('files.v.empty_search_none_text') : t('files.v.empty_search_ask_text'), 'search'],
      folder: [t('files.v.empty_folder_title'), canWrite() ? t('files.v.empty_folder_text') : '', 'folder'],
    }[mode];
    return h('div', { class: 'grid-empty static' }, icon(text[2], 'empty-icon'), h('div', { class: 'empty-title' }, text[0]), text[1] ? h('div', { class: 'empty-text' }, text[1]) : null,
      mode === 'folder' && canWrite() ? h('div', { class: 'empty-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => ctx.fileUploader.pickFiles(folderId) }, icon('upload'), h('span', null, t('files.v.upload_files'))), h('button', { type: 'button', class: 'btn btn-tonal', onclick: newFolder }, icon('newFolder'), h('span', null, t('files.v.new_folder')))) : null);
  }

  function renderCrumbs() {
    // Auf der obersten Ebene steht schon der Titel „Meine Dateien“ da – kein doppelter Pfad
    crumbsEl.classList.toggle('hidden', mode !== 'folder' || !folderId);
    if (mode !== 'folder' || !folderId) return;
    replaceChildren(crumbsEl);
    // Ordner innerhalb einer Freigabe: Der Weg führt nicht über die Wurzel des Eigentümers
    const own = !folder || folder.role === 'owner';
    const parts = [];
    if (own) parts.push({ name: t('files.v.title_root'), id: null });
    else parts.push({ name: t('files.v.title_shared'), to: '/dateien/freigaben' });
    for (const c of crumbs) parts.push(c);
    parts.forEach((p, i) => {
      const last = i === parts.length - 1;
      if (last) crumbsEl.append(h('span', { class: 'crumb current', 'aria-current': 'page' }, p.name));
      else crumbsEl.append(h('a', { class: 'crumb', href: routeToUrl(p.to || filesRoute(p.id)), onclick: (e) => { e.preventDefault(); ctx.navigate(p.to || filesRoute(p.id)); } }, p.name), icon('chevronRight', 'crumb-sep'));
    });
  }

  /** Offene Einladungen (nur unter „Für mich freigegeben“): annehmen oder ablehnen. */
  function renderInvitations() {
    const inv = ctx.invites?.items || [];
    invBox.classList.toggle('hidden', mode !== 'shared' || !inv.length);
    if (mode !== 'shared' || !inv.length) return replaceChildren(invBox);
    replaceChildren(invBox, h('h2', { class: 'section-title' }, t('files.v.open_invitations', { n: inv.length })),
      ...inv.map((i) => {
        const by = i.invitedBy?.displayName || i.invitedBy?.email || t('files.v.someone');
        return h('div', { class: 'inv-row' }, icon('folderShared', 'inv-icon'),
          h('div', { class: 'inv-text' },
            h('div', { class: 'inv-title' }, i.folderName),
            h('div', { class: 'inv-sub' }, t('files.v.invites_you_as', { by, role: ROLE_LABELS[i.role] || i.role }))),
          h('button', { type: 'button', class: 'btn btn-text danger', onclick: () => decline(i) }, t('files.v.decline')),
          h('button', { type: 'button', class: 'btn', onclick: (e) => accept(i, e.currentTarget) }, t('files.v.accept')));
      }));
  }

  async function accept(inv, btn) {
    btn.disabled = true;
    try {
      const node = await fapi.acceptInvitation(inv.id);
      ctx.invites.drop(inv.id);
      toast(t('files.v.accepted_toast', { name: inv.folderName }), { action: t('files.v.open'), onAction: () => ctx.navigate(filesRoute(node.id)) });
      load(true, { quiet: true });
    } catch (e) {
      btn.disabled = false;
      toast(e?.message || t('files.v.accept_failed'), { error: true });
      if (e?.status === 404) ctx.invites.refresh();
    }
  }

  async function decline(inv) {
    const sure = await confirmDialog({ title: t('files.v.decline_title'), text: t('files.v.decline_text', { name: inv.folderName }), confirm: t('files.v.decline'), danger: true });
    if (!sure) return;
    try {
      await fapi.declineInvitation(inv.id);
      ctx.invites.drop(inv.id);
      toast(t('files.v.declined'));
    } catch (e) {
      toast(e?.message || t('files.v.decline_failed'), { error: true });
    }
  }

  function renderBanner() {
    renderInvitations();
    const n = ctx.invites?.count || 0;
    banner.classList.toggle('hidden', !(n > 0 && mode !== 'shared'));
    if (n > 0) {
      replaceChildren(banner, icon('mailOpen'), h('span', null, t('files.v.banner', { n })),
        h('a', { class: 'btn btn-small', href: routeToUrl('/dateien/freigaben'), onclick: (e) => { e.preventDefault(); ctx.navigate('/dateien/freigaben'); } }, t('files.v.view')));
    }
  }

  function renderActions() {
    replaceChildren(actionsEl);
    if (mode === 'folder' && canWrite()) {
      actionsEl.append(h('button', { type: 'button', class: 'btn', onclick: (e) => newMenu(e.currentTarget) }, icon('add'), h('span', null, t('files.v.new')), icon('dropDown')));
    }
    if (mode === 'trash') {
      actionsEl.append(h('button', { type: 'button', class: 'btn btn-tonal', disabled: !items.length, onclick: emptyTrash }, icon('deleteForever'), h('span', null, t('files.v.empty_trash'))));
    }
    if (mode !== 'trash') actionsEl.append(iconButton('sort', t('files.v.sort'), (e) => sortMenu(e.currentTarget)));
    actionsEl.append(iconButton(prefs.mode === 'list' ? 'viewGrid' : 'viewList', prefs.mode === 'list' ? t('files.v.grid_view') : t('files.v.list_view'), () => setMode(prefs.mode === 'list' ? 'grid' : 'list')));
  }

  function sortMenu(anchor) {
    const entries = [];
    for (const key of ['name', 'modified', 'size']) {
      for (const order of ['asc', 'desc']) {
        const active = prefs.sort === key && prefs.order === order;
        entries.push({ label: `${SORT_LABELS[key]} ${order === 'asc' ? '↑' : '↓'}${active ? '  ✓' : ''}`, icon: order === 'asc' ? 'arrowUp' : 'arrowDown', onClick: () => setSort({ sort: key, order }) });
      }
    }
    popupMenu(anchor, entries);
  }

  function newMenu(anchor) {
    popupMenu(anchor, [
      { label: t('files.v.new_folder_menu'), icon: 'newFolder', onClick: newFolder },
      { label: t('files.v.upload_files_menu'), icon: 'upload', onClick: () => ctx.fileUploader.pickFiles(folderId) },
      { label: t('files.v.upload_folder_menu'), icon: 'folder', onClick: () => ctx.fileUploader.pickFolder(folderId) },
    ]);
  }

  // --- Auswahlleiste ------------------------------------------------------------------
  function updateBars() {
    const nodes = list.selectedNodes();
    const on = nodes.length > 0;
    toolbar.classList.toggle('hidden', on);
    selbar.classList.toggle('hidden', !on);
    selCount.textContent = t('files.v.n_selected', { n: nodes.length });
    replaceChildren(selActions);
    if (!on) return;
    const btn = (ic, label, fn, cls = '') => h('button', { type: 'button', class: `sel-btn ${cls}`, title: label, onclick: fn }, icon(ic), h('span', null, label));
    if (mode === 'trash') {
      selActions.append(btn('restore', t('files.v.restore'), () => restoreNodes(nodes)), btn('deleteForever', t('files.v.delete_forever'), () => purgeNodes(nodes), 'danger'));
      return;
    }
    selActions.append(btn('download', nodes.length > 1 || nodes[0].kind === 'folder' ? t('files.v.as_zip') : t('files.v.download'), () => download(nodes)));
    if (mode === 'folder' && nodes.every((n) => can(n.role || role(), 'move'))) selActions.append(btn('moveTo', t('files.v.move'), () => moveNodes(nodes)));
    if (nodes.length === 1 && nodes[0].kind === 'folder' && nodes[0].role === 'owner') selActions.append(btn('share', t('files.v.share'), () => share(nodes[0])));
    if (nodes.every((n) => can(n.role || role(), 'trash')) && mode !== 'shared') selActions.append(btn('trash', t('files.v.delete'), () => trashNodes(nodes), 'danger'));
  }

  // --- Kontextmenü --------------------------------------------------------------------
  function showMenu(nodes, anchor) {
    const items = [];
    if (mode === 'trash') {
      items.push({ label: t('files.v.restore'), icon: 'restore', onClick: () => restoreNodes(nodes) });
      items.push({ label: t('files.v.delete_forever'), icon: 'deleteForever', danger: true, onClick: () => purgeNodes(nodes) });
      if (nodes.length === 1 && nodes[0].workspaceUpload) items.push({ label: t('files.v.origin_rights'), icon: 'info', onClick: () => workspaceUploadDialog(nodes[0]) });
      return popupMenu(anchor, items);
    }
    const one = nodes.length === 1 ? nodes[0] : null;
    const r = (n) => n.role || role();
    if (one && one.kind === 'folder') items.push({ label: t('files.v.open'), icon: 'folder', onClick: () => open(one) });
    if (one && isViewable(one)) items.push({ label: t('files.v.view_item'), icon: 'visibility', onClick: () => openViewer(one) });
    if (one && isOpenableImage(one)) items.push({ label: t('files.v.open_new_tab'), icon: 'openNew', onClick: () => openInTab(one).catch((e) => toast(e?.message || t('files.v.open_failed'), { error: true })) });
    items.push({ label: one && one.kind === 'file' ? t('files.v.download') : t('files.v.download_zip'), icon: one && one.kind === 'file' ? 'download' : 'zip', onClick: () => download(nodes) });
    if (mode === 'search' && one?.parentId !== undefined) items.push({ label: t('files.v.open_folder'), icon: 'folder', onClick: () => ctx.navigate(filesRoute(one.parentId)) });
    if (one && can(r(one), 'rename') && mode !== 'shared') items.push({ label: t('files.v.rename'), icon: 'edit', onClick: () => rename(one) });
    if (nodes.every((n) => can(r(n), 'move')) && mode !== 'shared') items.push({ label: t('files.v.move_menu'), icon: 'moveTo', onClick: () => moveNodes(nodes) });
    if (one && one.kind === 'folder' && one.role === 'owner') items.push({ label: t('files.v.share_menu'), icon: 'share', onClick: () => share(one) });
    if (one && one.kind === 'folder' && one.role === 'owner' && mode === 'folder') items.push({ label: t('files.v.create_workspace'), icon: 'openNew', onClick: () => createWorkspaceDialog(ctx, { folder: one }) });
    if (one && one.kind === 'file') items.push({ label: t('files.v.versions'), icon: 'history', onClick: () => versionsDialog(one, { onChange: () => load(true, { quiet: true }) }) });
    // Über einen Workspace-Link hochgeladen: Name, Urhebernennung, Nutzungsrecht
    if (one?.workspaceUpload) items.push({ label: t('files.v.origin_rights'), icon: 'info', onClick: () => workspaceUploadDialog(one) });
    if (nodes.every((n) => can(r(n), 'trash')) && mode !== 'shared') items.push({ label: t('files.v.to_trash'), icon: 'trash', danger: true, onClick: () => trashNodes(nodes) });
    if (one && mode === 'shared' && one.membership?.id) items.push({ label: t('files.v.leave_share'), icon: 'close', danger: true, onClick: () => leaveShare(one) });
    popupMenu(anchor, items);
  }

  // --- Aktionen -----------------------------------------------------------------------
  async function download(nodes) {
    try {
      const sameParent = new Set(nodes.map((n) => n.parentId ?? null)).size === 1;
      if (nodes.length === 1) await downloadNode(nodes[0]);
      else if (sameParent && mode === 'folder') {
        if (nodes.length > 1000) return void toast(t('files.v.zip_limit'), { error: true, timeout: 8000 });
        await downloadZip(nodes, `${(folder?.name || 'Polder')}.zip`);
        toast(t('files.v.zip_started'));
      } else await downloadEach(nodes);
    } catch (e) {
      toast(e?.message || t('files.v.download_failed'), { error: true });
    }
  }

  async function newFolder() {
    const created = await promptDialog({
      title: t('files.v.new_folder_title'), label: t('files.v.name'), value: t('files.v.new_folder_title'), confirm: t('files.v.create'),
      validate: (v) => nameError(cleanName(v)),
      action: async (v) => {
        try {
          return await fapi.createFolder(folderId, cleanName(v), 'fail');
        } catch (e) {
          throw new Error(conflictText(e, t('files.v.create_failed')));
        }
      },
    });
    if (created) {
      toast(t('files.v.folder_created'));
      load(true, { quiet: true });
    }
  }

  async function rename(n) {
    const res = await promptDialog({
      title: n.kind === 'folder' ? t('files.v.rename_folder') : t('files.v.rename_file'), label: t('files.v.name'), value: n.name, confirm: t('files.v.rename'),
      validate: (v) => nameError(cleanName(v)),
      action: async (v) => {
        const name = cleanName(v);
        if (name === n.name) return n;
        try {
          return await fapi.renameNode(n.id, name, 'fail');
        } catch (e) {
          throw new Error(conflictText(e, t('files.v.rename_failed')));
        }
      },
    });
    if (res) {
      list.clearSelection();
      load(true, { quiet: true });
    }
  }

  async function moveNodes(nodes) {
    const target = await pickFolderDialog({
      title: nodes.length === 1 ? t('files.v.move_one_title', { name: nodes[0].name }) : t('files.v.move_many_title', { items: t('files.v.elements', { n: nodes.length }) }),
      confirm: t('files.v.move_here'), excludeIds: nodes.filter((n) => n.kind === 'folder').map((n) => n.id), startId: folderId,
    });
    if (!target) return;
    let ok = 0;
    const failed = [];
    for (const n of nodes) {
      if ((n.parentId ?? null) === target.id) { ok++; continue; }
      try {
        await fapi.moveNode(n.id, target.id, 'fail');
        ok++;
      } catch (e) {
        failed.push(`${n.name}: ${conflictText(e, t('files.v.failed'))}`);
      }
    }
    if (ok) toast(t('files.v.moved_toast', { items: t('files.v.elements', { n: ok }), target: target.name }));
    if (failed.length) toast(failed.slice(0, 3).join(' · '), { error: true, timeout: 9000 });
    list.clearSelection();
    load(true, { quiet: true });
  }

  async function leaveShare(node) {
    const sure = await confirmDialog({ title: t('files.v.leave_title'), text: t('files.v.leave_text', { name: node.name }), confirm: t('files.v.leave'), danger: true });
    if (!sure) return;
    try {
      await fapi.removeMember(node.membership.id);
      items = items.filter((i) => i.id !== node.id);
      list.clearSelection();
      render();
      toast(t('files.v.left_toast', { name: node.name }));
    } catch (e) {
      toast(e?.message || t('files.v.leave_failed'), { error: true });
    }
  }

  async function trashNodes(nodes) {
    const done = [];
    for (const n of nodes) {
      try {
        await fapi.trashNode(n.id);
        done.push(n);
      } catch (e) {
        toast(`${n.name}: ${e?.message || t('files.v.delete_failed')}`, { error: true });
      }
    }
    list.clearSelection();
    if (!done.length) return;
    items = items.filter((i) => !done.some((d) => d.id === i.id));
    render();
    refreshUsage(true);
    // Mitglieder (Bearbeiter) sehen den Papierkorb des Eigentümers nicht: Wiederherstellen ergibt dort 404,
    // „Rückgängig“ gäbe es nur zum Schein
    const ownerOnly = done.every((n) => (n.role || role()) === 'owner');
    toast(t(ownerOnly ? 'files.v.trashed_toast' : 'files.v.trashed_owner_toast', { items: t('files.v.elements', { n: done.length }) }), ownerOnly ? {
      action: t('files.v.undo'),
      onAction: async () => {
        for (const n of done) await fapi.restoreNode(n.id, 'rename').catch(() => {});
        load(true, { quiet: true });
      },
    } : {});
  }

  async function restoreNodes(nodes) {
    let ok = 0;
    for (const n of nodes) {
      try {
        await fapi.restoreNode(n.id, 'rename');
        ok++;
      } catch (e) {
        toast(`${n.name}: ${e?.message || t('files.v.restore_failed')}`, { error: true });
      }
    }
    if (ok) toast(t('files.v.restored_toast', { items: t('files.v.elements', { n: ok }) }));
    refreshUsage(true);
    list.clearSelection();
    load(true, { quiet: true });
  }

  async function purgeNodes(nodes) {
    const sure = await confirmDialog({
      title: nodes.length === 1 ? t('files.v.purge_title_one') : t('files.v.purge_title_many', { items: t('files.v.elements', { n: nodes.length }) }),
      text: t('files.v.purge_text'), confirm: t('files.v.delete'), danger: true,
    });
    if (!sure) return;
    let ok = 0;
    for (const n of nodes) {
      try {
        await fapi.purgeNode(n.id);
        ok++;
      } catch (e) {
        toast(`${n.name}: ${e?.message || t('files.v.delete_failed')}`, { error: true });
      }
    }
    if (ok) toast(t('files.v.purged_toast', { items: t('files.v.elements', { n: ok }) }));
    refreshUsage(true);
    list.clearSelection();
    load(true, { quiet: true });
  }

  async function emptyTrash() {
    const sure = await confirmDialog({ title: t('files.v.empty_trash_title2'), text: t('files.v.empty_trash_text2'), confirm: t('files.v.empty_confirm'), danger: true });
    if (!sure) return;
    try {
      await fapi.emptyTrash();
      toast(t('files.v.emptying'));
      items = [];
      render();
      setTimeout(() => !destroyed && refreshUsage(true), 2500);
      scheduleReload(2500);
    } catch (e) {
      toast(e?.message || t('files.v.empty_failed'), { error: true });
    }
  }

  function share(n) {
    shareDialog(n, { onChange: () => load(true, { quiet: true }) });
  }

  // --- Hochladen per Drag & Drop --------------------------------------------------------
  async function onDrop(dt) {
    if (mode !== 'folder' || !canWrite()) {
      toast(mode === 'folder' ? t('files.v.drop_denied') : t('files.v.drop_open_folder'), { error: true });
      return;
    }
    const target = folderId;
    const tree = await collectDropTree(dt);
    ctx.fileUploader.addTo(target, tree.files);
    if (tree.emptyDirs.length) ctx.fileUploader.createEmptyFolders(target, tree.emptyDirs);
  }

  function dropHint() {
    if (mode !== 'folder' || !canWrite()) return { title: t('files.v.drop_none_title'), sub: t('files.v.drop_none_sub') };
    return { title: t('files.v.drop_title', { name: folder?.name || t('files.v.title_root') }), sub: t('files.v.drop_sub') };
  }

  // --- Ereignisse -----------------------------------------------------------------------
  const unsubUpload = ctx.fileUploader.subscribe(() => { if (mode === 'folder') scheduleReload(); });
  const onInvites = () => renderBanner();
  ctx.invites?.addEventListener('change', onInvites);
  const onVisible = () => { if (!document.hidden && loaded) load(true, { quiet: true }); };
  document.addEventListener('visibilitychange', onVisible);

  render();
  load(true);

  return {
    el,
    dropTarget: { drop: onDrop, hint: dropHint },
    destroy() {
      destroyed = true;
      viewer?.close();
      thumbUi?.destroy();
      clearTimeout(reloadTimer);
      clearTimeout(usageTimer);
      unsubUpload();
      ctx.invites?.removeEventListener('change', onInvites);
      document.removeEventListener('visibilitychange', onVisible);
    },
    onKey(e) {
      if (viewer) return false; // die Einzelansicht hat die Tastatur
      const mod = e.ctrlKey || e.metaKey;
      const sel = list.selectedNodes();
      if (mod && e.key.toLowerCase() === 'a') { list.selectAll(); return true; }
      if (e.key === 'Escape' && sel.length) { list.clearSelection(); return true; }
      if (e.key === 'Delete' && sel.length) {
        if (mode === 'trash') purgeNodes(sel);
        else if (mode !== 'shared' && sel.every((n) => can(n.role || role(), 'trash'))) trashNodes(sel);
        return true;
      }
      if (e.key === 'F2' && sel.length === 1 && mode === 'folder' && can(sel[0].role || role(), 'rename')) { rename(sel[0]); return true; }
      return false;
    },
  };
}
