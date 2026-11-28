// Lokaler Medien-Index wie in der App: Erstsynchronisierung über GET /media (seitenweise,
// neueste zuerst), danach nur noch GET /sync/changes ab dem gemerkten Cursor (docs/API.md).
// Bei „Angemeldet bleiben“ liegt der schlanke Index zusätzlich in IndexedDB, damit der nächste
// Start sofort steht; sonst nur im Arbeitsspeicher.

import { api, ApiError } from './api.js';
import { MEDIA_PAGE_SIZE, SYNC_INTERVAL_MS } from './config.js';
import * as idb from './idb.js';
import { compareRecs, filterKey, matches, toRec } from './media.js';
import { RuleEngine } from './rules.js';

const SCHEMA = 2;
const CHUNK = 1000;

export class Store extends EventTarget {
  constructor() {
    super();
    this.items = new Map();
    this.albums = new Map();
    this.people = new Map();
    this.engine = new RuleEngine([]);
    this.rulesVersion = null;
    this.cursor = null;
    this.version = 0;
    this.loaded = false; // vollständiger Stand vorhanden
    this.progress = null; // {done, phase}
    this.db = null;
    this.userId = null;
    this.syncing = null;
    this.timer = null;
    this.sortedCache = null;
    this.listCache = new Map();
    // Persistenz in Blöcken: Blocknummer → IDs, ID → Blocknummer
    this.chunks = new Map();
    this.chunkOf = new Map();
    this.dirty = new Set();
    this.nextChunk = 0;
    this.tail = null;
    this.flushTimer = null;
    this.changeTimer = null;
    this.onVisible = () => {
      if (document.visibilityState === 'visible') this.poll();
    };
  }

  async start(user, persistent) {
    this.userId = user.id;
    if (persistent) this.db = await idb.openDb();
    let restored = false;
    if (this.db) {
      try {
        restored = await this.restore();
      } catch {
        restored = false;
      }
    }
    if (restored) {
      this.loaded = true;
      this.changed();
      this.poll();
    } else {
      await this.fullSync();
    }
    this.timer = setInterval(() => {
      if (document.visibilityState === 'visible') this.poll();
    }, SYNC_INTERVAL_MS);
    document.addEventListener('visibilitychange', this.onVisible);
  }

  stop() {
    clearInterval(this.timer);
    clearTimeout(this.flushTimer);
    document.removeEventListener('visibilitychange', this.onVisible);
    this.stopped = true;
  }

  async restore() {
    const state = await idb.getMeta(this.db, 'state');
    if (!state || state.schema !== SCHEMA || state.userId !== this.userId || !state.cursor) return false;
    const blocks = await idb.getAllChunks(this.db);
    this.items = new Map();
    this.chunks = new Map();
    this.chunkOf = new Map();
    for (const { key, recs } of blocks) {
      const ids = new Set();
      for (const r of recs) {
        if (this.items.has(r.id)) continue;
        this.items.set(r.id, r);
        ids.add(r.id);
        this.chunkOf.set(r.id, key);
      }
      this.chunks.set(key, ids);
      this.nextChunk = Math.max(this.nextChunk, key + 1);
      if (ids.size < CHUNK) this.tail = key;
    }
    this.albums = new Map((state.albums || []).map((a) => [a.id, a]));
    this.people = new Map((state.people || []).map((p) => [p.id, p]));
    this.engine = new RuleEngine(state.rules || []);
    this.rules = state.rules || [];
    this.rulesVersion = state.rulesVersion;
    this.cursor = state.cursor;
    return true;
  }

