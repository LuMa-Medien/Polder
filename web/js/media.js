// Schlanke Medien-Einträge für das Raster (100.000+ Medien passen in den Speicher) und die
// Filter der Ansichten – gleiche Regeln wie die App (data/media/MediaMapper.kt, GalleryQueryBuilder.kt).

import { intlTag, labels } from './i18n.js';
import { epochDay, localMillis, parseIso, period } from './dates.js';

/**
 * Ausgeblendet wegen Verknüpfung: eingehendes edited_from (Original einer Bearbeitung; der Server meldet es nur,
 * solange die bearbeitete Version nicht im Papierkorb liegt),
 * ausgehendes motion_part (Video-Teil eines Bewegungsfotos), ausgehendes raw_pair (RAW; gezeigt wird das JPEG),
 * ausgehendes proxy_of (Proxy-Video der 360°-Kamera, LRV; dient nur als Streaming-Quelle des Originals).
 */
export function isLinkHidden(links = []) {
  return links.some(
    (l) =>
      (l.kind === 'edited_from' && l.direction === 'in') ||
      (l.kind === 'motion_part' && l.direction === 'out') ||
      (l.kind === 'raw_pair' && l.direction === 'out') ||
      (l.kind === 'proxy_of' && l.direction === 'out'),
  );
}

function linkTarget(links, kind, direction) {
  return links.find((l) => l.kind === kind && l.direction === direction)?.mediaId ?? null;
}

/**
 * Media (API) → schlanker Eintrag.
 * @param {object} m Media-Objekt aus der API
 * @param {{categorize: Function}} rules
 */
export function toRec(m, rules) {
  const t = parseIso(m.takenAt) ?? parseIso(m.createdAt) ?? 0;
  const lt = localMillis(t, m.takenAtOffsetMin);
  const links = m.links || [];
  const sources = m.sources || [];
  const primary = sources.find((s) => s.isPrimary) || sources[0] || null;
  const cat = rules.categorize(sources);
  const rec = {
    id: m.id,
    t,
    off: m.takenAtOffsetMin ?? null,
    lt,
    day: epochDay(lt),
    period: period(t, m.takenAtOffsetMin ?? null),
    video: m.mediaType === 'video',
    mime: m.mimeType || '',
    ext: m.fileExt || '',
    raw: !!m.isRaw,
    size: m.size || 0,
    w: m.width ?? null,
    h: m.height ?? null,
    dur: m.durationMs ?? null,
    fav: !!m.isFavorite,
    arch: parseIso(m.archivedAt) ?? 0,
    trash: parseIso(m.trashedAt) ?? 0,
    purge: parseIso(m.purgeAt) ?? 0,
    backup: m.backupState || 'pending',
    thumb: !!m.previews?.thumb,
    large: !!m.previews?.large,
    linkHidden: isLinkHidden(links),
    rawPair: linkTarget(links, 'raw_pair', 'in'),
    motion: linkTarget(links, 'motion_part', 'in'),
    editedFrom: linkTarget(links, 'edited_from', 'out'),
    // Proxy-Video der 360°-Kamera (LRV): folgt dem Original, eigene Kachel auch nicht im Papierkorb
    proxyOf: linkTarget(links, 'proxy_of', 'out'),
    // 360°: equirectangular | dual_fisheye | null (docs/KONZEPT-360.md)
    pano: m.projection || null,
    cat: cat.key,
    catLabel: cat.label,
    name: primary?.originalFilename || '',
    updated: parseIso(m.updatedAt) ?? 0,
  };
  if (m.projection) {
    rec.panoParams = m.projectionParams || {};
    if (m.videoCodec) rec.codec = m.videoCodec;
    if (m.playback?.length) rec.playback = m.playback;
  }
  if (m.albumIds?.length) rec.albums = m.albumIds;
  if (m.personIds?.length) rec.people = m.personIds;
  return rec;
}

