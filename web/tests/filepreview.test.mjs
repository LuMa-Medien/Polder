// Tests: Vorschauen für Dateien (Dateien-Bereich und Workspaces) – Entscheidung Vorschau/Viewer-Art je `preview`,
// Bildquellen (large/Original), 360°-Quellen, Kennzeichnung, Drosselung der Vorschaubilder und der Zugriff über
// den Workspace-Link (reine Logik, ohne Browser).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { ApiError } from '../js/api.js';
import { ORIGINAL_DISPLAY_MAX_BYTES } from '../js/config.js';
import {
  browserCanPlay, browserImageType, hasThumb, imageSources, isViewable, nodePreview, pauseAfter429, previewBadges, previewFacts,
  previewKey, sourceProjection, THUMB_LIMITS, versionQuery, viewerPlan,
} from '../js/filepreview.js';
import { NodeThumbs } from '../js/nodethumbs.js';
import { WorkspaceClient } from '../js/wsclient.js';

const UUID = '12345678-1234-4234-8234-123456789abc';
const TOKEN = `lws_${'A'.repeat(20)}${'b_-'.repeat(7)}12`;

const P = (o = {}) => ({ thumb: true, large: true, width: 4000, height: 3000, durationMs: null, projection: null, projectionParams: null, videoCodec: null, ...o });
const file = (name, preview = P(), extra = {}) => ({ id: UUID, kind: 'file', name, size: 1000, mimeType: 'application/octet-stream', versionId: 'v1', preview, ...extra });

test('preview wird geprüft: Ordner, fehlend, unbekannte Projektion, falsche Typen', () => {
  assert.equal(nodePreview({ kind: 'folder', name: 'x', preview: P() }), null);
  assert.equal(nodePreview(file('a.jpg', null)), null);
  const old = file('a.jpg');
  delete old.preview;
  assert.equal(nodePreview(old), null, 'alter Server ohne preview');
  const p = nodePreview(file('a.jpg', P({ thumb: 'ja', large: 1, width: -3, durationMs: 'x', projection: 'cubemap', projectionParams: { yawDeg: 3 } })));
  assert.equal(p.thumb, false, 'nur true zählt');
  assert.equal(p.large, false);
  assert.equal(p.width, null);
  assert.equal(p.durationMs, null);
  assert.equal(p.projection, null, 'unbekannte Projektion → normale Darstellung');
  assert.deepEqual(p.projectionParams, {});
  const q = nodePreview(file('a.insp', P({ projection: 'dual_fisheye', projectionParams: [1, 2] })));
  assert.deepEqual(q.projectionParams, {}, 'Parameter müssen ein Objekt sein');
});

test('Vorschaubild nur bei preview.thumb = true (nicht auf Verdacht, kein Abschalten nach 404)', () => {
  assert.equal(hasThumb(file('a.jpg')), true);
  assert.equal(hasThumb(file('a.jpg', P({ thumb: false }))), false, 'Erzeugung steht noch aus');
  assert.equal(hasThumb(file('a.jpg', null)), false);
  assert.equal(hasThumb(file('Rechnung.pdf', null)), false);
  assert.equal(hasThumb({ kind: 'folder', name: 'Bilder' }), false);
});

test('Schlüssel und Version: neue Version → neues Bild; Workspaces ohne versionId nach Änderungszeit', () => {
  assert.equal(previewKey(file('a.jpg')), `${UUID}:v1`);
  assert.equal(previewKey({ id: UUID, modifiedAt: '2024-01-01T00:00:00Z' }), `${UUID}:2024-01-01T00:00:00Z`);
  assert.equal(versionQuery(file('a.jpg')), '?version=v1');
  assert.equal(versionQuery({ id: UUID }), '');
  assert.equal(versionQuery({ versionId: 'a&b=c' }), '?version=a%26b%3Dc');
});

