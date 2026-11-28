// Bausteine des Dashboards: Server-Karte, Storage-Box-Karte, Balken, Höchstwert-Tabelle, Leer-Hinweis.
// Gemeinsam genutzt von der Übersicht (dashboard.js) und der Detailansicht (dashdetail.js).

import { copyText } from '../dialogs.js';
import { t } from '../i18n.js';
import { h, icon, toast } from '../dom.js';
import {
  INSTALL_COMMAND, LEVEL_TEXT, RANGES, barWidth, boxUsage, formatFullIn, formatGrowth, formatLoad, formatPeak, formatPercent, formatRate,
  formatUptime, hasMetrics, isOnline, loadLevel, metricsStale, opsBadges, peakRows, peakValues, percentLevel, sourceLabel,
} from '../dashboard.js';
import { RUN_STATUS_LABELS, backupLine, deviceIcon, formatBytes, isRevoked, relativeTime } from '../fmt.js';
import { tabForBadge } from '../opsdetail.js';
import { platformLabel } from './devparts.js';

/** Balken mit Prozent (Farbe nach Stufe; die Stufe steht zusätzlich als Text daneben). */
export function meter(percent, label, level = percentLevel(percent)) {
  const pct = barWidth(percent);
  return h('div', { class: `progress small dv-meter ${level === 'warn' ? 'warn' : level === 'bad' ? 'bad' : ''}`, role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(pct)), 'aria-valuetext': `${formatPercent(percent)}${LEVEL_TEXT[level] ? `, ${LEVEL_TEXT[level]}` : ''}`, 'aria-label': label },
    h('div', { class: 'progress-fill', style: { width: `${pct}%` } }));
}

/** Zeile „Beschriftung … Wert“ mit optionalem Balken und Stufen-Hinweis. */
function metricRow(label, valueText, { percent = null, level = 'none', sub = null, wide = false } = {}) {
  return h('div', { class: `dv-metric lvl-${level}${wide ? ' wide' : ''}` },
    h('div', { class: 'dv-metric-line' },
      h('span', { class: 'dv-metric-label' }, label),
      h('span', { class: 'dv-metric-value' }, valueText, LEVEL_TEXT[level] ? h('span', { class: `dv-flag ${level}` }, LEVEL_TEXT[level]) : null)),
    percent !== null ? meter(percent, label, level) : null,
    sub ? h('div', { class: 'dv-metric-sub' }, sub) : null);
}

/** Hinweis, wenn ein Server noch keine Messwerte geliefert hat. */
export function noMetricsNote(server) {
  const ver = server?.device?.agentVersion;
  return h('div', { class: 'dv-empty-box', role: 'note' },
    icon('info', 'fl-mini'),
    h('div', null,
      h('p', null, h('strong', null, t('dashboard.no_metrics_title')), t('dashboard.no_metrics_text', { ver: ver ? t('dashboard.installed_ver', { ver }) : '' })),
      h('div', { class: 'dv-cmd' },
        h('code', { class: 'mono' }, INSTALL_COMMAND),
        h('button', { type: 'button', class: 'btn btn-tonal btn-small', onclick: async () => { toast((await copyText(INSTALL_COMMAND)) ? t('dashboard.cmd_copied') : t('dashboard.copy_failed'), { error: false }); } }, icon('copy'), h('span', null, t('dashboard.copy'))))));
}

/** Tabelle der Höchstwerte (Zeilen = kennzahlen, Spalten = 24 h / 7 d / 30 d / 365 d). */
export function peaksTable(server, caption = t('dashboard.peaks')) {  // Überschrift steht schon über der Tabelle: Beschriftung nur für Screenreader
  const rows = peakRows(server);
  if (!rows.some((r) => r.values.some((v) => v !== null))) return h('p', { class: 'card-note flush' }, t('dashboard.no_peaks'));
  return h('div', { class: 'dv-table-wrap' },
    h('table', { class: 'dv-peaks' },
      h('caption', { class: 'sr-only' }, caption),
      h('thead', null, h('tr', null, h('th', { scope: 'col' }, t('dashboard.metric_col')), RANGES.map((r) => h('th', { scope: 'col', title: r.long }, r.label)))),
      h('tbody', null, rows.map((r) => h('tr', null,
        h('th', { scope: 'row' }, r.label),
        r.values.map((v, i) => h('td', { class: `lvl-${r.levels[i]}${v === null ? ' none' : ''}`, 'data-label': RANGES[i].label }, formatPeak(r.kind, v),
          LEVEL_TEXT[r.levels[i]] ? h('span', { class: 'sr-only' }, ` (${LEVEL_TEXT[r.levels[i]]})`) : null)))))));
}

/** Letzter Backup-Status eines Servers (aus `backup`). */
export function backupStatus(device) {
  const b = device?.backup;
  return h('div', { class: 'dv-backup' },
    icon('cloudDone', 'fl-mini'),
    h('span', null, backupLine(device)),
    b?.lastRunStatus ? h('span', { class: `badge run-${b.lastRunStatus}` }, RUN_STATUS_LABELS[b.lastRunStatus] || b.lastRunStatus) : null,
    b?.overdue ? h('span', { class: 'badge warn', title: t('dashboard.overdue_title') }, t('dashboard.overdue')) : null);
}

