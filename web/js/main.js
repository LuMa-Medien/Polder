// Polder – Web-Oberfläche: Start, Anmeldung, Seitenleiste, Routen.

import { t, number, onLocaleChange, resolveLocale } from './i18n.js';
import { api, configureApi } from './api.js';
import { googleSignedOut, loadAuthConfig, renderLogin, session } from './auth.js';
import { h, icon, toast } from './dom.js';
import { createFileThumbs } from './filesources.js';
import { FileUploader } from './fileupload.js';
import { Invitations } from './invites.js';
import { accountRoute, locationToRoute, parseRoute, routeToUrl } from './routes.js';
import { deleteDatabase } from './idb.js';
import { Store } from './store.js';
import { Thumbs } from './thumbs.js';
import { forgetAll, registerServiceWorker } from './swbridge.js';
import { clearUnlock } from './unlock.js';
import { installDropZone, Uploader } from './upload.js';
import { collectDrop } from './uploadcore.js';
import { Viewer } from './viewer.js';
import { groupCollapsed, groupNav, isActive, NAV, navItems, permissionsOf } from './nav.js';
import { updateChip } from './updatecheck.js';
import { anyModule, homeRoute, moduleSet, routeEnabled, routeNeeds } from './modules.js';
import { renderSetup } from './setup.js';
import { accountView } from './views/account.js';
import { adminAuditView } from './views/adminaudit.js';
import { adminModulesView } from './views/adminmodules.js';
import { adminOrgsView } from './views/adminorgs.js';
import { adminRolesView } from './views/adminroles.js';
import { adminSettingsView } from './views/adminsettings.js';
import { adminStorageView } from './views/adminstorage.js';
import { adminUsersView } from './views/adminusers.js';
import { albumsView } from './views/albums.js';
import { backupPasswordView } from './views/backuppw.js';
import { backupsOverview } from './views/backups.js';
import { dashboardBoxView, dashboardServerView } from './views/dashdetail.js';
import { dashboardView } from './views/dashboard.js';
import { moduleDisabledView } from './views/disabled.js';
import { dashboardDisplaysView } from './views/displays.js';
import { displayView } from './views/display.js';
import { deviceView } from './views/geraet.js';
import { devicesOverview } from './views/geraete.js';
import { devicesView } from './views/devices.js';
import { filesView } from './views/files.js';
import { galleryView } from './views/gallery.js';
import { invitationView } from './views/invitation.js';
import { pairView } from './views/pair.js';
import { forgetBackupBrowser, snapshotView } from './views/snapshot.js';
import { workspacesView, workspaceView } from './views/workspaces.js';
import { workspacePublicView } from './views/wspublic.js';

const root = document.getElementById('app');
const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

let app = null; // { store, thumbs, fileThumbs, uploader, fileUploader, invites, main, navEl, view, removeDrop }
let viewer = null;
let ignorePop = 0;
let deferredNav = null;

// Die Foto-Bereiche sind echte Pfade (/albums …), Dateien, Geräte & Backups usw. Hash-Routen
// (/#/files …, siehe routes.js). Die Einträge der Seitenleiste stehen zentral in nav.js.

// --- Start ------------------------------------------------------------------------------

