import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests: Systemzustand, Änderungen, EOL und Domains in den Betriebsdetails, Kennzeichen der Kachel (reine Logik).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { opsBadges } from '../js/dashboard.js';
import {
  blockKindLabel, changeKind, diskState, domainText, eolText, formatDiskSize, formatOffset, fsRow, groupChanges, kernelKindLabel, raidState, splitBlocks, tabForBadge,
} from '../js/opsdetail.js';

test('RAID und SMART: Zustand und Stufe', () => {
  assert.deepEqual(raidState({ state: 'active', status: 'UU' }), { text: 'in Ordnung', level: 'ok' });
  assert.deepEqual(raidState({ state: 'active', degraded: true, status: '_U' }), { text: 'degradiert', level: 'bad' });
  assert.deepEqual(raidState({ state: 'active', degraded: true, syncAction: 'recovery', syncPercent: 42.5 }), { text: 'degradiert · Wiederherstellung 42,5 %', level: 'bad' });
  assert.deepEqual(raidState({ state: 'active', syncAction: 'check', syncPercent: 10 }), { text: 'in Ordnung · Prüfung 10 %', level: 'ok' });
  assert.deepEqual(raidState({ state: 'active', syncAction: 'resync', syncPercent: 10 }).level, 'warn');
  assert.deepEqual(raidState({ state: 'inactive' }).level, 'bad');
  assert.equal(diskState({ passed: false }).level, 'bad');
  assert.equal(diskState({ passed: true, pending: 8 }).text, 'defekte Sektoren');
  assert.equal(diskState({ passed: true, reallocated: 2 }).level, 'warn');
  assert.equal(diskState({ passed: true, percentUsed: 95 }).level, 'warn');
  assert.deepEqual(diskState({ passed: true, reallocated: 0, percentUsed: 7, mediaErrors: 0 }), { text: 'in Ordnung', level: 'ok' });
  assert.equal(diskState({ standby: true }).level, 'none');
  assert.equal(formatOffset(0.0035), '+3,5 ms');
  assert.equal(formatOffset(-0.00012), '−120 µs');
  assert.equal(formatOffset(2.04), '+2 s');
  assert.equal(formatOffset(null), '–');
  assert.equal(kernelKindLabel('oom'), 'Speicher voll (OOM-Kill)');
});

test('Änderungen: nach Meldung gruppiert, neueste zuerst, Filter und Suche', () => {
  const list = [
    { at: '2026-11-08T10:00:00Z', kind: 'package_changed', name: 'openssl', old: '3.0.15-1', new: '3.0.17-1' },
    { at: '2026-11-08T10:00:00Z', kind: 'package_added', name: 'curl', old: null, new: '7.88.1' },
    { at: '2026-11-09T08:00:00Z', kind: 'container_image', name: 'web', old: 'nginx:1.25', new: 'nginx:1.27' },
    { at: 'x', kind: 7 }, null,
  ];
  const g = groupChanges(list);
  assert.deepEqual(g.map((x) => [x.at, x.items.length]), [['2026-11-09T08:00:00Z', 1], ['2026-11-08T10:00:00Z', 2]]);
  assert.deepEqual(groupChanges(list, { type: 'package' }).map((x) => x.items.map((i) => i.name)), [['openssl', 'curl']]);
  assert.deepEqual(groupChanges(list, { query: '1.27' }).map((x) => x.items[0].name), ['web']);
  assert.deepEqual(changeKind('package_removed'), { text: 'Paket entfernt', level: 'warn' });
  assert.equal(changeKind('?').text, 'Änderung');
});

test('EOL und Domains: Texte', () => {
  assert.equal(eolText({ daysLeft: -12, level: 'expired', eol: '2026-10-27' }), 'Unterstützung beendet seit 12 Tagen');
  assert.equal(eolText({ daysLeft: 4, level: 'soon', eol: '2026-11-12' }), 'endet in 4 Tagen');
  assert.equal(eolText({ daysLeft: 600, level: 'ok', eol: '2028-06-30' }), 'unterstützt bis 30.06.2028');
  assert.equal(eolText({ daysLeft: 1300, level: 'ok', eol: '2030-06-30', via: 'Debian 13', upstreamEol: '2026-04-30' }),
    'unterstützt bis 30.06.2030 (über Debian 13; Hersteller bis 30.04.2026)');
  assert.equal(domainText({ daysLeft: 9 }), 'läuft ab in 9 Tagen');
  assert.equal(domainText({ daysLeft: -3 }), 'abgelaufen seit 3 Tagen');
  assert.equal(domainText({ daysLeft: null, error: 'kein Ablaufdatum veröffentlicht' }), 'unbekannt (kein Ablaufdatum veröffentlicht)');
  assert.equal(domainText({ daysLeft: null }), 'noch nicht geprüft');
});

