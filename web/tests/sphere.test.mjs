// 360°-Mathematik und Quellenwahl (web/js/sphere.js). Die Abbildungen entsprechen ffmpeg v360 (gegengeprüft mit
// einem Koordinaten-Testbild, Abweichung < 0,4 % der Bildbreite; Konzept: docs/KONZEPT-360.md).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
  apply3, contentType, displayAspect, displayLabel, displayUniforms, dragView, equirectDir, equirectUv, fisheyeUv, fitScale,
  flatSample, frontWeight, normalizeDisplay, paramRotation, pickSource, playbackCandidates, rawSample, readDisplayPref,
  sampleFor, screenRay, textureSize, toColumnMajor, uniformsFor, viewRotation, wrapAngle, writeDisplayPref, DISPLAY_KEY,
  DISPLAY_MODES, FOV_DEFAULT, PITCH_LIMIT,
} from '../js/sphere.js';
import { CAMERA_360_EXT, isLinkHidden, toRec, typeForFilename } from '../js/media.js';

const near = (a, b, eps = 1e-9) => assert.ok(Math.abs(a - b) < eps, `${a} ≠ ${b}`);
const nearV = (a, b, eps = 1e-9) => a.forEach((x, i) => near(x, b[i], eps));

test('Drehungen: ffmpeg-Reihenfolge ypr, rechtshändig, orthonormal', () => {
  nearV(apply3(paramRotation({ rollDeg: 180 }), [1, 0, 0]), [-1, 0, 0]);
  nearV(apply3(paramRotation({ yawDeg: 90 }), [0, 0, 1]), [1, 0, 0]);
  nearV(apply3(paramRotation({ pitchDeg: 90 }), [0, 0, 1]), [0, -1, 0]); // y nach unten: positives Nicken = nach oben
  const m = paramRotation({ yawDeg: 33, pitchDeg: -12, rollDeg: 71 });
  for (const v of [[1, 0, 0], [0, 1, 0], [0, 0, 1]]) near(Math.hypot(...apply3(m, v)), 1, 1e-12);
  // Blickrichtung: Gieren nach rechts, Nicken nach oben
  nearV(apply3(viewRotation(Math.PI / 2, 0), [0, 0, 1]), [1, 0, 0]);
  nearV(apply3(viewRotation(0, Math.PI / 2), [0, 0, 1]), [0, -1, 0]);
  assert.deepEqual(toColumnMajor([1, 2, 3, 4, 5, 6, 7, 8, 9]), [1, 4, 7, 2, 5, 8, 3, 6, 9]);
});

test('Equirektangular: Mitte, Pole, Seiten, Ausschnitt und Stereo', () => {
  nearV(equirectUv([0, 0, 1]), [0.5, 0.5]);
  nearV(equirectUv([0, -1, 0]), [0.5, 0]); // oben
  nearV(equirectUv([1, 0, 0]), [0.75, 0.5]);
  nearV(sampleFor([0, 0, 1], 'equirectangular', { stereo: 'top_bottom' })[0].uv, [0.5, 0.25]);
  const crop = { fullWidth: 8000, fullHeight: 4000, left: 2000, top: 1000, width: 4000, height: 2000 };
  nearV(sampleFor([0, 0, 1], 'equirectangular', { crop })[0].uv, [0.5, 0.5]);
  assert.deepEqual(sampleFor([0, 0, -1], 'equirectangular', { crop }), []); // außerhalb des Ausschnitts
});

