// Zugriff über einen Workspace-Link ohne Konto (docs/API.md „Workspaces“, Abschnitt „Öffentlicher Zugriff“).
// Das Token steht nur im Speicher (und im Fragment der Adresse) und geht ausschließlich im Header
// „X-Workspace-Token“ an den Server – nie in Pfad oder Query, nie in localStorage. Die Sitzung nach der
// Passworteingabe („X-Workspace-Session“, 12 h) liegt in sessionStorage unter einem aus dem Token
// abgeleiteten Schlüssel, damit ein Neuladen nicht erneut nach dem Passwort fragt.

import { api, apiFetch, ApiError } from './api.js';
import { httpRangeSource } from './dualtrack.js';
import { t } from './i18n.js';
import { isUuid } from './routes.js';
import { parseStoredSession, safeDownloadUrl, sessionKey } from './workspaces.js';

const BASE = '/public/workspace';

function defaultStorage() {
  try {
    return window.sessionStorage;
  } catch {
    return null;
  }
}

const q = (params) => {
  const u = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') u.set(k, String(v));
  const s = u.toString();
  return s ? `?${s}` : '';
};

/** Knoten-ID für einen Pfad: 'root' oder eine UUID – alles andere wird gar nicht erst angefragt. */
function nodeId(id) {
  if (id === null || id === undefined || id === 'root') return 'root';
  if (!isUuid(id)) throw new ApiError(404, 'not_found', t('files.cli.not_found'));
  return id.toLowerCase();
}

export class WorkspaceClient {
  /**
   * @param {string} token Workspace-Token aus dem Fragment
   * @param {{storage?: Storage|null, origin?: string, onLocked?: () => void}} o
   */
  constructor(token, { storage = defaultStorage(), origin = globalThis.location?.origin || 'https://polder.invalid', onLocked = null } = {}) {
    this.token = token;
    this.storage = storage;
    this.origin = origin;
    this.onLocked = onLocked;
    this.key = sessionKey(token);
    this.session = null;
    try {
      this.session = parseStoredSession(this.storage?.getItem(this.key))?.session || null;
    } catch {
      this.session = null;
    }
  }

  headers() {
    const hdrs = { 'X-Workspace-Token': this.token };
    if (this.session) hdrs['X-Workspace-Session'] = this.session;
    return hdrs;
  }

  saveSession(session, expiresAt) {
    this.session = session;
    try {
      this.storage?.setItem(this.key, JSON.stringify({ session, expiresAt: expiresAt ?? null }));
    } catch {
      /* ohne sessionStorage gilt die Sitzung nur bis zum Neuladen */
    }
  }

  clearSession() {
    this.session = null;
    try {
      this.storage?.removeItem(this.key);
    } catch {
      /* nichts zu tun */
    }
  }

  /** 401 (Passwort nötig, Sitzung abgelaufen oder beendet): Sitzung verwerfen und melden. */
  check401(e) {
    if (e instanceof ApiError && e.status === 401) {
      this.clearSession();
      this.onLocked?.();
    }
    return e;
  }

  async request(path, o = {}) {
    try {
      return await api(BASE + path, { retries: 1, ...o, auth: false, headers: { ...this.headers(), ...(o.headers || {}) } });
    } catch (e) {
      throw this.check401(e);
    }
  }

  /** GET /public/workspace → { name, ownerName, canUpload, canView, passwordRequired, unlocked, expiresAt, maxFileBytes } */
  info() {
    return this.request('', { retries: 0 });
  }

  /** Passwort prüfen; die Sitzung wird gemerkt. Fehler: 403 falsch, 429 zu viele Versuche (retryAfter). */
  async unlock(password) {
    const res = await api(`${BASE}/unlock`, { method: 'POST', json: { password }, retries: 0, auth: false, headers: { 'X-Workspace-Token': this.token } });
    if (!res || typeof res.session !== 'string') throw new ApiError(500, 'internal', 'Unerwartete Antwort des Servers');
    this.saveSession(res.session, res.expiresAt);
    return res;
  }

