// Gemeinsame Bausteine für Foto- und Datei-Uploads: SHA-256 im Web Worker, Upload-Stücke per XHR
// (mit Fortschritt), Wiederholungsregeln und Einsammeln von Drag-&-Drop-Ordnern.

import { ApiError, authHeader, notifyUnauthorized } from './api.js';
import { t } from './i18n.js';
import { API_BASE } from './config.js';

export const PARALLEL = 2;
export const MAX_ATTEMPTS = 8;
export const RETRIABLE = new Set(['network', 'rate_limited', 'storage_unavailable', 'insufficient_storage', 'internal']);

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

let worker = null;
let jobSeq = 0;
const jobs = new Map();

export function hashFile(file, onProgress) {
  if (!worker) {
    worker = new Worker('/js/hash-worker.js', { type: 'module' });
    worker.onmessage = (e) => {
      const job = jobs.get(e.data.id);
      if (!job) return;
      if (e.data.type === 'progress') job.onProgress(e.data.done / e.data.total);
      else {
        jobs.delete(e.data.id);
        if (e.data.type === 'done') job.resolve(e.data.hex);
        else job.reject(new Error(e.data.message));
      }
    };
  }
  const id = ++jobSeq;
  return new Promise((resolve, reject) => {
    jobs.set(id, { resolve, reject, onProgress });
    worker.postMessage({ type: 'hash', id, file });
  });
}

/**
 * Ein Stück per XHR (fetch kennt keinen Upload-Fortschritt). Liefert den neuen Offset.
 * `endpoint` (Workspace-Links): eigener Basis-Pfad und eigene Kopfzeilen statt der Anmeldung.
 * @param {{base?: string, auth?: boolean, headers?: object}} [endpoint]
 */
export function patchChunk(uploadId, offset, blob, onProgress, signal, endpoint = {}) {
  const { base = '/uploads', auth = true, headers = {} } = endpoint;
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('PATCH', `${API_BASE}${base}/${uploadId}`);
    for (const [k, v] of Object.entries(auth ? authHeader() : headers)) xhr.setRequestHeader(k, v);
    xhr.setRequestHeader('Upload-Offset', String(offset));
    xhr.setRequestHeader('Content-Type', 'application/offset+octet-stream');
    xhr.upload.onprogress = (e) => onProgress(offset + e.loaded);
    xhr.onload = () => {
      if (xhr.status === 204) {
        const n = Number(xhr.getResponseHeader('Upload-Offset'));
        return Number.isFinite(n) ? resolve(n) : reject(new ApiError(500, 'internal', t('photos.uploadcore.offset_missing')));
      }
      let err = new ApiError(xhr.status, xhr.status === 404 ? 'not_found' : 'internal', t('photos.uploadcore.http_error', { status: xhr.status }));
      try {
        const d = JSON.parse(xhr.responseText);
        if (d?.error) {
          const { code, message, ...extra } = d.error;
          err = new ApiError(xhr.status, code, message, extra);
        }
      } catch {
        /* kein JSON (z. B. von nginx) */
      }
      if (xhr.status === 413) err = new ApiError(413, 'payload_too_large', t('photos.uploadcore.too_big'));
      if (xhr.status === 429) err = new ApiError(429, 'rate_limited', t('photos.uploadcore.rate'));
      // 503 storage_unavailable (Storage Box weg, sehr große Dateien) bzw. 429: Wartezeit des Servers übernehmen
      if (xhr.status === 503 || xhr.status === 429) err.retryAfter = Number(xhr.getResponseHeader('Retry-After')) || null;
      if (xhr.status === 401 && auth) notifyUnauthorized();
      reject(err);
    };
    xhr.onerror = () => reject(new ApiError(0, 'network', t('photos.uploadcore.network')));
    xhr.ontimeout = xhr.onerror;
    signal.addEventListener('abort', () => xhr.abort(), { once: true });
    xhr.onabort = () => reject(new DOMException('Aborted', 'AbortError'));
    xhr.send(blob);
  });
}


export function dirOf(relPath) {
  const i = relPath.lastIndexOf('/');
  return i > 0 ? relPath.slice(0, i) : '';
}

/**
 * Dateien und Ordner aus einem Drop einsammeln (Ordner rekursiv, per webkitGetAsEntry).
 * Liefert die Dateien mit ihrem Ordnerpfad (relativ zum Ablageort, „Urlaub/2024“) und die
 * leeren Ordner, damit auch sie angelegt werden können.
 * @returns {Promise<{files: {file: File, dir: string}[], emptyDirs: string[]}>}
 */
export async function collectDropTree(dt) {
  const files = [];
  const emptyDirs = [];
  const entries = [...dt.items].filter((i) => i.kind === 'file').map((i) => i.webkitGetAsEntry?.() || null);
  if (!entries.length || entries.some((e) => e === null)) {
    for (const f of dt.files) files.push({ file: f, dir: '' });
    return { files, emptyDirs };
  }
  const walk = async (entry, dir) => {
    if (entry.isFile) {
      const file = await new Promise((res, rej) => entry.file(res, rej));
      files.push({ file, dir });
    } else if (entry.isDirectory) {
      const reader = entry.createReader();
      const sub = dir ? `${dir}/${entry.name}` : entry.name;
      let any = false;
      for (;;) {
        const batch = await new Promise((res, rej) => reader.readEntries(res, rej));
        if (!batch.length) break;
        any = true;
        for (const e of batch) await walk(e, sub);
      }
      if (!any) emptyDirs.push(sub);
    }
  };
  for (const e of entries) await walk(e, '');
  return { files, emptyDirs };
}

/** Wie collectDropTree, nur die Dateien (Foto-Upload kennt keine leeren Ordner). */
export async function collectDrop(dt) {
  return (await collectDropTree(dt)).files;
}