test('Bilder: zuerst large, das Original nur, wenn der Browser es kann (nie RAW/HEIC/TIFF/SVG)', () => {
  assert.deepEqual(imageSources(file('a.jpg')).map((s) => s.variant), ['large', 'original']);
  assert.deepEqual(imageSources(file('a.jpg', P(), { size: ORIGINAL_DISPLAY_MAX_BYTES + 1 })).map((s) => s.variant), ['large'], 'riesiges Original nicht zusätzlich');
  assert.deepEqual(imageSources(file('a.jpg', P({ large: false }), { size: ORIGINAL_DISPLAY_MAX_BYTES + 1 })).map((s) => s.variant), ['original'], 'ohne large: Original');
  assert.deepEqual(imageSources(file('a.jpg', null)).map((s) => s.variant), ['original']);
  for (const raw of ['IMG.DNG', 'a.cr3', 'a.nef', 'a.arw', 'a.HEIC', 'a.heif', 'a.tif']) {
    assert.deepEqual(imageSources(file(raw)).map((s) => s.variant), ['large'], `${raw}: nur large`);
    assert.deepEqual(imageSources(file(raw, P({ large: false }))), [], `${raw}: ohne large keine Quelle`);
  }
  assert.equal(imageSources(file('a.png')).find((s) => s.variant === 'original').type, 'image/png');
});

test('Typ des Originals allein aus der Endung (nie aus dem Upload-MIME-Typ)', () => {
  assert.equal(browserImageType(file('x.png', null, { mimeType: 'text/html' })), 'image/png');
  assert.equal(browserImageType(file('x.html', null, { mimeType: 'image/png' })), null);
  assert.equal(browserImageType(file('logo.svg', null, { mimeType: 'image/svg+xml' })), null);
  assert.equal(browserImageType(file('IMG_1.insp')), 'image/jpeg', 'Insta360-Foto ist ein JPEG');
  // HTML mit Bild-Typ: nur die (vom Server erzeugte) große Vorschau, nie der Inhalt
  assert.deepEqual(viewerPlan(file('x.html', P(), { mimeType: 'image/png' })).sources.map((s) => s.variant), ['large']);
  assert.equal(viewerPlan(file('logo.svg', null, { mimeType: 'image/svg+xml' })), null);
});

test('Viewer-Art je Datei: Bild, Video, 360°, nichts', () => {
  assert.equal(viewerPlan(file('a.jpg')).kind, 'image');
  assert.equal(viewerPlan(file('IMG.DNG', P({ large: false }))).kind, 'image', 'Vorschaubild mit Hinweis, große Vorschau folgt');
  assert.equal(viewerPlan(file('IMG.DNG', null)), null, 'RAW ohne Vorschau → herunterladen');
  assert.equal(viewerPlan(file('Rechnung.pdf', null, { mimeType: 'application/pdf' })), null);
  assert.equal(viewerPlan(file('notizen.txt', null)), null);
  assert.equal(viewerPlan({ kind: 'folder', name: 'Bilder' }), null);
  assert.equal(isViewable(file('a.jpg', null)), true, 'darstellbares Bild auch ohne Server-Vorschau');

  const v = viewerPlan(file('clip.mp4', P({ durationMs: 65_000 })));
  assert.equal(v.kind, 'video');
  assert.equal(v.playable, true);
  assert.equal(v.still, true);
  const avi = viewerPlan(file('alt.avi', P({ durationMs: 1000 })));
  assert.equal(avi.kind, 'video');
  assert.equal(avi.playable, false, 'AVI: Standbild und Hinweis statt Abspielversuch');
  assert.equal(viewerPlan(file('alt.avi', null)), null, 'nicht abspielbar und ohne Vorschau → herunterladen');
  assert.equal(viewerPlan(file('x', null, { mimeType: 'video/webm' })).kind, 'video', 'Video am MIME-Typ erkannt');
  assert.equal(viewerPlan(file('Aufnahme', P({ durationMs: 3000 }))).kind, 'video', 'Laufzeit in der Vorschau = Video');
  assert.equal(browserCanPlay(file('x', null, { mimeType: 'video/quicktime' })), true);
  assert.equal(browserCanPlay(file('a.wmv')), false);
});

test('360°-Fotos: large ist schon equirektangular umgerechnet, das Original bleibt Dual-Fisheye', () => {
  const params = { fovDeg: 200, yawDeg: 10, layout: 'side_by_side' };
  const plan = viewerPlan(file('IMG_1.insp', P({ projection: 'dual_fisheye', projectionParams: params })));
  assert.equal(plan.kind, 'pano-image');
  assert.deepEqual(plan.sources[0], { variant: 'large', projection: 'equirectangular', params: {} });
  assert.deepEqual(plan.sources[1], { variant: 'original', type: 'image/jpeg', projection: 'dual_fisheye', params });
  const eq = { stereo: 'top_bottom', yawDeg: 5 };
  const pano = viewerPlan(file('pano.jpg', P({ projection: 'equirectangular', projectionParams: eq })));
  assert.deepEqual(pano.sources[0], { variant: 'large', projection: 'equirectangular', params: eq }, 'Equirect-Vorschau ist nur verkleinert');
  assert.deepEqual(sourceProjection('large', null, { yawDeg: 1 }), { projection: null, params: {} });
  // HEIC/RAW-360°: nur large
  assert.deepEqual(viewerPlan(file('p.heic', P({ projection: 'equirectangular', projectionParams: {} }))).sources.map((s) => s.variant), ['large']);
});

