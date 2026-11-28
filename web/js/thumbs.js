// Vorschaubilder (thumb, ~320 px): bevorzugt gebündelt als Monatspaket (GET /packs/{id}, LMB1,
// stromweise gelesen), sonst einzeln (GET /media/{id}/previews/thumb, vom Browser-Cache gehalten).
// Alles wird per fetch mit Authorization-Header geholt und als Object-URL angezeigt; ein LRU
// mit Byte-Budget gibt Object-URLs wieder frei.

import { apiFetch, ApiError, RateLimiter } from './api.js';
import { PACK_MAX_BYTES, THUMB_CACHE_BYTES } from './config.js';
import { Lmb1Parser, sniffImageType } from './lmb1.js';

const PACK_LIST_TTL = 10 * 60_000;
const MAX_PACKS_PARALLEL = 2; // PHP-FPM hat nur wenige Prozesse – lange Downloads begrenzen

export class Thumbs {
  constructor() {
    this.cache = new Map(); // id → {url, size} (Einfügereihenfolge = LRU)
    this.bytes = 0;
    this.listeners = new Set();
    this.packsByPeriod = new Map();
    this.packState = new Map(); // packId → 'queued' | 'loading' | 'done' | 'failed'
    this.packList = null;
    this.packListAt = 0;
    this.packListLoading = null;
    this.packQueue = [];
    this.packRunning = 0;
    this.singles = new Map(); // id → AbortController
    this.missing = new Set(); // 404 in dieser Sitzung
    this.wanted = new Set();
    this.limiter = new RateLimiter({ rate: 8, burst: 30, concurrency: 4 });
    this.aborts = new Set();
  }

  /** Callback (id, url) für fertige Vorschauen. */
  subscribe(fn) {
    this.listeners.add(fn);
    return () => this.listeners.delete(fn);
  }

  get(id) {
    const e = this.cache.get(id);
    if (!e) return null;
    this.cache.delete(id);
    this.cache.set(id, e);
    return e.url;
  }

  has(id) {
    return this.cache.has(id);
  }

  /** Vorschau direkt übernehmen (z. B. nach einem Upload im Browser erzeugt). */
  putBlob(id, blob) {
    const old = this.cache.get(id);
    if (old) {
      URL.revokeObjectURL(old.url);
      this.bytes -= old.size;
      this.cache.delete(id);
    }
    const url = URL.createObjectURL(blob);
    this.cache.set(id, { url, size: blob.size });
    this.bytes += blob.size;
    this.evict();
    for (const fn of this.listeners) fn(id, url);
    return url;
  }

  evict() {
    if (this.bytes <= THUMB_CACHE_BYTES) return;
    for (const [id, e] of this.cache) {
      if (this.bytes <= THUMB_CACHE_BYTES * 0.9) break;
      if (this.wanted.has(id)) continue;
      URL.revokeObjectURL(e.url);
      this.bytes -= e.size;
      this.cache.delete(id);
    }
  }

  async ensurePackList() {
    if (this.packList && Date.now() - this.packListAt < PACK_LIST_TTL) return;
    if (this.packListLoading) return this.packListLoading;
    this.packListLoading = (async () => {
      try {
        const res = await apiFetch('/packs?variant=thumb');
        const data = await res.json();
        const byPeriod = new Map();
        for (const p of data.packs || []) {
          if (!byPeriod.has(p.period)) byPeriod.set(p.period, []);
          byPeriod.get(p.period).push(p);
        }
        // Neue Paket-IDs (Zusammenfassung über Nacht) werden neu geladen, bekannte bleiben „done“
        this.packsByPeriod = byPeriod;
        this.packList = data.packs || [];
      } catch {
        this.packList ??= [];
      } finally {
        this.packListAt = Date.now();
        this.packListLoading = null;
      }
    })();
    return this.packListLoading;
  }

  periodUsesPacks(period) {
    const packs = this.packsByPeriod.get(period);
    if (!packs) return false;
    const total = packs.reduce((s, p) => s + p.size, 0);
    return total <= PACK_MAX_BYTES;
  }