  /** Alles neu laden (erster Start, ungültiger Cursor, geänderte Herkunftsregeln). */
  async fullSync() {
    if (this.syncing) return this.syncing;
    this.syncing = (async () => {
      const first = this.items.size === 0;
      this.progress = { phase: 'media', done: 0 };
      this.emit('progress');
      const state = await api('/sync/state');
      const [rules, albums, people] = await Promise.all([api('/source-rules'), api('/albums'), api('/people')]);
      this.rules = rules.rules || [];
      this.engine = new RuleEngine(this.rules);
      this.rulesVersion = rules.version ?? state.sourceRulesVersion ?? null;
      this.albums = new Map(albums.albums.map((a) => [a.id, a]));
      this.people = new Map(people.people.map((p) => [p.id, p]));
      const next = first ? this.items : new Map();
      let cursor = null;
      do {
        const q = `/media?limit=${MEDIA_PAGE_SIZE}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`;
        const page = await api(q);
        for (const m of page.items) next.set(m.id, toRec(m, this.engine));
        cursor = page.nextCursor;
        this.progress = { phase: 'media', done: next.size };
        this.emit('progress');
        if (first) this.changed();
        if (this.stopped) return;
      } while (cursor);
      this.items = next;
      this.cursor = state.cursor;
      this.loaded = true;
      this.progress = null;
      this.changed();
      this.emit('progress');
      if (this.db) {
        this.rechunk();
        const puts = new Map();
        for (const [k, ids] of this.chunks) puts.set(k, [...ids].map((id) => this.items.get(id)));
        this.dirty.clear();
        await idb.writeChunks(this.db, puts, [], true);
        await this.saveState();
      }
      // Änderungen während des Ladens nachholen
      await this.pollChanges();
    })();
    try {
      await this.syncing;
    } finally {
      this.syncing = null;
    }
  }

  async saveState() {
    if (!this.db) return;
    await idb.putMeta(this.db, 'state', {
      schema: SCHEMA,
      userId: this.userId,
      cursor: this.cursor,
      rulesVersion: this.rulesVersion,
      rules: this.rules,
      albums: [...this.albums.values()],
      people: [...this.people.values()],
      savedAt: Date.now(),
    });
  }

  /** Änderungs-Feed abfragen (nicht parallel zu einer laufenden Synchronisierung). */
  async poll() {
    if (this.syncing || !this.loaded || this.stopped) return;
    const now = Date.now();
    if (this.lastPoll && now - this.lastPoll < 5000) return;
    this.lastPoll = now;
    this.syncing = this.pollChanges().catch((e) => {
      if (e instanceof ApiError && e.code === 'cursor_invalid') return 'resync';
      throw e;
    });
    let result;
    try {
      result = await this.syncing;
    } catch {
      result = null; // offline o. Ä. – nächster Versuch beim nächsten Intervall
    } finally {
      this.syncing = null;
    }
    if (result === 'resync' || result === 'rules') await this.fullSync();
  }

  async pollChanges() {
    let more = true;
    let any = false;
    while (more && !this.stopped) {
      const c = await api(`/sync/changes?cursor=${encodeURIComponent(this.cursor)}&limit=500`);
      if (c.sourceRulesVersion && this.rulesVersion && c.sourceRulesVersion !== this.rulesVersion) return 'rules';
      for (const m of c.media || []) this.put(toRec(m, this.engine));
      for (const id of c.deletedMedia || []) this.del(id);
      for (const a of c.albums || []) this.albums.set(a.id, a);
      for (const id of c.deletedAlbums || []) this.albums.delete(id);
      for (const p of c.people || []) this.people.set(p.id, p);
      for (const id of c.deletedPeople || []) this.people.delete(id);
      any ||= (c.media?.length || c.deletedMedia?.length || c.albums?.length || c.deletedAlbums?.length || c.people?.length || c.deletedPeople?.length) > 0;
      this.cursor = c.cursor;
      more = !!c.hasMore;
    }
    if (any) this.changed();
    this.scheduleFlush(true);
    return any ? 'changed' : 'none';
  }

