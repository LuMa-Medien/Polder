// Reine Layout-Berechnung des virtualisierten Rasters: Abschnitte (Tage bzw. Monate) → Zeilen
// mit festen Höhen in typisierten Feldern, damit auch 100.000+ Medien schnell gehen.

import { monthKey } from './dates.js';

export const ROW_HEADER = 0;
export const ROW_TILES = 1;

/**
 * Gruppiert sortierte Einträge.
 * @param {{day:number, lt:number}[]} items
 * @param {'day'|'month'|'none'} groupBy
 * @returns {{keys: number[], starts: number[], counts: number[]}}
 */
export function buildSections(items, groupBy) {
  const keys = [];
  const starts = [];
  const counts = [];
  if (groupBy === 'none') {
    if (items.length) {
      keys.push(0);
      starts.push(0);
      counts.push(items.length);
    }
    return { keys, starts, counts };
  }
  let prev = null;
  for (let i = 0; i < items.length; i++) {
    const k = groupBy === 'month' ? monthKey(items[i].lt) : items[i].day;
    if (k !== prev) {
      keys.push(k);
      starts.push(i);
      counts.push(0);
      prev = k;
    }
    counts[counts.length - 1]++;
  }
  return { keys, starts, counts };
}

/**
 * Zeilen für eine Spaltenzahl.
 * @param {{keys:number[], starts:number[], counts:number[]}} sections
 * @param {{cols:number, tile:number, gap:number, header:number, top:number, bottom:number, headers:boolean}} o
 */
export function buildRows(sections, o) {
  const n = sections.keys.length;
  let rowCount = 0;
  for (let s = 0; s < n; s++) rowCount += (o.headers ? 1 : 0) + Math.ceil(sections.counts[s] / o.cols);
  const tops = new Float64Array(rowCount + 1);
  const kind = new Uint8Array(rowCount);
  const sec = new Int32Array(rowCount);
  const start = new Int32Array(rowCount);
  const count = new Int32Array(rowCount);
  let y = o.top;
  let r = 0;
  const rowH = o.tile + o.gap;
  for (let s = 0; s < n; s++) {
    if (o.headers) {
      tops[r] = y;
      kind[r] = ROW_HEADER;
      sec[r] = s;
      start[r] = sections.starts[s];
      count[r] = 0;
      y += o.header;
      r++;
    }
    const c = sections.counts[s];
    for (let i = 0; i < c; i += o.cols) {
      tops[r] = y;
      kind[r] = ROW_TILES;
      sec[r] = s;
      start[r] = sections.starts[s] + i;
      count[r] = Math.min(o.cols, c - i);
      y += rowH;
      r++;
    }
  }
  tops[r] = y + o.bottom;
  return { tops, kind, sec, start, count, length: rowCount, total: y + o.bottom, rowH };
}

/** Index der Zeile, in der y liegt (letzte Zeile mit top ≤ y). */
export function rowAt(rows, y) {
  let lo = 0;
  let hi = rows.length - 1;
  if (hi < 0) return -1;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (rows.tops[mid] <= y) lo = mid;
    else hi = mid - 1;
  }
  return lo;
}

/** Zeile, die den Eintrag mit Index idx enthält. */
export function rowOfItem(rows, idx) {
  let lo = 0;
  let hi = rows.length - 1;
  if (hi < 0) return -1;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (rows.start[mid] <= idx) lo = mid;
    else hi = mid - 1;
  }
  // Kopfzeile und erste Kachelzeile haben denselben Start → zur Kachelzeile
  while (lo < rows.length - 1 && rows.kind[lo] === ROW_HEADER) lo++;
  return lo;
}