async function boot() {
  resolveLocale(); // gemerkte Wahl bzw. Browsersprache gleich anwenden (auch wenn /auth/config nichts liefert)
  // Display-Link (#/display/ldd_…): Dashboard ohne Anmeldung, ohne Sitzung, Service Worker und Navigation
  const first = parseRoute(currentRoute());
  if (first?.name === 'display') return startDisplay(first.token);
  // Workspace-Link (#/w/lws_…): Hochladen/Ansehen ohne Konto – ebenfalls ohne Sitzung, Service Worker und Navigation
  if (first?.name === 'workspace-public') return startWorkspace(first.token);
  configureApi({
    token: () => session.token,
    unauthorized: () => endSession(t('shell.session_expired')),
    blocked: (code) => endSession(code === 'account_blocked' ? t('shell.account_blocked') : t('shell.account_pending')),
    // ein Modul wurde abgeschaltet, während die Seite offen war: Auswahl neu laden, Navigation und Route anpassen
    moduleDisabled: () => refreshMe(),
  });
  registerServiceWorker(() => session.token);
  window.addEventListener('storage', (e) => {
    // In einem anderen Tab abgemeldet
    if (e.key === 'polder.token' && !e.newValue && app) endSession(t('shell.signed_out_other_tab'));
  });
  window.addEventListener('popstate', onPopState);
  // Änderungen der Modulauswahl durch einen Administrator bald übernehmen (beim Zurückkehren in den Tab, höchstens einmal pro Minute)
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && app && Date.now() - lastRefresh > 60_000) refreshMe();
  });
  document.addEventListener('keydown', onKey);

  if (!session.load()) {
    authConfig = await loadAuthConfig();
    if (authConfig?.setupRequired) return showSetup();
    return showLogin(loginHint());
  }
  loadAuthConfig().then((c) => {
    authConfig = c;
    if (c?.instanceName) brandName = c.instanceName;
  });
  try {
    const user = await api('/me');
    session.setUser(user);
  } catch (e) {
    // 401 bzw. gesperrt/wartend: endSession läuft bereits (configureApi)
    if (e.status === 401 || e.code === 'account_blocked' || e.code === 'account_pending') return;
    if (!session.user) return showError(e);
    toast(t('shell.server_unreachable'), { error: true });
  }
  startApp();
}

/** Display-Seite: Vollbild, dunkel; das Token bleibt nur im Speicher (und im Fragment der Adresse). */
function startDisplay(token) {
  document.documentElement.classList.add('display-mode');
  root.className = 'display-root';
  while (root.firstChild) root.firstChild.remove();
  root.append(displayView(token).el);
  // anderes Fragment (anderer Link, andere Seite): sauber neu starten
  window.addEventListener('hashchange', () => location.reload());
}

/** Öffentliche Workspace-Seite: hell/dunkel nach System; das Token bleibt nur im Speicher (und im Fragment). */
function startWorkspace(token) {
  document.documentElement.classList.add('ws-mode');
  root.className = 'ws-host';
  while (root.firstChild) root.firstChild.remove();
  root.append(workspacePublicView(token).el);
  window.addEventListener('hashchange', () => location.reload());
}

/** Hinweis auf der Anmeldeseite, wenn ein Einladungs- oder Kopplungslink geöffnet wurde. */
function loginHint() {
  const r = parseRoute(currentRoute());
  if (r?.name === 'invitation') return t('shell.login_to_accept');
  if (r?.name === 'pair') return t('shell.login_to_pair');
  return undefined;
}

// Die Adresse bleibt beim Anmelden stehen (auch #/invitation/… und #/devices/pair?code=…):
// startApp() liest sie danach und öffnet die ursprünglich aufgerufene Seite.
let authConfig = null; // GET /auth/config: Instanzname, Anmeldewege, Einrichtung offen?
let brandName = 'Polder';

/** Einrichtungsassistent (solange der Server die Einrichtung als offen meldet). */
async function showSetup() {
  let status = null;
  try {
    status = await api('/setup', { auth: false, retries: 1 });
  } catch {
    return showLogin();
  }
  renderSetup(root, {
    status,
    onSuccess: () => {
      history.replaceState(null, '', '/');
      startApp();
    },
  });
}

async function showLogin(message) {
  authConfig ??= await loadAuthConfig();
  if (authConfig?.instanceName) brandName = authConfig.instanceName;
  document.title = `${t('login.title')} – ${brandName}`;
  renderLogin(root, {
    message,
    config: authConfig,
    onSuccess: () => {
      if (location.pathname === '/anmelden') history.replaceState(null, '', `/${location.search}${location.hash}`);
      startApp();
    },
  });
}

function showError(e) {
  root.className = 'login-root';
  while (root.firstChild) root.firstChild.remove();
  root.append(h('div', { class: 'login-card' }, icon('warning', 'login-state-icon'), h('h1', null, t('shell.no_connection')), h('p', { class: 'login-sub' }, e?.message || t('shell.server_down')),
    h('button', { type: 'button', class: 'btn', onclick: () => location.reload() }, t('common.retry'))));
}

