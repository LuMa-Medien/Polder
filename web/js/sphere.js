// 360°-Darstellung: reine Mathematik und Quellenwahl (ohne DOM, getestet in web/tests/sphere.test.mjs) sowie die
// Shader für den WebGL-Viewer (panoviewer.js). Konzept: docs/KONZEPT-360.md.
//
// Koordinaten wie ffmpeg v360 (damit Server-Vorschau und Viewer dasselbe zeigen): x nach rechts, y nach UNTEN,
// z nach vorn. Drehung der Parameter (yawDeg, pitchDeg, rollDeg) = ffmpeg yaw/pitch/roll in Reihenfolge „ypr“:
// R = Ry(yaw) · Rx(pitch) · Rz(roll), angewandt auf die Blickrichtung vor dem Nachschlagen im Bild.
//   equirectangular: u = atan2(x, z)/π · ½ + ½, v = asin(y)/(π/2) · ½ + ½ (v = 0 oben)
//   dual_fisheye:    rechte Bildhälfte = vordere Linse (+z), linke = hintere (gespiegelt); äquidistant,
//                    Kreisrand = fovDeg/2 Grad von der Linsenachse. An der Naht (|Winkel − 90°| < Blendbreite)
//                    werden beide Linsen weich überblendet.
//   two_tracks:      je Linse eine eigene Textur (Original im Browser, dualtrack.js): Spur 0 = vordere Linse
//                    (uTex), Spur 1 = hintere (uTex2, gespiegelt wie die linke Hälfte von side_by_side).
//
// Darstellungen (DISPLAY_MODES, umschaltbar ohne Neuladen – nur Uniforms ändern sich):
//   sphere = 360° drehbar · planet = Little Planet (stereografisch) · raw = Bild/Video wie gespeichert (eingepasst)
//   flat   = ganze Kugel als entzerrtes 2:1-Panorama (eingepasst), für equirectangular und dual_fisheye

import { labels, t as tr } from './i18n.js';

const DEG = Math.PI / 180;

export const FOV_MIN = 30 * DEG;
export const FOV_MAX = 110 * DEG;
export const FOV_DEFAULT = 75 * DEG;
export const PITCH_LIMIT = 89.5 * DEG;
/** Breite der weichen Naht zwischen den Linsen (halbe Breite, Bogenmaß; höchstens so breit wie die Überlappung) */
export const SEAM_BLEND = 4 * DEG;

/** 3×3-Matrix (Zeilen) als flaches Array [m00, m01, m02, m10, …]. */
export function mul3(a, b) {
  const o = new Array(9);
  for (let r = 0; r < 3; r++) {
    for (let c = 0; c < 3; c++) o[r * 3 + c] = a[r * 3] * b[c] + a[r * 3 + 1] * b[3 + c] + a[r * 3 + 2] * b[6 + c];
  }
  return o;
}

export function apply3(m, v) {
  return [m[0] * v[0] + m[1] * v[1] + m[2] * v[2], m[3] * v[0] + m[4] * v[1] + m[5] * v[2], m[6] * v[0] + m[7] * v[1] + m[8] * v[2]];
}

/** Rechtshändige Drehungen um die Achsen (wie die Quaternionen in ffmpeg v360). */
export function rotY(a) {
  const c = Math.cos(a), s = Math.sin(a);
  return [c, 0, s, 0, 1, 0, -s, 0, c];
}
export function rotX(a) {
  const c = Math.cos(a), s = Math.sin(a);
  return [1, 0, 0, 0, c, -s, 0, s, c];
}
export function rotZ(a) {
  const c = Math.cos(a), s = Math.sin(a);
  return [c, -s, 0, s, c, 0, 0, 0, 1];
}

/** Drehung aus den Projektionsparametern (Grad, ffmpeg-Semantik). */
export function paramRotation(p = {}) {
  const n = (v) => (Number.isFinite(v) ? v : 0) * DEG;
  return mul3(mul3(rotY(n(p.yawDeg)), rotX(n(p.pitchDeg))), rotZ(n(p.rollDeg)));
}