test('360°-Videos: Original als Quelle; getrennte Linsenspuren → keine Quelle, Hinweis', () => {
  const p = P({ durationMs: 10_000, width: 5760, height: 2880, projection: 'dual_fisheye', projectionParams: { layout: 'side_by_side', fovDeg: 190 }, videoCodec: 'hevc' });
  const plan = viewerPlan(file('VID_1.insv', p));
  assert.equal(plan.kind, 'pano-video');
  assert.equal(plan.twoTracks, false);
  assert.equal(plan.mp4, true);
  assert.deepEqual(plan.candidates, [{
    kind: 'original', key: `original:${UUID}`, label: 'Original', id: UUID, playbackId: null, codec: 'hevc', width: 5760, height: 2880, size: 1000,
    projection: 'dual_fisheye', params: { layout: 'side_by_side', fovDeg: 190 },
  }]);
  const two = viewerPlan(file('VID_2.insv', { ...p, projectionParams: { layout: 'two_tracks' } }));
  assert.equal(two.kind, 'pano-video');
  assert.equal(two.twoTracks, true);
  assert.deepEqual(two.candidates, []);
  // Workspace-Einträge haben kein videoCodec
  const ws = viewerPlan({ id: UUID, kind: 'file', name: 'LRV_1.lrv', size: 9, mimeType: 'video/mp4', preview: { ...p, videoCodec: undefined } });
  assert.equal(ws.candidates[0].codec, null);
  assert.equal(viewerPlan(file('VID.mp4', { ...p, projection: 'fisheye_v2' })).kind, 'video', 'unbekannte Projektion → normales Video');
});

test('360°-Abspielversionen: LRV vor der vom PC erzeugten, dann das Original; two_tracks nie als <video>', () => {
  const LRV = '22222222-2222-4222-8222-222222222222';
  const GEN = '33333333-3333-4333-8333-333333333333';
  const side = { layout: 'side_by_side', fovDeg: 190 };
  const playback = [
    { source: 'generated', id: GEN, mimeType: 'video/mp4', size: 900, width: 2880, height: 1440, videoCodec: 'h264', projection: 'dual_fisheye', projectionParams: side },
    { source: 'lrv', id: LRV, mimeType: 'video/mp4', size: 500, width: 1920, height: 960, videoCodec: 'h264', projection: 'dual_fisheye', projectionParams: side },
    { source: 'lrv', id: 'x', projection: 'dual_fisheye', projectionParams: { layout: 'two_tracks' } }, // unbrauchbar
    { source: 'proxy_v9', id: 'y', projection: 'dual_fisheye' }, // unbekannte Art
    { source: 'generated', id: '', projection: 'dual_fisheye' }, // ohne ID
  ];
  const p = P({ durationMs: 10_000, width: 7680, height: 3840, projection: 'dual_fisheye', projectionParams: { layout: 'two_tracks', fovDeg: 190 }, videoCodec: 'hevc', playback });
  const plan = viewerPlan(file('VID_20250301_101500_00_008.insv', p));
  assert.deepEqual(plan.candidates.map((c) => [c.kind, c.playbackId, c.label]), [
    ['lrv', LRV, 'Playback version (LRV)'], ['generated', GEN, 'Playback version (PC)'],
  ]);
  assert.deepEqual(plan.candidates[0].params, side);
  assert.equal(plan.twoTracks, true);
  assert.deepEqual([plan.codec, plan.width, plan.height], ['hevc', 7680, 3840], 'Angaben für die Vorprüfung (WebCodecs)');
  // side_by_side-Original kommt nach den Abspielversionen
  const sbs = viewerPlan(file('VID_1.insv', { ...p, projectionParams: side }));
  assert.deepEqual(sbs.candidates.map((c) => c.kind), ['lrv', 'generated', 'original']);
  // Format, das der Browser nicht kann, aber mit Abspielversion → trotzdem ansehbar
  const odd = viewerPlan(file('clip.xyz', { ...p, thumb: false, large: false, projectionParams: side }));
  assert.deepEqual(odd.candidates.map((c) => c.kind), ['lrv', 'generated']);
  assert.equal(odd.playable, false);
  assert.equal(odd.mp4, false);
  // nur Dateien mit Projektion haben Abspielversionen
  assert.deepEqual(nodePreview(file('a.mp4', P({ durationMs: 1, playback }))).playback, []);
});

