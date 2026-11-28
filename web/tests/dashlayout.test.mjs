// Tests: Dashboard auf einer Bildschirmseite (Raster, Detailstufen), Display-Seite (Token, Takt, Anzeige) – reine Logik.
import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  DISPLAY_REFRESH_MS, STACK_BELOW, TILE_LIMITS, TILE_SIZES, boardLayout, entryKey, formatAgo, isDisplayToken, normalizeDisplayDashboard,
  retryDelay, topFilesystems, diskGaugeFs, isNetworkFs,
} from '../js/dashlayout.js';
import { filesystemsTitle, percentLevel } from '../js/dashboard.js';
import { dashboardDisplaysRoute, locationToRoute, parseRoute, routeToUrl } from '../js/routes.js';

const TOKEN = `ldd_${'A'.repeat(20)}${'b-_'.repeat(7)}12`;

/** Passt das Raster in die Fläche? (Breite je Zeile, Höhe aller Zeilen beim gewählten Maßstab) */
function fits(l, W, H) {
  const size = TILE_SIZES[l.level];
  const gap = l.gap;
  const okW = (!l.serverCols || l.serverCols * size.server.w * l.scale + (l.serverCols - 1) * gap <= W + 0.5)
    && (!l.boxCols || l.boxCols * size.box.w * l.scale + (l.boxCols - 1) * gap <= W + 0.5);
  const rows = l.serverRows + l.boxRows;
  const okH = l.serverRows * size.server.h * l.scale + l.boxRows * size.box.h * l.scale + Math.max(0, rows - 1) * gap <= H + 0.5;
  return okW && okH;
}

test('Raster: 4 Server und 2 Boxen passen bei allen Zielauflösungen auf eine Seite', () => {
  // Fläche ungefähr wie in der normalen Ansicht (ohne Seitenleiste/Kopf) bzw. auf dem Display
  for (const [W, H] of [[1600, 960], [1900, 1010], [960, 600], [1240, 650], [2240, 1320], [2520, 1370], [760, 1800], [1050, 1840]]) {
    const l = boardLayout({ width: W, height: H, servers: 4, boxes: 2, maxScale: 3 });
    assert.equal(l.mode, 'grid', `${W}x${H}`);
    assert.ok(l.serverCols * l.serverRows >= 4 && l.boxCols * l.boxRows >= 2, `${W}x${H}: alle Objekte haben Platz`);
    assert.ok(fits(l, W, H), `${W}x${H}: ${JSON.stringify(l)}`);
    assert.ok(l.scale >= 0.7, `${W}x${H}: lesbar (${l.scale})`);
    assert.ok(l.boxHeight > 0 && l.boxHeight <= H);
  }
  // Querformat Full-HD: volle Stufe, Boxen in einer Zeile nebeneinander
  const fhd = boardLayout({ width: 1900, height: 1010, servers: 4, boxes: 2, maxScale: 3 });
  assert.equal(fhd.level, 'full');
  assert.equal(fhd.boxRows, 1);
  assert.equal(fhd.boxCols, 2);
});

test('Raster: mehr Objekte werden kleiner und knapper statt zu scrollen', () => {
  const few = boardLayout({ width: 1240, height: 650, servers: 4, boxes: 2 });
  const many = boardLayout({ width: 1240, height: 650, servers: 9, boxes: 4 });
  assert.equal(many.mode, 'grid');
  assert.ok(many.scale <= few.scale);
  assert.ok(fits(many, 1240, 650), JSON.stringify(many));
  assert.notEqual(many.level, 'full', 'auf 1280×720 mit 9+4 Objekten ohne Kurve');
  assert.ok(many.serverCols * many.serverRows >= 9 && many.boxCols * many.boxRows >= 4);
  // sehr viele Objekte: minimale Stufe, Maßstab nach unten begrenzt
  const lots = boardLayout({ width: 1240, height: 650, servers: 40, boxes: 10 });
  assert.equal(lots.level, 'minimal');
  assert.ok(lots.scale >= 0.42);
  // keine halbleeren Zeilen: 4 Server nicht als 3 + 1
  for (const [W, H] of [[1600, 960], [1240, 650], [2520, 1370]]) {
    const l = boardLayout({ width: W, height: H, servers: 4, boxes: 0 });
    assert.notEqual(l.serverCols, 3);
    assert.equal(l.boxRows, 0);
    assert.equal(l.boxHeight, 0);
  }
});