/** Blickrichtung des Betrachters: Gieren (rechts positiv) und Nicken (oben positiv). */
export function viewRotation(yaw, pitch) {
  return mul3(rotY(yaw), rotX(pitch));
}

/**
 * Strahl durch einen Bildschirmpunkt (ndcX/ndcY in −1…1, y nach oben wie WebGL) in Kamerakoordinaten.
 * planet: stereografische Ansicht („kleiner Planet“, Kamera blickt nach unten) statt Zentralprojektion.
 */
export function screenRay(ndcX, ndcY, fovY, aspect, planet = false) {
  const t = Math.tan(fovY / 2);
  if (!planet) {
    const v = [ndcX * t * aspect, -ndcY * t, 1];
    const l = Math.hypot(v[0], v[1], v[2]);
    return [v[0] / l, v[1] / l, v[2] / l];
  }
  // inverse stereografische Projektion (Projektionszentrum am Gegenpol der Blickrichtung)
  const px = ndcX * t * aspect * 2;
  const py = -ndcY * t * 2;
  const r2 = px * px + py * py;
  return [(2 * px) / (1 + r2), (2 * py) / (1 + r2), (1 - r2) / (1 + r2)];
}

export function equirectUv(d) {
  const phi = Math.atan2(d[0], d[2]);
  const theta = Math.asin(Math.max(-1, Math.min(1, d[1])));
  return [phi / Math.PI * 0.5 + 0.5, theta / (Math.PI / 2) * 0.5 + 0.5];
}

/**
 * Koordinate innerhalb des Kreises einer Linse (0…1 in beiden Achsen, ungespiegelt) oder null außerhalb.
 * Entspricht ffmpeg xyz_to_dfisheye für die zuständige Halbkugel.
 */
export function lensUv(d, lensFov, front) {
  const z = front ? d[2] : -d[2];
  const angle = Math.acos(Math.max(-1, Math.min(1, z)));
  if (angle > lensFov / 2 + 1e-9) return null; // außerhalb des Kreises (auch genau gegenüber der Linse)
  const theta = angle / Math.PI;
  const h = Math.hypot(d[0], d[1]);
  const lh = h > 0 ? h : 1;
  const r0 = lensFov / (2 * Math.PI); // ffmpeg: ih_fov / 360
  const lx = (theta * (d[0] / lh)) / r0;
  const ly = (theta * (d[1] / lh)) / r0;
  if (lx * lx + ly * ly > 1.0000001) return null;
  return [lx * 0.5 + 0.5, ly * 0.5 + 0.5];
}

/**
 * Texturkoordinate einer Linse (front = vordere, rechte Bildhälfte) oder null außerhalb des Kreises.
 * twoTex: je Linse eine eigene Textur (two_tracks) – dann [u, v] in der Textur dieser Linse.
 */
export function fisheyeUv(d, lensFov, front, twoTex = false) {
  const l = lensUv(d, lensFov, front);
  if (!l) return null;
  const [ul, v] = l;
  if (twoTex) return [front ? ul : 1 - ul, v];
  return [front ? 0.5 + ul * 0.5 : 0.5 * (1 - ul), v];
}

/** Gewicht der vorderen Linse (1 = nur vorne, 0 = nur hinten) mit weicher Naht um 90°. */
export function frontWeight(d, lensFov) {
  const a = Math.acos(Math.max(-1, Math.min(1, d[2])));
  const b = Math.max(0.0001, Math.min(SEAM_BLEND, lensFov / 2 - Math.PI / 2));
  const t = Math.max(0, Math.min(1, (a - (Math.PI / 2 - b)) / (2 * b)));
  return 1 - t * t * (3 - 2 * t);
}

/**
 * Wohin schaut der Bildschirmpunkt im Bild? Liefert [{uv, w}] (eine oder zwei Proben).
 * Dieselbe Rechnung wie der Fragment-Shader (FRAGMENT_SHADER) – Grundlage der Tests.
 * twoTex: Dual-Fisheye mit je einer Textur pro Linse; die Proben tragen dann tex (0 = vorn, 1 = hinten).
 */
