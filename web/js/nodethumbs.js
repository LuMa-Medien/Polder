// Vorschaubilder für Dateien (Dateien-Bereich und Workspace-Seite): einzeln per fetch mit Header geholt (Bearer
// bzw. X-Workspace-Token – nie in einer URL), als Object-URL angezeigt und in einem LRU mit Byte-Budget gehalten.
// Gedrosselt wie die Mediathek (RateLimiter: Token-Bucket + Parallelitätsgrenze); angefragt wird nur, was die
// Ansicht als sichtbar meldet (thumbui.js), und nur für preview.thumb = true. 404 merkt sich der Zwischenspeicher
// für die Sitzung, 429 pausiert die Warteschlange.

import { ApiError, RateLimiter } from './api.js';
import { hasThumb, pauseAfter429, previewKey, THUMB_LIMITS } from './filepreview.js';

export class NodeThumbs {
  /**
   * @param {{fetchThumb: (node: object, signal: AbortSignal) => Promise<Blob|null>, area?: 'files'|'workspace',
   *          maxBytes?: number, limiter?: {rate: number, burst: number, concurrency: number}}} o
   */
  constructor({ fetchThumb, area = 'files', maxBytes = 64 * 1024 * 1024, limiter } = {}) {
    this.fetchThumb = fetchThumb;
    this.area = area;
    this.maxBytes = maxBytes;
    this.limiter = new RateLimiter(limiter || THUMB_LIMITS[area] || THUMB_LIMITS.files);
    this.cache = new Map(); // Schlüssel → {url, size} (Einfügereihenfolge = LRU)
    this.bytes = 0;
    this.loading = new Map(); // Schlüssel → {ctrl, promise}
    this.missing = new Set(); // 404 in dieser Sitzung
    this.pinned = new Set(); // gerade angezeigt: nicht verdrängen
  }

  /** Object-URL aus dem Zwischenspeicher (oder null). */
  get(node) {
    const key = previewKey(node);
    const e = this.cache.get(key);
    if (!e) return null;
    this.cache.delete(key);
    this.cache.set(key, e);
    return e.url;
  }

  /** Lohnt eine Anfrage (Vorschau vorhanden, nicht schon als fehlend bekannt)? */
  wants(node) {
    return hasThumb(node) && !this.missing.has(previewKey(node));
  }

  pin(node) {
    this.pinned.add(previewKey(node));
  }

  unpinAll() {
    this.pinned.clear();
  }

  /**
   * Vorschau laden (eingereiht hinter der Drosselung). Liefert die Object-URL oder null (keine Vorschau,
   * abgebrochen, Fehler). Gleichzeitige Aufrufe für dieselbe Datei teilen sich eine Anfrage.
   */
  load(node) {
    const key = previewKey(node);
    const cached = this.get(node);
    if (cached) return Promise.resolve(cached);
    if (!this.wants(node)) return Promise.resolve(null);
    const running = this.loading.get(key);
    if (running) return running.promise;
    const ctrl = new AbortController();
    const entry = { ctrl, promise: null, started: false };
    entry.promise = this.limiter
      .run(async () => {
        entry.started = true;
        const blob = await this.fetchThumb(node, ctrl.signal);
        if (ctrl.signal.aborted) return null;
        if (!blob || !blob.size) {
          this.missing.add(key);
          return null;
        }
        return this.put(key, blob);
      }, ctrl.signal)
      .catch((e) => {
        if (e instanceof ApiError && e.status === 404) this.missing.add(key);
        if (e instanceof ApiError && e.status === 429) this.limiter.pause(pauseAfter429(e.retryAfter, this.area));
        return null;
      })
      .finally(() => {
        if (this.loading.get(key)?.ctrl === ctrl) this.loading.delete(key);
      });
    this.loading.set(key, entry);
    return entry.promise;
  }

  /**
   * Nicht mehr sichtbar: wartende Anfrage verwerfen (sie wird auch später nicht nachgeholt, erst wieder, wenn der
   * Eintrag sichtbar wird). Eine schon laufende darf fertig werden – das Bild landet im Zwischenspeicher, statt
   * beim Zurückscrollen ein zweites Mal geladen zu werden.
   */
  cancel(node) {
    const key = previewKey(node);
    const l = this.loading.get(key);
    if (!l || l.started) return;
    l.ctrl.abort();
    this.loading.delete(key);
  }

  /** Alles Wartende und Laufende verwerfen (Ordnerwechsel, Ansicht geschlossen); Fertiges bleibt im Zwischenspeicher. */
  cancelAll() {
    for (const l of this.loading.values()) l.ctrl.abort();
    this.loading.clear();
    this.limiter.clear();
  }

  put(key, blob) {
    const old = this.cache.get(key);
    if (old) {
      URL.revokeObjectURL(old.url);
      this.bytes -= old.size;
      this.cache.delete(key);
    }
    // Typ selbst festlegen (nie aus der Antwort): die Blob-Adresse ist immer nur ein Bild
    const url = URL.createObjectURL(new Blob([blob], { type: 'image/webp' }));
    this.cache.set(key, { url, size: blob.size });
    this.bytes += blob.size;
    this.evict();
    return url;
  }

  evict() {
    if (this.bytes <= this.maxBytes) return;
    for (const [key, e] of this.cache) {
      if (this.bytes <= this.maxBytes * 0.9) break;
      if (this.pinned.has(key)) continue;
      URL.revokeObjectURL(e.url);
      this.bytes -= e.size;
      this.cache.delete(key);
    }
  }

  /** Abmelden bzw. Seite verlassen: alles abbrechen und alle Object-URLs freigeben. */
  clear() {
    this.cancelAll();
    for (const e of this.cache.values()) URL.revokeObjectURL(e.url);
    this.cache.clear();
    this.bytes = 0;
    this.missing.clear();
    this.pinned.clear();
  }
}