// --- Oberfläche -------------------------------------------------------------------------

async function startApp() {
  // Login und Einrichtung liefern nur das Konto; Module und Startseite kommen mit GET /me
  if (!Array.isArray(session.user?.modules)) {
    try {
      session.setUser(await api('/me'));
    } catch {
      /* ohne Modulangabe gelten alle Module (älterer Server) */
    }
  }
  const store = new Store();
  const thumbs = new Thumbs();
  const fileThumbs = createFileThumbs(); // Vorschaubilder in „Dateien“ (über Ordnerwechsel hinweg)
  const uploader = new Uploader({ store, thumbs });
  const fileUploader = new FileUploader();
  const invites = new Invitations();
  const navEl = h('nav', { class: 'nav', 'aria-label': t('shell.navigation') });
  invites.addEventListener('change', () => updateInviteBadge());
  const name = session.user?.displayName || session.user?.email || '';
  const accountChip = h('a', { class: 'account-chip', href: routeToUrl(accountRoute()), onclick: (e) => { e.preventDefault(); navigate(accountRoute()); } },
    h('div', { class: 'avatar' }, (name || '?').trim().charAt(0).toUpperCase()),
    h('div', { class: 'account-text' }, h('div', { class: 'account-name' }, session.user?.displayName || t('shell.account')), h('div', { class: 'account-mail' }, session.user?.email || '')));
  const syncInfo = h('div', { class: 'sync-info hidden' });
  const sidebar = h('aside', { class: 'sidebar' },
    h('a', { class: 'brand', href: '/', title: t('shell.home'), onclick: (e) => { e.preventDefault(); navigate('/'); } }, h('img', { src: '/favicon.svg', alt: '', class: 'brand-logo' }), h('span', null, brandName)),
    navEl, h('div', { class: 'grow' }), syncInfo, accountChip);
  // Administratoren: Hinweis auf eine neuere Polder-Version (Server prüft täglich; älterer Server ohne Endpunkt: nichts)
  if (permissionsOf(session.user).has('admin.settings')) {
    api('/admin/update', { retries: 0 }).then((s) => {
      const chip = updateChip(s);
      if (chip && sidebar.isConnected) sidebar.insertBefore(chip, syncInfo);
    }).catch(() => {});
  }
  const main = h('main', { class: 'main' });
  while (root.firstChild) root.firstChild.remove();
  root.className = 'shell';
  root.append(sidebar, main, h('div', { class: 'uploads-host' }, fileUploader.el, uploader.el));
  // Drag & Drop: In „Dateien“ nimmt die Ansicht den Drop entgegen (Ordner = aktueller Ordner),
  // überall sonst landen Fotos und Videos im Foto-Upload (nur mit dem Modul Fotos).
  const dropTarget = {
    drop: async (dt) => {
      if (app?.view?.dropTarget) return app.view.dropTarget.drop(dt);
      if (!hasModule('photos')) return undefined;
      return uploader.add(await collectDrop(dt));
    },
    hint: () => app?.view?.dropTarget?.hint?.() || null,
  };
  app = { store, thumbs, fileThumbs, uploader, fileUploader, invites, main, navEl, syncInfo, view: null, removeDrop: installDropZone(dropTarget), photosStarted: false, drivePolling: false };

  store.addEventListener('progress', () => {
    syncInfo.classList.toggle('hidden', !store.progress);
    if (store.progress) syncInfo.textContent = t('shell.media_loading', { n: number(store.progress.done) });
  });
  buildNav();
  startServices();
  route();
  // Sprachwechsel (Mein Konto): Navigation und Ansicht neu aufbauen
  if (!localeWatch) localeWatch = onLocaleChange(() => { if (app) { buildNav(); route(); } });
}
let localeWatch = null;

/** Aktive Module des Kontos; null = unbekannt (älterer Server) = alle. */
function modules() {
  return moduleSet(session.user, authConfig?.modules);
}

