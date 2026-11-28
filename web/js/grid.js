// Virtualisiertes Raster (Zeitleiste, Alben, Favoriten, Papierkorb …) im Stil der Samsung Galerie:
// quadratische Kacheln, fette Tagesköpfe, Zoomstufen (Strg + Mausrad, Trackpad-Pinch, Knöpfe),
// Monatsansicht, Schnellscroll-Leiste mit Jahresmarken, Mehrfachauswahl mit Klick/Umschalt/Strg.
// Gerendert werden nur die sichtbaren Zeilen (+ Vorlauf) – auch bei 100.000+ Medien.

import { buildRows, buildSections, rowAt, rowOfItem, ROW_HEADER } from './layout.js';
import { dayHeader, daysLeft, duration, monthHeader, shortMonthYear, todayEpochDay } from './dates.js';
import { h, icon } from './dom.js';
import { t } from './i18n.js';

export const ZOOM_LEVELS = [
  { cols: 4, get label() { return t('photos.grid.cols_4'); } },
  { cols: 5, get label() { return t('photos.grid.cols_5'); } },
  { cols: 6, get label() { return t('photos.grid.cols_6'); } },
  { cols: 8, get label() { return t('photos.grid.cols_8'); } },
  { cols: 10, get label() { return t('photos.grid.cols_10'); } },
  { cols: 12, get label() { return t('photos.grid.cols_12'); } },
  { month: true, get label() { return t('photos.grid.months'); } },
];
const DEFAULT_ZOOM = 2;
const ZOOM_KEY = 'polder.zoom';
const SIDE = 16;

function loadZoom() {
  try {
    const raw = localStorage.getItem(ZOOM_KEY);
    const v = raw === null ? NaN : Number(raw);
    return Number.isInteger(v) && v >= 0 && v < ZOOM_LEVELS.length ? v : DEFAULT_ZOOM;
  } catch {
    return DEFAULT_ZOOM;
  }
}

export class Grid {
  /**
   * @param {{thumbs: import('./thumbs.js').Thumbs, onOpen: (idx:number)=>void, onSelection?: ()=>void, trash?: boolean, onZoom?: ()=>void}} o
   */
  constructor(o) {
    this.o = o;
    this.items = [];
    this.index = new Map();
    this.sel = new Set();
    this.anchor = null;
    this.selectMode = false;
    this.zoom = loadZoom();
    this.rows = null;
    this.rowEls = new Map();
    this.imgs = new Map();
    this.today = todayEpochDay();
    this.wheelAcc = 0;
    this.lastZoomAt = 0;
    this.thumbTimer = null;
    this.raf = 0;

    this.spacer = h('div', { class: 'grid-spacer' });
    this.scroller = h('div', { class: 'grid-scroller', tabindex: '-1' }, this.spacer);
    this.fsThumb = h('div', { class: 'fs-thumb' });
    this.fsBubble = h('div', { class: 'fs-bubble' });
    this.fsYears = h('div', { class: 'fs-years' });
    this.fs = h('div', { class: 'fs', 'aria-hidden': 'true' }, this.fsYears, this.fsThumb, this.fsBubble);
    this.emptyEl = h('div', { class: 'grid-empty hidden' });
    this.el = h('div', { class: 'grid-root' }, this.scroller, this.fs, this.emptyEl);

    this.scroller.addEventListener('scroll', () => this.onScroll(), { passive: true });
    this.scroller.addEventListener('click', (e) => this.onClick(e));
    this.el.addEventListener('wheel', (e) => this.onWheel(e), { passive: false });
    this.setupFastScroll();
    this.unsub = o.thumbs.subscribe((id, url) => {
      if (id === null) return this.scheduleThumbs(0);
      const img = this.imgs.get(id);
      if (img && img.getAttribute('src') !== url) img.src = url;
    });
    this.ro = new ResizeObserver(() => {
      const w = this.scroller.clientWidth;
      if (w !== this.lastWidth) {
        this.lastWidth = w;
        this.relayout(this.captureAnchor());
      } else {
        this.buildYearMarks();
        this.render();
      }
    });
    this.ro.observe(this.scroller);
  }

  destroy() {
    this.unsub();
    this.ro.disconnect();
    clearTimeout(this.thumbTimer);
    cancelAnimationFrame(this.raf);
  }