test('Kennzeichnung: Video mit Dauer, 360°', () => {
  assert.deepEqual(previewBadges(file('clip.mp4', P({ durationMs: 65_000 }))), { video: true, duration: '1:05', pano: false });
  assert.deepEqual(previewBadges(file('clip.mov', null)), { video: true, duration: null, pano: false });
  assert.deepEqual(previewBadges(file('VID.insv', P({ durationMs: 3_600_000, projection: 'dual_fisheye' }))), { video: true, duration: '1:00:00', pano: true });
  assert.deepEqual(previewBadges(file('pano.jpg', P({ projection: 'equirectangular' }))), { video: false, duration: null, pano: true });
  assert.deepEqual(previewBadges(file('a.jpg')), { video: false, duration: null, pano: false });
  assert.deepEqual(previewBadges({ kind: 'folder', name: 'Videos.mp4' }), { video: false, duration: null, pano: false });
  assert.deepEqual(previewFacts(file('VID.insv', P({ width: 5760, height: 2880, durationMs: 5000, projection: 'dual_fisheye' }))), ['5760 × 2880', '0:05', '360° (Dual-Fisheye)']);
});

test('Drosselung: Workspace-Vorschaubilder zügig, aber unter der nginx-Zone der Vorschaubilder (20/s, Spitze 100)', () => {
  const ws = THUMB_LIMITS.workspace;
  assert.deepEqual(ws, { rate: 12, burst: 60, concurrency: 6 });
  assert.ok(ws.rate <= 20 * 0.75, 'dauerhaft mit Luft für große Vorschauen, Downloads und Uploads');
  assert.ok(ws.burst <= 100 * 0.75, 'Spitze unter der von nginx');
  assert.ok(ws.rate >= 10 && ws.burst >= 50, 'eine Ordneransicht (≈ 60 sichtbare Bilder) sofort, nicht eins pro Sekunde');
  assert.ok(THUMB_LIMITS.files.rate <= 10 && THUMB_LIMITS.files.concurrency <= 4, 'Dateien wie die Mediathek');
  assert.equal(pauseAfter429(20), 20_000);
  assert.equal(pauseAfter429(null), 10_000);
  assert.equal(pauseAfter429(null, 'workspace'), 30_000);
  assert.equal(pauseAfter429(3600, 'workspace'), 120_000, 'höchstens 2 min');
});

/** Antwort nach Bedarf freigeben, um die Parallelität zu beobachten. */
function controlledFetch() {
  const calls = [];
  let running = 0;
  let peak = 0;
  const fetchThumb = (node, signal) => new Promise((resolve, reject) => {
    running++;
    peak = Math.max(peak, running);
    const entry = { node, signal, resolve: (b) => { running--; resolve(b); }, reject: (e) => { running--; reject(e); } };
    signal.addEventListener('abort', () => entry.reject(new DOMException('Abgebrochen', 'AbortError')), { once: true });
    calls.push(entry);
  });
  return { calls, fetchThumb, peak: () => peak };
}

const tick = () => new Promise((r) => setTimeout(r, 15));
const node = (i, preview = P()) => ({ id: `${UUID.slice(0, -2)}${String(i).padStart(2, '0')}`, kind: 'file', name: `${i}.jpg`, versionId: 'v', preview });

