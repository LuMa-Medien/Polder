import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Dashboard – Formatierung, Schwellen, Höchstwerte, Zusammenführung, Diagramm-Skalierung (reine Logik).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  applyOrder, areaPath, barWidth, boxUsage, formatAxisValue, formatFullIn, formatGrowth, formatLoad, formatPeak, formatPercent, formatRate,
  formatUptime, hasMetrics, linePath, linearScale, loadLevel, mergeStorageBoxes, metricsStale, nearestIndex, niceCeil,
  moveKey, normalizePoints, peakRows, peakValues, percentLevel, rangeByParam, sameOrder, seriesMax, serverKey, serverMetrics,
  sortBoxes, sortServers, sourceLabel, splitSegments, timeTicks, valueAxis,
} from '../js/dashboard.js';
import { dashboardBoxRoute, dashboardServerRoute, locationToRoute, parseRoute, routeToUrl } from '../js/routes.js';

const UUID = '0a1b2c3d-1111-4222-8333-444455556666';

test('Formatierung: Prozent, Rate, Load, Laufzeit', () => {
  assert.equal(formatPercent(41.23), '41,2 %');
  assert.equal(formatPercent(100), '100 %');
  assert.equal(formatPercent(null), '–');
  assert.equal(formatPercent(12.5, 0), '13 %');
  assert.equal(formatRate(0), '0 B/s');
  assert.equal(formatRate(3400), '3,3 KB/s');
  assert.equal(formatRate(5 * 1024 * 1024), '5 MB/s');
  assert.equal(formatRate(undefined), '–');
  assert.equal(formatLoad(0.4), '0,4');
  assert.equal(formatLoad(12.345), '12,35');
  assert.equal(formatUptime(30), '30 s');
  assert.equal(formatUptime(12 * 60 + 5), '12 Min.');
  assert.equal(formatUptime(5 * 3600 + 12 * 60), '5 Std. 12 Min.');
  assert.equal(formatUptime(3 * 86400 + 4 * 3600 + 59), '3 Tage 4 Std.');
  assert.equal(formatUptime(86400), '1 Tag');
  assert.equal(formatUptime(-1), '–');
});

test('Formatierung: Zuwachs und „voll in“', () => {
  assert.equal(formatGrowth(0), 'kein Zuwachs');
  assert.equal(formatGrowth(1.5 * 1024 ** 3), '+1,5 GB/Tag');
  assert.equal(formatGrowth(-300 * 1024 ** 2), '−300 MB/Tag');
  assert.equal(formatGrowth(null), '–');
  assert.equal(formatFullIn(null), null);
  assert.equal(formatFullIn(0.4), 'weniger als 1 Tag');
  assert.equal(formatFullIn(1), 'ca. 1 Tag');
  assert.equal(formatFullIn(120.4), 'ca. 120 Tagen');
  assert.equal(formatFullIn(1100), 'ca. 3 Jahren');
  assert.equal(formatFullIn(40000), 'mehr als 20 Jahren');
});

test('Schwellen: Warnfarbe ab 80 %, kritisch ab 90 %', () => {
  assert.equal(percentLevel(79.9), 'ok');
  assert.equal(percentLevel(80), 'warn');
  assert.equal(percentLevel(89.99), 'warn');
  assert.equal(percentLevel(90), 'bad');
  assert.equal(percentLevel(100), 'bad');
  assert.equal(percentLevel(null), 'none');
  assert.equal(loadLevel(0.9, 1), 'ok');
  assert.equal(loadLevel(2, 2), 'warn');
  assert.equal(loadLevel(4, 2), 'bad');
  assert.equal(loadLevel(1, undefined), 'warn');
  assert.equal(barWidth(120), 100);
  assert.equal(barWidth(-3), 0);
  assert.equal(barWidth(null), 0);
});

