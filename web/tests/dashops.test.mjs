import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Dashboard – Betriebsdaten der Server (Kennzeichen, Warnstufen, Diagramme) und Platz auf einer Seite.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { formatCount, formatPeak, opsBadges, opsLevel, peakRows, serverMetrics } from '../js/dashboard.js';
import { TILE_SIZES, boardLayout, tileSize } from '../js/dashlayout.js';

const FULL_OPS = {
  reportedAt: '2026-10-17T10:00:00Z',
  services: { total: 4, down: 0, failedUnits: 0, units: [{ name: 'nginx', unit: 'nginx.service', state: 'active', ok: true }], failedNames: [] },
  web: { source: 'nginx', requestsPerSecond: 12.5, errorPercent5xx: 0.4, activeConnections: 9 },
  phpFpm: { pools: 3, processes: 14 },
  databases: { instances: 2, connections: 7, queriesPerSecond: 40, slowQueriesPerMinute: 0, items: [{ instance: 'mysql-default', engine: 'mariadb', connections: 5, queriesPerSecond: 30 }] },
  tls: { certificates: 4, earliestExpiry: '2026-11-30T12:00:00Z', daysLeft: 44, domain: 'maps.example' },
  updates: { pending: 12, security: 0, checkedAt: '2026-10-17T06:00:00Z' },
  rebootRequired: false,
  alerts: [],
};

test('Betrieb: Kennzeichen ohne Warnungen', () => {
  const b = opsBadges(FULL_OPS);
  assert.deepEqual(b.map((x) => x.key), ['services', 'web', 'fpm', 'db', 'tls', 'updates']);
  assert.deepEqual(b.map((x) => x.text), ['Dienste ok (4)', '12,5 req/s · 5xx 0,4 %', 'FPM 3/14', 'DB 7 Verb. · 40 q/s', 'TLS 44 Tage', '12 Updates']);
  assert.deepEqual(b.map((x) => x.level), ['ok', 'none', 'none', 'none', 'ok', 'none']);
  assert.match(b[4].title, /30\.11\.2026, maps\.example/);
  assert.match(b[3].title, /mysql-default: 5 Verb\., 30 q\/s/);
  assert.equal(opsLevel(FULL_OPS), 'ok');
  assert.deepEqual(opsBadges(null), []);
  assert.deepEqual(opsBadges({ services: null, web: null }), []);
  assert.equal(opsLevel(undefined), 'none');
});

test('Betrieb: Warnfarben (Dienst aus, TLS < 14 Tage, Sicherheitsupdates, Neustart, 5xx)', () => {
  const ops = {
    ...FULL_OPS,
    services: { total: 4, down: 1, failedUnits: 2, units: [{ name: 'nginx', unit: 'nginx.service', state: 'failed', ok: false }], failedNames: ['nginx.service', 'certbot.service'] },
    web: { requestsPerSecond: 3, errorPercent5xx: 6 },
    tls: { certificates: 2, daysLeft: 13, earliestExpiry: '2026-10-30T00:00:00Z' },
    updates: { pending: 5, security: 2 },
    rebootRequired: true,
  };
  const b = opsBadges(ops);
  // Warnungen zuerst: rot, dann gelb
  assert.deepEqual(b.map((x) => `${x.key}:${x.level}`), ['services:bad', 'web:bad', 'tls:warn', 'updates:warn', 'reboot:warn', 'fpm:none', 'db:none']);
  assert.equal(b[0].text, '1 Dienst aus');
  assert.match(b[0].title, /Ausgefallen: nginx\.service \(failed\)/);
  assert.match(b[0].title, /certbot\.service/);
  assert.equal(b[2].text, 'TLS 13 Tage');
  assert.equal(b[3].text, '2 Sicherheits-Upd.');
  assert.equal(b[4].text, 'Neustart nötig');
  assert.equal(opsLevel(ops), 'bad');
  // nur fehlgeschlagene Units, abgelaufenes Zertifikat, 5xx gelb ab 1 %
  const b2 = opsBadges({ services: { total: 2, down: 0, failedUnits: 1 }, tls: { certificates: 1, daysLeft: -2 }, web: { requestsPerSecond: 1, errorPercent5xx: 1 } });
  assert.deepEqual(b2.map((x) => `${x.text}|${x.level}`), ['1 Unit fehlerhaft|bad', 'TLS abgelaufen|bad', '1 req/s · 5xx 1 %|warn']);
  assert.equal(opsBadges({ updates: { pending: 0, security: 0 } })[0].text, 'Pakete aktuell');
  assert.equal(opsLevel({ rebootRequired: true }), 'warn');
});

