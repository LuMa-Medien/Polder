// Vorschauen für Dateien (docs/API.md „Vorschauen für Dateien“): reine Entscheidungen ohne DOM, getestet in
// web/tests/filepreview.test.mjs. Gilt für den Dateien-Bereich (FileNode.preview) und die Workspace-Seite
// (Einträge der Ordnerliste mit „preview“, ohne videoCodec).
//
// Grundsätze:
// - Vorschaubilder nur, wenn preview.thumb = true (nichts „auf Verdacht“ anfragen – bei Workspaces zählt jede
//   Anfrage gegen das Rate-Limit).
// - Bilder zeigt die Einzelansicht in der großen Vorschau (large, ≈ 2048 px). Das Original nur, wenn der Browser
//   das Format selbst darstellen kann (nie RAW/HEIC/TIFF/SVG) – als Rückfall ohne large oder auf Wunsch.
// - Videos spielt der Browser aus dem Inhalt (Range); 360° rendert der Client selbst (wie bei Medien).
// - 360°-Videos: zuerst die Abspielversionen aus preview.playback (LRV der Kamera vor der vom PC erzeugten, docs/API.md
//   „360°-Abspielversionen“), dann das Original; getrennte Linsenspuren (two_tracks) nie als <video>, dafür ggf.
//   „Original (volle Qualität)“ über WebCodecs (dualtrack.js, Entscheidung in der Ansicht).
// - Die große Vorschau eines Dual-Fisheye-Fotos hat der Server schon equirektangular umgerechnet (ffmpeg v360 mit
//   yaw/pitch/roll): sie wird als equirektangular ohne weitere Drehung gezeigt.

import { duration } from './dates.js';
import { fileExt, typeForFilename } from './media.js';
import { ORIGINAL_DISPLAY_MAX_BYTES } from './config.js';
import { SOURCE_LABELS, isMp4Container, orderSources, playbackSource } from './sphere.js';

/** Projektionen, die der 360°-Viewer kennt; alles andere → normale Darstellung (docs/API.md „360°-Aufnahmen“). */
export const PANO_PROJECTIONS = new Set(['equirectangular', 'dual_fisheye']);

/** Formate, die Browser selbst als Bild darstellen (Insta360 .insp ist ein JPEG). Nie SVG (Skripte). */
const BROWSER_IMAGE = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp', avif: 'image/avif', bmp: 'image/bmp', insp: 'image/jpeg' };

/** Videoformate, die ein Browser abspielen kann (oft – der Codec entscheidet; scheitert es, gibt es eine Meldung). */
const BROWSER_VIDEO = new Set(['mp4', 'm4v', 'mov', 'webm', 'mkv', '3gp', 'ogv', 'insv', 'lrv']);

/** Ohne Service Worker wird ein Video ganz geladen (Blob) – nur bis zu dieser Größe. */
export const VIDEO_BLOB_MAX_BYTES = 512 * 1024 * 1024;

/**
 * Drosselung der Vorschaubilder. Dateien: wie die Mediathek (nginx-API-Grenze 20/s, Spitze 100).
 * Workspaces: Vorschaubilder haben in nginx eine eigene Zone (polder_workspace_upload, zusammen mit Upload-Stücken
 * und signierten Downloads: 20/s je IP, Spitze 100; dazu die allgemeine API-Grenze 20/s) – nicht die strenge Zone
 * polder_workspace (120/min) der Ordnerlisten. Höchstens 12/s + 60 auf einmal, 6 gleichzeitig: Luft für große
 * Vorschauen, Downloads und Uploads im selben Tab; 429 pausiert trotzdem (pauseAfter429).
 */
export const THUMB_LIMITS = {
  files: { rate: 8, burst: 30, concurrency: 4 },
  workspace: { rate: 12, burst: 60, concurrency: 6 },
};

/** Wartezeit nach 429 (Retry-After, sonst 10 s bzw. 30 s bei Workspaces), höchstens 2 min. */
export function pauseAfter429(retryAfterSeconds, area = 'files') {
  const s = Number(retryAfterSeconds);
  const ms = Number.isFinite(s) && s > 0 ? s * 1000 : area === 'workspace' ? 30_000 : 10_000;
  return Math.min(ms, 120_000);
}

const num = (v) => (Number.isFinite(v) && v > 0 ? v : null);

