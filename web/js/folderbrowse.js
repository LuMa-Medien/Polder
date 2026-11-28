// Ordner eines Geräts live abfragen (docs/API.md „Ordnerauswahl“): Anfrage stellen, dann alle 500 ms
// nachfragen, bis der Agent geantwortet hat (höchstens 60 s). Ohne DOM; `request` ist austauschbar (Tests).

import { api, ApiError } from './api.js';
import { normalizeEntries } from './folderpick.js';
import { t } from './i18n.js';

export const BROWSE_POLL_MS = 500;
export const BROWSE_TIMEOUT_MS = 60_000;
/** Gleichzeitige Anfragen je Gerät (Server: höchstens 10 offene; wir bleiben deutlich darunter). */
export const BROWSE_PARALLEL = 4;
const MAX_POLL_FAILURES = 4;

/** Fehler mit `code` ('offline' | 'expired' | 'timeout' | 'busy' | 'device' | 'gone' | 'network' | 'aborted'). */
export class BrowseError extends Error {
  constructor(code, message) {
    super(message);
    this.code = code;
  }
}

const sleepDefault = (ms, signal) =>
  new Promise((resolve, reject) => {
    const id = setTimeout(resolve, ms);
    signal?.addEventListener('abort', () => { clearTimeout(id); reject(new BrowseError('aborted', t('backup.browse.aborted'))); }, { once: true });
  });

/** API-Fehler in eine verständliche Meldung übersetzen. */
export function describeBrowseError(e) {
  if (e instanceof BrowseError) return e;
  if (e instanceof ApiError) {
    if (e.code === 'device_offline') return new BrowseError('offline', t('backup.browse.offline'));
    if (e.status === 404) return new BrowseError('gone', t('backup.device.gone'));
    if (e.status === 429) return new BrowseError('busy', t('backup.browse.busy'));
    if (e.status === 0) return new BrowseError('network', t('backup.browse.no_connection'));
    return new BrowseError('network', e.message || t('backup.browse.request_failed'));
  }
  return new BrowseError('network', e?.message || t('backup.browse.request_failed'));
}

/**
 * Ordner unter `path` auflisten (leer = Wurzeln: Laufwerke bzw. `/`).
 * @param {string} deviceId
 * @param {string} path
 * @param {{request?: typeof api, sleep?: (ms: number, signal?: AbortSignal) => Promise<void>, now?: () => number,
 *          signal?: AbortSignal, timeoutMs?: number, pollMs?: number, onWaiting?: (elapsedMs: number) => void}} [o]
 * @returns {Promise<{entries: object[], truncated: boolean}>} bereinigte Einträge (folderpick.normalizeEntries)
 */
export async function browseDevice(deviceId, path, o = {}) {
  const { request = api, sleep = sleepDefault, now = () => Date.now(), signal, timeoutMs = BROWSE_TIMEOUT_MS, pollMs = BROWSE_POLL_MS, onWaiting } = o;
  const base = `/devices/${encodeURIComponent(deviceId)}/browse`;
  const started = now();
  let created;
  try {
    created = await request(base, { method: 'POST', json: { path }, retries: 0, signal });
  } catch (e) {
    if (signal?.aborted) throw new BrowseError('aborted', t('backup.browse.aborted'));
    throw describeBrowseError(e);
  }
  const id = created?.requestId;
  if (typeof id !== 'string' || !id) throw new BrowseError('network', t('backup.browse.unexpected'));
  let failures = 0;
  for (;;) {
    if (signal?.aborted) throw new BrowseError('aborted', t('backup.browse.aborted'));
    if (now() - started >= timeoutMs) throw new BrowseError('timeout', t('backup.browse.timeout'));
    await sleep(pollMs, signal);
    let res;
    try {
      res = await request(`${base}/${encodeURIComponent(id)}`, { retries: 0, signal });
      failures = 0;
    } catch (e) {
      if (signal?.aborted) throw new BrowseError('aborted', t('backup.browse.aborted'));
      // Unbekannte Anfrage-ID (zu alt, schon gelöscht) heißt: abgelaufen
      if (e instanceof ApiError && e.status === 404) throw new BrowseError('expired', t('backup.browse.expired'));
      const err = describeBrowseError(e);
      // Kurze Aussetzer (Netz, 5xx) überbrücken; eindeutige Fehler sofort melden
      if ((err.code === 'network' || err.code === 'busy') && ++failures < MAX_POLL_FAILURES) continue;
      throw err;
    }
    if (res?.state === 'done') return { entries: normalizeEntries(res.entries, { keepOrder: path === '' }), truncated: res.truncated === true };
    if (res?.state === 'error') {
      const why = typeof res.error === 'string' && res.error.trim() ? res.error.trim() : t('backup.browse.unknown_error');
      throw new BrowseError('device', t('backup.browse.device_error', { why }));
    }
    if (res?.state === 'expired') throw new BrowseError('expired', t('backup.browse.expired'));
    onWaiting?.(now() - started);
  }
}

/** Begrenzt gleichzeitige Anfragen (wartende werden der Reihe nach gestartet). */
export function createLimiter(limit = BROWSE_PARALLEL) {
  let running = 0;
  const queue = [];
  const pump = () => {
    while (running < limit && queue.length) {
      const job = queue.shift();
      running++;
      job.fn().then(job.resolve, job.reject).finally(() => {
        running--;
        pump();
      });
    }
  };
  return (fn) => new Promise((resolve, reject) => {
    queue.push({ fn, resolve, reject });
    pump();
  });
}