test('Betrieb: Display-Daten ohne Namen (nur Zähler)', () => {
  const display = { services: { total: 3, down: 1, failedUnits: 1 }, tls: { certificates: 4, daysLeft: 20 }, databases: { instances: 1, connections: 2, queriesPerSecond: null, slowQueriesPerMinute: null }, alerts: ['service_down'] };
  const b = opsBadges(display);
  assert.equal(b[0].title, '1 von 3 Diensten ausgefallen');
  assert.equal(b.find((x) => x.key === 'db').text, 'DB 2 Verb.');
  assert.doesNotMatch(b.find((x) => x.key === 'tls').title, /\(/);
});

test('Betrieb: Diagramme und Höchstwerte nur mit gemeldeten Werten', () => {
  const plain = { current: { filesystems: [] }, peaks: { webRps: { h24: null, d7: null, d30: null, d365: null } } };
  assert.ok(!serverMetrics(plain).some((m) => m.metric === 'webRps'));
  const withOps = { current: { filesystems: [] }, ops: { web: { requestsPerSecond: 2 }, databases: null }, peaks: { dbQps: { h24: 5, d7: null, d30: null, d365: null } } };
  const metrics = serverMetrics(withOps).map((m) => `${m.metric}:${m.kind}`);
  assert.ok(metrics.includes('webRps:count') && metrics.includes('dbQps:count') && !metrics.includes('dbConnections:count'));
  const rows = peakRows(withOps).map((r) => r.key);
  assert.ok(rows.includes('webRps') && rows.includes('dbQps'));
  assert.equal(formatCount(1204.56), '1.204,6');
  assert.equal(formatPeak('count', 12), '12');
  assert.equal(formatCount(null), '–');
});

/** Passt das Raster in die Fläche? */
function fits(l, W, H, opsRow) {
  const size = tileSize(l.level, opsRow);
  const okW = l.serverCols * size.server.w * l.scale + (l.serverCols - 1) * l.gap <= W + 0.5
    && (!l.boxCols || l.boxCols * size.box.w * l.scale + (l.boxCols - 1) * l.gap <= W + 0.5);
  const rows = l.serverRows + l.boxRows;
  return okW && l.serverRows * size.server.h * l.scale + l.boxRows * size.box.h * l.scale + Math.max(0, rows - 1) * l.gap <= H + 0.5;
}

test('Betrieb: mit Zeile der Betriebsdaten weiterhin eine Seite ohne Scrollen', () => {
  assert.equal(tileSize('full', false), TILE_SIZES.full);
  assert.ok(tileSize('compact', true).server.h > TILE_SIZES.compact.server.h);
  for (const [W, H] of [[1600, 960], [1900, 1010], [960, 600], [1240, 650], [2240, 1320], [2520, 1370]]) {
    const l = boardLayout({ width: W, height: H, servers: 4, boxes: 2, maxScale: 3, opsRow: true });
    assert.equal(l.mode, 'grid');
    assert.ok(fits(l, W, H, true), `${W}x${H}: ${JSON.stringify(l)}`);
    assert.ok(l.scale >= 0.7, `${W}x${H}: lesbar (${l.scale})`);
  }
  // Display 1920×1080: weiterhin volle Stufe mit Kurve, Boxen nebeneinander
  const fhd = boardLayout({ width: 1900, height: 1010, servers: 4, boxes: 2, maxScale: 3, opsRow: true });
  assert.equal(fhd.level, 'full');
  assert.equal(fhd.boxRows, 1);
  // 8 Server und 4 Boxen auf 1280×720: kleiner statt scrollen
  const many = boardLayout({ width: 1240, height: 650, servers: 8, boxes: 4, opsRow: true });
  assert.ok(fits(many, 1240, 650, true), JSON.stringify(many));
});