  /**
   * Die Ansicht meldet, was gerade sichtbar ist (inkl. etwas Vorlauf). Alles andere wird nicht
   * mehr angefordert; wartende Einzelanfragen werden verworfen.
   * @param {{id:string, period:string, thumb:boolean}[]} recs
   */
  async request(recs) {
    this.wanted = new Set(recs.map((r) => r.id));
    if (!this.packList) await this.ensurePackList();
    else if (Date.now() - this.packListAt > PACK_LIST_TTL) this.ensurePackList();

    // Nicht mehr sichtbare Einzelanfragen abbrechen
    for (const [id, ctrl] of this.singles) {
      if (!this.wanted.has(id)) {
        ctrl.abort();
        this.singles.delete(id);
      }
    }
    const wantedPeriods = new Set();
    for (const r of recs) {
      if (!r.thumb || this.cache.has(r.id) || this.missing.has(r.id)) continue;
      if (this.periodUsesPacks(r.period)) {
        const packs = this.packsByPeriod.get(r.period);
        const pending = packs.filter((p) => !this.packState.has(p.id) || this.packState.get(p.id) === 'queued');
        const loading = packs.some((p) => this.packState.get(p.id) === 'loading');
        if (pending.length || loading) {
          wantedPeriods.add(r.period);
          for (const p of pending) this.queuePack(p);
          continue;
        }
      }
      this.queueSingle(r.id);
    }
    // Noch nicht gestartete Pakete nicht mehr sichtbarer Monate verwerfen
    this.packQueue = this.packQueue.filter((p) => {
      if (wantedPeriods.has(p.period)) return true;
      this.packState.delete(p.id);
      return false;
    });
    this.pumpPacks();
  }

  queuePack(p) {
    if (this.packState.has(p.id)) return;
    this.packState.set(p.id, 'queued');
    this.packQueue.push(p);
  }

  pumpPacks() {
    while (this.packRunning < MAX_PACKS_PARALLEL && this.packQueue.length) {
      const p = this.packQueue.shift();
      this.packRunning++;
      this.packState.set(p.id, 'loading');
      this.loadPack(p)
        .then(() => this.packState.set(p.id, 'done'))
        .catch((e) => {
          if (e?.name === 'AbortError') this.packState.delete(p.id);
          else this.packState.set(p.id, 'failed');
        })
        .finally(() => {
          this.packRunning--;
          this.pumpPacks();
          // Was das Paket nicht enthielt, einzeln nachladen
          for (const fn of this.listeners) fn(null, null);
        });
    }
  }

  async loadPack(p) {
    const ctrl = new AbortController();
    this.aborts.add(ctrl);
    try {
      const res = await apiFetch(`/packs/${p.id}`, { signal: ctrl.signal });
      const reader = res.body.getReader();
      const parser = new Lmb1Parser();
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        for (const e of parser.push(value)) {
          if (e.variant !== 'thumb' || e.data.length === 0) continue;
          if (this.cache.has(e.id)) continue;
          this.putBlob(e.id, new Blob([e.data], { type: sniffImageType(e.data) }));
        }
      }
      parser.end();
    } finally {
      this.aborts.delete(ctrl);
    }
  }

  queueSingle(id) {
    if (this.singles.has(id)) return;
    const ctrl = new AbortController();
    this.singles.set(id, ctrl);
    this.limiter
      .run(async () => {
        const res = await apiFetch(`/media/${id}/previews/thumb`, { signal: ctrl.signal, cache: 'default', retries: 1 });
        const blob = await res.blob();
        if (!this.cache.has(id)) this.putBlob(id, blob.type.startsWith('image/') ? blob : new Blob([blob], { type: 'image/webp' }));
      }, ctrl.signal)
      .catch((e) => {
        if (e instanceof ApiError && e.status === 404) this.missing.add(id);
        if (e instanceof ApiError && e.status === 429) this.limiter.pause(10_000);
      })
      .finally(() => {
        if (this.singles.get(id) === ctrl) this.singles.delete(id);
      });
  }

  /** Nach neuen Vorschauen auf dem Server (Sync) erneut versuchen. */
  forgetMissing(id) {
    this.missing.delete(id);
  }

  reset() {
    for (const c of this.aborts) c.abort();
    for (const c of this.singles.values()) c.abort();
    this.limiter.clear();
    for (const e of this.cache.values()) URL.revokeObjectURL(e.url);
    this.cache.clear();
    this.bytes = 0;
    this.packState.clear();
    this.packQueue = [];
    this.packList = null;
    this.missing.clear();
  }
}
