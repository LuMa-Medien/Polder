// Dashboard auf einer Bildschirmseite: Kachel-Raster für Server und Storage Boxen.
// Gemeinsam genutzt von der normalen Übersicht (views/dashboard.js) und der Display-Seite ohne Anmeldung
// (views/display.js). Größe und Detailstufe der Kacheln berechnet dashlayout.js aus der verfügbaren Fläche
// (ResizeObserver); der Inhalt ist in em gestaltet und wächst/schrumpft mit dem Maßstab (--dv-scale).

import {
  LEVEL_TEXT, RANGES, barWidth, boxUsage, formatFullIn, formatGrowth, formatLoad, formatPeak, formatPercent, formatRate,
  formatUptime, hasMetrics, isOnline, linePath, areaPath, linearScale, loadLevel, metricsStale, moveKey, normalizePoints,
  opsBadges, opsLevel, peakValues, percentLevel, splitSegments, filesystemsTitle,
} from '../dashboard.js';
import { SPARK_REFRESH_MS, TILE_LIMITS, boardLayout, diskGaugeFs, entryKey, topFilesystems } from '../dashlayout.js';
import { LOAD_TAB, connectivityInfo, tabForBadge } from '../opsdetail.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon } from '../dom.js';
import { formatBytes, relativeTime } from '../fmt.js';
import { t } from '../i18n.js';

const SVG_NS = 'http://www.w3.org/2000/svg';
const SPARK_W = 240;
const SPARK_H = 60;

function svg(tag, attrs = {}) {
  const el = document.createElementNS(SVG_NS, tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, String(v));
  return el;
}

/** Schmaler Balken (Breite über CSSOM, Farbe nach Stufe). */
function bar(percent, level, cls = '') {
  const fill = h('i', { class: 'dv-bar-fill' });
  fill.style.width = `${barWidth(percent)}%`;
  return h('span', { class: `dv-bar lvl-${level} ${cls}`.trim(), 'aria-hidden': 'true' }, fill);
}

/** Kennzahl mit großem Wert: CPU, RAM, Load, Platte, Netzwerk. */
function gauge(label, value, { percent = null, level = 'none', title = null, sub = null, onClick = null, cls = '' } = {}) {
  const text = `${label}: ${value}${LEVEL_TEXT[level] ? `, ${LEVEL_TEXT[level]}` : ''}`;
  // mit onClick ein Knopf: öffnet die Verursacher der Auslastung (Betriebsdetails)
  const attrs = onClick
    ? { type: 'button', class: `dv-g lvl-${level} ${cls}`.trim(), title: title ? t('dashboard.tile.click_causes', { title }) : t('dashboard.tile.show_causes'), 'aria-label': t('dashboard.tile.aria_causes', { text }),
      onclick: (e) => { e.stopPropagation(); onClick(); } }
    : { class: `dv-g lvl-${level} ${cls}`.trim(), title, role: 'group', 'aria-label': text };
  return h(onClick ? 'button' : 'div', attrs,
    h('span', { class: 'dv-g-l' }, label),
    // Einheit „%“ kleiner: „100 %“ passt so auch in schmale Kacheln (Hochformat)
    h('span', { class: 'dv-g-v' }, ...(/\s?%$/.test(value) ? [value.replace(/\s?%$/, ''), h('span', { class: 'dv-g-u' }, '%')] : [value])),
    sub ? h('span', { class: 'dv-g-s' }, sub) : null,
    percent !== null ? bar(percent, level) : null);
}

/** Höchstwert in der Kachel: Prozent ganzzahlig (genauer Wert im Tooltip). */
function compactPeak(kind, v) {
  if (v === null || v === undefined) return '–';
  return kind === 'percent' ? formatPercent(v, 0) : formatPeak(kind, v);
}