  get level() {
    return ZOOM_LEVELS[this.zoom];
  }

  setEmpty(state) {
    this.empty = state;
    this.updateEmpty();
  }

  updateEmpty() {
    const show = this.items.length === 0 && this.empty;
    this.emptyEl.classList.toggle('hidden', !show);
    if (!show) return;
    while (this.emptyEl.firstChild) this.emptyEl.firstChild.remove();
    this.emptyEl.append(
      this.empty.loading ? h('div', { class: 'spinner' }) : icon(this.empty.icon || 'photos', 'empty-icon'),
      h('div', { class: 'empty-title' }, this.empty.title),
      this.empty.text ? h('div', { class: 'empty-text' }, this.empty.text) : null,
    );
  }

  /** Neue Liste (sortiert). Auswahl und Scrollposition bleiben erhalten, soweit möglich. */
  setItems(items) {
    const anchor = this.captureAnchor();
    this.items = items;
    this.index = new Map();
    for (let i = 0; i < items.length; i++) this.index.set(items[i].id, i);
    let selChanged = false;
    for (const id of this.sel) {
      if (!this.index.has(id)) {
        this.sel.delete(id);
        selChanged = true;
      }
    }
    this.today = todayEpochDay();
    this.relayout(anchor);
    this.updateEmpty();
    if (selChanged) this.o.onSelection?.();
  }

  captureAnchor(pointerY = null) {
    if (!this.rows || !this.rows.length || !this.items.length) return null;
    const y = this.scroller.scrollTop + (pointerY ?? 0);
    let r = rowAt(this.rows, y);
    if (this.rows.kind[r] === ROW_HEADER && r + 1 < this.rows.length) r++;
    const idx = this.rows.start[r];
    const rec = this.items[idx];
    if (!rec) return null;
    const frac = (y - this.rows.tops[r]) / this.rows.rowH;
    return { id: rec.id, idx, pointerY: pointerY ?? 0, frac: pointerY === null ? 0 : frac, delta: this.rows.tops[r] - this.scroller.scrollTop, zoomed: pointerY !== null };
  }

  relayout(anchor = null) {
    const width = this.scroller.clientWidth || this.el.clientWidth || 800;
    const lvl = this.level;
    const inner = Math.max(100, width - 2 * SIDE);
    const cols = lvl.month ? Math.max(12, Math.round(inner / 64)) : lvl.cols;
    const gap = cols >= 10 ? 1 : 2;
    const tile = (inner - (cols - 1) * gap) / cols;
    this.cols = cols;
    this.gap = gap;
    this.tile = tile;
    this.compact = tile < 110;
    this.sections = buildSections(this.items, lvl.month ? 'month' : 'day');
    this.rows = buildRows(this.sections, { cols, tile, gap, header: lvl.month ? 56 : 50, top: 0, bottom: 96, headers: true });
    this.spacer.style.height = `${this.rows.total}px`;
    this.el.classList.toggle('month', !!lvl.month);
    this.el.classList.toggle('compact', this.compact);
    for (const el of this.rowEls.values()) el.remove();
    this.rowEls.clear();
    this.imgs.clear();
    if (anchor) {
      let idx = this.index.get(anchor.id);
      if (idx === undefined) idx = Math.min(anchor.idx, this.items.length - 1);
      if (idx >= 0) {
        const r = rowOfItem(this.rows, idx);
        const top = anchor.zoomed
          ? this.rows.tops[r] + anchor.frac * this.rows.rowH - anchor.pointerY
          : this.rows.tops[r] - anchor.delta;
        this.scroller.scrollTop = Math.max(0, top);
      }
    }
    this.buildYearMarks();
    this.render();
  }

  onScroll() {
    if (!this.raf) {
      this.raf = requestAnimationFrame(() => {
        this.raf = 0;
        this.render();
        this.updateFastScroll(true);
      });
    }
  }

  render() {
    const rows = this.rows;
    if (!rows) return;
    const top = this.scroller.scrollTop;
    const vh = this.scroller.clientHeight || 600;
    const first = Math.max(0, rowAt(rows, top - vh * 0.5));
    const last = rows.length ? rowAt(rows, top + vh * 1.5) : -1;
    for (const [r, el] of this.rowEls) {
      if (r < first || r > last) {
        this.dropRow(r, el);
      }
    }
    for (let r = first; r <= last; r++) {
      if (!this.rowEls.has(r)) {
        const el = this.createRow(r);
        this.rowEls.set(r, el);
        this.spacer.appendChild(el);
      }
    }
    this.scheduleThumbs();
  }

