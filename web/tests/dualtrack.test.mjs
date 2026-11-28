// „Original (volle Qualität)“ (web/js/dualtrack.js): Index suchen, Sample-/Keyframe-Auswahl, Puffergrenzen, Uhr und
// Ton-Synchronisation, Vorprüfung – sowie ein Durchlauf des Players mit Attrappen für WebCodecs. Die Testdatei
// fixtures/two_tracks.mp4 (≈ 10 KB, mit ffmpeg erzeugt) hat zwei H.264-Videospuren (32 × 32, 10 Bilder/s, Keyframe
// alle 4 Bilder, 1 s) und eine AAC-Spur; das moov liegt wie bei Kameras hinter dem mdat.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
  DualTrackError, DualTrackPlayer, MAX_MOOV_BYTES, MediaClock, audioConfig, audioPlacement, avcCodec, checkRange, hevcCodec,
  httpRangeSource, keyframeAtOrBefore, loadMp4box, locateMoov, mayFetch, mergeOrder, parseBoxHeader, parseMovie, planRead,
  offerFullOriginal, precheck, rangeHeader, sampleAtOrBefore, selectFrame, syncDecision, trackSize, trackTable, videoConfig,
  webCodecsAvailable,
} from '../js/dualtrack.js';
import { isMp4Container } from '../js/sphere.js';

const FIXTURE = new Uint8Array(readFileSync(new URL('./fixtures/two_tracks.mp4', import.meta.url)));
/** Wie bei Insta360: proprietärer Anhang ohne Boxstruktur hinter dem moov. */
const WITH_TRAILER = (() => {
  const t = new Uint8Array(FIXTURE.length + 64);
  t.set(FIXTURE);
  t.fill(0xff, FIXTURE.length);
  return t;
})();

const near = (a, b, eps = 1e-6) => assert.ok(Math.abs(a - b) < eps, `${a} ≠ ${b}`);

function memorySource(bytes) {
  const reads = [];
  return {
    size: bytes.length,
    reads,
    async read(start, end) {
      reads.push([start, end]);
      return bytes.slice(start, end);
    },
  };
}

/** Kleine Tabelle wie trackTable: [offset, size, cts, sync] */
function table(rows, dur = 0.1) {
  return trackTable(rows.map(([offset, size, cts, sync]) => ({ offset, size, cts: Math.round(cts * 1000), duration: dur * 1000, is_sync: !!sync })), 1000);
}

test('Box-Kopfzeilen: 32/64 Bit, Größe 0 = bis zum Ende, ungültige Typen', () => {
  const b = new Uint8Array(16);
  const dv = new DataView(b.buffer);
  dv.setUint32(0, 24);
  b.set([0x6d, 0x6f, 0x6f, 0x76], 4); // moov
  assert.deepEqual(parseBoxHeader(b, 100, 1000), { type: 'moov', start: 100, size: 24, header: 8, end: 124 });
  dv.setUint32(0, 1);
  b.set([0x6d, 0x64, 0x61, 0x74], 4); // mdat
  dv.setBigUint64(8, 30n * 1024n ** 3n); // 30 GiB (Insta360)
  assert.deepEqual(parseBoxHeader(b, 0, 40 * 1024 ** 3), { type: 'mdat', start: 0, size: 30 * 1024 ** 3, header: 16, end: 30 * 1024 ** 3 });
  assert.equal(parseBoxHeader(b.subarray(0, 8), 0, 100), null, '64-Bit-Größe ohne die 8 Byte');
  dv.setUint32(0, 0);
  assert.equal(parseBoxHeader(b, 10, 500).end, 500);
  b.set([0, 1, 2, 3], 4);
  assert.equal(parseBoxHeader(b, 0, 100), null, 'Anhang/Datenmüll ist keine Box');
  dv.setUint32(0, 4);
  b.set([0x66, 0x72, 0x65, 0x65], 4);
  assert.equal(parseBoxHeader(b, 0, 100), null, 'kleiner als die Kopfzeile');
});