/** Kleine Höchstwert-Tabelle (Zeilen × 24 h/7 d/30 d/365 d). */
function peakTable(rows, cls = '') {
  return h('table', { class: `dv-t-peaks ${cls}`.trim() },
    h('caption', { class: 'sr-only' }, t('dashboard.peaks')),
    h('thead', null, h('tr', null, rows[0]?.label !== undefined ? h('th', { scope: 'col' }, h('span', { class: 'sr-only' }, t('dashboard.metric_col'))) : null,
      RANGES.map((r) => h('th', { scope: 'col', title: r.long }, r.label)))),
    h('tbody', null, rows.map((r) => h('tr', null,
      r.label !== undefined ? h('th', { scope: 'row' }, r.label) : null,
      r.values.map((v, i) => {
        const level = r.levels[i];
        return h('td', { class: `lvl-${level}${v === null ? ' none' : ''}`, title: formatPeak(r.kind, v) }, compactPeak(r.kind, v), LEVEL_TEXT[level] ? h('span', { class: 'sr-only' }, ` (${LEVEL_TEXT[level]})`) : null);
      })))));
}

function serverPeakRows(server, n) {
  const peaks = server?.peaks || {};
  const cores = server?.current?.cores;
  const defs = [
    ['cpuPercent', 'CPU', 'percent'],
    ['memoryPercent', 'RAM', 'percent'],
    ['load1', 'Load', 'load'],
  ].slice(0, n);
  return defs.map(([key, label, kind]) => {
    const values = peakValues(peaks[key]);
    return { label, kind, values, levels: values.map((v) => (kind === 'load' ? loadLevel(v, cores) : percentLevel(v))) };
  });
}

/** Verlaufslinie CPU 24 h (Mittel als Linie, Höchstwerte als Fläche); Lücken werden nicht überbrückt. */
export function sparkline(points, now = Date.now()) {
  const pts = normalizePoints(points);
  const el = svg('svg', { class: 'dv-spark-svg', viewBox: `0 0 ${SPARK_W} ${SPARK_H}`, preserveAspectRatio: 'none', 'aria-hidden': 'true' });
  if (!pts.length) return el;
  const t1 = Math.max(now, pts[pts.length - 1].t);
  const x = linearScale(t1 - 86_400_000, t1, 0, SPARK_W);
  const y = linearScale(0, 100, SPARK_H - 1, 1);
  for (const seg of splitSegments(pts.filter((p) => p.t >= t1 - 86_400_000), 5 * 60_000)) {
    if (seg.length < 2) continue;
    const area = svg('path', { class: 'dv-spark-area', d: areaPath(seg, x, (v) => y(Math.min(100, v)), SPARK_H, 'max') });
    const line = svg('path', { class: 'dv-spark-line', d: linePath(seg, x, (v) => y(Math.min(100, v)), 'avg'), fill: 'none', 'vector-effect': 'non-scaling-stroke' });
    el.append(area, line);
  }
  return el;
}

function sparkSummary(points) {
  const pts = normalizePoints(points);
  if (!pts.length) return t('dashboard.tile.no_values');
  const max = Math.max(...pts.map((p) => p.max));
  return t('dashboard.tile.spike', { v: formatPercent(max) });
}

/** Zustand rechts im Kopf: „online · 3 Tage 4 Std.“ bzw. „offline · vor 2 Tagen“ (Zusatz entfällt bei schmalen Kacheln). */
function stateEl(server, now) {
  const d = server.device || {};
  if (!isOnline(server)) {
    return h('span', { class: 'dv-t-state off' }, t('dashboard.tile.offline'), h('span', { class: 'dv-t-extra' }, ` · ${relativeTime(d.lastSeenAt || server.lastMetricsAt, now)}`));
  }
  const up = server.current?.uptimeSeconds;
  return h('span', { class: 'dv-t-state on' }, t('dashboard.tile.online'), Number.isFinite(up) ? h('span', { class: 'dv-t-extra', title: t('dashboard.tile.uptime_title') }, ` · ${formatUptime(up)}`) : null);
}

/** Kurzform des Backup-Stands für die Kachel. */
function backupShort(device, now) {
  const b = device?.backup;
  if (!b) return t('dashboard.tile.no_backup');
  if (!b.lastSuccessAt) return t('dashboard.tile.no_backup_yet');
  return t('dashboard.tile.backup_when', { when: relativeTime(b.lastSuccessAt, now) });
}