test('Dual-Fisheye: rechte Hälfte vorn, linke hinten, weiche Naht', () => {
  const p = { fovDeg: 190 };
  nearV(sampleFor([0, 0, 1], 'dual_fisheye', p)[0].uv, [0.75, 0.5]);
  nearV(sampleFor([0, 0, -1], 'dual_fisheye', p)[0].uv, [0.25, 0.5]);
  // genau zur Seite: beide Linsen je zur Hälfte, gespiegelt
  const side = sampleFor([1, 0, 0], 'dual_fisheye', p);
  assert.equal(side.length, 2);
  near(side[0].w, 0.5);
  near(side[1].w, 0.5);
  const r = 0.5 / (190 / 360);
  nearV(side[0].uv, [0.5 + (r * 0.5 + 0.5) * 0.5, 0.5]);
  nearV(side[1].uv, [0.5 * (1 - (r * 0.5 + 0.5)), 0.5]);
  // außerhalb der Naht nur eine Linse
  const a = 80 * Math.PI / 180;
  assert.equal(sampleFor([Math.sin(a), 0, Math.cos(a)], 'dual_fisheye', p).length, 1);
  near(frontWeight([0, 0, 1], 190 * Math.PI / 180), 1);
  near(frontWeight([0, 0, -1], 190 * Math.PI / 180), 0);
  // Kreisrand: außerhalb des Sichtfelds keine Probe aus dieser Linse
  assert.equal(fisheyeUv([0, 0, -1], 190 * Math.PI / 180, true), null);
  // 180° ohne Überlappung: harte Kante, nie NaN
  const s = sampleFor([1, 0, 0], 'dual_fisheye', { fovDeg: 180 });
  assert.ok(s.length >= 1 && s.every((x) => Number.isFinite(x.uv[0]) && Number.isFinite(x.uv[1])));
  // Rollen um 180° dreht das Bild in beiden Linsen
  nearV(sampleFor([0, -0.5, Math.sqrt(0.75)], 'dual_fisheye', { fovDeg: 190, rollDeg: 180 })[0].uv,
    sampleFor([0, 0.5, Math.sqrt(0.75)], 'dual_fisheye', { fovDeg: 190 })[0].uv);
});

test('Bildschirmstrahl, kleiner Planet und Bedienung', () => {
  nearV(screenRay(0, 0, FOV_DEFAULT, 1.5), [0, 0, 1]);
  const top = screenRay(0, 1, Math.PI / 2, 1);
  assert.ok(top[1] < 0); // oben auf dem Schirm = y negativ (nach oben)
  nearV(screenRay(0, 0, 1, 1, true), [0, 0, 1]);
  near(Math.hypot(...screenRay(0.7, -0.3, 1.2, 1.6, true)), 1, 1e-12);
  const v = dragView({ yaw: 0, pitch: 0, fov: 1 }, 100, 0, 1000);
  near(v.yaw, -0.1);
  assert.equal(dragView({ yaw: 0, pitch: 1.5, fov: 1 }, 0, 10_000, 100).pitch, PITCH_LIMIT);
  near(Math.abs(wrapAngle(3 * Math.PI)), Math.PI, 1e-9);
  near(wrapAngle(-0.5), -0.5);
  assert.deepEqual(textureSize(11904, 5952, 8192), [8192, 4096]);
  assert.deepEqual(textureSize(2000, 1000, 8192), [2000, 1000]);
  const u = uniformsFor('dual_fisheye', { fovDeg: 200 });
  assert.equal(u.mode, 1);
  near(u.lensFov, 200 * Math.PI / 180);
  assert.deepEqual(uniformsFor('equirectangular', { stereo: 'top_bottom' }).stereo, [1, 0.5]);
});

test('Quellenwahl: Abspielversionen (LRV, vom PC) vor dem Original, getrennte Linsenspuren nie direkt', async () => {
  const base = { id: 'o', pano: 'dual_fisheye', codec: 'hevc', w: 7680, h: 3840, size: 30e9 };
  const proxy = { source: 'proxy', mediaId: 'p', videoCodec: 'h264', width: 1920, height: 960, size: 5e8, projection: 'dual_fisheye', projectionParams: { layout: 'side_by_side' } };
  const gen = { source: 'generated', id: 'g', mediaId: 'o', videoCodec: 'h264', width: 2880, height: 1440, projection: 'dual_fisheye', projectionParams: { layout: 'side_by_side' } };
  const side = playbackCandidates({ ...base, panoParams: { layout: 'side_by_side' }, playback: [gen, proxy] });
  assert.deepEqual(side.map((c) => [c.kind, c.id, c.path]), [
    ['lrv', 'p', '/api/v1/media/p/original'],
    ['generated', 'g', '/api/v1/media/o/playback/g'],
    ['original', 'o', '/api/v1/media/o/original'],
  ]);
  assert.deepEqual(side.map((c) => c.label), ['Playback version (LRV)', 'Playback version (PC)', 'Original']);
  const two = playbackCandidates({ ...base, panoParams: { layout: 'two_tracks' }, playback: [proxy] });
  assert.deepEqual(two.map((c) => c.id), ['p']);
  assert.deepEqual(playbackCandidates({ ...base, panoParams: { layout: 'two_tracks' } }), []);
  assert.deepEqual(playbackCandidates({ ...base, panoParams: {}, playback: [{ ...proxy, projection: null }, { ...gen, projectionParams: { layout: 'two_tracks' } }] }).map((c) => c.kind), ['original']);

  const caps = { hevc: { supported: true, smooth: false }, h264: { supported: true, smooth: true } };
  const orig = side.find((c) => c.kind === 'original');
  const lrv = side[0];
  assert.equal((await pickSource([orig, lrv], async (c) => caps[c.codec])).source.id, 'p');
  assert.equal((await pickSource([orig, lrv], async (c) => ({ supported: c.codec === 'hevc', smooth: false }))).source.id, 'o');
  assert.equal(await pickSource([orig, lrv], async () => ({ supported: false, smooth: false })), null);
  assert.equal(await pickSource([orig, lrv], async () => { throw new Error('x'); }), null);
  // größer als die Texturgrenze → übersprungen
  assert.equal((await pickSource([orig, lrv], async () => ({ supported: true, smooth: true }), 4096)).source.id, 'p');
  assert.match(contentType('hevc'), /hvc1/);
  assert.match(contentType('h264'), /avc1/);
  assert.equal(contentType(null), 'video/mp4');
});