const SERVER = {
  device: { id: UUID, name: 'files' },
  online: true,
  lastMetricsAt: '2026-10-17T10:00:00Z',
  current: { cpuPercent: 12.5, cores: 2, filesystems: [{ mount: '/', usedPercent: 85 }, { mount: '/mnt/files', usedPercent: 40 }] },
  peaks: {
    cpuPercent: { h24: 80.1, d7: 95, d30: 99, d365: 100 },
    memoryPercent: { h24: 50, d7: null, d30: 70 },
    load1: { h24: 1, d7: 5, d30: 1, d365: 1 },
    rxBps: { h24: 9000, d7: 9000, d30: 9000, d365: 9000 },
    txBps: {},
    filesystems: { '/': { h24: 85, d7: 85, d30: 85, d365: 91 }, '/mnt/files': { h24: 40 }, '/alt': { h24: 10 } },
  },
};

test('Höchstwerte: vier Zeiträume, fehlende Werte als null, Stufen', () => {
  assert.deepEqual(peakValues({ h24: 1, d30: 3 }), [1, null, 3, null]);
  assert.deepEqual(peakValues(null), [null, null, null, null]);
  const rows = peakRows(SERVER);
  assert.deepEqual(rows.map((r) => r.key), ['cpuPercent', 'memoryPercent', 'load1', 'rxBps', 'txBps', 'fs:/', 'fs:/mnt/files', 'fs:/alt']);
  assert.deepEqual(rows[0].values, [80.1, 95, 99, 100]);
  assert.deepEqual(rows[0].levels, ['warn', 'bad', 'bad', 'bad']);
  assert.deepEqual(rows[1].values, [50, null, 70, null]);
  assert.deepEqual(rows[1].levels, ['ok', 'none', 'ok', 'none']);
  assert.deepEqual(rows[2].levels, ['ok', 'bad', 'ok', 'ok']); // Load 5 bei 2 Kernen
  assert.deepEqual(rows[3].levels, ['none', 'none', 'none', 'none']);
  assert.equal(rows[5].label, 'Dateisystem /');
  assert.deepEqual(rows[5].levels, ['warn', 'warn', 'warn', 'bad']);
  assert.deepEqual(peakRows({}).map((r) => r.key), ['cpuPercent', 'memoryPercent', 'load1', 'rxBps', 'txBps']);
  assert.equal(formatPeak('percent', 99), '99 %');
  assert.equal(formatPeak('rate', 9000), '8,8 KB/s');
  assert.equal(formatPeak('load', null), '–');
});

test('Kennzahlen für Diagramme: feste Metriken plus je Dateisystem', () => {
  assert.deepEqual(serverMetrics(SERVER).map((m) => m.metric), ['cpuPercent', 'memoryPercent', 'load1', 'rxBps', 'txBps', 'fs:/', 'fs:/mnt/files', 'fs:/alt']);
  assert.equal(serverMetrics({}).length, 5);
});

test('Server: Messwerte vorhanden, veraltet, sortiert', () => {
  assert.equal(hasMetrics(SERVER), true);
  assert.equal(hasMetrics({ device: {}, current: null, lastMetricsAt: null }), false);
  assert.equal(hasMetrics({ current: {}, lastMetricsAt: null }), false);
  const now = Date.parse('2026-10-17T10:02:00Z');
  assert.equal(metricsStale(SERVER, now), false);
  assert.equal(metricsStale(SERVER, now + 3 * 60_000), true);
  assert.equal(metricsStale({ lastMetricsAt: null }, now), false);
  // alphabetisch, unabhängig vom Online-Stand (Kacheln springen nicht), ohne Groß-/Kleinschreibung, Zahlen natürlich
  const list = sortServers([
    { online: false, device: { name: 'a' } }, { online: true, device: { name: 'z' } }, { online: true, device: { name: 'B' } },
    { online: true, device: { name: 'Server 10' } }, { online: true, device: { name: 'Server 2' } },
  ]);
  assert.deepEqual(list.map((s) => s.device.name), ['a', 'B', 'Server 2', 'Server 10', 'z']);
  assert.deepEqual(sortServers([{ ref: 's_2', device: { name: 'x' } }, { ref: 's_1', device: { name: 'X' } }]).map((s) => s.ref), ['s_1', 's_2']);
});