/**
 * Kachel eines Servers.
 * @param {object} server Eintrag aus GET /dashboard bzw. /display/dashboard
 * @param {{level: string, now: number, interactive: boolean, onOpen?: () => void, href?: string|null, spark?: object|null,
 *          onOps?: ((tab: string) => void)|null}} o onOps: Klick auf TLS/Updates/Dienste/5xx/DB/FPM bzw. CPU/RAM/Load öffnet
 *          die Betriebsdetails
 */
export function serverTile(server, { level, now, interactive, onOpen = null, href = null, spark = null, onOps = null }) {
  const d = server.device || {};
  const online = isOnline(server);
  const metrics = hasMetrics(server);
  const stale = metrics && (!online || metricsStale(server, now));
  const cur = server.current || {};
  const cores = cur.cores;
  const limits = TILE_LIMITS[level] || TILE_LIMITS.full;
  const name = d.name || 'Server';

  const headInner = [
    h('span', { class: `status-dot ${online ? 'on' : 'off'}`, role: 'img', 'aria-label': online ? t('dashboard.tile.online') : t('dashboard.tile.offline') }),
    h('h3', { class: 'dv-t-name', title: name }, name),
    stateEl(server, now),
  ];
  const head = interactive && href
    ? h('a', { class: 'dv-t-head dv-t-link', href, 'aria-label': t('dashboard.show_history', { name }), onclick: (e) => { e.preventDefault(); onOpen?.(); } }, headInner, icon('chevronRight', 'dv-t-go'))
    : h('div', { class: 'dv-t-head' }, headInner);

  const subBits = [];
  // Eigentümer: „online seit …“ (seit dem letzten Ausfall) – steht immer sichtbar in der Unterzeile
  const conn = online ? connectivityInfo(server.connectivity, now) : null;
  if (conn?.since) subBits.push(t('dashboard.tile.online_since', { since: conn.since }));
  if (stale) subBits.push(t('dashboard.tile.last_measured', { when: relativeTime(server.lastMetricsAt, now) }));
  if (cores) subBits.push(t('dashboard.cores', { n: cores }));
  if (d.backup !== undefined) subBits.push(backupShort(d, now));
  const backupFlag = d.backup?.overdue ? h('span', { class: 'dv-chip warn' }, t('dashboard.tile.backup_overdue')) : d.backup?.lastRunStatus === 'failed' ? h('span', { class: 'dv-chip bad' }, t('dashboard.tile.backup_failed')) : null;
  const sub = h('div', { class: `dv-t-sub${stale ? ' stale' : ''}` }, backupFlag, h('span', { title: conn?.title || null }, subBits.join(' · ')));

  // Betriebsdaten: Dienste, Webserver, PHP-FPM, Datenbanken, TLS, Updates, Neustart (Warnungen zuerst); leer = unsichtbar.
  // Steht direkt unter den Kennzahlen: wird es eng, fallen Kurve, Höchstwerte und Laufwerke weg, nicht die Warnungen.
  // Eigentümer: Ausfälle der letzten 24 h als Kennzeichen (Klick → Verfügbarkeit); Displays kennen connectivity nicht
  const availBadge = connectivityInfo(server.connectivity, now)?.badge;
  const opsEl = h('ul', { class: `dv-t-services${stale ? ' stale' : ''}`, dataset: { slot: 'services' }, 'aria-label': t('dashboard.ops_title') },
    [...(availBadge ? [availBadge] : []), ...opsBadges(server.ops)].map((b) => {
      const inner = [b.text, LEVEL_TEXT[b.level] ? h('span', { class: 'sr-only' }, ` (${b.level === 'bad' ? t('dashboard.tile.sr_bad') : t('dashboard.tile.sr_warn')})`) : null];
      const tab = interactive && onOps ? tabForBadge(b.key) : null;
      return h('li', { class: `dv-ops lvl-${b.level}${tab ? ' dv-ops-link' : ''}`, title: b.title }, tab
        ? h('button', { type: 'button', class: 'dv-ops-go', 'aria-label': t('dashboard.show_details', { text: b.text }), onclick: (e) => { e.stopPropagation(); onOps(tab); } }, inner)
        : inner);
    }));

  const parts = [head, sub];
  if (!metrics) {
    parts.push(h('div', { class: 'dv-t-empty' }, icon('info'),
      h('span', null, interactive ? t('dashboard.tile.no_metrics_open') : t('dashboard.tile.no_metrics'))), opsEl);
  } else {
    const mem = cur.memoryPercent;
    const load1 = Array.isArray(cur.load) ? cur.load[0] : null;
    const loadLvl = loadLevel(load1, cores);
    const loadPct = Number.isFinite(load1) ? (load1 / (Math.max(1, cores || 1) * 2)) * 100 : null;
    // Linux-Server mit Betriebsdaten: CPU/RAM/Load öffnen „Prozesse / Verursacher“
    const onClick = interactive && onOps && server.ops ? () => onOps(LOAD_TAB) : null;
    // Platte: Belegung des am stärksten belegten lokalen Dateisystems (dashlayout.diskGaugeFs); mit „minimal“ entfällt sie
    // (dort zeigt die Dateisystem-Zeile ohnehin das vollste)
    const diskFs = diskGaugeFs(server);
    parts.push(h('div', { class: `dv-t-gauges${stale ? ' stale' : ''}${diskFs ? ' has-disk' : ''}` },
      gauge('CPU', formatPercent(cur.cpuPercent, 0), { percent: cur.cpuPercent ?? null, level: percentLevel(cur.cpuPercent), onClick }),
      gauge('RAM', formatPercent(mem, 0), {
        percent: mem ?? null, level: percentLevel(mem), onClick,
        title: Number.isFinite(cur.memoryUsedBytes) && Number.isFinite(cur.memoryTotalBytes) ? t('dashboard.fs.used_of', { used: formatBytes(cur.memoryUsedBytes), total: formatBytes(cur.memoryTotalBytes) }) : null,
      }),
      gauge('Load', formatLoad(load1), { percent: loadPct, level: loadLvl, title: Array.isArray(cur.load) ? t('dashboard.tile.load_title', { v: cur.load.map(formatLoad).join(' · ') }) : null, onClick }),
      diskFs ? gauge(t('dashboard.tile.disk'), formatPercent(diskFs.usedPercent, 0), { percent: diskFs.usedPercent, level: percentLevel(diskFs.usedPercent), title: filesystemsTitle(server, diskFs), cls: 'dv-g-disk' }) : null,
      h('div', { class: 'dv-g dv-g-net', role: 'group', 'aria-label': t('dashboard.tile.net_aria', { rx: formatRate(cur.rxBps), tx: formatRate(cur.txBps) }) },
        h('span', { class: 'dv-g-l' }, t('dashboard.tile.net')),
        h('span', { class: 'dv-g-net-v' }, h('span', null, `↓ ${formatRate(cur.rxBps)}`), h('span', null, `↑ ${formatRate(cur.txBps)}`)))), opsEl);
    const fs = topFilesystems(server, limits.filesystems);
    if (fs.length) {
      parts.push(h('ul', { class: `dv-t-fs${stale ? ' stale' : ''}`, 'aria-label': t('dashboard.filesystems') }, fs.map((f) => {
        const lvl = percentLevel(f.usedPercent);
        return h('li', { class: `lvl-${lvl}`, title: Number.isFinite(f.usedBytes) && Number.isFinite(f.totalBytes) ? `${f.mount}: ${t('dashboard.fs.used_of', { used: formatBytes(f.usedBytes), total: formatBytes(f.totalBytes) })}` : f.mount },
          h('span', { class: 'dv-fs-m' }, f.mount), bar(f.usedPercent, lvl), h('span', { class: 'dv-fs-v' }, formatPercent(f.usedPercent, 0), LEVEL_TEXT[lvl] ? h('span', { class: 'sr-only' }, ` (${LEVEL_TEXT[lvl]})`) : null));
      })));
    }
    if (limits.peakRows > 0) parts.push(peakTable(serverPeakRows(server, limits.peakRows)));
    if (limits.spark) {
      parts.push(h('div', { class: 'dv-t-spark', dataset: { spark: entryKey(server) } },
        h('span', { class: 'dv-spark-l' }, 'CPU 24 h', spark?.points ? h('span', { class: 'dv-spark-s' }, ` · ${sparkSummary(spark.points)}`) : null),
        sparkline(spark?.points || [], now)));
    }
  }
  const opsBad = opsLevel(server.ops) === 'bad';
  return h('article', { class: `dv-tile dv-srv${online ? '' : ' offline'}${opsBad ? ' ops-bad' : ''}`, 'aria-label': opsBad ? t('dashboard.tile.name_aria_bad', { name }) : name, dataset: { key: entryKey(server) } }, h('div', { class: 'dv-in' }, parts));
}