/**
 * preview eines Knotens prüfen und vereinheitlichen; null = keine Vorschau (Ordner, Typ ohne Vorschau, alter Server).
 * playback: brauchbare Abspielversionen (sphere.js playbackSource; nur bei Dateien mit Projektion).
 * @returns {{thumb: boolean, large: boolean, width: number|null, height: number|null, durationMs: number|null,
 *            projection: string|null, projectionParams: object, videoCodec: string|null, playback: object[]}|null}
 */
export function nodePreview(node) {
  const p = node?.kind === 'file' ? node.preview : null;
  if (!p || typeof p !== 'object') return null;
  const projection = typeof p.projection === 'string' && PANO_PROJECTIONS.has(p.projection) ? p.projection : null;
  const params = p.projectionParams && typeof p.projectionParams === 'object' && !Array.isArray(p.projectionParams) ? p.projectionParams : {};
  return {
    thumb: p.thumb === true,
    large: p.large === true,
    width: num(p.width),
    height: num(p.height),
    durationMs: num(p.durationMs),
    projection,
    projectionParams: projection ? params : {},
    videoCodec: typeof p.videoCodec === 'string' ? p.videoCodec : null,
    playback: projection && Array.isArray(p.playback) ? p.playback.map((e) => playbackSource(e)).filter(Boolean) : [],
  };
}

/**
 * Abspielbare Quellen eines 360°-Videos (Dateien/Workspaces), beste zuerst: LRV, vom PC erzeugt, Original (nur wenn
 * der Browser das Format kann und die Linsen nicht in getrennten Spuren liegen). playbackId = ID für
 * /files/nodes/{id}/playback/{playbackId} bzw. die signierte Workspace-Adresse (null = Original).
 */
export function fileCandidates(node, p = nodePreview(node)) {
  if (!p?.projection) return [];
  const out = p.playback.map((c) => ({ ...c, playbackId: c.id }));
  if (browserCanPlay(node) && p.projectionParams.layout !== 'two_tracks') {
    out.push({
      kind: 'original', key: `original:${node.id}`, label: SOURCE_LABELS.original, id: node.id, playbackId: null, codec: p.videoCodec,
      width: p.width, height: p.height, size: num(node.size), projection: p.projection, params: p.projectionParams,
    });
  }
  return orderSources(out);
}

/** Lässt sich das Original im Browser zerlegen (MP4-Container, für „Original (volle Qualität)“)? */
export function mp4Container(node) {
  return isMp4Container(fileExt(String(node?.name || '')), node?.mimeType);
}

/** Gibt es ein Vorschaubild zum Abholen? */
export function hasThumb(node) {
  return nodePreview(node)?.thumb === true;
}

/** Schlüssel für Zwischenspeicher: neue Version bzw. Änderung → neues Bild. */
export function previewKey(node) {
  return `${node.id}:${node.versionId || node.modifiedAt || ''}`;
}

/** Abfrage-Teil für die Version (Dateien-Bereich; die Antwort ist dann unveränderlich zwischenspeicherbar). */
export function versionQuery(node) {
  return node?.versionId ? `?version=${encodeURIComponent(node.versionId)}` : '';
}