  dropRow(r, el) {
    if (this.rows.kind[r] !== ROW_HEADER) {
      const s = this.rows.start[r];
      for (let i = s; i < s + this.rows.count[r]; i++) {
        const rec = this.items[i];
        if (rec) this.imgs.delete(rec.id);
      }
    }
    el.remove();
    this.rowEls.delete(r);
  }

  createRow(r) {
    const rows = this.rows;
    const top = rows.tops[r];
    if (rows.kind[r] === ROW_HEADER) {
      const s = rows.sec[r];
      const key = this.sections.keys[s];
      const label = this.level.month ? monthHeader(key) : dayHeader(key, this.today);
      const el = h(
        'div',
        { class: 'grid-header', dataset: { sec: String(s) } },
        h('button', { type: 'button', class: 'hdr-check', title: t('photos.grid.select_all'), 'aria-label': t('photos.grid.select_section', { label }) }, icon('check')),
        h('span', { class: 'hdr-label' }, label),
      );
      el.style.transform = `translateY(${top}px)`;
      el.style.height = `${rows.tops[r + 1] - top}px`;
      this.updateHeaderSel(el, s);
      return el;
    }
    const el = h('div', { class: 'grid-row' });
    el.style.transform = `translateY(${top}px)`;
    el.style.height = `${this.tile}px`;
    el.style.gridTemplateColumns = `repeat(${this.cols}, ${this.tile}px)`;
    el.style.gap = `${this.gap}px`;
    const s = rows.start[r];
    for (let i = s; i < s + rows.count[r]; i++) el.appendChild(this.createTile(i));
    return el;
  }

  createTile(i) {
    const rec = this.items[i];
    const url = this.o.thumbs.get(rec.id);
    const img = h('img', { alt: '', draggable: 'false', decoding: 'async' });
    img.addEventListener('load', () => img.classList.add('ok'));
    if (url) img.src = url;
    this.imgs.set(rec.id, img);
    const tile = h('div', { class: `tile${this.sel.has(rec.id) ? ' selected' : ''}${rec.thumb ? '' : ' no-thumb'}`, dataset: { i: String(i) } }, img);
    if (!rec.thumb) tile.appendChild(icon(rec.video ? 'videos' : 'photos', 'tile-ph'));
    if (rec.video) {
      tile.appendChild(h('span', { class: 'tile-video' }, this.compact ? null : h('span', null, duration(rec.dur)), icon('playCircle')));
    }
    const left = [];
    if (rec.fav && !this.o.trash) left.push(icon('heart', 'tile-fav'));
    if (rec.rawPair && !this.compact) left.push(h('span', { class: 'tile-raw' }, 'RAW'));
    if (rec.pano && !this.compact) left.push(h('span', { class: 'tile-raw tile-360', title: t('photos.grid.pano_badge') }, '360°'));
    if (rec.motion && !this.compact) left.push(icon('motion', 'tile-motion'));
    if (left.length) tile.appendChild(h('span', { class: 'tile-left' }, left));
    if (this.o.trash && rec.purge && !this.compact) {
      const d = daysLeft(rec.purge);
      tile.appendChild(h('span', { class: 'tile-days' }, t('photos.grid.days_left', { n: d })));
    }
    if (rec.backup === 'failed' && !this.compact) tile.appendChild(icon('warning', 'tile-warn'));
    tile.appendChild(h('span', { class: 'tile-check', title: t('photos.grid.select') }, icon('check')));
    return tile;
  }

  // --- Vorschauen ---------------------------------------------------------------

  scheduleThumbs(delay = 90) {
    clearTimeout(this.thumbTimer);
    this.thumbTimer = setTimeout(() => this.requestThumbs(), delay);
  }

  requestThumbs() {
    const rows = this.rows;
    if (!rows || !rows.length) return;
    const top = this.scroller.scrollTop;
    const vh = this.scroller.clientHeight || 600;
    const first = rowAt(rows, top - vh * 0.25);
    const last = rowAt(rows, top + vh * 1.25);
    const recs = [];
    for (let r = first; r <= last; r++) {
      if (rows.kind[r] === ROW_HEADER) continue;
      for (let i = rows.start[r]; i < rows.start[r] + rows.count[r]; i++) recs.push(this.items[i]);
    }
    // Was gerade im Bild ist zuerst
    this.o.thumbs.request(recs);
  }