test('NodeThumbs: nur mit preview.thumb, gedrosselt parallel, gemeinsame Anfrage, Zwischenspeicher', async () => {
  const f = controlledFetch();
  const t = new NodeThumbs({ fetchThumb: f.fetchThumb, limiter: { rate: 1000, burst: 100, concurrency: 2 } });
  const nodes = [1, 2, 3, 4, 5].map((i) => node(i));
  assert.equal(await t.load(node(9, P({ thumb: false }))), null);
  assert.equal(await t.load(node(8, null)), null);
  const pending = nodes.map((n) => t.load(n));
  const again = t.load(nodes[0]);
  await tick();
  assert.equal(f.calls.length, 2, 'höchstens zwei gleichzeitig');
  while (f.calls.some((c) => !c.done)) {
    for (const c of f.calls.filter((x) => !x.done)) {
      c.done = true;
      c.resolve(new Blob([new Uint8Array([1, 2, 3])], { type: 'text/html' }));
    }
    await tick();
  }
  const urls = await Promise.all(pending);
  assert.equal(f.calls.length, 5, 'jede Datei einmal');
  assert.equal(f.peak(), 2);
  assert.ok(urls.every((u) => typeof u === 'string' && u.startsWith('blob:')));
  assert.equal(await again, urls[0], 'gleichzeitige Aufrufe teilen sich die Anfrage');
  assert.equal(t.get(nodes[0]), urls[0]);
  assert.equal(await t.load(nodes[0]), urls[0], 'aus dem Zwischenspeicher, ohne neue Anfrage');
  assert.equal(f.calls.length, 5);
  assert.equal(t.get({ ...nodes[0], versionId: 'neu' }), null, 'neue Version → neues Bild');
  t.clear();
  assert.equal(t.get(nodes[0]), null);
  assert.equal(t.bytes, 0);
});

test('NodeThumbs: 404 merkt sich die Datei, 429 pausiert, Abbruch verwirft Wartendes', async () => {
  const f = controlledFetch();
  const t = new NodeThumbs({ fetchThumb: f.fetchThumb, area: 'workspace', limiter: { rate: 1000, burst: 100, concurrency: 3 } });
  const a = node(1);
  const b = node(2);
  const c = node(3);
  const d = node(4);
  const pa = t.load(a);
  const pb = t.load(b);
  const pc = t.load(c);
  const pd = t.load(d);
  await tick();
  assert.equal(f.calls.length, 3, 'd wartet');
  f.calls[0].reject(new ApiError(404, 'not_found', 'Nicht gefunden'));
  const e429 = new ApiError(429, 'rate_limited', 'zu viele');
  e429.retryAfter = 1;
  f.calls[1].reject(e429);
  // aus dem Bild gescrollt: d (wartet) wird verworfen, c (läuft schon) darf fertig werden
  t.cancel(d);
  t.cancel(c);
  assert.equal(await pa, null);
  assert.equal(await pb, null);
  assert.equal(await pd, null);
  assert.equal(f.calls[2].signal.aborted, false, 'laufende Anfrage nicht abgebrochen');
  f.calls[2].resolve(new Blob([new Uint8Array([1, 2])]));
  const urlC = await pc;
  assert.ok(urlC?.startsWith('blob:'));
  assert.equal(t.get(c), urlC, 'beim Zurückscrollen aus dem Zwischenspeicher');
  assert.equal(t.wants(a), false, 'nach 404 nicht erneut fragen');
  assert.equal(t.wants(b), true, '429 ist kein „fehlt“');
  assert.equal(t.wants(d), true, 'abgebrochen ist kein „fehlt“');
  assert.ok(t.limiter.pausedUntil > performance.now() + 500, 'Pause nach Retry-After');
  assert.equal(await t.load(a), null);
  await tick();
  assert.equal(f.calls.length, 3, 'verworfene Anfrage wird nicht nachgeholt');
  // Ordnerwechsel: auch Laufendes abbrechen
  const pe = t.load(node(5));
  t.limiter.pausedUntil = 0;
  t.limiter.pump();
  await tick();
  assert.equal(f.calls.length, 4);
  t.cancelAll();
  assert.equal(await pe, null);
  assert.equal(f.calls[3].signal.aborted, true);
  t.clear();
});

test('NodeThumbs: Byte-Budget verdrängt die ältesten, aber keine angezeigten', async () => {
  const t = new NodeThumbs({ fetchThumb: async () => new Blob([new Uint8Array(400)]), maxBytes: 1000, limiter: { rate: 1000, burst: 100, concurrency: 4 } });
  const [a, b, c] = [node(1), node(2), node(3)];
  t.pin(a);
  await t.load(a);
  await t.load(b);
  await t.load(c);
  assert.ok(t.get(a), 'angezeigt: bleibt');
  assert.equal(t.get(b), null, 'ältestes nicht angezeigtes fällt heraus');
  assert.ok(t.get(c));
  assert.ok(t.bytes <= 1000);
  t.clear();
});