/** Ist die Datei ein Video? Endung bzw. MIME-Typ; eine Laufzeit in der Vorschau zählt auch. */
export function isVideoFile(node, p = nodePreview(node)) {
  if (node?.kind !== 'file') return false;
  if (p?.durationMs) return true;
  if (/^video\//.test(String(node.mimeType || ''))) return true;
  return typeForFilename(String(node.name || '')) === 'video';
}

/** Ist die Datei ein Bild (inkl. RAW/HEIC)? */
export function isImageFile(node, p = nodePreview(node)) {
  if (node?.kind !== 'file' || isVideoFile(node, p)) return false;
  if (/^image\//.test(String(node.mimeType || '')) && !/svg/.test(String(node.mimeType))) return true;
  return typeForFilename(String(node.name || '')) === 'image';
}

/**
 * Bildtyp für die Anzeige des Originals – allein aus der Endung (nie aus dem Upload-MIME-Typ: eine Datei „x.png“
 * mit Typ text/html darf nie als Seite im eigenen Ursprung erscheinen). null = Browser kann es nicht anzeigen.
 */
export function browserImageType(node) {
  return BROWSER_IMAGE[fileExt(String(node?.name || ''))] || null;
}

/** Kann der Browser das Video (wahrscheinlich) abspielen? Endung, sonst MIME-Typ. */
export function browserCanPlay(node) {
  const e = fileExt(String(node?.name || ''));
  if (e) return BROWSER_VIDEO.has(e);
  return /^video\/(mp4|webm|quicktime|ogg)$/.test(String(node?.mimeType || ''));
}

/** Projektion für eine Bildquelle: die große Vorschau von Dual-Fisheye ist schon equirektangular (gedreht). */
export function sourceProjection(variant, projection, params = {}) {
  if (!projection) return { projection: null, params: {} };
  if (variant !== 'original' && projection === 'dual_fisheye') return { projection: 'equirectangular', params: {} };
  return { projection, params: params || {} };
}

/**
 * Bildquellen in der Reihenfolge der Anzeige: zuerst large, dann – nur wenn der Browser es kann und es nicht
 * riesig ist – das Original. Ohne large: das Original (auch größer, der Nutzer hat es geöffnet).
 * @returns {{variant: 'large'|'original', projection: string|null, params: object, type?: string}[]}
 */
export function imageSources(node, p = nodePreview(node)) {
  const out = [];
  const type = browserImageType(node);
  const proj = p?.projection || null;
  const params = p?.projectionParams || {};
  if (p?.large) out.push({ variant: 'large', ...sourceProjection('large', proj, params) });
  if (type && (!p?.large || (node.size ?? 0) <= ORIGINAL_DISPLAY_MAX_BYTES)) out.push({ variant: 'original', type, ...sourceProjection('original', proj, params) });
  return out;
}

/**
 * Was zeigt die Einzelansicht für diese Datei? null = keine Ansicht (herunterladen bzw. PDF im Tab).
 * - image / pano-image: sources (s. imageSources); ohne Quelle nur das Vorschaubild mit Hinweis.
 * - video / pano-video: playable = Browser kann das Format; candidates = abspielbare 360°-Quellen (fileCandidates:
 *   Abspielversionen, dann das Original – bei getrennten Linsenspuren „two_tracks“ ohne das Original);
 *   mp4 = Original ist ein MP4-Container (WebCodecs möglich); still = Standbild aus large.
 * @returns {null|{kind: 'image'|'pano-image'|'video'|'pano-video', projection: string|null, params: object,
 *   sources?: object[], playable?: boolean, candidates?: object[], twoTracks?: boolean, still: boolean, thumb: boolean}}
 */
export function viewerPlan(node) {
  if (node?.kind !== 'file') return null;
  const p = nodePreview(node);
  const projection = p?.projection || null;
  const params = p?.projectionParams || {};
  const base = { projection, params, still: !!p?.large, thumb: !!p?.thumb };
  if (isVideoFile(node, p)) {
    const playable = browserCanPlay(node);
    const twoTracks = projection === 'dual_fisheye' && params.layout === 'two_tracks';
    const candidates = fileCandidates(node, p);
    if (!playable && !candidates.length && !p?.thumb && !p?.large) return null;
    return { ...base, kind: projection ? 'pano-video' : 'video', playable, candidates, twoTracks, mp4: mp4Container(node), codec: p?.videoCodec || null, width: p?.width || null, height: p?.height || null };
  }
  if (isImageFile(node, p)) {
    const sources = imageSources(node, p);
    if (!sources.length && !p?.thumb) return null;
    return { ...base, kind: projection ? 'pano-image' : 'image', sources };
  }
  return null;
}

/** Öffnet die Einzelansicht diese Datei? */
export function isViewable(node) {
  return viewerPlan(node) !== null;
}

/**
 * Kennzeichnung für Liste und Raster: Video (mit Dauer, falls bekannt) und 360°.
 * @returns {{video: boolean, duration: string|null, pano: boolean}}
 */
export function previewBadges(node) {
  const p = nodePreview(node);
  const video = node?.kind === 'file' && isVideoFile(node, p);
  return { video, duration: video && p?.durationMs ? duration(p.durationMs) : null, pano: !!p?.projection };
}

/** Untertitel der Einzelansicht: Größe, Maße, Dauer, 360°. */
export function previewFacts(node) {
  const p = nodePreview(node);
  const parts = [];
  if (p?.width && p?.height) parts.push(`${p.width} × ${p.height}`);
  if (p?.durationMs) parts.push(duration(p.durationMs));
  if (p?.projection) parts.push(p.projection === 'dual_fisheye' ? '360° (Dual-Fisheye)' : '360°');
  return parts;
}