test('Anordnung der Server: Reihenfolge anwenden und verschieben', () => {
  const srv = (id) => ({ device: { id, name: id.toUpperCase() } });
  const list = ['a', 'b', 'c', 'd'].map(srv);
  assert.equal(serverKey(srv('a')), 'a');
  assert.equal(serverKey({ ref: 's_x', device: { name: 'X' } }), 's_x');
  assert.equal(serverKey(null), '');
  // angeordnete zuerst, übrige dahinter in bisheriger Reihenfolge, unbekannte Schlüssel übergangen
  assert.deepEqual(applyOrder(list, ['c', 'zz', 'a']).map(serverKey), ['c', 'a', 'b', 'd']);
  assert.deepEqual(applyOrder(list, []).map(serverKey), ['a', 'b', 'c', 'd']);
  assert.deepEqual(applyOrder(list, null).map(serverKey), ['a', 'b', 'c', 'd']);
  assert.notEqual(applyOrder(list, []), list, 'neue Liste');
  // verschieben: begrenzt auf Anfang/Ende, Eingabe bleibt unverändert
  const keys = ['a', 'b', 'c', 'd'];
  assert.deepEqual(moveKey(keys, 'b', -1), ['b', 'a', 'c', 'd']);
  assert.deepEqual(moveKey(keys, 'b', 1), ['a', 'c', 'b', 'd']);
  assert.deepEqual(moveKey(keys, 'a', -1), keys);
  assert.deepEqual(moveKey(keys, 'd', 1), keys);
  assert.deepEqual(moveKey(keys, 'c', -99), ['c', 'a', 'b', 'd']);
  assert.deepEqual(moveKey(keys, 'b', 99), ['a', 'c', 'd', 'b']);
  assert.deepEqual(moveKey(keys, 'x', 1), keys);
  assert.deepEqual(keys, ['a', 'b', 'c', 'd']);
  assert.equal(sameOrder(['a', 'b'], ['a', 'b']), true);
  assert.equal(sameOrder(['a', 'b'], ['b', 'a']), false);
  assert.equal(sameOrder(['a'], ['a', 'b']), false);
});

test('Quellen und Zusammenführung der Storage Boxen', () => {
  assert.equal(sourceLabel({ type: 'polder-pool', boxId: 1 }), 'Polder-Speicherpool Box 1');
  assert.equal(sourceLabel({ type: 'agent', deviceId: 'x', deviceName: 'files', mount: '/mnt/files' }), 'eingebunden auf files unter /mnt/files');
  assert.equal(sourceLabel({ type: 'agent', deviceId: 'x', mount: '/m' }), 'eingebunden auf x unter /m');
  assert.equal(sourceLabel({ type: 'neu' }), '');
  assert.equal(sourceLabel(null), '');

  const a = {
    id: 'u1', name: 'Polder Box 1', online: false, measuredAt: '2026-10-17T09:00:00Z', usedBytes: 10, capacityBytes: 100, usedPercent: 10,
    sources: [{ type: 'polder-pool', boxId: 1 }], peaks: { usedPercent: { h24: 10, d7: 9, d30: null, d365: null } }, growthBytesPerDay30d: 5, fullInDays: 100,
  };
  const b = {
    id: 'u1', name: 'Polder Box 1', online: true, measuredAt: '2026-10-17T10:00:00Z', usedBytes: 20, capacityBytes: 100, usedPercent: 20,
    sources: [{ type: 'polder-pool', boxId: 1 }, { type: 'agent', deviceId: 'd', deviceName: 'files', mount: '/mnt/files' }],
    peaks: { usedPercent: { h24: 20, d7: 8, d30: 7, d365: null } }, growthBytesPerDay30d: 7, fullInDays: null,
  };
  const c = { id: 'u2', name: 'Box 2', sources: [] };
  const merged = mergeStorageBoxes([a, b, c, null, { name: 'ohne id' }]);
  assert.equal(merged.length, 2);
  const m = merged[0];
  assert.equal(m.usedBytes, 20); // jüngste Messung
  assert.equal(m.online, true);
  assert.equal(m.sources.length, 2); // Pool-Quelle nicht doppelt
  assert.deepEqual(peakValues(m.peaks.usedPercent), [20, 9, 7, null]);
  assert.equal(m.growthBytesPerDay30d, 7);
  assert.equal(m.fullInDays, 100);
  assert.equal(a.usedBytes, 10); // Eingabe unverändert
  assert.deepEqual(mergeStorageBoxes(undefined), []);

  const sorted = sortBoxes([c, { id: 'x', name: 'Files', sources: [{ type: 'agent', mount: '/' }] }, { id: 'p2', name: 'P2', sources: [{ type: 'polder-pool', boxId: 2 }] }, a]);
  // alphabetisch nach Namen (Box 2, Files, P2, Polder Box 1), ohne Namen nach Kennung
  assert.deepEqual(sorted.map((x) => x.id), ['u2', 'x', 'p2', 'u1']);
  assert.deepEqual(sortBoxes([{ id: 'b' }, { id: 'a', name: 'c' }, { id: 'u10', name: 'Box 10' }, { id: 'u9', name: 'box 9' }]).map((x) => x.id), ['b', 'u9', 'u10', 'a']);
});