function hasModule(m) {
  const mods = modules();
  return !mods || mods.has(m);
}

/** Navigation aus der zentralen Liste (nav.js) für die aktiven Module. */
function buildNav() {
  if (!app) return;
  const { navEl } = app;
  while (navEl.firstChild) navEl.firstChild.remove();
  const here = currentRoute().split('?')[0];
  const saved = loadNavGroups();
  for (const g of groupNav(navItems(session.user, { modules: modules() }))) {
    if (g.sep) {
      navEl.append(h('div', { class: 'nav-sep' }));
      continue;
    }
    const link = (item, child = false) => {
      const badge = item.badge === 'invites' ? h('span', { class: 'nav-badge hidden', role: 'status' }) : null;
      return h('a', { class: `nav-item${child ? ' nav-child' : ''}`, href: routeToUrl(item.path), dataset: { path: item.path }, onclick: (e) => { e.preventDefault(); navigate(item.path); } }, icon(item.icon), h('span', null, item.label), badge);
    };
    if (!g.children.length) {
      navEl.append(link(g.item));
      continue;
    }
    // Eintrag mit Unterpunkten (Fotos): einklappbar, standardmäßig eingeklappt, damit Geräte, Backups und Dashboard vorne stehen
    const collapsed = groupCollapsed(g, here, saved);
    const kids = h('div', { class: 'nav-children', id: `nav-grp-${g.item.path.slice(1)}`, hidden: collapsed }, ...g.children.map((c) => link(c, true)));
    const toggle = h('button', { type: 'button', class: 'nav-toggle', 'aria-expanded': String(!collapsed), 'aria-controls': kids.id, 'aria-label': t(collapsed ? 'shell.subitems_show' : 'shell.subitems_hide', { label: g.item.label }) }, icon(collapsed ? 'chevronRight' : 'chevronDown'));
    const grp = h('div', { class: 'nav-group', dataset: { group: g.item.path, label: g.item.label } }, h('div', { class: 'nav-group-head' }, link(g.item), toggle), kids);
    toggle.onclick = () => setGroupOpen(grp, kids.hidden, true);
    navEl.append(grp);
  }
  updateInviteBadge();
}

/** Gruppe der Seitenleiste auf- oder zuklappen; persist: Zustand für den nächsten Besuch merken. */
function setGroupOpen(grp, open, persist) {
  const kids = grp.querySelector('.nav-children');
  const toggle = grp.querySelector('.nav-toggle');
  kids.hidden = !open;
  toggle.setAttribute('aria-expanded', String(open));
  toggle.setAttribute('aria-label', t(open ? 'shell.subitems_hide' : 'shell.subitems_show', { label: grp.dataset.label }));
  toggle.replaceChildren(icon(open ? 'chevronDown' : 'chevronRight'));
  if (persist) saveNavGroup(grp.dataset.group, !open);
}

const NAV_GROUPS_KEY = 'polder.nav.groups';
function loadNavGroups() {
  try {
    const v = JSON.parse(localStorage.getItem(NAV_GROUPS_KEY) || '{}');
    return v && typeof v === 'object' ? v : {};
  } catch {
    return {};
  }
}
function saveNavGroup(path, collapsed) {
  try {
    localStorage.setItem(NAV_GROUPS_KEY, JSON.stringify({ ...loadNavGroups(), [path]: collapsed }));
  } catch {
    /* Speicher gesperrt: Zustand gilt nur für diese Sitzung */
  }
}

function updateInviteBadge() {
  if (!app) return;
  const badge = app.navEl.querySelector('.nav-badge');
  if (!badge) return;
  const n = app.invites.count;
  badge.textContent = n > 99 ? '99+' : String(n);
  badge.classList.toggle('hidden', n === 0);
  badge.setAttribute('aria-label', t('shell.open_invitations', { n }));
}