test('Raster: Maßstab begrenzt, Handy gestapelt, Sonderfälle', () => {
  assert.ok(boardLayout({ width: 3800, height: 2100, servers: 1, boxes: 0 }).scale <= 1.25);
  assert.ok(boardLayout({ width: 3800, height: 2100, servers: 1, boxes: 0, maxScale: 3 }).scale <= 3);
  const phone = boardLayout({ width: STACK_BELOW - 1, height: 800, servers: 4, boxes: 2 });
  assert.equal(phone.mode, 'stack');
  assert.equal(phone.scale, 1);
  assert.equal(boardLayout({ width: 0, height: 0, servers: 4, boxes: 2 }).mode, 'stack');
  const none = boardLayout({ width: 1600, height: 900, servers: 0, boxes: 0 });
  assert.equal(none.mode, 'grid');
  const boxesOnly = boardLayout({ width: 1600, height: 900, servers: 0, boxes: 3 });
  assert.equal(boxesOnly.serverRows, 0);
  assert.ok(boxesOnly.boxCols * boxesOnly.boxRows >= 3);
  // Detailstufen: knappere Stufen zeigen weniger
  assert.ok(TILE_LIMITS.full.spark && !TILE_LIMITS.compact.spark && !TILE_LIMITS.minimal.spark);
  assert.ok(TILE_LIMITS.full.filesystems > TILE_LIMITS.minimal.filesystems);
});

test('Wichtigste Dateisysteme: vollste zuerst, begrenzt', () => {
  const server = { current: { filesystems: [
    { mount: '/', usedPercent: 41 }, { mount: '/mnt/files', usedPercent: 86 }, { mount: '/data', usedPercent: 93 }, { mount: '/boot', usedPercent: null }, { mount: '/srv', usedPercent: 41 },
  ] } };
  assert.deepEqual(topFilesystems(server, 3).map((f) => f.mount), ['/data', '/mnt/files', '/']);
  assert.deepEqual(topFilesystems(server, 0), []);
  assert.deepEqual(topFilesystems({ current: null }, 3), []);
  assert.deepEqual(topFilesystems(server, 10).at(-1).mount, '/boot');
});

test('Display: Token-Format, Schlüssel, Antwort aufbereiten', () => {
  assert.equal(isDisplayToken(TOKEN), true);
  assert.equal(TOKEN.length, 47);
  assert.equal(isDisplayToken(TOKEN.slice(0, -1)), false);
  assert.equal(isDisplayToken(`${TOKEN}x`), false);
  assert.equal(isDisplayToken(`lmc_${TOKEN.slice(4)}`), false);
  assert.equal(isDisplayToken(null), false);
  assert.equal(entryKey({ ref: 's_1', device: { id: 'x' } }), 's_1');
  assert.equal(entryKey({ device: { id: 'x' } }), 'x');
  assert.equal(entryKey({ id: 'u1' }), 'u1');
  const d = normalizeDisplayDashboard({ generatedAt: 't', label: 'Flur', servers: [{ ref: 's_a' }, null], storageBoxes: [{ ref: 'b_a', name: 'Box' }, 'x'], extra: 1 });
  assert.deepEqual(d, { generatedAt: 't', label: 'Flur', servers: [{ ref: 's_a' }], storageBoxes: [{ ref: 'b_a', name: 'Box', id: 'b_a' }], rotation: { perPage: null, seconds: 30 } });
  assert.deepEqual(normalizeDisplayDashboard(null), { generatedAt: null, label: '', servers: [], storageBoxes: [], rotation: { perPage: null, seconds: 30 } });
});

test('Display: Takt und erneute Versuche', () => {
  assert.equal(DISPLAY_REFRESH_MS, 30_000);
  assert.equal(retryDelay(0), 30_000);
  assert.equal(retryDelay(1), 10_000);
  assert.equal(retryDelay(2), 30_000);
  assert.equal(retryDelay(3), 60_000);
  assert.equal(retryDelay(50), 60_000);
  assert.equal(retryDelay(1, 401), 300_000);
});

test('Display: „aktualisiert vor …“', () => {
  const now = Date.parse('2026-10-17T10:00:00Z');
  assert.equal(formatAgo(now - 2000, now), 'gerade eben');
  assert.equal(formatAgo(now - 12_000, now), 'vor 12 s');
  assert.equal(formatAgo(now - 3 * 60_000, now), 'vor 3 Min.');
  assert.equal(formatAgo(now - 5 * 3_600_000, now), 'vor 5 Std.');
  assert.equal(formatAgo(now - 3 * 86_400_000, now), 'vor 3 Tagen');
  assert.equal(formatAgo('2026-10-17T09:59:30Z', now), 'vor 30 s');
  assert.equal(formatAgo(null, now), 'noch nie');
  assert.equal(formatAgo(now + 5000, now), 'gerade eben');
});

test('Routen: Display-Link und Verwaltung', () => {
  assert.deepEqual(parseRoute(locationToRoute({ pathname: '/', hash: `#/display/${TOKEN}` })), { name: 'display', token: TOKEN });
  assert.equal(parseRoute(`/display/${TOKEN.slice(0, 20)}`), null);
  assert.equal(parseRoute(`/display/${TOKEN}/x`), null);
  assert.equal(parseRoute('/display'), null);
  assert.equal(routeToUrl(`/display/${TOKEN}`), `/#/display/${TOKEN}`);
  assert.equal(dashboardDisplaysRoute(), '/settings/dashboard-displays');
  assert.deepEqual(parseRoute(dashboardDisplaysRoute()), { name: 'dashboard-displays' });
  assert.equal(routeToUrl(dashboardDisplaysRoute()), '/#/settings/dashboard-displays');
  assert.deepEqual(parseRoute('/settings/backup-password'), { name: 'backup-password' });
  assert.equal(parseRoute('/settings/unbekannt'), null);
});

