// Zugriff auf die API (docs/API.md). Das Token geht ausschließlich im Header
// „Authorization: Bearer …“ mit – nie in einer URL.

import { API_BASE } from './config.js';
import { locale, t } from './i18n.js';

export class ApiError extends Error {
  constructor(status, code, message, extra = {}) {
    super(message || code);
    this.status = status;
    this.code = code;
    this.extra = extra;
  }
}

const MESSAGES = {
  get network() { return t('common.err_network'); },
  get rate_limited() { return t('common.err_rate_limited'); },
  get storage_unavailable() { return t('common.err_storage_unavailable'); },
  get insufficient_storage() { return t('common.err_insufficient_storage'); },
  get internal() { return t('common.err_server'); },
};

let getToken = () => null;
let onUnauthorized = () => {};
let onBlocked = () => {};
let onModuleDisabled = () => {};

export function configureApi({ token, unauthorized, blocked, moduleDisabled }) {
  getToken = token;
  onUnauthorized = unauthorized;
  onBlocked = blocked || (() => {});
  onModuleDisabled = moduleDisabled || (() => {});
}

/** Für Anfragen außerhalb von apiFetch (XHR-Uploads): Sitzung ungültig. */
export function notifyUnauthorized() {
  onUnauthorized();
}

export function authHeader() {
  const t = getToken();
  return t ? { Authorization: `Bearer ${t}` } : {};
}

const sleep = (ms, signal) =>
  new Promise((resolve, reject) => {
    const id = setTimeout(resolve, ms);
    signal?.addEventListener('abort', () => { clearTimeout(id); reject(signal.reason ?? new DOMException('Abgebrochen', 'AbortError')); }, { once: true });
  });

function retryAfter(res) {
  const v = Number(res.headers.get('Retry-After'));
  return Number.isFinite(v) && v > 0 ? Math.min(v, 30) * 1000 : 5000;
}

/**
 * Anfrage an die API; liefert die Response (2xx/3xx) oder wirft ApiError.
 * @param {string} path z. B. '/media?limit=200'
 * @param {{method?:string, json?:any, body?:BodyInit, headers?:object, signal?:AbortSignal, auth?:boolean, retries?:number, cache?:RequestCache}} o
 */
export async function apiFetch(path, o = {}) {
  const { method = 'GET', json, body, headers = {}, signal, auth = true, retries = 2, cache = 'no-store' } = o;
  const hdrs = { 'Accept-Language': locale(), ...headers };
  if (auth) Object.assign(hdrs, authHeader());
  let payload = body;
  if (json !== undefined) {
    hdrs['Content-Type'] = 'application/json';
    payload = JSON.stringify(json);
  }
  for (let attempt = 0; ; attempt++) {
    let res;
    try {
      res = await fetch(API_BASE + path, { method, headers: hdrs, body: payload, signal, cache, credentials: 'omit', referrerPolicy: 'no-referrer' });
    } catch (e) {
      if (e?.name === 'AbortError') throw e;
      throw new ApiError(0, 'network', MESSAGES.network);
    }
    if (res.ok || res.status === 304) return res;
    if ((res.status === 429 || res.status === 503) && attempt < retries) {
      await sleep(retryAfter(res), signal);
      continue;
    }
    let err = null;
    try {
      const data = await res.json();
      if (data?.error) {
        const { code, message, ...extra } = data.error;
        err = new ApiError(res.status, code, MESSAGES[code] && code !== 'internal' ? MESSAGES[code] : message, extra);
      }
    } catch {
      /* kein JSON */
    }
    err ??= new ApiError(res.status, res.status === 404 ? 'not_found' : 'internal', res.status === 404 ? t('common.err_not_found') : t('common.err_http', { status: res.status }));
    if (res.status === 429) err.retryAfter = Number(res.headers.get('Retry-After')) || null; // Sekunden (z. B. Passwort-Fehlversuche)
    if (res.status === 401 && auth && err.code === 'unauthorized') onUnauthorized();
    // Modul inzwischen abgeschaltet (404 module_disabled): die Oberfläche lädt die Modulauswahl neu und blendet den Bereich aus
    if (res.status === 404 && err.code === 'module_disabled') onModuleDisabled(err);
    if (res.status === 403 && auth && (err.code === 'account_blocked' || err.code === 'account_pending')) onBlocked(err.code);
    throw err;
  }
}

/** JSON-Anfrage; liefert den geparsten Body bzw. null bei 204. */
export async function api(path, o = {}) {
  const res = await apiFetch(path, o);
  if (res.status === 204) return null;
  return res.json();
}

/**
 * Token-Bucket + Parallelitätsgrenze für Hintergrundanfragen (einzelne Vorschauen),
 * damit die nginx-Grenze (20 Anfragen/s je IP, Spitze 100) nie erreicht wird – auch nicht,
 * wenn das Handy im selben Netz gleichzeitig sichert.
 */
export class RateLimiter {
  constructor({ rate, burst, concurrency }) {
    this.rate = rate;
    this.burst = burst;
    this.tokens = burst;
    this.concurrency = concurrency;
    this.running = 0;
    this.queue = [];
    this.last = performance.now();
    this.pausedUntil = 0;
    this.timer = null;
  }

  /** Führt fn aus, sobald erlaubt. Abgebrochene Aufträge werden übersprungen. */
  run(fn, signal) {
    return new Promise((resolve, reject) => {
      this.queue.push({ fn, signal, resolve, reject });
      this.pump();
    });
  }

  pause(ms) {
    this.pausedUntil = Math.max(this.pausedUntil, performance.now() + ms);
    this.pump();
  }

  pump() {
    const now = performance.now();
    this.tokens = Math.min(this.burst, this.tokens + ((now - this.last) / 1000) * this.rate);
    this.last = now;
    while (this.queue.length && this.queue[0].signal?.aborted) {
      this.queue.shift().reject(new DOMException('Abgebrochen', 'AbortError'));
    }
    if (now < this.pausedUntil) return this.schedule(this.pausedUntil - now);
    while (this.queue.length && this.running < this.concurrency && this.tokens >= 1) {
      const job = this.queue.shift();
      if (job.signal?.aborted) {
        job.reject(new DOMException('Abgebrochen', 'AbortError'));
        continue;
      }
      this.tokens -= 1;
      this.running++;
      Promise.resolve()
        .then(job.fn)
        .then(job.resolve, job.reject)
        .finally(() => {
          this.running--;
          this.pump();
        });
    }
    if (this.queue.length && this.tokens < 1) this.schedule(((1 - this.tokens) / this.rate) * 1000);
  }

  schedule(ms) {
    if (this.timer) return;
    this.timer = setTimeout(() => {
      this.timer = null;
      this.pump();
    }, Math.max(10, ms));
  }

  /** Wartende Aufträge verwerfen (z. B. bei Abmeldung). */
  clear() {
    for (const job of this.queue.splice(0)) job.reject(new DOMException('Abgebrochen', 'AbortError'));
  }
}
