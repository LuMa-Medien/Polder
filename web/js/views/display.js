// Display-Seite ohne Anmeldung: #/display/ldd_… (docs/API.md „Dashboard-Anzeige ohne Anmeldung“).
// Vollbild ohne Navigation, dunkel, Uhrzeit und „aktualisiert vor …“. Mit „Kacheln je Seite“ wechselt die Seite
// nach der eingestellten Zeit (Rotation, unabhängig vom Neuladen). Lädt alle 30 s neu; bei Fehlern bleibt
// der letzte Stand sichtbar und es wird automatisch weiter versucht. Das Token steht nur im Speicher und geht
// ausschließlich im Header „X-Display-Token“ an den Server (nie in eine URL, nie in localStorage); die Adresse
// behält es im Fragment, damit ein Neuladen auf dem Display funktioniert.

import { t, setAccountLocale } from '../i18n.js';
import { api } from '../api.js';
import { DISPLAY_REFRESH_MS, displayPages, formatAgo, formatClock, formatDisplayDate, normalizeDisplayDashboard, retryDelay } from '../dashlayout.js';
import { h, icon } from '../dom.js';
import { tileBoard } from './dashtiles.js';

/**
 * @param {string} token Display-Token aus dem Fragment
 * @returns {{el: HTMLElement, destroy: () => void}}
 */
