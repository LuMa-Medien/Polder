// Seite ↔ Service Worker (sw.js): Marken für Video-Streaming und Downloads.
// Ohne aktiven Service Worker (z. B. erzwungenes Neuladen mit Umschalt, privates Fenster in Firefox)
// fallen Video und Download auf „ganze Datei per fetch als Blob“ zurück.
//
// Eine Marke steht für genau eine erlaubte API-Anfrage: Medien-Original (Streaming/Download),
// Datei-Inhalt (Video-Streaming und Download), ZIP eines Ordners bzw. mehrerer Knoten (POST) und Dateien
// aus Backup-Snapshots.
// Token und – für Snapshots – das Entsperr-Token des Backup-Passworts holt der Service Worker
// bei der Seite (MessageChannel); sie stehen nie in einer URL.

import { toast } from './dom.js';
import { t } from './i18n.js';
import { clearUnlock, unlockToken } from './unlock.js';

let getToken = () => null;
const tickets = new Map(); // Marke → { path, kind, method, body, needsUnlock, mediaId? }

function nonce() {
  const b = crypto.getRandomValues(new Uint8Array(18));
  return btoa(String.fromCharCode(...b)).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
}

export async function registerServiceWorker(tokenFn) {
  getToken = tokenFn;
  if (!('serviceWorker' in navigator)) return;
  navigator.serviceWorker.addEventListener('message', (e) => {
    if (e.origin && e.origin !== location.origin) return;
    if (e.data?.type === 'polder-download-failed') return downloadFailed(e.data);
    if (e.data?.type !== 'polder-resolve' || !e.ports[0]) return;
    const t = tickets.get(e.data.nonce);
    const token = getToken();
    if (!t || !token) {
      e.ports[0].postMessage(null);
    } else {
      e.ports[0].postMessage({
        mediaId: t.mediaId, // ältere Service Worker kennen nur diese Form
        path: t.path,
        method: t.method,
        body: t.body,
        kind: t.kind,
        token,
        unlockToken: t.needsUnlock ? unlockToken() : null,
      });
    }
    if (t?.kind === 'download') setTimeout(() => tickets.delete(e.data.nonce), 1000);
  });
  try {
    await navigator.serviceWorker.register('/sw.js', { scope: '/', updateViaCache: 'none' });
  } catch {
    /* ohne Service Worker geht es mit dem Rückfallweg weiter */
  }
}

/** Download über den Service Worker fehlgeschlagen: Grund anzeigen (das iframe zeigt nichts an). */
export function downloadFailed({ status, code, message } = {}) {
  let text = t('backup.dbdumps.download_failed');
  if (code === 'backup_locked') {
    clearUnlock(); // die Freischaltung gilt nicht mehr: beim nächsten Versuch wird das Passwort abgefragt
    text = t('backup.dl.unlock_expired');
  } else if (code === 'storage_unavailable' || status === 503) text = t('backup.dl.storage_unavailable');
  else if (status === 404) text = t('backup.dl.file_gone');
  else if (status === 401) text = t('backup.dl.session_expired');
  else if (message) text = `${t('backup.dbdumps.download_failed')}: ${message}`;
  toast(text, { error: true, timeout: 8000 });
}

/** Steuert ein Service Worker diese Seite? */
export function swActive() {
  return !!navigator.serviceWorker?.controller;
}

export function streamUrl(mediaId) {
  const n = nonce();
  tickets.set(n, { mediaId, path: `/api/v1/media/${mediaId}/original`, kind: 'stream', method: 'GET' });
  return `/_sw/stream/${n}`;
}

/**
 * Streaming-Marke für eine erlaubte API-Anfrage (Pfad inkl. /api/v1 und Query), z. B. Videos aus „Dateien“
 * (`/api/v1/files/nodes/<id>/content`). Der Service Worker reicht Range-Anfragen durch; freigeben mit releaseUrl.
 */
export function streamApiUrl(path) {
  const n = nonce();
  tickets.set(n, { path, kind: 'stream', method: 'GET' });
  return `/_sw/stream/${n}`;
}

export function releaseUrl(url) {
  const n = url?.split('/').pop();
  if (n) tickets.delete(n);
}

export function downloadUrl(mediaId) {
  return apiDownloadUrl(`/api/v1/media/${mediaId}/original`, { mediaId });
}

/**
 * Download-Marke für eine erlaubte API-Anfrage (Pfad inkl. /api/v1 und Query).
 * @param {string} path z. B. „/api/v1/files/nodes/<id>/content“
 * @param {{method?: 'GET'|'POST', json?: any, needsUnlock?: boolean, mediaId?: string}} o
 */
export function apiDownloadUrl(path, { method = 'GET', json, needsUnlock = false, mediaId } = {}) {
  const n = nonce();
  tickets.set(n, { path, kind: 'download', method, body: json === undefined ? undefined : JSON.stringify(json), needsUnlock, mediaId });
  setTimeout(() => tickets.delete(n), 60_000);
  return `/_sw/download/${n}`;
}

/** Bei Abmeldung: alle Marken (auch die gemerkten Tokens im Service Worker) verwerfen. */
export function forgetAll() {
  tickets.clear();
  navigator.serviceWorker?.controller?.postMessage({ type: 'polder-forget' });
}
