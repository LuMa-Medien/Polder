// Dashboard-Detail: Verlaufsdiagramme eines Servers (CPU, RAM, Load, Netzwerk, je Dateisystem)
// bzw. einer Storage Box über 24 h / 7 d / 30 d / 365 d (GET /dashboard/series).
// Aktualisiert sich alle 30 Sekunden; nur geänderte Diagramme werden neu gezeichnet.

import { api } from '../api.js';
import { lineChart } from '../chartsvg.js';
import { REFRESH_MS, RANGES, formatterFor, hasMetrics, isOnline, normalizePoints, rangeByParam, seriesMax, serverMetrics } from '../dashboard.js';
import { replaceChildren } from '../dialogs.js';
import { h, iconButton } from '../dom.js';
import { relativeTime } from '../fmt.js';
import { t } from '../i18n.js';
import { poll } from '../poll.js';
import { boxCard, opsCard, peaksTable, serverCard } from './dashparts.js';
import { openOpsDetail } from './opsdetail.js';

const RANGE_KEY = 'polder.dash.range';

function readRange() {
  try {
    return rangeByParam(localStorage.getItem(RANGE_KEY)).range;
  } catch {
    return '24h';
  }
}

function writeRange(range) {
  try {
    localStorage.setItem(RANGE_KEY, range);
  } catch {
    /* nur Komfort */
  }
}

/**
 * @param {object} ctx
 * @param {{type: 'server'|'box', id: string}} target
 */