/** Hintergrunddienste nur für aktive Module: Medienliste (Fotos) und Einladungen (Drive). */
function startServices() {
  if (!app) return;
  if (hasModule('photos') && !app.photosStarted) {
    app.photosStarted = true;
    app.store.start(session.user || { id: 0 }, session.persistent).catch((e) => {
      if (e?.status === 401 || e?.code === 'module_disabled') return;
      toast(t('shell.media_load_failed', { error: e?.message || e }), { error: true, timeout: 15000, action: t('common.reload'), onAction: () => location.reload() });
    });
  } else if (!hasModule('photos') && app.photosStarted) {
    app.store.stop(); // Fotos abgeschaltet: keine Abfragen mehr; beim Wiedereinschalten lädt die Seite neu
    app.photosStarted = 'stopped';
  }
  if (hasModule('drive') && !app.drivePolling) {
    app.drivePolling = true;
    app.invites.start();
  } else if (!hasModule('drive') && app.drivePolling) {
    app.drivePolling = false;
    app.invites.stop();
    app.invites.items = [];
  }
}

let refreshing = null;
let lastRefresh = 0;
/** Modulauswahl und Startseite neu vom Server holen (nach Änderungen in der Verwaltung, bei module_disabled, beim Zurückkehren in den Tab). */
async function refreshMe() {
  if (!app) return undefined;
  if (refreshing) return refreshing;
  refreshing = (async () => {
    try {
      const before = [...(modules() ?? [])].sort().join(',');
      session.setUser(await api('/me', { retries: 0 }));
      lastRefresh = Date.now();
      if (!app) return;
      if (app.photosStarted === 'stopped' && hasModule('photos')) {
        location.reload(); // Medienliste war angehalten: sauber neu starten
        return;
      }
      buildNav();
      startServices();
      if ([...(modules() ?? [])].sort().join(',') !== before || !routeEnabled(currentRoute(), modules())) route();
    } catch {
      /* offline o. Ä.: nächster Versuch beim nächsten Anlass */
    } finally {
      refreshing = null;
    }
  })();
  return refreshing;
}

function ctx() {
  return { store: app.store, thumbs: app.thumbs, fileThumbs: app.fileThumbs, uploader: app.uploader, fileUploader: app.fileUploader, invites: app.invites, session, navigate, openViewer, logout, hasModule, refreshMe };
}

/** Neue Bereiche (Dateien, Geräte & Backups, Dashboard, Kopplung, Einladung, Einstellungen, Admin). */
function newViewFor(r) {
  const c = ctx();
  switch (r.name) {
    case 'files':
    case 'files-trash':
    case 'files-shared':
    case 'files-search':
      return filesView(c, r);
    case 'workspaces':
      return workspacesView(c);
    case 'workspace':
      return workspaceView(c, r);
    case 'devices':
      return devicesOverview(c);
    case 'backups':
      return backupsOverview(c);
    case 'account':
      return accountView(c);
    case 'admin-modules':
      return adminModulesView(c);
    case 'device':
      return deviceView(c, r);
    case 'snapshot':
      return snapshotView(c, r);
    case 'pair':
      return pairView(c, r);
    case 'invitation':
      return invitationView(c, r);
    case 'backup-password':
      return backupPasswordView(c);
    case 'dashboard':
      return dashboardView(c);
    case 'dashboard-server':
      return dashboardServerView(c, r);
    case 'dashboard-box':
      return dashboardBoxView(c, r);
    case 'dashboard-displays':
      return dashboardDisplaysView(c);
    case 'admin-storage':
      return adminStorageView(c);
    case 'admin-settings':
      return adminSettingsView(c);
    case 'admin-users':
      return adminUsersView(c);
    case 'admin-orgs':
      return adminOrgsView(c);
    case 'admin-roles':
      return adminRolesView(c);
    case 'admin-audit':
      return adminAuditView(c);
    default:
      return null;
  }
}

// Ein kaputtes „%“ in der Adresse (z. B. /albums/origin/%E0) darf die Oberfläche nicht zum Absturz bringen.
function safeDecode(s) {
  try {
    return decodeURIComponent(s);
  } catch {
    return s;
  }
}

function currentRoute() {
  return locationToRoute({ pathname: location.pathname, hash: location.hash });
}