test('moov hinter dem mdat finden: wenige kleine Abrufe, Anhang dahinter stört nicht', async () => {
  const src = memorySource(WITH_TRAILER);
  const { ftyp, moov } = await locateMoov((s, e) => src.read(s, e), src.size);
  assert.deepEqual([ftyp.start, ftyp.end], [0, 32]);
  assert.equal(moov.type, 'moov');
  assert.equal(moov.end, FIXTURE.length);
  assert.ok(src.reads.every(([s, e]) => e - s <= 16), 'nur Kopfzeilen gelesen');
  assert.equal(src.reads.length, 4); // ftyp, free, mdat, moov
  // ohne moov (abgeschnitten) bzw. riesiger Index → klare Fehler
  const cut = memorySource(FIXTURE.slice(0, 7560));
  await assert.rejects(locateMoov((s, e) => cut.read(s, e), cut.size), (e) => e instanceof DualTrackError && e.code === 'no_moov');
  const huge = new Uint8Array(16);
  new DataView(huge.buffer).setUint32(0, 1);
  huge.set([0x6d, 0x6f, 0x6f, 0x76], 4);
  new DataView(huge.buffer).setBigUint64(8, BigInt(MAX_MOOV_BYTES + 1));
  await assert.rejects(locateMoov(async () => huge, MAX_MOOV_BYTES * 2), (e) => e.code === 'moov_too_large');
});

test('Index mit mp4box.js: Spuren, Sample-Tabellen, genaue Decoder-Konfiguration', async () => {
  const M = await loadMp4box();
  const { file, info } = parseMovie(M, FIXTURE.slice(0, 32), FIXTURE.slice(7560));
  const vids = info.videoTracks.map((t) => t.id);
  assert.deepEqual(vids, [1, 2]);
  const t1 = file.getTrackById(1);
  const tb = trackTable(t1.samples, info.videoTracks[0].timescale);
  assert.equal(tb.n, 10);
  near(tb.duration, 1, 1e-3);
  assert.deepEqual([...tb.sync], [1, 0, 0, 0, 1, 0, 0, 0, 1, 0]);
  near(tb.cts[4], 0.4, 1e-3);
  assert.ok(tb.offsets[0] >= 48 && tb.offsets[9] < 7560, 'Offsets im mdat');
  const cfg = videoConfig(M, t1);
  assert.match(cfg.codec, /^avc1\./);
  assert.equal(cfg.codedWidth, 32);
  assert.equal(cfg.description[0], 1, 'avcC ohne Kopfzeile (configurationVersion = 1)');
  const a = audioConfig(file.getTrackById(info.audioTracks[0].id));
  assert.equal(a.codec, 'mp4a.40.2');
  assert.equal(a.sampleRate, 48000);
  assert.equal(a.numberOfChannels, 1);
  assert.ok(a.description.length >= 2, 'AudioSpecificConfig aus esds');
  assert.throws(() => parseMovie(M, null, new Uint8Array([0, 0, 0, 8, 0x6d, 0x6f, 0x6f, 0x76])), (e) => e.code === 'bad_moov');
});

test('Keyframe vor der Zielzeit, Ton-Sample per binärer Suche', () => {
  const v = table([[0, 10, 0, 1], [10, 5, 0.1, 0], [15, 5, 0.2, 0], [20, 10, 0.3, 1], [30, 5, 0.4, 0]]);
  assert.equal(keyframeAtOrBefore(v, 0.25), 0);
  assert.equal(keyframeAtOrBefore(v, 0.3), 3);
  assert.equal(keyframeAtOrBefore(v, 99), 3);
  assert.equal(keyframeAtOrBefore(v, -1), 0, 'vor dem ersten: erster Keyframe');
  // B-Frames: Anzeigezeiten in Dekodierreihenfolge nicht aufsteigend – gesucht wird trotzdem richtig
  const b = table([[0, 1, 0.0, 1], [1, 1, 0.3, 0], [2, 1, 0.1, 0], [3, 1, 0.4, 1], [4, 1, 0.7, 0], [5, 1, 0.5, 0]]);
  assert.equal(keyframeAtOrBefore(b, 0.45), 3);
  const a = table([[0, 1, 0, 1], [1, 1, 0.021, 1], [2, 1, 0.042, 1], [3, 1, 0.064, 1]], 0.021);
  assert.equal(sampleAtOrBefore(a, 0.05), 2);
  assert.equal(sampleAtOrBefore(a, 0), 0);
  assert.equal(sampleAtOrBefore(a, 5), 3);
});

