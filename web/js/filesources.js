// Datenquellen für Vorschauen im Dateien-Bereich (angemeldet; docs/API.md „Vorschauen für Dateien“):
// Vorschaubilder und große Vorschauen per fetch mit Bearer-Header (GET /files/nodes/{id}/preview/{thumb|large}
// mit ?version=, damit die unveränderliche Antwort im Browser-Cache zur Version passt), Originale darstellbarer
// Bilder als Blob mit selbst festgelegtem Typ, Videos über den Service Worker (/_sw/stream/<marke> →
// GET /files/nodes/{id}/content mit Range) bzw. ohne Service Worker als ganzes Blob (bis VIDEO_BLOB_MAX_BYTES).
// 360°-Abspielversionen (LRV, vom PC erzeugt) ebenso über GET /files/nodes/{id}/playback/{playbackId};
// „Original (volle Qualität)“ liest das Original stückweise per Range (apiFetch mit Bearer-Header, dualtrack.js).

import { apiFetch, ApiError } from './api.js';
import { httpRangeSource } from './dualtrack.js';
import { downloadNode } from './filedl.js';
import { browserImageType, versionQuery, VIDEO_BLOB_MAX_BYTES } from './filepreview.js';
import { t } from './i18n.js';
import { NodeThumbs } from './nodethumbs.js';
import { releaseUrl, streamApiUrl, swActive } from './swbridge.js';

/** Typen für Video-Blobs (der Upload-MIME-Typ wird nur übernommen, wenn er hier steht). */
const SAFE_VIDEO_TYPES = new Set(['video/mp4', 'video/webm', 'video/quicktime', 'video/ogg', 'video/x-matroska']);

/** Antwort stückweise lesen (Fortschritt ab 2 MB); liefert die Teile. */
async function readAll(res, expected, onProgress) {
  const total = Number(res.headers.get('Content-Length')) || expected || 0;
  if (!onProgress || !res.body || total <= 2_000_000) return [await res.arrayBuffer()];
  const reader = res.body.getReader();
  const parts = [];
  let got = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    parts.push(value);
    got += value.length;
    onProgress(got / Math.max(1, total), total);
  }
  return parts;
}

/** Vorschaubilder des Dateien-Bereichs (eine Instanz je Anmeldung, main.js; beim Abmelden clear()). */
export function createFileThumbs() {
  return new NodeThumbs({
    area: 'files',
    fetchThumb: async (node, signal) => {
      const res = await apiFetch(`/files/nodes/${node.id}/preview/thumb${versionQuery(node)}`, { signal, cache: 'default', retries: 0 });
      return res.blob();
    },
  });
}

/**
 * Quelle für FileViewer im Dateien-Bereich.
 * @param {NodeThumbs} thumbs
 */
export function filesSource(thumbs) {
  return {
    thumbUrl: (node) => thumbs?.get(node) || null,

    async image(node, variant, signal, onProgress) {
      if (variant === 'large') {
        const res = await apiFetch(`/files/nodes/${node.id}/preview/large${versionQuery(node)}`, { signal, cache: 'default', retries: 1 });
        return new Blob([await res.blob()], { type: 'image/webp' });
      }
      // Original nur für Formate, die der Browser selbst darstellt; Typ allein aus der Endung (nie HTML/SVG)
      const type = browserImageType(node);
      if (!type) return null;
      const res = await apiFetch(`/files/nodes/${node.id}/content${versionQuery(node)}`, { signal, cache: 'default' });
      return new Blob(await readAll(res, node.size, onProgress), { type });
    },

    /** playback: Abspielversion (filepreview.js fileCandidates) oder null = Original */
    async video(node, signal, onProgress, playback = null) {
      const path = playback
        ? `/files/nodes/${node.id}/playback/${encodeURIComponent(playback.playbackId)}`
        : `/files/nodes/${node.id}/content${versionQuery(node)}`;
      const size = playback ? playback.size ?? 0 : node.size ?? 0;
      if (swActive()) {
        const src = streamApiUrl(`/api/v1${path}`);
        return { src, release: () => releaseUrl(src) };
      }
      // Rückfall ohne Service Worker: ganze Datei laden (nur bis zu einer vernünftigen Größe)
      if (size > VIDEO_BLOB_MAX_BYTES) {
        throw new ApiError(0, 'too_large', t('files.src.no_sw_video'));
      }
      onProgress?.(0, size);
      const res = await apiFetch(path, { signal, cache: 'default' });
      const parts = await readAll(res, size, onProgress);
      const mime = playback ? 'video/mp4' : String(node.mimeType || '').toLowerCase();
      const src = URL.createObjectURL(new Blob(parts, { type: SAFE_VIDEO_TYPES.has(mime) ? mime : 'video/mp4' }));
      return { src, release: () => URL.revokeObjectURL(src) };
    },

    /** Range-Zugriff auf das Original (aktuelle Version) für „Original (volle Qualität)“. */
    range(node) {
      const path = `/files/nodes/${node.id}/content${versionQuery(node)}`;
      return httpRangeSource(node.size ?? 0, (headers, signal) => apiFetch(path, { headers, signal, cache: 'no-store', retries: 1 }));
    },

    download: (node) => downloadNode(node),
  };
}