export function sampleFor(dirView, projection, params = {}, twoTex = false) {
  const d = apply3(paramRotation(params), dirView);
  if (projection === 'dual_fisheye') {
    const fov = (Number.isFinite(params.fovDeg) ? params.fovDeg : 190) * DEG;
    const w = frontWeight(d, fov);
    const out = [];
    const f = w > 0 ? fisheyeUv(d, fov, true, twoTex) : null;
    const b = w < 1 ? fisheyeUv(d, fov, false, twoTex) : null;
    const tag = (o, tex) => (twoTex ? { ...o, tex } : o);
    if (f && b) return [tag({ uv: f, w }, 0), tag({ uv: b, w: 1 - w }, 1)];
    if (f) out.push(tag({ uv: f, w: 1 }, 0));
    else if (b) out.push(tag({ uv: b, w: 1 }, 1));
    return out;
  }
  let [u, v] = equirectUv(d);
  const c = params.crop;
  if (c && c.fullWidth > 0 && c.fullHeight > 0) {
    u = (u * c.fullWidth - c.left) / c.width;
    v = (v * c.fullHeight - c.top) / c.height;
    if (u < 0 || u > 1 || v < 0 || v > 1) return [];
  }
  if (params.stereo === 'top_bottom') v *= 0.5;
  else if (params.stereo === 'left_right') u *= 0.5;
  return [{ uv: [u, v], w: 1 }];
}

// --- Darstellungen ---------------------------------------------------------------------

/** Umschaltbare Darstellungen (Reihenfolge = Menü). */
export const DISPLAY_MODES = [
  { id: 'sphere', get label() { return tr('photos.sphere.mode.sphere.label'); }, get title() { return tr('photos.sphere.mode.sphere.title'); } },
  { id: 'raw', get label() { return tr('photos.sphere.mode.raw.label'); }, get title() { return tr('photos.sphere.mode.raw.title'); } },
  { id: 'flat', get label() { return tr('photos.sphere.mode.flat.label'); }, get title() { return tr('photos.sphere.mode.flat.title'); } },
  { id: 'planet', get label() { return tr('photos.sphere.mode.planet.label'); }, get title() { return tr('photos.sphere.mode.planet.title'); } },
];
export const DISPLAY_DEFAULT = 'sphere';
/** Schlüssel in localStorage (gilt je Gerät/Browser) */
export const DISPLAY_KEY = 'polder.panoDisplay';

export function normalizeDisplay(mode) {
  return DISPLAY_MODES.some((m) => m.id === mode) ? mode : DISPLAY_DEFAULT;
}

export function displayLabel(mode) {
  return DISPLAY_MODES.find((m) => m.id === normalizeDisplay(mode)).label;
}

/** Gemerkte Darstellung (Speicher kann fehlen oder werfen, z. B. privates Fenster). */
export function readDisplayPref(storage) {
  try {
    return normalizeDisplay(storage?.getItem(DISPLAY_KEY));
  } catch {
    return DISPLAY_DEFAULT;
  }
}

export function writeDisplayPref(storage, mode) {
  try {
    storage?.setItem(DISPLAY_KEY, normalizeDisplay(mode));
    return true;
  } catch {
    return false;
  }
}

/** Uniforms der Darstellung: uDisplay (0 Kugel, 1 Flach, 2 Roh) und uPlanet. */
export function displayUniforms(mode) {
  switch (normalizeDisplay(mode)) {
    case 'flat':
      return { display: 1, planet: 0 };
    case 'raw':
      return { display: 2, planet: 0 };
    case 'planet':
      return { display: 0, planet: 1 };
    default:
      return { display: 0, planet: 0 };
  }
}

/**
 * Seitenverhältnis des eingepassten Inhalts: Flach immer 2:1, Rohansicht wie gespeichert (zwei Linsenspuren
 * nebeneinander), 360°/Planet füllen die Fläche (null).
 */