test('Belegung einer Box', () => {
  assert.equal(boxUsage({ capacityBytes: null, usedBytes: null }), null);
  assert.equal(boxUsage({ capacityBytes: 0, usedBytes: 0 }), null);
  const u = boxUsage({ capacityBytes: 200, usedBytes: 50 });
  assert.equal(u.percent, 25);
  assert.equal(u.freeBytes, 150);
  assert.equal(boxUsage({ capacityBytes: 200, usedBytes: 50, usedPercent: 26 }).percent, 26);
});

test('Diagramm: schöne Werte und Wertachse', () => {
  assert.equal(niceCeil(0.3), 0.5);
  assert.equal(niceCeil(1), 1);
  assert.equal(niceCeil(1.2), 2);
  assert.equal(niceCeil(2.2), 2.5);
  assert.equal(niceCeil(7), 10);
  assert.equal(niceCeil(130), 200);
  assert.equal(niceCeil(0), 1);
  assert.deepEqual(valueAxis('percent', 3).ticks, [0, 1.25, 2.5, 3.75, 5]);
  assert.equal(valueAxis('percent', 30).max, 50);
  assert.equal(valueAxis('percent', 99).max, 100);
  assert.equal(valueAxis('percent', 140).max, 100); // Prozentachse reicht nie über 100
  assert.equal(valueAxis('percent', 0).ticks.length, 5);
  assert.equal(valueAxis('load', 1.9).max, 2);
  assert.equal(valueAxis('load', 0).max, 1);
  assert.equal(valueAxis('rate', 0).max, 1024);
  assert.equal(valueAxis('rate', 3000).max, 5120);
  const mb = valueAxis('rate', 3.2 * 1024 ** 2);
  assert.equal(mb.max, 5 * 1024 ** 2);
  assert.equal(mb.ticks[4], mb.max);
  assert.equal(valueAxis('rate', 700).max, 1000);
  assert.equal(formatAxisValue('percent', 25), '25 %');
  assert.equal(formatAxisValue('load', 2.5), '2,5');
});

