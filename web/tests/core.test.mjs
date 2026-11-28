import { chooseLocale } from '../js/i18n.js';
chooseLocale('de'); // diese Tests prüfen deutsche Texte und Formate
// Tests der reinen Module der Web-Oberfläche: node --test web/tests
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';

import { Sha256 } from '../js/sha256.js';
import { Lmb1Parser, sniffImageType, uuidFromBytes } from '../js/lmb1.js';
import { dayHeader, duration, epochDay, localMillis, monthHeader, monthKey, period, DAY_MS } from '../js/dates.js';
import { RuleEngine } from '../js/rules.js';
import { compareRecs, isLinkHidden, matches, toRec, typeForFilename } from '../js/media.js';
import { buildRows, buildSections, rowAt, rowOfItem, ROW_HEADER, ROW_TILES } from '../js/layout.js';

test('SHA-256 stimmt mit node:crypto überein (auch stückweise)', () => {
  for (const size of [0, 1, 55, 56, 63, 64, 65, 119, 120, 1000, 100_003]) {
    const data = randomBytes(size);
    const expected = createHash('sha256').update(data).digest('hex');
    assert.equal(new Sha256().update(new Uint8Array(data)).hex(), expected, `Größe ${size}`);
    const h = new Sha256();
    let pos = 0;
    while (pos < size) {
      const n = Math.min(size - pos, 1 + Math.floor(Math.random() * 200));
      h.update(new Uint8Array(data.subarray(pos, pos + n)));
      pos += n;
    }
    assert.equal(h.hex(), expected, `stückweise ${size}`);
  }
  assert.equal(new Sha256().update(new TextEncoder().encode('abc')).hex(), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
});

function uuidBytes(uuid) {
  return Uint8Array.from(Buffer.from(uuid.replaceAll('-', ''), 'hex'));
}

function buildLmb1(entries) {
  const parts = [Buffer.from('LMB1')];
  for (const e of entries) {
    const head = Buffer.alloc(21);
    Buffer.from(uuidBytes(e.id)).copy(head, 0);
    head[16] = e.variant;
    head.writeUInt32BE(e.data.length, 17);
    parts.push(head, e.data);
  }
  return new Uint8Array(Buffer.concat(parts));
}

test('LMB1 wird stromweise mit beliebigen Stückgrenzen gelesen', () => {
  const entries = [
    { id: '0f8fad5b-d9cb-469f-a165-70867728950e', variant: 0, data: randomBytes(5000) },
    { id: '7c9e6679-7425-40de-944b-e07fc1f90ae7', variant: 1, data: randomBytes(1) },
    { id: 'a1b2c3d4-0000-4000-8000-000000000001', variant: 0, data: Buffer.alloc(0) },
    { id: 'ffffffff-ffff-4fff-bfff-ffffffffffff', variant: 0, data: randomBytes(70_000) },
  ];
  const bytes = buildLmb1(entries);
  for (const step of [1, 3, 21, 25, 4096, bytes.length]) {
    const p = new Lmb1Parser();
    const got = [];
    for (let i = 0; i < bytes.length; i += step) got.push(...p.push(bytes.slice(i, i + step)));
    p.end();
    assert.equal(got.length, entries.length);
    got.forEach((g, i) => {
      assert.equal(g.id, entries[i].id);
      assert.equal(g.variant, entries[i].variant === 0 ? 'thumb' : 'large');
      assert.deepEqual(Buffer.from(g.data), Buffer.from(entries[i].data));
    });
  }
});

test('LMB1: falsches Magic und abgeschnittene Pakete werden erkannt', () => {
  assert.throws(() => new Lmb1Parser().push(new TextEncoder().encode('LMP1xxxx')));
  const bytes = buildLmb1([{ id: '0f8fad5b-d9cb-469f-a165-70867728950e', variant: 0, data: randomBytes(100) }]);
  const p = new Lmb1Parser();
  p.push(bytes.slice(0, bytes.length - 1));
  assert.throws(() => p.end());
  const empty = new Lmb1Parser();
  empty.push(new TextEncoder().encode('LMB1'));
  empty.end();
});

test('UUID und Bildtyp', () => {
  assert.equal(uuidFromBytes(uuidBytes('0f8fad5b-d9cb-469f-a165-70867728950e')), '0f8fad5b-d9cb-469f-a165-70867728950e');
  assert.equal(sniffImageType(new Uint8Array([0x52, 0x49, 0x46, 0x46, 0, 0, 0, 0, 0x57, 0x45, 0x42, 0x50])), 'image/webp');
  assert.equal(sniffImageType(new Uint8Array([0xff, 0xd8, 0xff, 0xe0])), 'image/jpeg');
});

test('Datum: Ortszeit, Periode wie Server, Überschriften', () => {
  const t = Date.parse('2024-05-31T23:30:00Z');
  assert.equal(localMillis(t, 120), Date.parse('2024-06-01T01:30:00Z'));
  assert.equal(period(t, 120), '2024-06');
  assert.equal(period(t, null), '2024-05');
  const today = epochDay(Date.parse('2026-10-16T12:00:00Z'));
  assert.equal(dayHeader(today, today), 'Heute');
  assert.equal(dayHeader(today - 1, today), 'Gestern');
  assert.equal(dayHeader(today - 2, today), '14. Okt.');
  assert.equal(dayHeader(epochDay(Date.parse('2025-03-02T00:00:00Z')), today), '2. März 2025');
  assert.equal(monthHeader(monthKey(Date.parse('2026-10-16T12:00:00Z'))), 'Oktober 2026');
  assert.equal(duration(42_000), '0:42');
  assert.equal(duration(3_723_000), '1:02:03');
  assert.equal(epochDay(DAY_MS * 3 + 5), 3);
});

const RULES = [
  { priority: 100, categoryKey: 'whatsapp', label: 'WhatsApp', field: 'ownerPackageName', pattern: '^com\\.whatsapp(\\.w4b)?$' },
  { priority: 400, categoryKey: 'camera', label: 'Kamera', field: 'relative_path', pattern: '^DCIM/(Camera|100ANDRO)/' },
  { priority: 500, categoryKey: 'kaputt', label: 'X', field: 'gibtsnicht', pattern: '.' },
  { priority: 600, categoryKey: 'kaputt2', label: 'Y', field: 'origin', pattern: '(' },
];

test('Herkunftsregeln wie API.md', () => {
  const e = new RuleEngine(RULES);
  assert.equal(e.rejected.length, 2);
  assert.deepEqual(e.categorize([{ relativePath: 'dcim/camera/', isPrimary: true }]), { key: 'camera', label: 'Kamera' });
  // Priorität vor Reihenfolge der Herkünfte
  assert.deepEqual(
    e.categorize([{ relativePath: 'DCIM/Camera/', isPrimary: true }, { ownerPackageName: 'com.whatsapp', isPrimary: false }]),
    { key: 'whatsapp', label: 'WhatsApp' },
  );
  assert.deepEqual(e.categorize([{ bucketDisplayName: 'Web-Upload', isPrimary: true }]), { key: 'other', label: 'Web-Upload' });
  assert.deepEqual(e.categorize([]), { key: 'other', label: 'Sonstige' });
});

function media(over = {}) {
  return {
    id: '00000000-0000-4000-8000-000000000001',
    mediaType: 'image',
    mimeType: 'image/jpeg',
    takenAt: '2024-05-01T08:00:00Z',
    takenAtOffsetMin: 120,
    isFavorite: false,
    archivedAt: null,
    trashedAt: null,
    previews: { thumb: true, large: false },
    sources: [{ originalFilename: 'a.jpg', relativePath: 'DCIM/Camera/', isPrimary: true }],
    links: [],
    albumIds: [],
    personIds: [],
    ...over,
  };
}

test('Medien-Einträge und Filter wie die App', () => {
  const e = new RuleEngine(RULES);
  const r = toRec(media(), e);
  assert.equal(r.cat, 'camera');
  assert.equal(r.period, '2024-05');
  assert.ok(matches(r, { kind: 'timeline' }));
  assert.ok(!matches(r, { kind: 'favorites' }));
  const arch = toRec(media({ archivedAt: '2024-06-01T00:00:00Z', isFavorite: true }), e);
  assert.ok(!matches(arch, { kind: 'timeline' }));
  assert.ok(matches(arch, { kind: 'archive' }));
  assert.ok(matches(arch, { kind: 'favorites' }));
  const trashed = toRec(media({ trashedAt: '2024-06-01T00:00:00Z', isFavorite: true, albumIds: ['x'] }), e);
  assert.ok(matches(trashed, { kind: 'trash' }));
  assert.ok(!matches(trashed, { kind: 'favorites' }));
  assert.ok(!matches(trashed, { kind: 'album', key: 'x' }));
  // Proxy-Video (LRV) im Papierkorb: keine eigene Kachel (folgt dem Original), das Original schon
  const proxy = toRec(media({ mediaType: 'video', trashedAt: '2024-06-01T00:00:00Z', links: [{ kind: 'proxy_of', direction: 'out', mediaId: 'insv' }] }), e);
  assert.equal(proxy.proxyOf, 'insv');
  assert.ok(!matches(proxy, { kind: 'trash' }));
  assert.ok(!matches(proxy, { kind: 'timeline' }));
  const original = toRec(media({ mediaType: 'video', trashedAt: '2024-06-01T00:00:00Z', links: [{ kind: 'proxy_of', direction: 'in', mediaId: 'lrv' }] }), e);
  assert.equal(original.proxyOf, null);
  assert.ok(matches(original, { kind: 'trash' }));
  assert.ok(isLinkHidden([{ kind: 'edited_from', direction: 'in', mediaId: 'x' }]));
  assert.ok(!isLinkHidden([{ kind: 'edited_from', direction: 'out', mediaId: 'x' }]));
  const jpeg = toRec(media({ links: [{ kind: 'raw_pair', direction: 'in', mediaId: 'raw' }] }), e);
  assert.equal(jpeg.rawPair, 'raw');
  assert.ok(matches(jpeg, { kind: 'timeline' }));
  const video = toRec(media({ mediaType: 'video' }), e);
  assert.ok(matches(video, { kind: 'videos' }));
  assert.equal(typeForFilename('X.HEIC'), 'image');
  assert.equal(typeForFilename('clip.MOV'), 'video');
  assert.equal(typeForFilename('doc.pdf'), null);
  const a = { lt: 2, id: 'a' };
  const b = { lt: 1, id: 'b' };
  assert.deepEqual([b, a].sort(compareRecs), [a, b]);
});

test('Layout: Abschnitte, Zeilen und Suche', () => {
  const items = [];
  // 3 Tage mit 5, 1 und 7 Einträgen
  for (const [day, n] of [[300, 5], [299, 1], [290, 7]]) {
    for (let i = 0; i < n; i++) items.push({ day, lt: day * DAY_MS + 1000 - i });
  }
  const s = buildSections(items, 'day');
  assert.deepEqual(s.counts, [5, 1, 7]);
  const rows = buildRows(s, { cols: 3, tile: 100, gap: 2, header: 40, top: 10, bottom: 20, headers: true });
  // Kopf + 2 Zeilen, Kopf + 1, Kopf + 3
  assert.equal(rows.length, 9);
  assert.equal(rows.kind[0], ROW_HEADER);
  assert.equal(rows.kind[1], ROW_TILES);
  assert.equal(rows.tops[1], 50);
  assert.equal(rows.total, 10 + 3 * 40 + 6 * 102 + 20);
  assert.equal(rowAt(rows, 0), 0);
  assert.equal(rowAt(rows, 51), 1);
  assert.equal(rowOfItem(rows, 0), 1);
  assert.equal(rowOfItem(rows, 4), 2);
  assert.equal(rowOfItem(rows, 5), 4);
  assert.equal(rowOfItem(rows, 12), 8);
  const m = buildSections(items, 'month');
  assert.equal(m.keys.length, 1);
});