export function displayAspect(mode, contentW, contentH, twoTex = false) {
  const m = normalizeDisplay(mode);
  if (m === 'flat') return 2;
  if (m !== 'raw') return null;
  if (!(contentW > 0 && contentH > 0)) return 2;
  return (contentW * (twoTex ? 2 : 1)) / contentH;
}

/** Anteil des eingepassten Inhalts an der Zeichenfläche in NDC ([sx, sy], je ≤ 1; Rest schwarz). */
export function fitScale(canvasAspect, contentAspect) {
  if (!(canvasAspect > 0) || !(contentAspect > 0)) return [1, 1];
  return canvasAspect > contentAspect ? [contentAspect / canvasAspect, 1] : [1, canvasAspect / contentAspect];
}

/** Richtung zu einem Punkt des equirektangularen Ausgabebilds (Umkehrung von equirectUv). */
export function equirectDir(u, v) {
  const phi = (u - 0.5) * 2 * Math.PI;
  const theta = (v - 0.5) * Math.PI;
  return [Math.cos(theta) * Math.sin(phi), Math.sin(theta), Math.cos(theta) * Math.cos(phi)];
}

/** Darstellung „Flach“: Probe(n) für den Punkt (u, v) des 2:1-Ausgabebilds (wie der Shader). */
export function flatSample(u, v, projection, params = {}, twoTex = false) {
  return sampleFor(equirectDir(u, v), projection, params, twoTex);
}

/** Darstellung „Rohansicht“: Texturkoordinate für (u, v); zwei Spuren nebeneinander (hinten links wie side_by_side). */
export function rawSample(u, v, twoTex = false) {
  if (!twoTex) return { tex: 0, uv: [u, v] };
  return u < 0.5 ? { tex: 1, uv: [u * 2, v] } : { tex: 0, uv: [u * 2 - 1, v] };
}

// --- Bedienung ------------------------------------------------------------------------

export function clampPitch(p) {
  return Math.max(-PITCH_LIMIT, Math.min(PITCH_LIMIT, p));
}

export function clampFov(f) {
  return Math.max(FOV_MIN, Math.min(FOV_MAX, f));
}

/** Ziehen um (dx, dy) Pixel bei Bildhöhe h: das Bild folgt dem Finger (Winkel je Pixel = Sichtfeld / Höhe). */
export function dragView(view, dx, dy, h) {
  const k = view.fov / Math.max(1, h);
  return { ...view, yaw: wrapAngle(view.yaw - dx * k), pitch: clampPitch(view.pitch + dy * k) };
}

export function wrapAngle(a) {
  const t = 2 * Math.PI;
  return ((((a + Math.PI) % t) + t) % t) - Math.PI;
}

/** Größe der Textur für ein Bild (längste Seite höchstens maxSize, Seitenverhältnis bleibt). */
export function textureSize(w, h, maxSize) {
  const s = Math.min(1, maxSize / Math.max(w, h));
  return [Math.max(1, Math.floor(w * s)), Math.max(1, Math.floor(h * s))];
}

// --- Quellenwahl für Videos ------------------------------------------------------------

/** MIME mit Codec-Angabe für MediaCapabilities/canPlayType. */
export function contentType(codec) {
  switch (codec) {
    case 'h264':
      return 'video/mp4; codecs="avc1.640033"';
    case 'hevc':
    case 'h265':
      return 'video/mp4; codecs="hvc1.1.6.L153.B0"';
    case 'av1':
      return 'video/mp4; codecs="av01.0.12M.08"';
    case 'vp9':
      return 'video/mp4; codecs="vp09.00.51.08"';
    default:
      return 'video/mp4';
  }
}

/** Endungen von Originalen im MP4-Container (ISO-BMFF), die mp4box.js zerlegen kann (Original im Browser). */
const MP4_EXT = new Set(['mp4', 'm4v', 'mov', 'insv', 'lrv']);