function statusText(server, now) {
  const d = server.device || {};
  if (isRevoked(d)) return t('dashboard.status.removed');
  if (isOnline(server)) {
    const up = server.current?.uptimeSeconds;
    return up !== undefined && up !== null ? t('dashboard.status.online_uptime', { up: formatUptime(up) }) : t('dashboard.status.online');
  }
  return t('dashboard.status.offline_seen', { when: relativeTime(d.lastSeenAt || server.lastMetricsAt, now) });
}

/**
 * Karte eines Servers.
 * @param {object} server Eintrag aus GET /dashboard
 * @param {{href?: string, onOpen?: () => void, now?: number, compact?: boolean}} o href/onOpen: Kopf ist ein Link zur Detailansicht;
 *   compact: ohne Dateisysteme und Höchstwerte (die Detailansicht zeigt sie als Diagramme bzw. eigene Tabelle)
 */
export function serverCard(server, { href = null, onOpen = null, now = Date.now(), compact = false } = {}) {
  const d = server.device || {};
  const online = isOnline(server);
  const cur = server.current;
  const metrics = hasMetrics(server);
  const stale = metrics && (!online || metricsStale(server, now));
  const cores = cur?.cores;
  const titleBits = [platformLabel(d), d.osVersion].filter(Boolean);
  const headInner = [
    icon(deviceIcon(d), 'device-icon big'),
    h('div', { class: 'device-text' },
      h('div', { class: 'device-name' }, d.name || 'Server',
        h('span', { class: `status-dot ${online ? 'on' : 'off'}`, role: 'img', 'aria-label': online ? 'online' : 'offline' }),
        isRevoked(d) ? h('span', { class: 'badge' }, t('dashboard.removed')) : null),
      h('div', { class: 'device-sub' }, titleBits.join(' · ') || '–'),
      h('div', { class: 'device-sub' }, [statusText(server, now), cores ? t('dashboard.cores', { n: cores }) : null, d.agentVersion ? `Agent ${d.agentVersion}` : null].filter(Boolean).join(' · '))),
  ];
  const head = href
    ? h('a', { class: 'dv-head dv-link', href, 'aria-label': t('dashboard.show_history', { name: d.name || 'Server' }), onclick: (e) => { e.preventDefault(); onOpen?.(); } }, headInner, icon('chevronRight', 'device-go'))
    : h('div', { class: 'dv-head' }, headInner);

  const body = [];
  if (!metrics) {
    body.push(noMetricsNote(server));
  } else {
    if (stale) body.push(h('p', { class: 'dv-stale-note' }, icon('schedule', 'fl-mini'), t('dashboard.last_measured_cap', { when: relativeTime(server.lastMetricsAt, now) })));
    const mem = cur.memoryPercent;
    body.push(h('div', { class: `dv-metrics${stale ? ' stale' : ''}` },
      metricRow('CPU', formatPercent(cur.cpuPercent), { percent: cur.cpuPercent ?? null, level: percentLevel(cur.cpuPercent) }),
      metricRow(t('dashboard.metric.memory'), formatPercent(mem), {
        percent: mem ?? null, level: percentLevel(mem),
        sub: [Number.isFinite(cur.memoryUsedBytes) && Number.isFinite(cur.memoryTotalBytes) ? t('dashboard.fs.used_of', { used: formatBytes(cur.memoryUsedBytes), total: formatBytes(cur.memoryTotalBytes) }) : null,
          Number.isFinite(cur.swapPercent) ? t('dashboard.swap', { v: formatPercent(cur.swapPercent) }) : null].filter(Boolean).join(' · '),
      }),
      metricRow(t('dashboard.load'), Array.isArray(cur.load) && cur.load.length ? cur.load.map(formatLoad).join(' · ') : '–', { level: loadLevel(cur.load?.[0], cores), sub: cores ? t('dashboard.load_sub_cores', { n: cores }) : t('dashboard.load_sub') }),
      metricRow(t('dashboard.network'), `↓ ${formatRate(cur.rxBps)}  ↑ ${formatRate(cur.txBps)}`, { sub: t('dashboard.net_dirs'), wide: true })));
    const fs = compact ? [] : cur.filesystems || [];
    if (fs.length) {
      body.push(h('h3', { class: 'dv-sub' }, t('dashboard.filesystems')),
        h('div', { class: `dv-fs${stale ? ' stale' : ''}` }, fs.map((f) => {
          const level = percentLevel(f.usedPercent);
          return metricRow(f.mount, formatPercent(f.usedPercent), {
            percent: f.usedPercent ?? null, level,
            sub: Number.isFinite(f.usedBytes) && Number.isFinite(f.totalBytes) ? t('dashboard.fs_used_sub', { used: formatBytes(f.usedBytes), total: formatBytes(f.totalBytes) }) : null,
          });
        })));
    }
    if (!compact) body.push(h('h3', { class: 'dv-sub' }, t('dashboard.peaks')), peaksTable(server));
  }
  return h('article', { class: `card dv-card${online ? '' : ' offline'}`, 'aria-label': d.name || 'Server' }, head, body, backupStatus(d));
}

