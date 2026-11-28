// Schlankes Verlaufsdiagramm als Inline-SVG ohne Bibliothek (Dashboard).
// Mittel = Linie, Höchstwert = Fläche darunter. Farben und Strichstärken stehen in css/dashboard.css
// (Klassen dv-*, Hell/Dunkel über Variablen); hier wird nur Geometrie gesetzt – keine style-Attribute
// im Markup, Positionen des Tooltips über CSSOM.
// Barrierearm: Titel und Beschreibung im SVG, Werte per Zeiger oder Pfeiltasten als Tooltip und
// zusätzlich als Tabelle („Werte als Tabelle“).

import { h } from './dom.js';
import { t } from './i18n.js';
import {
  areaPath, formatAxisValue, formatPointTime, formatterFor, linePath, linearScale, nearestIndex, rangeByParam,
  seriesMax, splitSegments, timeTicks, valueAxis,
} from './dashboard.js';

const NS = 'http://www.w3.org/2000/svg';
const HEIGHT = 216;
const TOP = 10;
const BOTTOM = 26;
const RIGHT = 12;
const MAX_TABLE_ROWS = 400;
let uid = 0;

function s(tag, attrs = {}, ...children) {
  const el = document.createElementNS(NS, tag);
  for (const [k, v] of Object.entries(attrs)) if (v !== null && v !== undefined) el.setAttribute(k, String(v));
  for (const c of children) if (c) el.append(c);
  return el;
}

const text = (cls, x, y, value, anchor = 'start') => {
  const t = s('text', { class: cls, x, y, 'text-anchor': anchor });
  t.textContent = value;
  return t;
};

/**
 * @param {{points: {t:number, avg:number, max:number}[], range: '24h'|'7d'|'30d'|'365d', kind: 'percent'|'load'|'rate',
 *          title: string, now?: number}} o  points: bereits mit normalizePoints() gesäubert
 * @returns {{el: HTMLElement, destroy: () => void}}
 */