/** Liegt das Original in einem MP4-Container? Endung, ohne Endung der MIME-Typ. */
export function isMp4Container(ext, mime) {
  const e = String(ext || '').toLowerCase();
  if (e) return MP4_EXT.has(e);
  return /^video\/(mp4|quicktime)$/.test(String(mime || ''));
}

/** Anzeigenamen der Quellen (Werkzeugleiste der 360°-Ansicht). */
export const SOURCE_LABELS = labels('photos.sphere.source', ['lrv', 'generated', 'original', 'webcodecs']);
const SOURCE_RANK = { lrv: 0, generated: 1, original: 2, webcodecs: 3 };

const posInt = (v) => (Number.isFinite(v) && v > 0 ? v : null);

/**
 * Eintrag aus `playback` (Medien: source proxy|generated, Dateien/Workspaces: lrv|generated) prüfen und als Quelle
 * vereinheitlichen; null = unbrauchbar (ohne Projektion, getrennte Linsenspuren, unbekannte Art, keine ID).
 * @param {object} p Eintrag aus playback
 * @param {string} idField Feld mit der ID (Medien-Proxy: mediaId, sonst id)
 */
export function playbackSource(p, idField = 'id') {
  if (!p || typeof p !== 'object') return null;
  const kind = p.source === 'proxy' || p.source === 'lrv' ? 'lrv' : p.source === 'generated' ? 'generated' : null;
  const id = p[idField];
  if (!kind || typeof id !== 'string' || !id || typeof p.projection !== 'string') return null;
  const params = p.projectionParams && typeof p.projectionParams === 'object' && !Array.isArray(p.projectionParams) ? p.projectionParams : {};
  if (params.layout === 'two_tracks') return null; // ein Browser-Video liefert nur eine Spur
  return {
    kind, key: `${kind}:${id}`, label: SOURCE_LABELS[kind], id, codec: typeof p.videoCodec === 'string' ? p.videoCodec : null,
    width: posInt(p.width), height: posInt(p.height), size: posInt(p.size), projection: p.projection, params,
  };
}

/** Quellen in der Reihenfolge von docs/API.md: LRV, vom PC erzeugt, Original (stabil innerhalb einer Art). */
export function orderSources(list) {
  return list.map((c, i) => [c, i]).sort((a, b) => (SOURCE_RANK[a[0].kind] - SOURCE_RANK[b[0].kind]) || a[1] - b[1]).map(([c]) => c);
}

/**
 * Abspielbare Quellen eines 360°-Videos der Mediathek, beste zuerst (docs/API.md „360°-Abspielversionen“):
 * Abspielversionen (LRV der Kamera = proxy, vom PC erzeugt = generated), danach das Original – außer bei getrennten
 * Linsenspuren, die ein Browser-Video nicht gemeinsam liefert (dafür gibt es „Original (volle Qualität)“, dualtrack.js).
 * path = API-Pfad für den Service Worker bzw. den Rückfall per fetch.
 * @param {object} rec schlanker Eintrag (media.js toRec)
 */
export function playbackCandidates(rec) {
  const out = [];
  if (rec.pano && rec.panoParams?.layout !== 'two_tracks') {
    out.push({ kind: 'original', key: `original:${rec.id}`, label: SOURCE_LABELS.original, id: rec.id, codec: rec.codec || null, width: rec.w, height: rec.h, size: rec.size || null, projection: rec.pano, params: rec.panoParams || {}, path: `/api/v1/media/${rec.id}/original` });
  }
  for (const p of rec.playback || []) {
    const c = playbackSource(p, p?.source === 'proxy' ? 'mediaId' : 'id');
    if (!c) continue;
    c.path = c.kind === 'lrv' ? `/api/v1/media/${c.id}/original` : `/api/v1/media/${rec.id}/playback/${c.id}`;
    out.push(c);
  }
  return orderSources(out);
}