/**
 * Breite Kachel einer Storage Box.
 * @param {{level: string, now: number, interactive: boolean, onOpen?: () => void, href?: string|null, onRename?: (() => void)|null}} o
 */
export function boxTile(box, { level, now, interactive, onOpen = null, href = null, onRename = null }) {
  const usage = boxUsage(box);
  const lvl = usage ? percentLevel(usage.percent) : 'none';
  const online = !!box.online;
  const name = box.name || box.id || t('dashboard.tile.storage_box');
  const headInner = [
    h('span', { class: `status-dot ${online ? 'on' : 'off'}`, role: 'img', 'aria-label': online ? t('dashboard.tile.online') : t('dashboard.tile.offline') }),
    h('h3', { class: 'dv-t-name', title: name }, name),
  ];
  const head = h('div', { class: 'dv-t-head' },
    interactive && href ? h('a', { class: 'dv-t-link dv-b-link', href, 'aria-label': t('dashboard.show_history', { name }), onclick: (e) => { e.preventDefault(); onOpen?.(); } }, headInner) : headInner,
    interactive && onRename ? h('button', { type: 'button', class: 'icon-btn dv-rename', title: t('dashboard.tile.rename'), 'aria-label': t('dashboard.tile.rename_aria', { name }), onclick: (e) => { e.stopPropagation(); onRename(); } }, icon('edit')) : null,
    // Stand nur zeigen, wenn er auffällt (offline oder älter als 30 Minuten) – der Name hat Vorrang
    !online ? h('span', { class: 'dv-t-state' }, t('dashboard.tile.offline'))
      : box.measuredAt && now - Date.parse(box.measuredAt) > 30 * 60_000 ? h('span', { class: 'dv-t-state' }, t('dashboard.tile.measured', { when: relativeTime(box.measuredAt, now) })) : null);
  const values = peakValues(box.peaks?.usedPercent);
  const fullIn = formatFullIn(box.fullInDays);
  const growth = box.growthBytesPerDay30d;
  return h('article', { class: `dv-tile dv-box${online ? '' : ' offline'}`, 'aria-label': name, dataset: { key: entryKey(box) } }, h('div', { class: 'dv-in' },
    h('div', { class: 'dv-b-main' },
      head,
      usage
        ? h('div', { class: `dv-b-usage lvl-${lvl}${online ? '' : ' stale'}` },
          h('span', { class: 'dv-b-pct' }, formatPercent(usage.percent, 0), LEVEL_TEXT[lvl] ? h('span', { class: 'sr-only' }, ` (${LEVEL_TEXT[lvl]})`) : null),
          h('span', { class: 'dv-b-abs' }, t('dashboard.tile.box_abs', { used: formatBytes(usage.usedBytes), total: formatBytes(usage.capacityBytes), free: formatBytes(usage.freeBytes) })),
          bar(usage.percent, lvl, 'dv-bar-big'))
        : h('div', { class: 'dv-b-usage none' }, h('span', { class: 'dv-b-abs' }, t('dashboard.tile.box_unmeasured')))),
    level === 'minimal' ? null : peakTable([{ label: t('dashboard.tile.max'), kind: 'percent', values, levels: values.map(percentLevel) }], 'dv-b-peaks'),
    h('dl', { class: 'dv-b-facts' },
      h('div', null, h('dt', null, t('dashboard.tile.growth')), h('dd', null, formatGrowth(growth))),
      h('div', null, h('dt', null, t('dashboard.tile.full_in')), h('dd', { class: Number.isFinite(box.fullInDays) && box.fullInDays < 30 ? 'lvl-bad' : '' }, fullIn || (Number.isFinite(growth) ? t('dashboard.tile.not_growing') : '–'))))));
}