test('Lesereihenfolge über alle Spuren, Abrufe mit Größengrenze und Lücken', () => {
  // zwei Videospuren und Ton verschachtelt wie im mdat
  const v0 = table([[100, 400, 0, 1], [1100, 400, 0.1, 0]]);
  const v1 = table([[500, 500, 0, 1], [1500, 300, 0.1, 0]]);
  const au = table([[1000, 100, 0, 1], [5_000_000, 100, 0.1, 1]]);
  const order = mergeOrder([v0, v1, au]);
  assert.deepEqual([...order.track], [0, 1, 2, 0, 1, 2]);
  assert.equal(order.pos[1][1], 4);
  assert.deepEqual(planRead(order, [v0, v1, au], 0, { maxBytes: 10_000, maxGap: 1000 }), { start: 100, end: 1800, next: 5 }, 'Lücke zum letzten Ton zu groß');
  assert.deepEqual(planRead(order, [v0, v1, au], 0, { maxBytes: 1000, maxGap: 1000 }), { start: 100, end: 1100, next: 3 });
  // ein einzelnes Sample größer als die Grenze wird allein gelesen
  const big = table([[0, 9000, 0, 1], [9000, 10, 0.1, 0]]);
  assert.deepEqual(planRead(mergeOrder([big]), [big], 0, { maxBytes: 1000 }), { start: 0, end: 9000, next: 1 });
  // Puffergrenze: 64 MB, nur für eine verhungernde Spur bis zum Doppelten
  assert.equal(mayFetch({ bytesAhead: 10, maxAhead: 100 }), true);
  assert.equal(mayFetch({ bytesAhead: 100, maxAhead: 100 }), false);
  assert.equal(mayFetch({ bytesAhead: 150, maxAhead: 100, starving: true }), true);
  assert.equal(mayFetch({ bytesAhead: 200, maxAhead: 100, starving: true }), false);
});

test('Bildauswahl: neuestes fälliges Bild, ältere verwerfen; beide Linsen gemeinsam nach dem Spulen', () => {
  assert.deepEqual(selectFrame([0.1, 0.2, 0.3], 0.25), { take: 1, drop: 1 });
  assert.deepEqual(selectFrame([0.3], 0.25), { take: -1, drop: 0 });
  assert.deepEqual(selectFrame([], 1), { take: -1, drop: 0 });
  // nach dem Spulen: Spur 1 hat noch kein Bild → warten (sonst stünde eine Linse auf dem alten Bild)
  assert.equal(syncDecision([[1.0], []], [null, null], 1.0), null);
  assert.deepEqual(syncDecision([[1.0], [1.0]], [null, null], 1.0), [{ take: 0, drop: 0 }, { take: 0, drop: 0 }]);
  // im Lauf: eine Spur ist schon weiter (ihr Bild noch nicht dran) → nur die andere aktualisieren
  assert.deepEqual(syncDecision([[1.1], [1.2]], [1.0, 1.1], 1.1), [{ take: 0, drop: 0 }, { take: -1, drop: 0 }]);
  assert.equal(syncDecision([[1.3], [1.3]], [1.0, 1.0], 1.1), null);
});

test('Uhr und Ton: Pause/Spulen ohne Sprung, Tonstücke zur richtigen Audio-Zeit', () => {
  let now = 10;
  const c = new MediaClock(() => now);
  c.seek(5);
  assert.equal(c.time(), 5);
  c.play();
  now = 12;
  assert.equal(c.time(), 7);
  c.pause();
  now = 20;
  assert.equal(c.time(), 7, 'steht in der Pause');
  c.play();
  now = 21;
  assert.equal(c.time(), 8);
  near(c.sourceTimeFor(8.5), 21.5);
  // Wechsel auf die Uhr des AudioContext (läuft ab 100): Medienzeit springt nicht
  let ctx = 100;
  c.setSource(() => ctx);
  assert.equal(c.time(), 8);
  ctx = 100.25;
  near(c.time(), 8.25);
  near(c.sourceTimeFor(9), 101);
  // Einplanen: rechtzeitig → genau dann; zu spät → sofort mit Versatz; ganz vorbei → weglassen
  assert.deepEqual(audioPlacement(101, 0.02, 100), { when: 101, offset: 0 });
  const late = audioPlacement(99.99, 0.1, 100);
  near(late.when, 100.005);
  near(late.offset, 0.015);
  assert.equal(audioPlacement(99, 0.1, 100), null);
});

