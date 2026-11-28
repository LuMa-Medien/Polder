// Polder (Desktop): Rahmen, Navigation und Zustandsverteilung.
// Die Seiten bekommen den Zustand des Dienstes über das Ereignis „state“ (Go-Seite fragt alle 2 bzw. 10 s).

import { hasBridge, native, onState } from './api.js';
import { resolveLanguage, setLanguage, t } from './i18n/index.js';
import { h, icon } from './dom.js';
import { hasModule } from './overview-model.js';
import { overviewView } from './views/overview.js';
import { restoreView } from './views/restore.js';
import { serviceErrorView } from './views/service-error.js';
import { settingsView } from './views/settings.js';
import { syncView } from './views/sync.js';

const ROUTES = [
  { id: 'overview', labelKey: 'nav.overview', icon: 'dashboard', create: overviewView },
  { id: 'restore', labelKey: 'nav.restore', icon: 'history', create: restoreView },
  { id: 'sync', labelKey: 'nav.sync', icon: 'sync', create: syncView },
  { id: 'settings', labelKey: 'nav.settings', icon: 'settings', create: settingsView },
];

const root = document.getElementById('app');

/** Status-Objekt (Wails liefert die Antwort des Dienstes schon als Objekt). */
function statusOf(state) {
  const s = state?.status;
  if (!s) return null;
  return typeof s === 'string' ? JSON.parse(s) : s;
}

/** Sprache der Oberfläche: Auswahl der App, sonst Systemsprache (Go-Seite), sonst die der Webansicht. */
async function initLanguage() {
  let pref = '';
  let system = [];
  try {
    const l = await native.getLanguage();
    pref = l?.preference || '';
    system = [l?.system].filter(Boolean);
  } catch {
    // ältere Go-Seite ohne Sprachwahl
  }
  setLanguage(resolveLanguage(pref, [...system, ...(navigator.languages || [])]));
}

async function boot() {
  if (!hasBridge()) setLanguage(resolveLanguage('', navigator.languages || []));
  if (!hasBridge()) {
    root.className = 'boot';
    root.replaceChildren(h('div', { class: 'boot-msg' }, h('img', { src: 'img/logo.svg', alt: '', class: 'boot-logo' }), h('p', null, t('api.onlyInApp'))));
    return;
  }
  await initLanguage();
  const info = await native.info();
  let state = await native.getState();
  let route = 'overview';
  let view = null;
  let viewKey = '';

  const navButtons = new Map();
  const dot = h('span', { class: 'dot offline' });
  const chipTitle = h('div', { class: 'chip-title' }, t('main.connecting'));
  const chipSub = h('div', { class: 'chip-sub' });
  const main = h('main', { class: 'main', id: 'main' });

  const ctx = {
    info,
    getState: () => state,
    getStatus: () => statusOf(state),
    refresh: async () => { try { apply(await native.refresh()); } catch { /* der nächste Zyklus holt es nach */ } },
    navigate: (id) => {
      if (!ROUTES.some((r) => r.id === id)) return;
      if (id === 'sync' && statusOf(state)?.deviceKind === 'server') return;
      route = id;
      mount();
    },
  };

  function mount() {
    const unavailable = state?.unavailable || null;
    // Server haben keine Sync-Ordner (der Dienst lehnt sie ab): Bereich ausblenden
    // Module des Servers: Datei-Sync nur mit Drive, Wiederherstellen nur mit Backups
    const st = statusOf(state);
    const noSync = st?.deviceKind === 'server' || !hasModule(st, 'drive');
    const noRestore = !hasModule(st, 'backup');
    navButtons.get('sync')?.toggleAttribute('hidden', noSync);
    navButtons.get('restore')?.toggleAttribute('hidden', noRestore);
    if (noSync && route === 'sync') route = 'overview';
    if (noRestore && route === 'restore') route = 'overview';
    const key = unavailable ? `error:${unavailable.kind}` : route;
    for (const [id, b] of navButtons) {
      b.classList.toggle('active', !unavailable && id === route);
      if (!unavailable && id === route) b.setAttribute('aria-current', 'page');
      else b.removeAttribute('aria-current');
    }
    if (key === viewKey && view) return;
    view?.destroy?.();
    viewKey = key;
    view = unavailable ? serviceErrorView(ctx, unavailable) : ROUTES.find((r) => r.id === route).create(ctx);
    main.replaceChildren(view.el);
  }

  function updateChip() {
    const sum = state?.summary;
    const st = statusOf(state);
    dot.className = `dot ${sum?.level || 'offline'}`;
    chipTitle.textContent = sum?.title || t('common.unknown');
    chipSub.textContent = st?.paired ? [st.deviceName, st.userEmail].filter(Boolean).join(' · ') : sum?.detail || '';
  }

  function apply(next) {
    if (!next) return;
    state = next;
    updateChip();
    mount();
    view?.update?.(next);
  }

  const nav = h('nav', { class: 'nav', 'aria-label': t('nav.label') }, ROUTES.map((r) => {
    const b = h('button', { type: 'button', class: 'nav-item', onclick: () => ctx.navigate(r.id) }, icon(r.icon), h('span', null, t(r.labelKey)));
    navButtons.set(r.id, b);
    return b;
  }));
  const shell = h('div', { class: 'shell' },
    h('aside', { class: 'sidebar' },
      h('div', { class: 'brand' }, h('img', { src: 'img/logo.svg', alt: '', class: 'brand-logo' }), h('span', null, 'Polder')),
      nav,
      h('div', { class: 'grow' }),
      h('div', { class: 'status-chip', title: t('main.chipTitle') }, dot, h('div', { class: 'chip-text' }, chipTitle, chipSub))),
    main);
  root.className = '';
  root.replaceChildren(shell);

  // Dateien, die auf das Fenster gezogen werden, nicht als Seite öffnen
  window.addEventListener('dragover', (e) => e.preventDefault());
  window.addEventListener('drop', (e) => e.preventDefault());

  onState((s) => apply(s));
  // Falls Ereignisse ausbleiben (Webansicht im Hintergrund pausiert), regelmäßig nachfragen
  setInterval(async () => {
    try { apply(await native.getState()); } catch { /* weiter */ }
  }, 15000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) ctx.refresh(); });

  apply(state);
}

boot().catch((e) => {
  root.className = 'boot';
  root.replaceChildren(h('div', { class: 'boot-msg' }, h('p', null, t('main.startFailed', { error: e?.message || e }))));
});