/**
 * Erste Quelle, die das Gerät flüssig dekodiert. check(candidate) → {supported, smooth} (MediaCapabilities bzw.
 * canPlayType). Ist keine flüssig, nimmt sie die erste überhaupt unterstützte. null = nichts abspielbar.
 * @returns {Promise<{source: object, smooth: boolean}|null>}
 */
export async function pickSource(candidates, check, maxTexture = 16384) {
  let fallback = null;
  for (const c of candidates) {
    if (c.width && c.height && Math.max(c.width, c.height) > maxTexture) continue;
    let r;
    try {
      r = await check(c);
    } catch {
      r = { supported: false, smooth: false };
    }
    if (r?.supported && r.smooth) return { source: c, smooth: true };
    if (r?.supported && !fallback) fallback = { source: c, smooth: false };
  }
  return fallback;
}

// --- Shader ------------------------------------------------------------------------------

export const VERTEX_SHADER = `
attribute vec2 aPos;
varying vec2 vNdc;
void main() {
  vNdc = aPos;
  gl_Position = vec4(aPos, 0.0, 1.0);
}`;

/**
 * Fragment-Shader: Strahl je Bildpunkt → Richtung → Texturkoordinate (dieselbe Rechnung wie sampleFor).
 * uDisplay 1 (Flach): Bildpunkt im eingepassten 2:1-Rechteck → Richtung (equirectDir) → wie oben.
 * uDisplay 2 (Roh): Bildpunkt im eingepassten Rechteck → Textur unverändert (rawSample).
 */