test('Vorprüfung: beide Spuren, Größe je Spur, passende Codec-Stufe; ohne WebCodecs nichts', async () => {
  assert.deepEqual(trackSize(7680, 3840, true), { width: 3840, height: 3840 });
  assert.deepEqual(trackSize(5760, 2880, false), { width: 5760, height: 2880 });
  assert.equal(hevcCodec(3840, 3840), 'hvc1.1.6.L183.B0');
  assert.equal(hevcCodec(1920, 1080), 'hvc1.1.6.L123.B0');
  assert.equal(avcCodec(3840, 3840), 'avc1.64003d');
  assert.equal(avcCodec(1920, 960), 'avc1.640029');
  const asked = [];
  const VD = { isConfigSupported: async (cfg) => { asked.push(cfg); return { supported: cfg.codec.startsWith('hvc1') && cfg.codedWidth <= 4096 }; } };
  assert.equal(await precheck({ codec: 'hevc', width: 7680, height: 3840, twoTracks: true }, VD), true);
  assert.equal(asked.length, 2, 'je Spur geprüft');
  assert.deepEqual(asked[0], { codec: 'hvc1.1.6.L183.B0', codedWidth: 3840, codedHeight: 3840 });
  assert.equal(await precheck({ codec: 'hevc', width: 11520, height: 5760, twoTracks: true }, VD), false, 'zu groß für den Decoder');
  assert.equal(await precheck({ codec: null, width: 7680, height: 3840, twoTracks: true }, VD), true, 'Workspace ohne Codec: HEVC oder H.264');
  assert.equal(await precheck({ codec: 'vp9', width: 100, height: 100 }, VD), false);
  assert.equal(await precheck({ codec: 'hevc' }, { isConfigSupported: async () => { throw new TypeError('x'); } }), false);
  assert.equal(await precheck({ codec: 'hevc' }, undefined), false);
  assert.equal(webCodecsAvailable({}), false);
  // angeboten nur für MP4-Container und nur, wenn <video> das Original nicht kann
  assert.equal(offerFullOriginal({ twoTracks: true, mp4: true, originalPlayable: false }), true);
  assert.equal(offerFullOriginal({ twoTracks: false, mp4: true, originalPlayable: false }), true, 'z. B. HEVC in Firefox');
  assert.equal(offerFullOriginal({ twoTracks: false, mp4: true, originalPlayable: true }), false);
  assert.equal(offerFullOriginal({ twoTracks: true, mp4: false }), false);
  assert.equal(isMp4Container('INSV', ''), true);
  assert.equal(isMp4Container('webm', 'video/mp4'), false, 'Endung zählt');
  assert.equal(isMp4Container('', 'video/quicktime'), true);
});

test('Range-Abrufe: Kopfzeile, nur 206 (200 nur für die ganze Datei), genaue Länge', async () => {
  assert.equal(rangeHeader(100, 200), 'bytes=100-199');
  assert.doesNotThrow(() => checkRange(206, 100, 100, 200, 1000));
  assert.doesNotThrow(() => checkRange(200, 1000, 0, 1000, 1000));
  assert.throws(() => checkRange(200, 1000, 0, 100, 1000), (e) => e.code === 'range', 'Server ignoriert Range');
  assert.throws(() => checkRange(206, 50, 100, 200, 1000), (e) => e.code === 'range');
  const seen = [];
  const src = httpRangeSource(1000, async (headers) => {
    seen.push(headers.Range);
    return new Response(new Uint8Array(10), { status: 206 });
  });
  assert.equal((await src.read(5, 15)).length, 10);
  assert.deepEqual(seen, ['bytes=5-14']);
});

// --- Player mit Attrappen ---------------------------------------------------------------------

function fakeApi({ supported = () => true } = {}) {
  const frames = [];
  class VD {
    static async isConfigSupported(cfg) { return { supported: supported(cfg) }; }
    constructor({ output, error }) {
      this.output = output;
      this.error = error;
      this.state = 'unconfigured';
      this.decodeQueueSize = 0;
    }
    configure() { this.state = 'configured'; }
    decode(chunk) {
      if (!this.seenKey && chunk.type !== 'key') throw new Error('erstes Stück muss ein Keyframe sein');
      this.seenKey = true;
      this.decodeQueueSize++;
      queueMicrotask(() => {
        this.decodeQueueSize--;
        if (this.state !== 'configured') return;
        const f = { timestamp: chunk.timestamp, closed: false, close() { this.closed = true; } };
        frames.push(f);
        this.output(f);
      });
    }
    flush() { return new Promise((r) => setTimeout(r, 0)); }
    close() { this.state = 'closed'; }
  }
  class EVC {
    constructor(init) { Object.assign(this, init); }
  }
  return { api: { VideoDecoder: VD, EncodedVideoChunk: EVC, AudioDecoder: undefined, AudioContext: undefined }, frames };
}

const tick = () => new Promise((r) => setTimeout(r, 0));

/** Wiedergabe treiben wie panoviewer.js: je Schritt takeFrames(), die Uhr läuft in 50-ms-Schritten. */
async function drive(player, clock, steps, dt = 0.05) {
  const shown = [];
  for (let i = 0; i < steps && !player.ended; i++) {
    await tick();
    const fr = player.takeFrames();
    if (fr) {
      shown.push(fr.map((f) => (f ? f.timestamp / 1e6 : null)));
      for (const f of fr) f?.close();
    }
    clock.t += dt;
  }
  return shown;
}