/**
 * Kachel-Raster (eine Bildschirmseite). Liefert { el, update(data), destroy() }.
 * @param {{interactive: boolean, maxScale?: number, loadSpark?: (entry: object) => Promise<any[]>,
 *          serverHref?: (s: object) => string|null, boxHref?: (b: object) => string|null,
 *          onOpenServer?: (s: object) => void, onOpenBox?: (b: object) => void, onRenameBox?: ((b: object) => void)|null,
 *          onOpsDetail?: ((s: object, tab: string) => void)|null,
 *          emptyText?: string}} o
 */
export function tileBoard(o) {
  const serversEl = h('div', { class: 'dv-board-servers', role: 'list', 'aria-label': t('dashboard.tile.servers') });
  // Anordnen (nur Übersicht): null oder { onReorder(keys, moved) } – Kacheln ziehen bzw. mit den Pfeilen verschieben
  let arrange = null;
  let dragKey = null;
  let focusAfter = null; // { key, dir } nach dem Verschieben mit den Pfeilen
  const boxesEl = h('div', { class: 'dv-board-boxes', role: 'list', 'aria-label': t('dashboard.tile.boxes') });
  const emptyEl = h('div', { class: 'dv-board-empty hidden' });
  const el = h('div', { class: 'dv-board' }, emptyEl, serversEl, boxesEl);
  let data = null;
  let layout = null;
  let destroyed = false;
  const sparks = new Map(); // Schlüssel → { points, at, loading }

  function applyLayout() {
    if (!data) return;
    const rect = el.getBoundingClientRect();
    const diskRow = data.servers.some((s) => hasMetrics(s) && !!diskGaugeFs(s));
    const opsRow = data.servers.some((s) => opsBadges(s.ops).length > 0 || !!connectivityInfo(s.connectivity)?.badge);
    const next = boardLayout({ width: rect.width, height: rect.height, servers: data.servers.length, boxes: data.storageBoxes.length, maxScale: o.maxScale ?? 1.25, opsRow, diskRow });
    const levelChanged = !layout || layout.level !== next.level || layout.mode !== next.mode;
    layout = next;
    el.classList.toggle('stack', next.mode === 'stack');
    el.classList.toggle('has-ops', opsRow);
    el.classList.toggle('has-disk', diskRow);
    for (const l of ['full', 'compact', 'minimal']) el.classList.toggle(`lvl-${l}`, next.level === l);
    const st = el.style;
    st.setProperty('--dv-scale', String(next.scale));
    st.setProperty('--dv-scols', String(Math.max(1, next.serverCols)));
    st.setProperty('--dv-srows', String(Math.max(1, next.serverRows)));
    st.setProperty('--dv-bcols', String(Math.max(1, next.boxCols)));
    st.setProperty('--dv-brows', String(Math.max(1, next.boxRows)));
    st.setProperty('--dv-sw', String(Math.max(1, next.serverWeight)));
    st.setProperty('--dv-bh', next.mode === 'grid' && next.boxRows ? `${Math.floor(next.boxHeight)}px` : 'auto');
    return levelChanged;
  }

  function render() {
    // während des Ziehens nicht neu zeichnen (die gezogene Kachel muss im DOM bleiben)
    if (!data || destroyed || dragKey !== null) return;
    const now = Date.now();
    const level = layout?.level || 'full';
    emptyEl.classList.toggle('hidden', data.servers.length + data.storageBoxes.length > 0);
    if (!data.servers.length && !data.storageBoxes.length) replaceChildren(emptyEl, h('p', null, o.emptyText || t('dashboard.tile.empty')));
    serversEl.classList.toggle('hidden', !data.servers.length);
    boxesEl.classList.toggle('hidden', !data.storageBoxes.length);
    // beim Anordnen keine Links/Knöpfe in den Kacheln (Klicks und Ziehen gehören dem Anordnen)
    const interactive = o.interactive && !arrange;
    el.classList.toggle('arranging', !!arrange);
    const keys = data.servers.map(entryKey);
    replaceChildren(serversEl, data.servers.map((s, i) => {
      const tile = serverTile(s, { level, now, interactive, href: interactive ? o.serverHref?.(s) ?? null : null, onOpen: () => o.onOpenServer?.(s), spark: sparks.get(entryKey(s)) || null,
        onOps: interactive && o.onOpsDetail ? (tab) => o.onOpsDetail(s, tab) : null });
      tile.setAttribute('role', 'listitem');
      if (arrange) arrangeControls(tile, s, i, keys);
      return tile;
    }));
    replaceChildren(boxesEl, data.storageBoxes.map((b) => {
      const tile = boxTile(b, { level, now, interactive, href: interactive ? o.boxHref?.(b) ?? null : null, onOpen: () => o.onOpenBox?.(b), onRename: interactive && o.onRenameBox ? () => o.onRenameBox(b) : null });
      tile.setAttribute('role', 'listitem');
      return tile;
    }));
    if (TILE_LIMITS[level]?.spark) loadSparks(now);
    if (focusAfter) {
      const tile = serversEl.querySelector(`[data-key="${CSS.escape(focusAfter.key)}"]`);
      const btn = (focusAfter.dir === 'handle' ? null : tile?.querySelector(`[data-move="${focusAfter.dir}"]:not(:disabled)`) || tile?.querySelector('[data-move]:not(:disabled)'))
        || tile?.querySelector('.dv-arr-handle');
      focusAfter = null;
      btn?.focus();
    }
  }

  /** Bedienelemente einer Server-Kachel beim Anordnen: Griff (Ziehen, Pfeiltasten) und „nach vorn“/„nach hinten“. */
  function arrangeControls(tile, server, index, keys) {
    const key = entryKey(server);
    const name = server.device?.name || 'Server';
    const stacked = layout?.mode === 'stack';
    const move = (delta, dir) => {
      const next = moveKey(keys, key, delta);
      if (next.every((k, i) => k === keys[i])) return;
      focusAfter = { key, dir };
      arrange?.onReorder(next, { key, name, index: next.indexOf(key), count: next.length });
    };
    const btn = (dir, delta, iconName, label) => h('button', {
      type: 'button', class: 'icon-btn dv-arr-btn', dataset: { move: dir }, title: label, 'aria-label': t('dashboard.tile.move_aria', { name, label }),
      disabled: delta < 0 ? index === 0 : index === keys.length - 1, onclick: () => move(delta, dir),
    }, icon(iconName));
    const handle = h('span', {
      class: 'dv-arr-handle', tabindex: '0', role: 'button', 'aria-roledescription': t('dashboard.tile.draggable'), title: t('dashboard.tile.drag_title'),
      'aria-label': t('dashboard.tile.handle_aria', { name, pos: index + 1, count: keys.length }),
      onkeydown: (e) => {
        const d = { ArrowLeft: -1, ArrowUp: -1, ArrowRight: 1, ArrowDown: 1, Home: -keys.length, End: keys.length }[e.key];
        if (!d) return;
        e.preventDefault();
        const next = moveKey(keys, key, d);
        if (next.every((k, i) => k === keys[i])) return;
        focusAfter = { key, dir: 'handle' };
        arrange?.onReorder(next, { key, name, index: next.indexOf(key), count: next.length });
      },
    }, icon('dragIndicator'), h('span', { class: 'dv-arr-pos', 'aria-hidden': 'true' }, String(index + 1)));
    tile.classList.add('arr');
    tile.draggable = true;
    tile.append(h('div', { class: 'dv-arr' },
      btn('prev', -1, stacked ? 'arrowUp' : 'chevronLeft', t('dashboard.tile.move_prev')),
      handle,
      btn('next', 1, stacked ? 'arrowDown' : 'chevronRight', t('dashboard.tile.move_next'))));
    tile.addEventListener('dragstart', (e) => {
      if (!arrange) return;
      dragKey = key;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', name);
      requestAnimationFrame(() => tile.classList.add('dragging'));
    });
    tile.addEventListener('dragend', () => {
      tile.classList.remove('dragging');
      if (dragKey === null) return;
      dragKey = null;
      finishDrag(key, name);
    });
  }

  /** Abgelegt: Reihenfolge aus dem DOM übernehmen (beim Ziehen werden die Kacheln schon verschoben). */
  function finishDrag(key, name) {
    const next = [...serversEl.querySelectorAll(':scope > [data-key]')].map((el) => el.dataset.key);
    const before = data.servers.map(entryKey);
    if (next.length !== before.length || next.every((k, i) => k === before[i])) {
      render();
      return;
    }
    focusAfter = { key, dir: 'handle' };
    arrange?.onReorder(next, { key, name, index: next.indexOf(key), count: next.length });
  }

  // Ziehen und Ablegen (Maus, Stift; auf Touch-Geräten die Pfeile): die gezogene Kachel wandert beim Überfahren
  // vor bzw. hinter die Kachel unter dem Zeiger
  serversEl.addEventListener('dragover', (e) => {
    if (!arrange || dragKey === null) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    const target = e.target.closest?.('.dv-srv');
    const dragged = serversEl.querySelector(`[data-key="${CSS.escape(dragKey)}"]`);
    if (!target || !dragged || target === dragged || target.parentNode !== serversEl) return;
    const tiles = [...serversEl.children];
    if (tiles.indexOf(dragged) < tiles.indexOf(target)) target.after(dragged);
    else target.before(dragged);
  });
  serversEl.addEventListener('drop', (e) => {
    if (arrange && dragKey !== null) e.preventDefault();
  });

  /** CPU-Verläufe nachladen (höchstens alle 5 Minuten je Server; nur Server mit Messwerten). */
  function loadSparks(now) {
    if (!o.loadSpark) return;
    for (const s of data.servers) {
      if (!hasMetrics(s)) continue;
      const key = entryKey(s);
      const cur = sparks.get(key);
      if (cur && (cur.loading || now - cur.at < SPARK_REFRESH_MS)) continue;
      const entry = { points: cur?.points || null, at: now, loading: true };
      sparks.set(key, entry);
      o.loadSpark(s).then((points) => {
        entry.points = Array.isArray(points) ? points : [];
      }).catch(() => {
        entry.at = now - SPARK_REFRESH_MS + 60_000; // nach einer Minute erneut versuchen
      }).finally(() => {
        entry.loading = false;
        if (destroyed) return;
        const host = el.querySelector(`[data-spark="${CSS.escape(key)}"]`);
        if (host && entry.points) {
          replaceChildren(host, h('span', { class: 'dv-spark-l' }, 'CPU 24 h', h('span', { class: 'dv-spark-s' }, ` · ${sparkSummary(entry.points)}`)), sparkline(entry.points));
        }
      });
    }
  }

  const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(() => { if (applyLayout()) render(); }) : null;
  ro?.observe(el);

  return {
    el,
    /** @param {{servers: object[], storageBoxes: object[]}} next */
    update(next) {
      data = { servers: next.servers || [], storageBoxes: next.storageBoxes || [] };
      // Schlüssel entfernter Server vergessen
      const keys = new Set(data.servers.map(entryKey));
      for (const k of sparks.keys()) if (!keys.has(k)) sparks.delete(k);
      // während des Ziehens nicht neu zeichnen (die gezogene Kachel muss bleiben); finishDrag zeichnet danach
      if (dragKey !== null) return;
      applyLayout();
      render();
    },
    /**
     * Anordnen ein-/ausschalten: { onReorder(keys, moved) } bzw. null. onReorder bekommt die neue Reihenfolge der
     * Schlüssel (entryKey) und { key, name, index, count } der verschobenen Kachel; die Ansicht ruft danach
     * update() mit den umsortierten Servern auf.
     */
    setArrange(cfg) {
      arrange = cfg || null;
      dragKey = null;
      render();
    },
    /** Layout neu berechnen (z. B. nachdem ein Hinweis darüber erschienen ist). */
    relayout() {
      if (applyLayout()) render();
    },
    destroy() {
      destroyed = true;
      ro?.disconnect();
    },
  };
}