/** Höchstbelegung einer Box (24 h … 365 d) als kleine Tabelle. */
export function boxPeaksTable(box) {
  const vals = peakValues(box.peaks?.usedPercent);
  if (vals.every((v) => v === null)) return null;
  return h('div', { class: 'dv-table-wrap' },
    h('table', { class: 'dv-peaks' },
      h('caption', { class: 'dv-caption' }, t('dashboard.box.peak_usage')),
      h('thead', null, h('tr', null, RANGES.map((r) => h('th', { scope: 'col', title: r.long }, r.label)))),
      h('tbody', null, h('tr', null, vals.map((v, i) => {
        const level = percentLevel(v);
        return h('td', { class: `lvl-${level}${v === null ? ' none' : ''}`, 'data-label': RANGES[i].label }, formatPercent(v), LEVEL_TEXT[level] ? h('span', { class: 'sr-only' }, ` (${LEVEL_TEXT[level]})`) : null);
      })))));
}

/** Karte einer (zusammengeführten) Storage Box. */
export function boxCard(box, { href = null, onOpen = null, now = Date.now() } = {}) {
  const usage = boxUsage(box);
  const level = usage ? percentLevel(usage.percent) : 'none';
  const online = !!box.online;
  const name = box.name || box.id;
  const headInner = [
    icon('storage', 'device-icon big'),
    h('div', { class: 'device-text' },
      h('div', { class: 'device-name' }, name,
        h('span', { class: `status-dot ${online ? 'on' : 'off'}`, role: 'img', 'aria-label': online ? 'online' : 'offline' })),
      h('div', { class: 'device-sub' }, box.host || box.id),
      h('div', { class: 'device-sub' }, `${online ? t('dashboard.box.online') : t('dashboard.box.offline')} · ${box.measuredAt ? t('dashboard.box.last_measured', { when: relativeTime(box.measuredAt, now) }) : t('dashboard.box.not_measured')}`)),
  ];
  const head = href
    ? h('a', { class: 'dv-head dv-link', href, 'aria-label': t('dashboard.show_history', { name }), onclick: (e) => { e.preventDefault(); onOpen?.(); } }, headInner, icon('chevronRight', 'device-go'))
    : h('div', { class: 'dv-head' }, headInner);
  const sources = (box.sources || []).map(sourceLabel).filter(Boolean);
  const fullIn = formatFullIn(box.fullInDays);
  const growth = box.growthBytesPerDay30d;
  return h('article', { class: `card dv-card${online ? '' : ' offline'}`, 'aria-label': name },
    head,
    sources.length ? h('ul', { class: 'dv-sources', 'aria-label': t('dashboard.box.sources') }, sources.map((src) => h('li', null, src))) : null,
    usage
      ? h('div', { class: `dv-metrics${online ? '' : ' stale'}` },
        metricRow(t('dashboard.box.usage'), t('dashboard.box.usage_val', { used: formatBytes(usage.usedBytes), total: formatBytes(usage.capacityBytes), pct: formatPercent(usage.percent) }), { percent: usage.percent, level, sub: t('dashboard.box.free', { free: formatBytes(usage.freeBytes) }) }))
      : h('p', { class: 'card-note flush' }, t('dashboard.box.usage_unknown')),
    boxPeaksTable(box),
    h('div', { class: 'dv-facts' },
      h('div', { class: 'kv' }, h('span', null, t('dashboard.box.growth_day')), h('strong', null, formatGrowth(growth))),
      h('div', { class: 'kv' }, h('span', null, t('dashboard.box.full_in')), h('strong', null, fullIn ? `${fullIn}` : (Number.isFinite(growth) ? t('dashboard.box.not_growing') : '–')))));
}

/**
 * Karte „Betrieb“ der Detailansicht: alle Kennzeichen der Betriebsdaten mit Einzelheiten (Dienste und Units,
 * Datenbank-Instanzen, Domain des frühesten TLS-Zertifikats …); null, wenn der Agent keine meldet.
 */
export function opsCard(server, now = Date.now(), onOps = null) {
  const badges = opsBadges(server?.ops);
  if (!badges.length) return null;
  const at = server.ops.reportedAt;
  return h('section', { class: 'card dv-ops-card', 'aria-label': t('dashboard.ops_title') },
    h('h2', { class: 'card-title' }, t('dashboard.ops_title')),
    h('ul', { class: 'dv-ops-list' }, badges.map((b) => h('li', null,
      onOps && tabForBadge(b.key)
        ? h('button', { type: 'button', class: `dv-ops dv-ops-link lvl-${b.level}`, 'aria-label': t('dashboard.show_details', { text: b.text }), onclick: () => onOps(tabForBadge(b.key)) }, b.text)
        : h('span', { class: `dv-ops lvl-${b.level}` }, b.text),
      h('span', { class: 'dv-ops-detail' }, b.title.split('\n').map((line) => h('span', null, line)))))),
    at ? h('p', { class: 'card-note flush' }, t('dashboard.ops_reported', { when: relativeTime(at, now) })) : null);
}