  // --- Auswahl ------------------------------------------------------------------

  onClick(e) {
    const hdr = e.target.closest('.hdr-check');
    if (hdr) {
      const s = Number(hdr.parentElement.dataset.sec);
      this.toggleSection(s);
      return;
    }
    const tile = e.target.closest('.tile');
    if (!tile) return;
    const i = Number(tile.dataset.i);
    const rec = this.items[i];
    if (!rec) return;
    if (e.shiftKey && this.anchor !== null && this.index.has(this.anchor)) {
      const a = this.index.get(this.anchor);
      const [lo, hi] = a < i ? [a, i] : [i, a];
      for (let k = lo; k <= hi; k++) this.sel.add(this.items[k].id);
      this.selectionChanged();
      return;
    }
    if (e.ctrlKey || e.metaKey || this.sel.size > 0 || this.selectMode || e.target.closest('.tile-check')) {
      if (this.sel.has(rec.id)) this.sel.delete(rec.id);
      else this.sel.add(rec.id);
      this.anchor = rec.id;
      this.selectionChanged();
      return;
    }
    this.anchor = rec.id;
    this.o.onOpen(i);
  }

  toggleSection(s) {
    const start = this.sections.starts[s];
    const end = start + this.sections.counts[s];
    let all = true;
    for (let i = start; i < end; i++) {
      if (!this.sel.has(this.items[i].id)) {
        all = false;
        break;
      }
    }
    for (let i = start; i < end; i++) {
      if (all) this.sel.delete(this.items[i].id);
      else this.sel.add(this.items[i].id);
    }
    this.selectionChanged();
  }

  updateHeaderSel(el, s) {
    const start = this.sections.starts[s];
    const end = start + this.sections.counts[s];
    let all = this.sel.size > 0;
    for (let i = start; i < end && all; i++) if (!this.sel.has(this.items[i].id)) all = false;
    el.classList.toggle('selected', all);
  }

  selectionChanged() {
    this.el.classList.toggle('selecting', this.sel.size > 0 || this.selectMode);
    for (const [r, el] of this.rowEls) {
      if (this.rows.kind[r] === ROW_HEADER) {
        this.updateHeaderSel(el, this.rows.sec[r]);
        continue;
      }
      for (const tile of el.children) {
        const rec = this.items[Number(tile.dataset.i)];
        if (rec) tile.classList.toggle('selected', this.sel.has(rec.id));
      }
    }
    this.o.onSelection?.();
  }

  selectAll() {
    for (const r of this.items) this.sel.add(r.id);
    this.selectionChanged();
  }

  clearSelection() {
    if (!this.sel.size) return;
    this.sel.clear();
    this.anchor = null;
    this.selectionChanged();
  }

  selectedRecs() {
    return this.items.filter((r) => this.sel.has(r.id));
  }

  // --- Zoom ---------------------------------------------------------------------

  setZoom(z, pointerY = null) {
    z = Math.max(0, Math.min(ZOOM_LEVELS.length - 1, z));
    if (z === this.zoom) return;
    const anchor = this.captureAnchor(pointerY ?? this.scroller.clientHeight / 2);
    this.zoom = z;
    try {
      localStorage.setItem(ZOOM_KEY, String(z));
    } catch {
      /* egal */
    }
    this.relayout(anchor);
    this.o.onZoom?.();
  }

  zoomIn() {
    this.setZoom(this.zoom - 1);
  }

  zoomOut() {
    this.setZoom(this.zoom + 1);
  }

  onWheel(e) {
    if (!e.ctrlKey && !e.metaKey) return;
    e.preventDefault();
    this.wheelAcc += e.deltaY * (e.deltaMode === 1 ? 33 : 1);
    const now = performance.now();
    if (Math.abs(this.wheelAcc) < 40 || now - this.lastZoomAt < 160) return;
    const dir = Math.sign(this.wheelAcc);
    this.wheelAcc = 0;
    this.lastZoomAt = now;
    const rect = this.scroller.getBoundingClientRect();
    this.setZoom(this.zoom + dir, e.clientY - rect.top);
  }