test('Diagramm: Punkte säubern, Lücken, Pfade, Maßstab', () => {
  const pts = normalizePoints([
    { t: '2026-10-17T10:10:00Z', avg: 2, max: 1 }, // max < avg → avg
    { t: '2026-10-17T10:00:00Z', avg: 1, max: 4 },
    { t: 'kaputt', avg: 1, max: 1 },
    { t: '2026-10-17T10:05:00Z', avg: null, max: 1 },
    { t: '2026-10-17T10:20:00Z', avg: 3 }, // ohne max
  ]);
  assert.deepEqual(pts.map((p) => [p.avg, p.max]), [[1, 4], [2, 2], [3, 3]]);
  assert.ok(pts[0].t < pts[1].t);
  assert.deepEqual(normalizePoints(undefined), []);
  assert.equal(seriesMax(pts), 4);
  assert.equal(seriesMax([]), 0);

  const step = 5 * 60_000;
  const t = (min) => min * 60_000;
  const series = [0, 5, 10, 60, 65, 200].map((m) => ({ t: t(m), avg: 1, max: 1 }));
  assert.deepEqual(splitSegments(series, step).map((s) => s.length), [3, 2, 1]); // Lücke > 2,5 Schritte trennt
  assert.deepEqual(splitSegments([], step), []);

  const x = linearScale(0, 100, 10, 110);
  const y = linearScale(0, 50, 200, 0);
  assert.equal(x(50), 60);
  assert.equal(y(25), 100);
  assert.equal(linearScale(5, 5, 0, 10)(5), 0); // leerer Bereich teilt nicht durch 0
  const p = [{ t: 0, avg: 0, max: 10 }, { t: 100, avg: 50, max: 50 }];
  assert.equal(linePath(p, x, y), 'M10 200L110 0');
  assert.equal(linePath(p, x, y, 'max'), 'M10 160L110 0');
  assert.equal(areaPath(p, x, y, 200), 'M10 160L110 0L110 200L10 200Z');
  assert.equal(areaPath([p[0]], x, y, 200), '');

  assert.equal(nearestIndex([], 5), -1);
  const ps = [{ t: 0 }, { t: 10 }, { t: 20 }];
  assert.equal(nearestIndex(ps, -5), 0);
  assert.equal(nearestIndex(ps, 4), 0);
  assert.equal(nearestIndex(ps, 6), 1);
  assert.equal(nearestIndex(ps, 14), 1);
  assert.equal(nearestIndex(ps, 99), 2);
});

test('Diagramm: Zeitachse je Zeitraum', () => {
  const t1 = Date.parse('2026-10-17T12:34:00');
  for (const [range, max, min] of [['24h', 7, 5], ['7d', 8, 6], ['30d', 7, 5], ['365d', 13, 11]]) {
    const span = rangeByParam(range).spanMs;
    const ticks = timeTicks(range, t1 - span, t1);
    assert.ok(ticks.length >= min && ticks.length <= max, `${range}: ${ticks.length} Teilstriche`);
    for (let i = 0; i < ticks.length; i++) {
      assert.ok(ticks[i].t >= t1 - span && ticks[i].t <= t1);
      assert.ok(ticks[i].label.length > 0);
      if (i) assert.ok(ticks[i].t > ticks[i - 1].t);
    }
  }
  const day = timeTicks('24h', t1 - 86_400_000, t1);
  assert.ok(day.every((tk) => new Date(tk.t).getHours() % 4 === 0 && new Date(tk.t).getMinutes() === 0));
  assert.ok(timeTicks('365d', t1 - 365 * 86_400_000, t1).every((tk) => new Date(tk.t).getDate() === 1));
  assert.equal(rangeByParam('quatsch').range, '24h');
});

test('Routen: Dashboard als Hash-Route', () => {
  assert.deepEqual(parseRoute('/dashboard'), { name: 'dashboard' });
  assert.deepEqual(parseRoute(dashboardServerRoute(UUID.toUpperCase())), { name: 'dashboard-server', id: UUID });
  assert.deepEqual(parseRoute(dashboardBoxRoute('u123456')), { name: 'dashboard-box', id: 'u123456' });
  assert.equal(parseRoute('/dashboard/server/kein-uuid'), null);
  assert.equal(parseRoute('/dashboard/box/a%2Fb'), null);
  assert.equal(parseRoute('/dashboard/anderes'), null);
  assert.equal(routeToUrl('/dashboard'), '/#/dashboard');
  assert.equal(locationToRoute({ pathname: '/', hash: '#/dashboard' }), '/dashboard');
});