export const FRAGMENT_SHADER = `
#ifdef GL_FRAGMENT_PRECISION_HIGH
precision highp float;
#else
precision mediump float;
#endif
varying vec2 vNdc;
uniform sampler2D uTex;  // Bild bzw. vordere Linse (two_tracks: Spur 0)
uniform sampler2D uTex2; // nur two_tracks: hintere Linse (Spur 1)
uniform int uTwoTex;     // 1 = je Linse eine Textur
uniform mat3 uView;      // Blickrichtung (viewRotation)
uniform mat3 uParam;     // Drehung der Projektionsparameter (paramRotation)
uniform float uTanHalf;  // tan(Sichtfeld/2)
uniform float uAspect;
uniform int uPlanet;     // 1 = kleiner Planet
uniform int uDisplay;    // 0 = Kugel (360°/Planet), 1 = Flach (2:1), 2 = Rohansicht
uniform vec2 uFit;       // Flach/Roh: Anteil des eingepassten Inhalts an der Fläche (fitScale)
uniform int uMode;       // 0 = equirectangular, 1 = dual_fisheye
uniform float uLensFov;  // Bogenmaß
uniform float uBlend;    // halbe Nahtbreite (Bogenmaß)
uniform vec4 uCrop;      // Ausschnitt im Vollpanorama: links, oben, Breite, Höhe (0…1)
uniform vec2 uStereo;    // Skalierung für Stereo (oben/unten: 1, 0.5)
const float PI = 3.14159265358979;

// Koordinate im Kreis einer Linse (0…1, ungespiegelt; lensUv)
vec2 fisheye(vec3 d, bool front, out float inside) {
  float z = front ? d.z : -d.z;
  float angle = acos(clamp(z, -1.0, 1.0));
  float theta = angle / PI;
  float h = length(d.xy);
  float lh = h > 0.0 ? h : 1.0;
  float r0 = uLensFov / (2.0 * PI);
  vec2 l = theta * (d.xy / lh) / r0;
  inside = (angle <= uLensFov * 0.5 + 0.0001) ? 1.0 : 0.0;
  return l * 0.5 + 0.5;
}

// Farbe einer Linse (fisheyeUv): eine Textur mit beiden Kreisen oder je Linse eine Textur
vec4 lens(vec2 ul, bool front) {
  if (uTwoTex == 1) return front ? texture2D(uTex, ul) : texture2D(uTex2, vec2(1.0 - ul.x, ul.y));
  return texture2D(uTex, front ? vec2(0.5 + ul.x * 0.5, ul.y) : vec2(0.5 * (1.0 - ul.x), ul.y));
}

void main() {
  vec3 d;
  if (uDisplay != 0) {
    vec2 q = vNdc / uFit;
    if (abs(q.x) > 1.0 || abs(q.y) > 1.0) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    vec2 o = vec2(q.x * 0.5 + 0.5, 0.5 - q.y * 0.5);
    if (uDisplay == 2) {
      if (uTwoTex == 1) {
        gl_FragColor = vec4((o.x < 0.5 ? texture2D(uTex2, vec2(o.x * 2.0, o.y)) : texture2D(uTex, vec2(o.x * 2.0 - 1.0, o.y))).rgb, 1.0);
      } else {
        gl_FragColor = vec4(texture2D(uTex, o).rgb, 1.0);
      }
      return;
    }
    float phi = (o.x - 0.5) * 2.0 * PI;
    float th = (o.y - 0.5) * PI;
    d = uParam * vec3(cos(th) * sin(phi), sin(th), cos(th) * cos(phi));
  } else {
    vec3 r;
    vec2 p = vec2(vNdc.x * uTanHalf * uAspect, -vNdc.y * uTanHalf);
    if (uPlanet == 1) {
      p *= 2.0;
      float r2 = dot(p, p);
      r = vec3(2.0 * p, 1.0 - r2) / (1.0 + r2);
    } else {
      r = normalize(vec3(p, 1.0));
    }
    d = uParam * (uView * r);
  }
  if (uMode == 1) {
    float a = acos(clamp(d.z, -1.0, 1.0));
    float b = max(0.0001, min(uBlend, uLensFov * 0.5 - PI * 0.5));
    float t = clamp((a - (PI * 0.5 - b)) / (2.0 * b), 0.0, 1.0);
    float w = 1.0 - t * t * (3.0 - 2.0 * t);
    float inF; float inB;
    vec2 uf = fisheye(d, true, inF);
    vec2 ub = fisheye(d, false, inB);
    float wf = w * inF;
    float wb = (1.0 - w) * inB;
    if (wf + wb <= 0.0) { wf = inF; wb = inB; }
    float sum = wf + wb;
    if (sum <= 0.0) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    vec4 c = lens(uf, true) * wf + lens(ub, false) * wb;
    gl_FragColor = vec4(c.rgb / sum, 1.0);
  } else {
    float u = atan(d.x, d.z) / PI * 0.5 + 0.5;
    float v = asin(clamp(d.y, -1.0, 1.0)) / (PI * 0.5) * 0.5 + 0.5;
    vec2 uv = (vec2(u, v) - uCrop.xy) / uCrop.zw;
    if (uv.x < 0.0 || uv.x > 1.0 || uv.y < 0.0 || uv.y > 1.0) { gl_FragColor = vec4(0.0, 0.0, 0.0, 1.0); return; }
    gl_FragColor = vec4(texture2D(uTex, uv * uStereo).rgb, 1.0);
  }
}`;

/** Werte für die Uniforms aus Projektion und Parametern (ohne WebGL, testbar). */
export function uniformsFor(projection, params = {}) {
  const c = params.crop;
  const crop = c && c.fullWidth > 0 && c.fullHeight > 0
    ? [c.left / c.fullWidth, c.top / c.fullHeight, c.width / c.fullWidth, c.height / c.fullHeight]
    : [0, 0, 1, 1];
  const stereo = params.stereo === 'top_bottom' ? [1, 0.5] : params.stereo === 'left_right' ? [0.5, 1] : [1, 1];
  return {
    mode: projection === 'dual_fisheye' ? 1 : 0,
    lensFov: (Number.isFinite(params.fovDeg) ? params.fovDeg : 190) * DEG,
    blend: SEAM_BLEND,
    crop,
    stereo,
    param: paramRotation(params),
  };
}

/** Zeilenmatrix → Spaltenreihenfolge für uniformMatrix3fv. */
export function toColumnMajor(m) {
  return [m[0], m[3], m[6], m[1], m[4], m[7], m[2], m[5], m[8]];
}