export function hiddenInTimeline(r) {
  return r.linkHidden || r.arch > 0 || r.trash > 0;
}

/**
 * Filter einer Ansicht.
 * @typedef {{kind: 'timeline'|'favorites'|'videos'|'archive'|'trash'|'category'|'album'|'person', key?: string, label?: string}} Filter
 */
export function matches(r, f) {
  switch (f.kind) {
    case 'timeline':
      return !hiddenInTimeline(r);
    case 'favorites':
      return r.fav && !r.trash && !r.linkHidden;
    case 'videos':
      return r.video && !hiddenInTimeline(r);
    case 'archive':
      return r.arch > 0 && !r.trash && !r.linkHidden;
    case 'trash':
      // Proxy-Videos liegen mit ihrem Original im Papierkorb und kommen mit ihm zurück (Server)
      return r.trash > 0 && !r.proxyOf;
    case 'category':
      return r.cat === f.key && !hiddenInTimeline(r) && (f.key !== 'other' || r.catLabel === f.label);
    case 'album':
      return !r.trash && !r.linkHidden && !!r.albums?.includes(f.key);
    case 'person':
      return !r.trash && !r.linkHidden && !!r.people?.includes(f.key);
    default:
      return false;
  }
}

export function filterKey(f) {
  return [f.kind, f.key ?? '', f.label ?? ''].join('\u001f');
}

/** Sortierung wie die App: Ortszeit absteigend, dann ID absteigend. */
export function compareRecs(a, b) {
  if (a.lt !== b.lt) return b.lt - a.lt;
  return a.id < b.id ? 1 : a.id > b.id ? -1 : 0;
}

// Dateitypen wie der Server (server/src/Media/MediaTypes.php)
const RAW_EXT = ['dng', 'cr2', 'cr3', 'crw', 'nef', 'nrw', 'arw', 'srf', 'sr2', 'orf', 'rw2', 'raf', 'pef', 'srw', 'raw', '3fr', 'erf', 'kdc', 'mrw', 'x3f', 'iiq', 'rwl'];
const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'avif', 'bmp', 'tif', 'tiff', 'insp'];
const VIDEO_EXT = ['mp4', 'm4v', 'mov', '3gp', '3g2', 'mkv', 'webm', 'avi', 'mts', 'm2ts', 'mpg', 'mpeg', 'wmv', 'mp', 'insv', 'lrv'];
/** Insta360-Originale (Dual-Fisheye): die Vorschau erzeugt der Server (equirektangular umgerechnet) */
export const CAMERA_360_EXT = ['insv', 'insp', 'lrv'];

export function fileExt(name) {
  const i = name.lastIndexOf('.');
  return i > 0 ? name.slice(i + 1).toLowerCase() : '';
}

/** 'image' | 'video' | null (nicht unterstützt) */
export function typeForFilename(name) {
  const e = fileExt(name);
  if (VIDEO_EXT.includes(e)) return 'video';
  if (IMAGE_EXT.includes(e) || RAW_EXT.includes(e)) return 'image';
  return null;
}

/** Kann der Browser das Original direkt als Bild anzeigen? (HEIC/RAW/TIFF nicht) */
export function browserCanShowImage(r) {
  if (r.video || r.raw) return false;
  return ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp'].includes(r.mime);
}

export function formatBytes(n) {
  if (!Number.isFinite(n)) return '–';
  if (n < 1024) return `${n} B`;
  const units = ['KB', 'MB', 'GB', 'TB'];
  let v = n / 1024;
  let i = 0;
  while (v >= 1024 && i < units.length - 1) {
    v /= 1024;
    i++;
  }
  return `${v.toLocaleString(intlTag(), { maximumFractionDigits: v < 10 ? 1 : 0 })} ${units[i]}`;
}

export const BACKUP_LABELS = labels('photos.backup', ['verified', 'stored', 'pending', 'failed']);