function viewFor(path) {
  const c = ctx();
  const { store } = app;
  let m;
  if (path === '/photos') {
    return galleryView(c, { filter: { kind: 'timeline' }, title: t('gallery.pictures'), upload: true, empty: { icon: 'photos', title: t('gallery.empty_title'), text: t('gallery.empty_text') } });
  }
  if (path === '/albums') return albumsView(c);
  if (path === '/favorites') return galleryView(c, { filter: { kind: 'favorites' }, title: t('nav.favorites'), empty: { icon: 'heartOutline', title: t('shell.no_favorites'), text: t('shell.no_favorites_text') } });
  if (path === '/videos') return galleryView(c, { filter: { kind: 'videos' }, title: t('nav.videos'), empty: { icon: 'videos', title: t('shell.no_videos') } });
  if (path === '/archive') return galleryView(c, { filter: { kind: 'archive' }, title: t('nav.archive'), note: t('gallery.archive_note'), empty: { icon: 'archive', title: t('gallery.archive_empty') } });
  if (path === '/trash') {
    return galleryView(c, { filter: { kind: 'trash' }, title: t('nav.trash'), trash: true, note: t('gallery.trash_note'), empty: { icon: 'trash', title: t('gallery.trash_empty') } });
  }
  if (path === '/photo-backup') return devicesView(c);
  if ((m = path.match(/^\/albums\/origin\/other\/(.+)$/))) {
    const label = safeDecode(m[1]);
    return galleryView(c, { filter: { kind: 'category', key: 'other', label }, title: label, back: '/albums', empty: { icon: 'albums', title: t('gallery.album_empty') } });
  }
  if ((m = path.match(/^\/albums\/origin\/([^/]+)$/))) {
    const key = safeDecode(m[1]);
    const title = () => store.list({ kind: 'category', key })[0]?.catLabel || store.rules?.find((r) => r.categoryKey === key)?.label || key;
    return galleryView(c, { filter: { kind: 'category', key }, title, back: '/albums', empty: { icon: 'albums', title: t('gallery.album_empty') } });
  }
  if ((m = path.match(new RegExp(`^/albums/(${UUID})$`)))) {
    const id = m[1].toLowerCase();
    return galleryView(c, { filter: { kind: 'album', key: id }, title: () => store.albums.get(id)?.title || t('gallery.album'), back: '/albums', empty: { icon: 'albums', title: t('gallery.album_empty') } });
  }
  if ((m = path.match(new RegExp(`^/people/(${UUID})$`)))) {
    const id = m[1].toLowerCase();
    return galleryView(c, { filter: { kind: 'person', key: id }, title: () => store.people.get(id)?.name || t('gallery.person'), back: '/albums', empty: { icon: 'person', title: t('gallery.no_pictures') } });
  }
  return null;
}

function route(depth = 0) {
  if (!app) return;
  const full = currentRoute();
  const path = full.split('?')[0] || '/';
  const parsed = parseRoute(full);
  if (parsed?.name === 'display' || parsed?.name === 'workspace-public') {
    location.reload(); // Display- und Workspace-Seite laufen ohne Sitzung und Oberfläche (boot)
    return;
  }
  // „/“ ist die Startseite: eigene Wahl bzw. Standard der Instanz bzw. erster aktiver Bereich (modules.js)
  if (path === '/' && depth < 2) {
    history.replaceState(null, '', routeToUrl(homeRoute(session.user, modules())));
    route(depth + 1);
    return;
  }
  if (parsed?.name !== 'snapshot') forgetBackupBrowser(); // Backup-Browser verlassen: Ordnerbaum im Speicher verwerfen
  // Direktaufruf eines Bereichs, dessen Modul abgeschaltet ist: freundliche Hinweisseite statt Fehler
  const needs = routeNeeds(full);
  let view = needs && !anyModule(needs.needs, modules()) ? moduleDisabledView(ctx(), needs) : parsed ? newViewFor(parsed) : viewFor(path);
  let active = path;
  if (!view && depth < 2) {
    history.replaceState(null, '', routeToUrl(homeRoute(session.user, modules())));
    route(depth + 1);
    return;
  }
  view ??= accountView(ctx());
  app.view?.destroy();
  while (app.main.firstChild) app.main.firstChild.remove();
  app.view = view;
  app.main.append(view.el);
  for (const a of app.navEl.querySelectorAll('.nav-item')) {
    const item = NAV.find((n) => n.path === a.dataset.path);
    const on = item ? isActive(item, active) : false;
    a.classList.toggle('active', on);
    if (on) a.setAttribute('aria-current', 'page');
    else a.removeAttribute('aria-current');
  }
  // Gruppe mit aktivem Unterpunkt klappt auf (ohne den gespeicherten Zustand zu ändern)
  for (const grp of app.navEl.querySelectorAll('.nav-group')) {
    if (grp.querySelector('.nav-item.active') && grp.querySelector('.nav-children').hidden) setGroupOpen(grp, true, false);
  }
  const title = view.el.querySelector('.tb-title')?.textContent;
  document.title = title ? `${title} – ${brandName}` : brandName;
}