test('Medien-Einträge: 360°-Felder, LRV ausgeblendet, Insta360-Endungen', () => {
  const rules = { categorize: () => ({ key: 'camera', label: 'Kamera' }) };
  const m = {
    id: 'a', mediaType: 'video', mimeType: 'video/mp4', takenAt: '2025-03-01T10:15:00Z', projection: 'dual_fisheye',
    projectionParams: { layout: 'two_tracks', fovDeg: 190 }, videoCodec: 'hevc',
    playback: [{ source: 'proxy', mediaId: 'b' }], links: [{ kind: 'proxy_of', mediaId: 'b', direction: 'in' }],
  };
  const r = toRec(m, rules);
  assert.equal(r.pano, 'dual_fisheye');
  assert.equal(r.panoParams.layout, 'two_tracks');
  assert.equal(r.codec, 'hevc');
  assert.equal(r.playback.length, 1);
  assert.equal(r.linkHidden, false);
  assert.equal(isLinkHidden([{ kind: 'proxy_of', mediaId: 'a', direction: 'out' }]), true);
  const plain = toRec({ id: 'c', mediaType: 'image', takenAt: '2025-03-01T10:15:00Z' }, rules);
  assert.equal(plain.pano, null);
  assert.equal('panoParams' in plain, false);
  assert.equal(typeForFilename('VID_20250301_101500_00_008.insv'), 'video');
  assert.equal(typeForFilename('LRV_20250301_101500_01_008.lrv'), 'video');
  assert.equal(typeForFilename('IMG_20250301_101500_00_009.insp'), 'image');
  assert.deepEqual(CAMERA_360_EXT, ['insv', 'insp', 'lrv']);
});

test('Darstellungen: vier Modi, Uniforms, Wahl gemerkt (Speicher darf fehlen oder werfen)', () => {
  assert.deepEqual(DISPLAY_MODES.map((m) => m.id), ['sphere', 'raw', 'flat', 'planet']);
  assert.deepEqual(DISPLAY_MODES.map((m) => m.label), ['360°', 'Raw view', 'Flat', 'Little Planet']);
  assert.equal(normalizeDisplay('quatsch'), 'sphere');
  assert.equal(displayLabel('flat'), 'Flat');
  assert.deepEqual(displayUniforms('sphere'), { display: 0, planet: 0 });
  assert.deepEqual(displayUniforms('planet'), { display: 0, planet: 1 });
  assert.deepEqual(displayUniforms('flat'), { display: 1, planet: 0 });
  assert.deepEqual(displayUniforms('raw'), { display: 2, planet: 0 });
  const mem = new Map();
  const storage = { getItem: (k) => mem.get(k) ?? null, setItem: (k, v) => mem.set(k, v) };
  assert.equal(readDisplayPref(storage), 'sphere');
  assert.equal(writeDisplayPref(storage, 'raw'), true);
  assert.equal(mem.get(DISPLAY_KEY), 'raw');
  assert.equal(readDisplayPref(storage), 'raw');
  mem.set(DISPLAY_KEY, '<script>');
  assert.equal(readDisplayPref(storage), 'sphere', 'nur bekannte Werte');
  const broken = { getItem() { throw new Error('SecurityError'); }, setItem() { throw new Error('QuotaExceeded'); } };
  assert.equal(readDisplayPref(broken), 'sphere');
  assert.equal(writeDisplayPref(broken, 'flat'), false);
  assert.equal(readDisplayPref(null), 'sphere');
});