  /** Eintrag sichtbar machen (z. B. nach Schließen der Einzelansicht). */
  reveal(id) {
    const idx = this.index.get(id);
    if (idx === undefined || !this.rows) return;
    const r = rowOfItem(this.rows, idx);
    const top = this.rows.tops[r];
    const st = this.scroller.scrollTop;
    const vh = this.scroller.clientHeight;
    if (top < st + 8) this.scroller.scrollTop = Math.max(0, top - 60);
    else if (top + this.tile > st + vh - 8) this.scroller.scrollTop = top + this.tile - vh + 60;
  }

  // --- Schnellscroll-Leiste ---------------------------------------------------------

  setupFastScroll() {
    let dragging = false;
    const toScroll = (clientY) => {
      const rect = this.fs.getBoundingClientRect();
      const th = this.fsThumb.offsetHeight || 44;
      const ratio = Math.max(0, Math.min(1, (clientY - rect.top - th / 2) / Math.max(1, rect.height - th)));
      this.scroller.scrollTop = ratio * Math.max(0, this.rows.total - this.scroller.clientHeight);
    };
    this.fs.addEventListener('pointerdown', (e) => {
      if (!this.rows || e.button !== 0) return;
      dragging = true;
      this.fs.setPointerCapture(e.pointerId);
      this.fs.classList.add('drag');
      toScroll(e.clientY);
      e.preventDefault();
    });
    this.fs.addEventListener('pointermove', (e) => {
      if (dragging) toScroll(e.clientY);
    });
    const end = (e) => {
      if (!dragging) return;
      dragging = false;
      this.fs.releasePointerCapture?.(e.pointerId);
      this.fs.classList.remove('drag');
      this.updateFastScroll(true);
    };
    this.fs.addEventListener('pointerup', end);
    this.fs.addEventListener('pointercancel', end);
    this.fs.addEventListener('pointerenter', () => this.fs.classList.add('hover'));
    this.fs.addEventListener('pointerleave', () => {
      this.fs.classList.remove('hover');
      this.updateFastScroll(true);
    });
  }

  updateFastScroll(active) {
    const rows = this.rows;
    const vh = this.scroller.clientHeight;
    const usable = rows && rows.total > vh * 3;
    this.fs.classList.toggle('enabled', !!usable);
    if (!usable) return;
    const trackH = this.fs.clientHeight;
    const th = this.fsThumb.offsetHeight || 44;
    const max = Math.max(1, rows.total - vh);
    const st = this.scroller.scrollTop;
    const y = (st / max) * (trackH - th);
    this.fsThumb.style.transform = `translateY(${y}px)`;
    this.fsBubble.style.transform = `translateY(${y + th / 2}px)`;
    const r = rowAt(rows, st + 1);
    const rec = this.items[rows.start[Math.min(r + (rows.kind[r] === ROW_HEADER ? 1 : 0), rows.length - 1)]];
    if (rec) this.fsBubble.textContent = shortMonthYear(rec.lt);
    if (active) {
      this.fs.classList.add('show');
      clearTimeout(this.fsTimer);
      this.fsTimer = setTimeout(() => this.fs.classList.remove('show'), 1600);
    }
  }

  buildYearMarks() {
    while (this.fsYears.firstChild) this.fsYears.firstChild.remove();
    const rows = this.rows;
    if (!rows || !rows.length) return;
    const vh = this.scroller.clientHeight || 600;
    const trackH = this.fs.clientHeight || vh;
    const th = 44;
    const max = Math.max(1, rows.total - vh);
    let lastYear = null;
    let lastY = -100;
    for (let s = 0; s < this.sections.keys.length; s++) {
      const rec = this.items[this.sections.starts[s]];
      const year = new Date(rec.lt).getUTCFullYear();
      if (year === lastYear) continue;
      lastYear = year;
      const r = rowOfItem(rows, this.sections.starts[s]);
      const y = Math.min(1, rows.tops[r] / max) * (trackH - th) + th / 2;
      if (y - lastY < 22) continue;
      lastY = y;
      const mark = h('span', { class: 'fs-year' }, String(year));
      mark.style.transform = `translateY(${y - 9}px)`;
      this.fsYears.appendChild(mark);
    }
  }
}