export function displayView(token) {
  let data = null;
  let lastOk = 0;
  let failures = 0;
  let lastError = null;
  let destroyed = false;
  let timer = null;
  let wakeLock = null;
  let page = 0;
  let pages = [];
  let rotTimer = null;
  let rotKey = '';

  const headers = { 'X-Display-Token': token };
  const fetchJson = (path) => api(path, { auth: false, headers, retries: 0 });

  const title = h('div', { class: 'dd-title' }, h('img', { src: '/favicon.svg', alt: '', class: 'dd-logo' }), h('span', { class: 'dd-label' }, 'Polder'));
  const status = h('div', { class: 'dd-status', role: 'status', 'aria-live': 'polite' });
  const date = h('div', { class: 'dd-date' });
  const clock = h('div', { class: 'dd-clock' });
  const board = tileBoard({
    interactive: false,
    maxScale: 3,
    loadSpark: async (s) => (await fetchJson(`/display/series?ref=${encodeURIComponent(s.ref)}&metric=cpuPercent&range=24h`))?.points || [],
    emptyText: t('display.empty'),
  });
  const message = h('div', { class: 'dd-message hidden', role: 'alert' });
  const pager = h('div', { class: 'dd-pager hidden', 'aria-hidden': 'true' });
  const el = h('div', { class: 'dd-root' },
    h('header', { class: 'dd-head' }, title, status, pager, h('div', { class: 'dd-time' }, date, clock)),
    message,
    h('main', { class: 'dd-board' }, board.el));

  function tick() {
    const now = Date.now();
    clock.textContent = formatClock(now);
    date.textContent = formatDisplayDate(now);
    if (!data) {
      status.textContent = lastError ? '' : t('display.loading');
    } else {
      status.replaceChildren(
        h('span', { class: `dd-dot ${lastError ? 'bad' : 'ok'}`, 'aria-hidden': 'true' }),
        h('span', null, t('display.updated', { when: formatAgo(lastOk, now) })),
        ...(lastError ? [h('span', { class: 'dd-err' }, ` · ${t(lastError.status === 401 ? 'display.link_invalid' : 'display.no_connection')} – ${t('display.retrying')}`)] : []));
    }
  }

  /** Aktuelle Seite zeigen (Seitenpunkte und Fortschrittsbalken bis zum nächsten Wechsel). */
  function showPage(withPager = true) {
    if (!data) return;
    page = pages.length ? page % pages.length : 0;
    const p = pages[page] || { servers: [], storageBoxes: [] };
    board.update({ ...data, servers: p.servers, storageBoxes: p.storageBoxes });
    pager.classList.toggle('hidden', pages.length < 2);
    // Fortschrittsbalken nur beim Seitenwechsel neu starten, nicht beim Neuladen der Werte
    if (withPager && pages.length > 1) {
      pager.replaceChildren(
        h('span', { class: 'dd-pages' }, `${page + 1}/${pages.length}`),
        ...pages.map((_, i) => h('span', { class: `dd-pdot${i === page ? ' on' : ''}` })),
        h('span', { class: 'dd-pbar' }, h('span', { style: { animationDuration: `${data.rotation.seconds}s` } })));
    }
  }

  function scheduleRotation() {
    clearTimeout(rotTimer);
    rotTimer = null;
    if (destroyed || pages.length < 2) return;
    rotTimer = setTimeout(() => {
      page = (page + 1) % pages.length;
      showPage();
      scheduleRotation();
    }, data.rotation.seconds * 1000);
  }

  function showMessage(text) {
    message.classList.toggle('hidden', !text);
    message.replaceChildren(...(text ? [icon('warning'), h('span', null, text)] : []));
    board.relayout();
  }

  async function load() {
    timer = null;
    try {
      const res = normalizeDisplayDashboard(await fetchJson('/display/dashboard'));
      if (destroyed) return;
      data = res;
      lastOk = Date.now();
      failures = 0;
      lastError = null;
      if (res.locale) setAccountLocale(res.locale); // Sprache des Link-Erstellers (bzw. Standard der Instanz)
      document.title = res.label ? `${res.label} – Polder` : 'Dashboard – Polder';
      title.lastChild.textContent = res.label ? `Polder · ${res.label}` : 'Polder';
      showMessage('');
      pages = displayPages(res, res.rotation.perPage);
      // geänderte Einstellung oder Anzahl: Rotation neu beginnen, sonst die aktuelle Seite mit neuen Werten zeigen
      const key = `${res.rotation.perPage}|${res.rotation.seconds}|${pages.length}`;
      if (key !== rotKey) {
        rotKey = key;
        page = 0;
        showPage();
        scheduleRotation();
      } else {
        showPage(false);
      }
    } catch (e) {
      if (destroyed) return;
      failures++;
      lastError = e;
      if (e?.status === 401) {
        // widerrufen oder ungültig: deutlich sagen, letzten Stand trotzdem stehen lassen
        showMessage(t('display.revoked'));
      } else if (!data) {
        showMessage(t('display.server_unreachable'));
      }
    }
    tick();
    if (!destroyed) timer = setTimeout(load, retryDelay(failures, lastError?.status));
  }

  /** Bildschirm wach halten, solange die Seite sichtbar ist (wo der Browser das kann). */
  async function keepAwake() {
    try {
      if (document.visibilityState === 'visible' && navigator.wakeLock && !wakeLock) {
        wakeLock = await navigator.wakeLock.request('screen');
        wakeLock.addEventListener('release', () => { wakeLock = null; });
      }
    } catch {
      /* nicht unterstützt oder abgelehnt */
    }
  }

  const onVisible = () => {
    if (document.visibilityState !== 'visible') return;
    keepAwake();
    // nach Ruhezustand/Tab-Wechsel sofort aktualisieren statt auf den Takt zu warten
    if (Date.now() - lastOk > DISPLAY_REFRESH_MS && timer) {
      clearTimeout(timer);
      load();
    }
  };
  document.addEventListener('visibilitychange', onVisible);
  const online = () => { if (timer) { clearTimeout(timer); load(); } };
  window.addEventListener('online', online);
  const clockTimer = setInterval(tick, 1000);
  tick();
  keepAwake();
  load();

  return {
    el,
    destroy() {
      destroyed = true;
      clearTimeout(timer);
      clearTimeout(rotTimer);
      clearInterval(clockTimer);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('online', online);
      board.destroy();
      wakeLock?.release?.().catch(() => {});
    },
  };
}