test('Einpassen: Flach immer 2:1, Rohansicht wie gespeichert (zwei Spuren nebeneinander)', () => {
  assert.equal(displayAspect('flat', 5760, 2880), 2);
  assert.equal(displayAspect('raw', 5760, 2880), 2);
  assert.equal(displayAspect('raw', 3840, 3840, true), 2, 'two_tracks: beide quadratischen Spuren nebeneinander');
  assert.equal(displayAspect('raw', 1080, 1920), 0.5625);
  assert.equal(displayAspect('sphere', 100, 50), null);
  assert.equal(displayAspect('raw', 0, 0), 2, 'Größe noch unbekannt');
  assert.deepEqual(fitScale(16 / 9, 2), [1, (16 / 9) / 2]); // schmaler als 2:1 → oben/unten schwarz
  assert.deepEqual(fitScale(3, 2), [2 / 3, 1]);
  assert.deepEqual(fitScale(0, 2), [1, 1]);
});

test('Flach: ganze Kugel als 2:1-Ausgabe; equirektangular unverändert, Dual-Fisheye entzerrt', () => {
  for (const [u, v] of [[0.5, 0.5], [0.1, 0.3], [0.9, 0.8]]) nearV(equirectUv(equirectDir(u, v)), [u, v], 1e-12);
  nearV(flatSample(0.3, 0.6, 'equirectangular')[0].uv, [0.3, 0.6], 1e-12);
  // Drehung der Parameter wirkt wie in der 360°-Ansicht
  nearV(flatSample(0.5, 0.5, 'equirectangular', { yawDeg: 90 })[0].uv, [0.75, 0.5], 1e-12);
  // Mitte vorn → Mitte der vorderen (rechten) Linse; Rand des Panoramas (hinten) → Mitte der hinteren Linse
  nearV(flatSample(0.5, 0.5, 'dual_fisheye', { fovDeg: 190 })[0].uv, [0.75, 0.5]);
  nearV(flatSample(0, 0.5, 'dual_fisheye', { fovDeg: 190 })[0].uv, [0.25, 0.5]);
  // Teilpanorama: außerhalb des Ausschnitts keine Probe (schwarz)
  const crop = { fullWidth: 8000, fullHeight: 4000, left: 0, top: 1000, width: 8000, height: 2000 };
  assert.deepEqual(flatSample(0.5, 0.05, 'equirectangular', { crop }), []);
});

test('Getrennte Linsenspuren: je Linse eine Textur, Rohansicht hinten links / vorn rechts', () => {
  const p = { fovDeg: 190 };
  const front = sampleFor([0, 0, 1], 'dual_fisheye', p, true);
  assert.deepEqual(front.map((s) => s.tex), [0]);
  nearV(front[0].uv, [0.5, 0.5]);
  const back = sampleFor([0, 0, -1], 'dual_fisheye', p, true);
  assert.deepEqual(back.map((s) => s.tex), [1]);
  nearV(back[0].uv, [0.5, 0.5]);
  // dieselbe Stelle wie im Bild mit beiden Kreisen nebeneinander (side_by_side = Spur 1 links, Spur 0 rechts)
  for (const d of [[0.3, -0.2, 0.93], [-0.6, 0.1, -0.79], [1, 0, 0]]) {
    const n = Math.hypot(...d);
    const dir = d.map((x) => x / n);
    const sbs = sampleFor(dir, 'dual_fisheye', p);
    const two = sampleFor(dir, 'dual_fisheye', p, true);
    assert.equal(two.length, sbs.length);
    two.forEach((s, i) => {
      const atlas = s.tex === 0 ? [0.5 + s.uv[0] * 0.5, s.uv[1]] : [s.uv[0] * 0.5, s.uv[1]];
      nearV(atlas, sbs[i].uv, 1e-12);
      near(s.w, sbs[i].w);
    });
  }
  assert.deepEqual(rawSample(0.25, 0.5, true), { tex: 1, uv: [0.5, 0.5] });
  assert.deepEqual(rawSample(0.75, 0.5, true), { tex: 0, uv: [0.5, 0.5] });
  assert.deepEqual(rawSample(0.75, 0.5), { tex: 0, uv: [0.75, 0.5] });
});