  /** Inhalt eines Ordners im Workspace (null/'root' = Zielordner). */
  async children(id, { cursor, limit = 200, sort = 'name', order = 'asc', signal } = {}) {
    return this.request(`/folders/${nodeId(id)}/children${q({ cursor, limit, sort, order })}`, { signal });
  }

  /**
   * Signierte Download-Adresse für eine Datei bzw. einen Ordner als ZIP ('root' = alles); mit playbackId die einer
   * 360°-Abspielversion der Datei (children[].preview.playback).
   * Nur Pfade unter /api/v1/public/workspace/dl/ auf dem eigenen Ursprung werden angenommen.
   */
  async downloadUrl(id, playbackId = null) {
    const o = { method: 'POST', retries: 0 };
    if (playbackId) {
      if (!isUuid(playbackId)) throw new ApiError(404, 'not_found', t('files.cli.not_found'));
      o.json = { playbackId: playbackId.toLowerCase() };
    }
    const res = await this.request(`/nodes/${nodeId(id)}/download`, o);
    const url = safeDownloadUrl(res?.url, this.origin);
    if (!url) throw new ApiError(500, 'internal', t('files.cli.bad_url'));
    return url;
  }

  /**
   * Range-Zugriff auf eine Datei über ihre signierte Adresse („Original (volle Qualität)“, dualtrack.js). Die Adresse
   * gilt 10 min: nach 8 min bzw. nach 403/404 wird einmal eine neue geholt. Ohne Header und ohne Cookies – die
   * Adresse trägt die Signatur; das Token geht dabei nur an POST …/download.
   */
  rangeSource(id, size, fetchFn = (...a) => globalThis.fetch(...a), now = () => Date.now()) {
    let url = null;
    let at = 0;
    const current = async (fresh) => {
      if (fresh || !url || now() - at > 8 * 60_000) {
        url = await this.downloadUrl(id);
        at = now();
      }
      return url;
    };
    return httpRangeSource(size, async (headers, signal) => {
      for (let attempt = 0; ; attempt++) {
        let res;
        try {
          res = await fetchFn(await current(attempt > 0), { headers, signal, credentials: 'omit', referrerPolicy: 'no-referrer', cache: 'no-store', redirect: 'error' });
        } catch (e) {
          if (e?.name === 'AbortError') throw e;
          throw new ApiError(0, 'network', t('common.err_network'));
        }
        if (res.ok) return res;
        if (attempt === 0 && (res.status === 403 || res.status === 404)) continue; // abgelaufen bzw. widerrufen?
        throw new ApiError(res.status, res.status === 404 ? 'not_found' : 'internal', res.status === 404 ? t('files.cli.gone') : t('files.cli.error', { status: res.status }));
      }
    });
  }

  /**
   * Vorschau (WebP) als Blob: 'thumb' (≈ 320 px) oder 'large' (≈ 2048 px). Angefragt wird sie nur für Einträge mit
   * preview.thumb bzw. preview.large = true (filepreview.js); 404 (noch keine) wirft ApiError wie jeder Fehler.
   */
  async preview(id, variant, signal) {
    if (variant !== 'thumb' && variant !== 'large') throw new ApiError(404, 'not_found', t('files.cli.not_found'));
    try {
      const res = await apiFetch(`${BASE}/nodes/${nodeId(id)}/${variant}`, { auth: false, headers: this.headers(), signal, retries: 0, cache: 'default' });
      const blob = await res.blob();
      return blob.size ? blob : null;
    } catch (e) {
      throw this.check401(e);
    }
  }

  /** GET /public/workspace/nodes/{id}/thumb */
  thumb(id, signal) {
    return this.preview(id, 'thumb', signal);
  }

  /** GET /public/workspace/nodes/{id}/large */
  large(id, signal) {
    return this.preview(id, 'large', signal);
  }

  /** POST /public/workspace/uploads → { uploadId, offset, chunkSize, expiresAt } */
  startUpload(body, signal) {
    return this.request('/uploads', { method: 'POST', json: body, signal, retries: 0 });
  }

  /** Für Uploader.runUpload: Pfad der Stücke/complete und die Kopfzeilen dieses Links (kein DELETE im Vertrag). */
  uploadEndpoint() {
    return { base: `${BASE}/uploads`, auth: false, headers: this.headers(), cancel: false };
  }
}