function detailView(ctx, { type, id }) {
  let range = readRange();
  let entry = null; // Eintrag aus GET /dashboard
  let error = null;
  let destroyed = false;
  let summarySig = '';
  let seriesSeq = 0;
  let cards = new Map(); // metric → { el, host, sig }
  let cardsKey = '';

  const isServer = type === 'server';
  const titleEl = h('h1', { class: 'tb-title' }, isServer ? 'Server' : t('dashboard.tile.storage_box'));
  const subEl = h('div', { class: 'tb-sub' }, t('dashboard.detail.subtitle'));
  const summaryHost = h('div', { class: 'dv-summary' });
  const rangeBar = h('div', { class: 'seg dv-range', role: 'group', 'aria-label': t('dashboard.detail.range') });
  const chartsHost = h('div', { class: 'dv-grid-charts' });
  const peaksHost = h('div', { class: 'dv-peaks-host' });
  const body = h('div', { class: 'dv-body' }, summaryHost);
  const scroll = h('div', { class: 'settings-scroll' }, body);
  const el = h('section', { class: 'view settings dashboard' },
    h('header', { class: 'toolbar' },
      iconButton('back', t('dashboard.detail.to_dashboard'), () => ctx.navigate('/dashboard'), 'tb-back'),
      h('div', { class: 'tb-titles' }, titleEl, subEl),
      h('div', { class: 'tb-actions' }, iconButton('refresh', t('common.refresh'), () => { summarySig = ''; refresh(true); }))),
    scroll);

  function renderRangeBar() {
    replaceChildren(rangeBar, RANGES.map((r) => h('button', {
      type: 'button', class: `seg-btn${r.range === range ? ' on' : ''}`, 'aria-pressed': String(r.range === range), title: t('dashboard.detail.range_title', { long: r.long }),
      onclick: () => { if (r.range === range) return; range = r.range; writeRange(range); renderRangeBar(); loadSeries(true); },
    }, r.label)));
  }

  function metricList() {
    if (isServer) return hasMetrics(entry) ? serverMetrics(entry) : [];
    return [{ metric: 'usedPercent', title: t('dashboard.detail.usage'), kind: 'percent' }];
  }

  function renderSummary() {
    const now = Date.now();
    if (isServer) {
      titleEl.textContent = entry.device?.name || 'Server';
      subEl.textContent = isOnline(entry) ? t('dashboard.detail.sub_online') : t('dashboard.detail.sub_offline', { when: relativeTime(entry.device?.lastSeenAt, now) });
      const server = entry;
      // Klick auf TLS/Updates/Dienste/5xx: Betriebsdetails; „nicht mehr überwachen“ ändert die Ampel → neu laden
      replaceChildren(summaryHost, serverCard(entry, { now, compact: true }),
        opsCard(entry, now, (tab) => openOpsDetail({ server, tab, user: ctx.session?.user, onChanged: () => refresh(true) })));
      replaceChildren(peaksHost, hasMetrics(entry) ? h('div', { class: 'card' }, h('h2', { class: 'card-title' }, t('dashboard.peaks')), peaksTable(entry)) : null);
    } else {
      titleEl.textContent = entry.name || entry.id;
      subEl.textContent = entry.host || t('dashboard.tile.storage_box');
      replaceChildren(summaryHost, boxCard(entry, { now }));
    }
    document.title = `${titleEl.textContent} – Dashboard – Polder`;
  }

  /** Karten für die aktuell vorhandenen Kennzahlen anlegen (neu nur, wenn sich die Liste ändert). */
  function ensureCards() {
    const list = metricList();
    const key = JSON.stringify(list.map((m) => m.metric));
    if (key === cardsKey) return list;
    cardsKey = key;
    cards = new Map();
    replaceChildren(chartsHost, list.map((m) => {
      const meta = h('span', { class: 'dv-chart-meta' });
      const host = h('div', { class: 'dv-chart-host', 'aria-busy': 'true' }, h('div', { class: 'spinner' }));
      const card = h('section', { class: 'card dv-chart-card', 'aria-label': m.title }, h('div', { class: 'dv-chart-head' }, h('h3', null, m.title), meta), host);
      cards.set(m.metric, { el: card, host, meta, sig: '', handle: null });
      return card;
    }));
    return list;
  }

  async function loadSeries(force = false) {
    if (!entry) return;
    const list = ensureCards();
    if (!list.length) return;
    if (force) for (const c of cards.values()) c.sig = '';
    const seq = ++seriesSeq;
    const param = isServer ? `device=${encodeURIComponent(id)}` : `storageBox=${encodeURIComponent(id)}`;
    const rangeNow = range;
    await Promise.all(list.map(async (m) => {
      const card = cards.get(m.metric);
      let res = null;
      let err = null;
      try {
        res = await api(`/dashboard/series?${param}&metric=${encodeURIComponent(m.metric)}&range=${rangeNow}`);
      } catch (e) {
        err = e;
      }
      if (destroyed || seq !== seriesSeq || !card) return;
      card.host.removeAttribute('aria-busy');
      if (err) {
        if (!card.handle) replaceChildren(card.host, h('p', { class: 'card-note flush', role: 'alert' }, err.message || t('dashboard.detail.series_failed')));
        return;
      }
      const points = normalizePoints(res?.points);
      const sig = `${rangeNow}:${points.length}:${points.at(-1)?.t}:${points.at(-1)?.avg}:${points.at(-1)?.max}`;
      if (sig === card.sig) return;
      card.sig = sig;
      const fmt = formatterFor(m.kind);
      const last = points.at(-1);
      card.meta.textContent = last ? t('dashboard.detail.meta', { avg: fmt(last.avg), max: fmt(seriesMax(points)) }) : '';
      const wasOpen = card.host.querySelector('details')?.open;
      card.handle?.destroy();
      card.handle = lineChart({ points, range: rangeNow, kind: m.kind, title: m.title });
      replaceChildren(card.host, card.handle.el);
      if (wasOpen) card.host.querySelector('details')?.setAttribute('open', '');
    }));
  }

  function renderState() {
    if (error && !entry) {
      replaceChildren(body, h('div', { class: 'card' }, h('p', { class: 'card-note flush' }, error.status === 404 ? t('dashboard.detail.not_found') : (error.message || t('dashboard.detail.load_failed'))),
        h('div', { class: 'card-actions' }, h('button', { type: 'button', class: 'btn', onclick: () => refresh(true) }, t('common.retry')))));
      return;
    }
    if (!entry) {
      replaceChildren(body, h('div', { class: 'spinner' }));
      return;
    }
    if (!body.contains(summaryHost)) {
      replaceChildren(body, summaryHost, h('div', { class: 'dv-range-row' }, h('h2', { class: 'section-title' }, t('dashboard.detail.history')), rangeBar), chartsHost, peaksHost);
    }
    renderSummary();
    if (isServer && !hasMetrics(entry)) {
      replaceChildren(chartsHost); // die Karte oben erklärt, warum es noch keine Verläufe gibt
      cardsKey = '';
    }
  }

  async function refresh(forceRender = false) {
    try {
      const res = await api('/dashboard?includeDesktops=true');
      if (destroyed) return;
      const found = isServer ? (res.servers || []).find((s) => s.device?.id === id) : (res.storageBoxes || []).find((b) => b.id === id);
      if (!found) {
        entry = null;
        error = Object.assign(new Error(t('dashboard.detail.not_found_short')), { status: 404 });
        renderState();
        return;
      }
      error = null;
      const sig = JSON.stringify([found, Math.floor(Date.now() / 60_000)]);
      const changed = sig !== summarySig || forceRender;
      summarySig = sig;
      entry = found;
      if (changed) {
        const top = scroll.scrollTop;
        renderState();
        scroll.scrollTop = top;
      }
    } catch (e) {
      if (destroyed) return;
      if (!entry) {
        error = e;
        renderState();
      }
      return;
    }
    if (!isServer || hasMetrics(entry)) await loadSeries();
  }

  renderRangeBar();
  renderState();
  refresh();
  const stop = poll(refresh, REFRESH_MS);
  return {
    el,
    destroy() {
      destroyed = true;
      stop();
      for (const c of cards.values()) c.handle?.destroy();
    },
  };
}

export const dashboardServerView = (ctx, { id }) => detailView(ctx, { type: 'server', id });
export const dashboardBoxView = (ctx, { id }) => detailView(ctx, { type: 'box', id });