test('Display: Seiten und Rotation', async () => {
  const { displayPages, normalizeDisplayDashboard } = await import('../js/dashlayout.js');
  const d = normalizeDisplayDashboard({ servers: [{ ref: 's1' }, { ref: 's2' }, { ref: 's3' }], storageBoxes: [{ ref: 'b1' }, { ref: 'b2' }], rotation: { perPage: 2, seconds: 15 } });
  assert.deepEqual(d.rotation, { perPage: 2, seconds: 15 });
  const pages = displayPages(d, 2);
  assert.deepEqual(pages.map((p) => [p.servers.map((s) => s.ref), p.storageBoxes.map((b) => b.ref)]), [[['s1', 's2'], []], [['s3'], ['b1']], [[], ['b2']]]);
  assert.equal(displayPages(d, null).length, 1, 'ohne perPage: eine Seite');
  assert.equal(displayPages({ servers: [], storageBoxes: [] }, 4).length, 1, 'leer: eine leere Seite');
  assert.deepEqual(normalizeDisplayDashboard({ servers: [] }).rotation, { perPage: null, seconds: 30 }, 'ältere Antwort ohne rotation');
  assert.deepEqual(normalizeDisplayDashboard({ rotation: { perPage: 0, seconds: 2 } }).rotation, { perPage: null, seconds: 30 });
});

test('Platten-Anzeige: das am stärksten belegte lokale Dateisystem, Netzlaufwerke zählen nicht', () => {
  const srv = (fs) => ({ current: { filesystems: fs } });
  const root = { mount: '/', usedPercent: 40, fsType: 'ext4' };
  const backup = { mount: '/srv/backup', usedPercent: 93.4, fsType: 'xfs' };
  assert.equal(diskGaugeFs(srv([root, backup])).mount, '/srv/backup');
  assert.equal(diskGaugeFs(srv([root])).mount, '/');
  // Netzlaufwerk und Storage Box (auch über die Kennung) zählen nicht
  const nas = { mount: '/mnt/nas', usedPercent: 99, fsType: 'nfs4' };
  const box = { mount: '/mnt/box', usedPercent: 98, fsType: 'ext4', storageBoxId: 'u1' };
  const flagged = { mount: '/mnt/x', usedPercent: 97, fsType: 'ext4', network: true };
  assert.equal(diskGaugeFs(srv([nas, box, flagged, root])).mount, '/');
  assert.equal(diskGaugeFs(srv([nas, box])), null);
  // Display: ohne Typ, nur das Flag des Servers; maskierte Mountnamen bleiben, wie geliefert
  assert.equal(diskGaugeFs(srv([{ mount: '/mnt/u••••56', usedPercent: 99, network: true }, { mount: '/', usedPercent: 12 }])).mount, '/');
  // Gleichstand: „/“ vor kürzerem Pfad vor Alphabet
  assert.equal(diskGaugeFs(srv([{ mount: '/home', usedPercent: 50 }, { mount: '/', usedPercent: 50 }])).mount, '/');
  assert.equal(diskGaugeFs(srv([{ mount: '/zz', usedPercent: 50 }, { mount: '/aa', usedPercent: 50 }])).mount, '/aa');
  // Unbrauchbares
  assert.equal(diskGaugeFs(srv([{ mount: '/', usedPercent: null }, { usedPercent: 5 }, null])), null);
  assert.equal(diskGaugeFs({}), null);
  assert.equal(diskGaugeFs(null), null);
  // Farbstufen wie bei den Dateisystem-Zeilen
  assert.deepEqual([79.9, 80, 89.9, 90].map(percentLevel), ['ok', 'warn', 'warn', 'bad']);
});

test('Platten-Anzeige: Netzlaufwerk-Erkennung und Tooltip mit allen Dateisystemen', () => {
  for (const t of ['nfs', 'nfs4', 'cifs', 'smb3', 'fuse.sshfs', 'sshfs', 'fuse.rclone', 'davfs']) assert.equal(isNetworkFs({ fsType: t }), true, t);
  for (const t of ['ext4', 'xfs', 'btrfs', 'zfs', 'fuseblk', 'vfat', undefined]) assert.equal(isNetworkFs({ fsType: t }), false, String(t));
  assert.equal(isNetworkFs({ fsType: 'ext4', network: true }), true);
  assert.equal(isNetworkFs({ fsType: 'nfs4', network: false }), false);
  const fs = [{ mount: '/', usedPercent: 41, usedBytes: 41 * 2 ** 30, totalBytes: 100 * 2 ** 30 }, { mount: '/mnt/nas', usedPercent: 5, network: true }];
  const title = filesystemsTitle({ current: { filesystems: fs } }, fs[0]).split('\n');
  assert.equal(title.length, 3);
  assert.equal(title[1], '▸ /: 41 % (41 GB von 100 GB)');
  assert.equal(title[2], '/mnt/nas: 5 % · Netzwerk');
});