test('Player: beide Linsen synchron von Anfang bis Ende, Ereignisse wie <video>, Speicher frei', async () => {
  const { api, frames } = fakeApi();
  const clock = { t: 0 };
  const src = memorySource(WITH_TRAILER);
  const p = new DualTrackPlayer(src, { tracks: 2, api, now: () => clock.t });
  const events = [];
  for (const ev of ['loadedmetadata', 'durationchange', 'canplay', 'play', 'playing', 'seeked', 'pause', 'ended', 'error']) p.addEventListener(ev, () => events.push(ev));
  await p.load();
  assert.equal(p.tracks, 2);
  near(p.duration, 1, 1e-3);
  assert.equal(p.muted, true, 'ohne Tonspur stumm');
  p.start(0, true);
  const shown = await drive(p, clock, 200);
  assert.equal(p.ended, true);
  const both = shown.filter((s) => s[0] !== null && s[1] !== null);
  assert.equal(both.length, shown.length, 'immer beide Spuren zugleich (gleiche Zeiten in der Datei)');
  assert.deepEqual(shown.map((s) => Math.round(s[0] * 10)), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9]);
  assert.ok(shown.every((s) => s[0] === s[1]));
  assert.deepEqual(events.slice(0, 2), ['loadedmetadata', 'durationchange']);
  assert.ok(events.includes('canplay') && events.includes('playing') && events.at(-1) === 'ended');
  p.destroy();
  assert.ok(frames.every((f) => f.closed), 'alle Bilder geschlossen');
  assert.equal(p.takeFrames(), null);
});

test('Player: Spulen springt zum vorherigen Keyframe beider Spuren, Lesen ab dort', async () => {
  const { api } = fakeApi();
  const clock = { t: 0 };
  const src = memorySource(FIXTURE);
  const p = new DualTrackPlayer(src, { tracks: 2, api, now: () => clock.t });
  await p.load();
  p.start(0.65, false); // Keyframes bei 0, 0,4, 0,8 s
  near(p.currentTime, 0.4, 1e-3);
  await tick();
  await tick();
  const fr = p.takeFrames();
  assert.deepEqual(fr.map((f) => Math.round(f.timestamp / 1e5)), [4, 4]);
  assert.equal(p.paused, true);
  // Regler: Zwischenstellungen werden zusammengefasst, currentTime zeigt sofort das Ziel
  p.currentTime = 0.2;
  p.currentTime = 0.9;
  near(p.currentTime, 0.9);
  await new Promise((r) => setTimeout(r, 150));
  near(p.currentTime, 0.8, 1e-3);
  p.destroy();
});

test('Player: Lesepuffer bleibt in der Grenze, nicht unterstützte Spuren und Fehler werden gemeldet', async () => {
  const { api } = fakeApi();
  const clock = { t: 0 };
  const src = memorySource(FIXTURE);
  const p = new DualTrackPlayer(src, { tracks: 2, api, now: () => clock.t, maxAhead: 1500, chunk: 800 });
  await p.load();
  p.start(0, true);
  await drive(p, clock, 200);
  assert.equal(p.ended, true);
  assert.ok(p.maxBuffered <= 1500 * 2 + 2500, `höchstens Grenze (bzw. das Doppelte) + ein Abruf: ${p.maxBuffered}`);
  assert.ok(src.reads.filter(([s]) => s >= 40 && s < 7560).length > 3, 'mdat in mehreren Stücken gelesen');
  p.destroy();

  const no = new DualTrackPlayer(memorySource(FIXTURE), { tracks: 2, api: fakeApi({ supported: () => false }).api });
  await assert.rejects(no.load(), (e) => e.code === 'unsupported');
  const one = new DualTrackPlayer(memorySource(FIXTURE), { tracks: 2, api: fakeApi({ supported: (c) => c.codedWidth !== 32 }).api });
  await assert.rejects(one.load(), (e) => e.code === 'unsupported' && /32 × 32/.test(e.message));

  // Lesefehler mitten im Abspielen → error (die Ansicht nimmt dann die Abspielversion)
  let fail = false;
  const flaky = { size: FIXTURE.length, async read(s, e) { if (fail) { const err = new Error('weg'); err.status = 404; throw err; } return FIXTURE.slice(s, e); } };
  const q = new DualTrackPlayer(flaky, { tracks: 2, api, now: () => clock.t, chunk: 500 });
  await q.load();
  let errored = false;
  q.addEventListener('error', () => { errored = true; });
  fail = true;
  q.start(0, true);
  await drive(q, clock, 20);
  assert.equal(errored, true);
  assert.equal(q.error.message, 'weg');
  q.destroy();
});