test('Kachel: RAID/SMART, EOL und Domains als Kennzeichen (nur wenn gemeldet), Klick → passender Reiter', () => {
  const b = opsBadges({
    storage: { raidDegraded: ['md1'], smartFailing: ['sda'] },
    eol: [{ label: 'PHP 8.1', eol: '2025-12-31', daysLeft: -300, level: 'expired' }, { label: 'PostgreSQL 14', eol: '2026-11-12', daysLeft: 4, level: 'soon' }],
    domains: [{ domain: 'example.org', daysLeft: 9, level: 'soon' }],
  });
  const by = Object.fromEntries(b.map((x) => [x.text, x]));
  assert.equal(by['RAID md1 degradiert'].level, 'bad');
  assert.equal(by['SMART: sda'].level, 'bad');
  assert.equal(by['EOL: 1 abgelaufen'].level, 'bad');
  assert.equal(by['Domain example.org: 9 T.'].level, 'warn');
  assert.equal(tabForBadge('storage'), 'system');
  assert.equal(tabForBadge('eol'), 'software');
  assert.equal(tabForBadge('domains'), 'tls');
  assert.equal(tabForBadge('changes'), 'changes');
  // Displays bekommen diese Felder nicht: keine zusätzlichen Kennzeichen
  assert.deepEqual(opsBadges({ rebootRequired: false }), []);
  assert.deepEqual(opsBadges({ storage: { raidDegraded: [], smartFailing: [] }, eol: [], domains: [] }), []);
});

test('Datenträger: Größen dezimal und gut lesbar', () => {
  assert.equal(formatDiskSize(512_110_190_592), '512 GB');
  assert.equal(formatDiskSize(1_000_204_886_016), '1 TB');
  assert.equal(formatDiskSize(1_920_383_410_176), '1,92 TB');
  assert.equal(formatDiskSize(4_000_787_030_016), '4 TB');
  assert.equal(formatDiskSize(960_197_124_096), '960 GB');
  assert.equal(formatDiskSize(8_589_934_592), '8,59 GB');
  assert.equal(formatDiskSize(999), '999 B');
  assert.equal(formatDiskSize(0), '0 B');
  assert.equal(formatDiskSize(1_200_000_000_000_000), '1,2 PB');
  for (const bad of [null, undefined, NaN, 'x', -1]) assert.equal(formatDiskSize(bad), '–');
});

test('Datenträger: physisch und RAID/LVM getrennt, Unbrauchbares fällt weg', () => {
  const { physical, logical } = splitBlocks([
    { name: 'nvme0n1', kind: 'nvme', sizeBytes: 5 }, { name: 'sda', kind: 'scsi', sizeBytes: 5 }, { name: 'vda', kind: 'virtio', sizeBytes: 5 }, { name: 'mmcblk0', kind: 'mmc', sizeBytes: 5 },
    { name: 'md0', kind: 'raid', sizeBytes: 5 }, { name: 'dm-0', kind: 'lvm', sizeBytes: 5 }, { name: 'dm-1', kind: 'crypt', sizeBytes: 5 },
    { name: 'sdb', kind: 'scsi' }, { kind: 'nvme', sizeBytes: 3 }, null, 'x',
  ]);
  assert.deepEqual(physical.map((b) => b.name), ['nvme0n1', 'sda', 'vda', 'mmcblk0']);
  assert.deepEqual(logical.map((b) => b.name), ['md0', 'dm-0', 'dm-1']);
  assert.deepEqual(splitBlocks(undefined), { physical: [], logical: [] });
  assert.equal(blockKindLabel('nvme'), 'NVMe');
  assert.equal(blockKindLabel('lvm'), 'LVM');
});

test('Dateisystem-Tabelle: Netzwerk nur als Typ, Größe, belegt, frei, Prozent und Stufe', () => {
  const r = fsRow({ mount: '/', fsType: 'ext4', device: 'vg0-root', totalBytes: 100_000_000_000, usedBytes: 41_000_000_000 });
  assert.deepEqual([r.mount, r.type, r.device, r.total, r.used, r.free, r.percentText, r.level], ['/', 'ext4', 'vg0-root', '100 GB', '41 GB', '59 GB', '41 %', 'ok']);
  const n = fsRow({ mount: '/mnt/nas', fsType: 'network', device: null, totalBytes: 5_000_000_000_000, usedBytes: 4_600_000_000_000 });
  assert.deepEqual([n.type, n.device, n.free, n.percentText, n.level], ['Netzwerk', '–', '400 GB', '92 %', 'bad']);
  assert.equal(fsRow({ mount: '/a', fsType: 'xfs', totalBytes: 100, usedBytes: 85 }).level, 'warn');
  const bad = fsRow({ mount: '/b', totalBytes: null, usedBytes: null });
  assert.deepEqual([bad.total, bad.free, bad.percentText, bad.level, bad.type], ['–', '–', '–', 'none', '–']);
});