test('Workspace: Vorschauen mit Header-Token, nie mit Token in der Adresse', async () => {
  const realFetch = globalThis.fetch;
  const calls = [];
  try {
    globalThis.fetch = async (url, init) => {
      calls.push({ url, init });
      if (url.includes('/large')) return new Response(new Uint8Array([82, 73, 70, 70]), { status: 200, headers: { 'Content-Type': 'image/webp' } });
      return new Response(JSON.stringify({ error: { code: 'not_found', message: 'Nicht gefunden' } }), { status: 404, headers: { 'Content-Type': 'application/json' } });
    };
    const c = new WorkspaceClient(TOKEN, { storage: null, origin: 'https://cloud.test' });
    const blob = await c.large(UUID);
    assert.equal(blob.size, 4);
    await assert.rejects(c.thumb(UUID), (e) => e.status === 404, '404 wird gemeldet, nicht still alle Vorschauen abgeschaltet');
    await assert.rejects(c.thumb(UUID), (e) => e.status === 404, 'und beim nächsten Mal wieder gefragt');
    await assert.rejects(c.preview(UUID, '../content'), (e) => e.status === 404);
    await assert.rejects(c.large('../../files'), (e) => e.status === 404);
    assert.deepEqual(calls.map((x) => x.url), [`/api/v1/public/workspace/nodes/${UUID}/large`, `/api/v1/public/workspace/nodes/${UUID}/thumb`, `/api/v1/public/workspace/nodes/${UUID}/thumb`]);
    for (const { url, init } of calls) {
      assert.ok(!url.includes(TOKEN), url);
      assert.equal(init.headers['X-Workspace-Token'], TOKEN);
      assert.equal(init.headers.Authorization, undefined);
      assert.equal(init.credentials, 'omit');
    }
  } finally {
    globalThis.fetch = realFetch;
  }
});

test('Workspace: Abspielversion über die signierte Adresse mit playbackId, Original per Range (neue Adresse nach 403)', async () => {
  const PID = '44444444-4444-4444-8444-444444444444';
  const realFetch = globalThis.fetch;
  const calls = [];
  let n = 0;
  try {
    globalThis.fetch = async (url, init) => {
      calls.push({ url, init });
      return new Response(JSON.stringify({ url: `/api/v1/public/workspace/dl/sig${++n}`, expiresAt: 'x' }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    };
    const c = new WorkspaceClient(TOKEN, { storage: null, origin: 'https://cloud.test' });
    assert.equal(await c.downloadUrl(UUID, PID), '/api/v1/public/workspace/dl/sig1');
    assert.equal(calls[0].url, `/api/v1/public/workspace/nodes/${UUID}/download`);
    assert.deepEqual(JSON.parse(calls[0].init.body), { playbackId: PID });
    await c.downloadUrl(UUID);
    assert.equal(calls[1].init.body, undefined, 'ohne playbackId wie bisher');
    await assert.rejects(c.downloadUrl(UUID, '../x'), (e) => e.status === 404);
    assert.equal(calls.length, 2, 'ungültige ID wird nicht angefragt');

    // Range über die signierte Adresse: ohne Token-Header; 403 (abgelaufen) → einmal neue Adresse
    const ranged = [];
    let deny = true;
    const src = c.rangeSource(UUID, 1000, async (url, init) => {
      ranged.push({ url, init });
      if (deny) {
        deny = false;
        return new Response('', { status: 403 });
      }
      return new Response(new Uint8Array(10), { status: 206 });
    });
    assert.equal((await src.read(0, 10)).length, 10);
    assert.deepEqual(ranged.map((r) => r.url), ['/api/v1/public/workspace/dl/sig3', '/api/v1/public/workspace/dl/sig4']);
    for (const { init } of ranged) {
      assert.equal(init.headers.Range, 'bytes=0-9');
      assert.equal(init.headers['X-Workspace-Token'], undefined);
      assert.equal(init.credentials, 'omit');
    }
    // zweimal verweigert → Fehler (keine Schleife)
    const bad = c.rangeSource(UUID, 1000, async () => new Response('', { status: 404 }));
    await assert.rejects(bad.read(0, 10), (e) => e.status === 404);
  } finally {
    globalThis.fetch = realFetch;
  }
});