  /** Alle Einträge neu auf Blöcke verteilen (nach der Erstsynchronisierung). */
  rechunk() {
    this.chunks = new Map();
    this.chunkOf = new Map();
    let k = 0;
    let set = null;
    for (const id of this.items.keys()) {
      if (!set || set.size >= CHUNK) {
        set = new Set();
        this.chunks.set(k++, set);
      }
      set.add(id);
      this.chunkOf.set(id, k - 1);
    }
    this.nextChunk = k;
    this.tail = set && set.size < CHUNK ? k - 1 : null;
  }

  put(rec) {
    this.items.set(rec.id, rec);
    if (!this.db) return;
    let k = this.chunkOf.get(rec.id);
    if (k === undefined) {
      if (this.tail === null || (this.chunks.get(this.tail)?.size ?? CHUNK) >= CHUNK) {
        this.tail = this.nextChunk++;
        this.chunks.set(this.tail, new Set());
      }
      k = this.tail;
      this.chunks.get(k).add(rec.id);
      this.chunkOf.set(rec.id, k);
    }
    this.dirty.add(k);
  }

  del(id) {
    this.items.delete(id);
    const k = this.chunkOf.get(id);
    if (k === undefined) return;
    this.chunks.get(k)?.delete(id);
    this.chunkOf.delete(id);
    this.dirty.add(k);
  }

  /** Media-Objekte aus Aktionen/Uploads übernehmen. */
  upsertMedia(list) {
    for (const m of list) this.put(toRec(m, this.engine));
    this.changed();
    this.scheduleFlush(false);
  }

  removeMedia(ids) {
    for (const id of ids) this.del(id);
    this.changed();
    this.scheduleFlush(false);
  }

  /** Einzelnes Feld lokal anpassen (z. B. Vorschau gerade hochgeladen). */
  patchRec(id, fields) {
    const r = this.items.get(id);
    if (!r) return;
    this.put({ ...r, ...fields });
    this.changed();
    this.scheduleFlush(false);
  }

  scheduleFlush(withState) {
    if (!this.db) return;
    this.flushState ||= withState;
    clearTimeout(this.flushTimer);
    this.flushTimer = setTimeout(() => this.flush(), 800);
  }

  async flush() {
    if (!this.db) return;
    const puts = new Map();
    const dels = [];
    for (const k of this.dirty) {
      const ids = this.chunks.get(k);
      if (ids?.size) puts.set(k, [...ids].map((id) => this.items.get(id)).filter(Boolean));
      else {
        dels.push(k);
        this.chunks.delete(k);
      }
    }
    this.dirty.clear();
    try {
      if (puts.size || dels.length) await idb.writeChunks(this.db, puts, dels);
      if (this.flushState) {
        this.flushState = false;
        await this.saveState();
      }
    } catch {
      /* Speicher voll o. Ä.: beim nächsten Start wird neu geladen */
    }
  }

  changed() {
    this.version++;
    this.sortedCache = null;
    this.listCache.clear();
    if (this.changeTimer) return;
    this.changeTimer = setTimeout(() => {
      this.changeTimer = null;
      this.emit('change');
    }, 60);
  }

  emit(type) {
    this.dispatchEvent(new Event(type));
  }

  /** Alle Einträge sortiert (Ortszeit absteigend). */
  sorted() {
    if (!this.sortedCache) this.sortedCache = [...this.items.values()].sort(compareRecs);
    return this.sortedCache;
  }

  /** Einträge einer Ansicht (gecacht je Stand). */
  list(filter) {
    const key = filterKey(filter);
    let l = this.listCache.get(key);
    if (!l) {
      l = this.sorted().filter((r) => matches(r, filter));
      this.listCache.set(key, l);
    }
    return l;
  }

  get(id) {
    return this.items.get(id) || null;
  }

  async wipe() {
    this.stop();
    if (this.db) {
      try {
        await idb.clearAll(this.db);
      } catch {
        /* egal */
      }
      this.db.close();
    }
    idb.deleteDatabase();
  }
}