/**
 * Zu einer Route wechseln (Pfad wie „/files/<id>“ oder „/albums“; Hash-Routen werden in die
 * Adresse „/#/…“ übersetzt). replace: Verlaufseintrag ersetzen (z. B. Einladungslink nach dem Annehmen).
 */
function navigate(path, { replace = false } = {}) {
  if (ignorePop) {
    deferredNav = path;
    return;
  }
  const url = routeToUrl(path);
  if (url !== location.pathname + location.search + location.hash) {
    if (replace) history.replaceState(null, '', url);
    else history.pushState(null, '', url);
  }
  route();
}

function onPopState() {
  if (ignorePop) {
    ignorePop--;
    if (!ignorePop && deferredNav) {
      const p = deferredNav;
      deferredNav = null;
      navigate(p);
    }
    return;
  }
  if (viewer) {
    const v = viewer;
    viewer = null;
    v.closedByHistory = true;
    v.close();
    return;
  }
  route();
}

function openViewer({ getList, index, trash, onClose }) {
  if (!app || viewer) return;
  const v = new Viewer({
    store: app.store,
    thumbs: app.thumbs,
    getList,
    trash,
    navigate,
    onClose: (id) => {
      if (viewer === v) viewer = null;
      if (!v.closedByHistory && history.state?.viewer) {
        ignorePop++;
        history.back();
      }
      onClose?.(id);
    },
  });
  history.pushState({ viewer: true }, '');
  viewer = v;
  v.open(index);
}

function onKey(e) {
  if (!app || viewer || e.defaultPrevented) return;
  if (document.querySelector('.dlg-overlay, .menu-overlay')) return;
  const t = e.target;
  if (t instanceof HTMLElement && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
  if (app.view?.onKey?.(e)) e.preventDefault();
}

// --- Abmelden ---------------------------------------------------------------------------

async function cleanup() {
  if (viewer) {
    const v = viewer;
    viewer = null;
    v.closedByHistory = true;
    v.close();
  }
  forgetAll();
  clearUnlock();
  if (app) {
    app.view?.destroy();
    app.removeDrop();
    for (const it of app.uploader.items) it.ctrl.abort();
    app.uploader.items = [];
    for (const it of app.fileUploader.items) it.ctrl.abort();
    app.fileUploader.items = [];
    app.invites.stop();
    app.thumbs.reset();
    app.fileThumbs.clear();
    await app.store.wipe();
    app = null;
  } else {
    // Sitzung schon beim Start abgelaufen/widerrufen: der lokale Index der letzten Sitzung (Namen, Alben) bleibt sonst im Browser liegen
    deleteDatabase();
  }
  session.clear();
  googleSignedOut();
}

async function logout() {
  try {
    await api('/auth/logout', { method: 'POST', retries: 0 });
  } catch {
    /* Sitzung ist ggf. schon ungültig */
  }
  await cleanup();
  history.replaceState(null, '', '/');
  showLogin();
}

let ending = false;
async function endSession(message) {
  if (ending) return;
  ending = true;
  await cleanup();
  ending = false;
  showLogin(message);
}

boot();