export function lineChart({ points, range, kind, title, now = Date.now() }) {
  const info = rangeByParam(range);
  const fmt = formatterFor(kind);
  const wrap = h('div', { class: 'dv-chart' });
  if (!points.length) {
    wrap.append(h('div', { class: 'dv-empty', role: 'status' }, t('dashboard.chart.no_values', { range: info.long })));
    return { el: wrap, destroy() {} };
  }

  const id = `dv${++uid}`;
  const t1 = Math.max(now, points[points.length - 1].t);
  const t0 = t1 - info.spanMs;
  const visible = points.filter((p) => p.t >= t0);
  const data = visible.length ? visible : points;
  const axis = valueAxis(kind, seriesMax(data));
  const last = data[data.length - 1];
  const peak = data.reduce((m, p) => (p.max > m.max ? p : m), data[0]);
  const summary = t('dashboard.chart.summary', { title, range: info.long, avg: fmt(last.avg), max: fmt(peak.max), when: formatPointTime(range, peak.t) });

  const tip = h('div', { class: 'dv-tip hidden', role: 'status' });
  const host = h('div', { class: 'dv-plot' }, tip);
  const key = h('div', { class: 'dv-key', 'aria-hidden': 'true' },
    h('span', { class: 'dv-key-item' }, h('span', { class: 'dv-key-line' }), t('dashboard.chart.avg')),
    h('span', { class: 'dv-key-item' }, h('span', { class: 'dv-key-area' }), t('dashboard.chart.max')));
  const details = h('details', { class: 'dv-table-details' }, h('summary', null, t('dashboard.chart.table')));
  let tableBuilt = false;
  details.addEventListener('toggle', () => {
    if (!details.open || tableBuilt) return;
    tableBuilt = true;
    const rows = [...data].reverse().slice(0, MAX_TABLE_ROWS);
    details.append(h('div', { class: 'dv-table-wrap' },
      h('table', { class: 'dv-table' },
        h('caption', { class: 'sr-only' }, `${title}, ${info.long}`),
        h('thead', null, h('tr', null, h('th', { scope: 'col' }, t('dashboard.chart.time')), h('th', { scope: 'col' }, t('dashboard.chart.avg')), h('th', { scope: 'col' }, t('dashboard.chart.max')))),
        h('tbody', null, rows.map((p) => h('tr', null, h('td', null, formatPointTime(range, p.t)), h('td', null, fmt(p.avg)), h('td', null, fmt(p.max))))))));
  });
  wrap.append(host, key, details);

  let svg = null;
  let width = 0;
  let active = -1;
  let cross = null;
  let dotAvg = null;
  let dotMax = null;
  let xOf = null;
  let geo = null;

  function show(i) {
    if (i < 0 || !geo) return;
    active = i;
    const p = data[i];
    const x = xOf(p.t);
    cross.setAttribute('x1', x);
    cross.setAttribute('x2', x);
    dotAvg.setAttribute('cx', x);
    dotAvg.setAttribute('cy', geo.y(p.avg));
    dotMax.setAttribute('cx', x);
    dotMax.setAttribute('cy', geo.y(p.max));
    cross.classList.remove('hidden');
    dotAvg.classList.remove('hidden');
    dotMax.classList.toggle('hidden', p.max <= p.avg);
    tip.replaceChildren(
      h('div', { class: 'dv-tip-time' }, formatPointTime(range, p.t)),
      h('div', { class: 'dv-tip-row' }, h('span', { class: 'dv-key-line' }), h('span', null, t('dashboard.chart.avg')), h('strong', null, fmt(p.avg))),
      h('div', { class: 'dv-tip-row' }, h('span', { class: 'dv-key-area' }), h('span', null, t('dashboard.chart.max')), h('strong', null, fmt(p.max))));
    tip.classList.remove('hidden');
    const tw = tip.offsetWidth;
    const left = x + 14 + tw > width ? x - 14 - tw : x + 14;
    tip.style.left = `${Math.max(0, left)}px`;
    tip.style.top = `${geo.top}px`;
  }

  function hide() {
    active = -1;
    cross?.classList.add('hidden');
    dotAvg?.classList.add('hidden');
    dotMax?.classList.add('hidden');
    tip.classList.add('hidden');
  }

  function draw() {
    width = Math.max(260, Math.floor(host.clientWidth || wrap.clientWidth || 600));
    const labels = axis.ticks.map((v) => formatAxisValue(kind, v));
    const left = Math.ceil(Math.max(...labels.map((l) => l.length)) * 6.6) + 14;
    const plotW = width - left - RIGHT;
    const plotH = HEIGHT - TOP - BOTTOM;
    xOf = linearScale(t0, t1, left, left + plotW);
    const y = linearScale(0, axis.max, TOP + plotH, TOP);
    geo = { y, top: TOP };
    const base = TOP + plotH;
    const clipId = `${id}-clip`;
    const parts = [
      s('title', { id: `${id}-t` }, title),
      s('desc', { id: `${id}-d` }, summary),
      s('defs', {}, s('clipPath', { id: clipId }, s('rect', { x: left, y: TOP - 2, width: plotW, height: plotH + 4 }))),
    ];
    axis.ticks.forEach((v, i) => {
      parts.push(s('line', { class: 'dv-grid', x1: left, x2: left + plotW, y1: y(v), y2: y(v) }));
      parts.push(text('dv-axis', left - 8, y(v) + 4, labels[i], 'end'));
    });
    // schmale Diagramme: jede zweite Beschriftung, damit nichts überlappt
    const xTicks = timeTicks(range, t0, t1).filter((_, i) => plotW >= 380 || i % 2 === 0);
    for (const tk of xTicks) {
      const x = xOf(tk.t);
      if (x < left || x > left + plotW) continue;
      parts.push(s('line', { class: 'dv-tick', x1: x, x2: x, y1: base, y2: base + 4 }));
      parts.push(text('dv-axis', x, base + 18, tk.label, 'middle'));
    }
    const series = [];
    for (const seg of splitSegments(data, info.stepMs)) {
      if (seg.length === 1) {
        const p = seg[0];
        series.push(s('circle', { class: 'dv-dot', cx: xOf(p.t), cy: y(p.avg), r: 2.5 }));
        continue;
      }
      series.push(s('path', { class: 'dv-area', d: areaPath(seg, xOf, y, base, 'max') }));
      series.push(s('path', { class: 'dv-max', d: linePath(seg, xOf, y, 'max'), fill: 'none' }));
      series.push(s('path', { class: 'dv-line', d: linePath(seg, xOf, y, 'avg'), fill: 'none' }));
    }
    parts.push(s('g', { 'clip-path': `url(#${clipId})` }, ...series));
    cross = s('line', { class: 'dv-cross hidden', y1: TOP, y2: base });
    dotMax = s('circle', { class: 'dv-hover-max hidden', r: 4 });
    dotAvg = s('circle', { class: 'dv-hover-avg hidden', r: 4.5 });
    parts.push(cross, dotMax, dotAvg);
    const hit = s('rect', { class: 'dv-hit', x: left, y: TOP, width: plotW, height: plotH, fill: 'transparent' });
    parts.push(hit);

    const next = s('svg', {
      class: 'dv-svg', width, height: HEIGHT, viewBox: `0 0 ${width} ${HEIGHT}`, role: 'img',
      'aria-labelledby': `${id}-t ${id}-d`, tabindex: 0, focusable: 'true',
    }, ...parts);
    const move = (e) => {
      const r = next.getBoundingClientRect();
      const px = ((e.clientX - r.left) / (r.width || width)) * width;
      if (px < left || px > left + plotW) return hide();
      show(nearestIndex(data, t0 + ((px - left) / plotW) * (t1 - t0)));
    };
    next.addEventListener('pointermove', move);
    next.addEventListener('pointerdown', move);
    next.addEventListener('pointerleave', hide);
    next.addEventListener('blur', hide);
    next.addEventListener('keydown', (e) => {
      const step = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
      if (step) show(Math.max(0, Math.min(data.length - 1, (active < 0 ? data.length - 1 : active) + step)));
      else if (e.key === 'Home') show(0);
      else if (e.key === 'End') show(data.length - 1);
      else if (e.key === 'Escape') hide();
      else return;
      e.preventDefault();
    });
    if (svg) svg.replaceWith(next);
    else host.prepend(next);
    svg = next;
    active = -1;
    tip.classList.add('hidden');
  }

  let ro = null;
  let raf = 0;
  draw(); // Breite noch unbekannt, wenn nicht eingehängt: der ResizeObserver zeichnet mit der echten Breite neu
  if (typeof ResizeObserver === 'function') {
    ro = new ResizeObserver(() => {
      const w = Math.floor(host.clientWidth);
      if (!w || Math.abs(w - width) < 2) return;
      cancelAnimationFrame(raf);
      raf = requestAnimationFrame(draw);
    });
    ro.observe(host);
  }
  return { el: wrap, destroy() { ro?.disconnect(); cancelAnimationFrame(raf); } };
}
