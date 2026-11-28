// Backups schnell durchsuchen (docs/API.md „Schnelles Durchsuchen (Ordnerbaum-Zwischenspeicher)“) – reine Logik.
//
// `ls` wird mit `depth=2` angefragt: Ordner-Einträge bringen dann ihre `children` mit (fehlen bei
// `childrenTruncated`). Daraus entsteht ein Baum bekannter Ordner, mit dem Unterordner sofort angezeigt werden.
// Die Antworten stehen nur im Arbeitsspeicher – nie in localStorage, sessionStorage oder IndexedDB – und gelten nur
// für einen Bereich aus Gerät, Snapshot und Freischaltungs-Token: Ändert sich einer davon (anderer Stand, neues
// Entsperren) oder endet die Freischaltung, ist alles verworfen. Vorausgeladen wird die nächste Ebene des sichtbaren
// Ordners, höchstens zwei Anfragen gleichzeitig, und nur, wenn der Server aus seinem Zwischenspeicher antwortet
// (`cached: true`; bei `cached: false` oder älteren Servern ohne das Feld nicht – dort liefe jedes Mal restic).

export const LS_DEPTH = 2;
export const PREFETCH_PARALLEL = 2;
/** Höchstens so viele Unterordner je sichtbarem Ordner vorausladen (Ordner mit tausenden Unterordnern). */
export const PREFETCH_MAX = 30;
/** Obergrenze für gemerkte Einträge; darüber fallen die zuerst gemerkten Ordner wieder heraus. */
export const MAX_ENTRIES = 300_000;

/** Anfrage-URL für `ls` (Pfad kodiert). */
export function lsUrl(deviceId, snapshotId, path, depth = LS_DEPTH) {
  return `/devices/${deviceId}/snapshots/${snapshotId}/ls?path=${encodeURIComponent(path)}&depth=${depth}`;
}

function strip(e) {
  const { children: _children, childrenTruncated: _truncated, ...rest } = e;
  return rest;
}

/** Ordnerbaum eines Snapshots im Arbeitsspeicher, gebunden an Gerät + Snapshot + Freischaltungs-Token. */
export class BackupTreeCache {
  constructor({ maxEntries = MAX_ENTRIES } = {}) {
    this.maxEntries = maxEntries;
    this.scope = null;
    this.dirs = new Map(); // Pfad → Einträge (ohne children)
    this.count = 0;
    /** Letztes `cached` des Servers in diesem Bereich: true / false / null (älterer Server ohne das Feld). */
    this.serverCached = null;
  }

  /**
   * Bereich festlegen. Weicht er vom bisherigen ab (anderes Gerät, anderer Snapshot, anderes Token) oder fehlt das
   * Token, wird alles verworfen. Liefert den Bereich (für ingest) oder null ohne Freischaltung.
   */
  bind(deviceId, snapshotId, token) {
    const scope = token && deviceId && snapshotId ? `${deviceId}\n${snapshotId}\n${token}` : null;
    if (scope !== this.scope) {
      this.clear();
      this.scope = scope;
    }
    return scope;
  }

  /** Alles verwerfen (Sperren, Abmelden, Ablauf, Verlassen des Backup-Bereichs). */
  clear() {
    this.scope = null;
    this.dirs.clear();
    this.count = 0;
    this.serverCached = null;
  }

  has(path) {
    return this.dirs.has(path);
  }

  /** Bekannte Einträge eines Ordners oder null. */
  get(path) {
    return this.dirs.get(path) ?? null;
  }

  /**
   * `ls`-Antwort übernehmen (nur, wenn scope noch der aktuelle Bereich ist – späte Antworten nach dem Sperren oder
   * nach einem Wechsel des Stands fallen weg). Liefert die Einträge des angefragten Ordners (ohne children).
   */
  ingest(scope, path, res) {
    const entries = (res?.entries || []).map(strip);
    if (!scope || scope !== this.scope) return entries;
    if (typeof res?.cached === 'boolean') this.serverCached = res.cached;
    this.put(path, entries);
    if (res?.path && res.path !== path) this.put(res.path, entries);
    this.ingestChildren(res?.entries || []);
    return entries;
  }

  ingestChildren(list) {
    for (const e of list) {
      if (e?.type !== 'dir' || !Array.isArray(e.children) || e.childrenTruncated || !e.path) continue;
      this.put(e.path, e.children.map(strip));
      this.ingestChildren(e.children);
    }
  }

  put(path, entries) {
    const old = this.dirs.get(path);
    if (old) {
      this.count -= old.length;
      this.dirs.delete(path);
    }
    this.dirs.set(path, entries);
    this.count += entries.length;
    // Älteste zuerst verwerfen, den gerade gemerkten Ordner nie
    for (const [p, list] of this.dirs) {
      if (this.count <= this.maxEntries || p === path) break;
      this.dirs.delete(p);
      this.count -= list.length;
    }
  }

  /** Soll vorausgeladen werden? Nur, wenn der Server aus seinem Zwischenspeicher antwortet. */
  get prefetchAllowed() {
    return this.scope !== null && this.serverCached === true;
  }

  /**
   * Welche Unterordner des sichtbaren Ordners vorausgeladen werden (dirPaths in Anzeigereihenfolge): die, deren
   * Inhalt noch unbekannt ist oder die selbst Unterordner mit unbekanntem Inhalt haben – `ls <Unterordner>` mit
   * depth=2 liefert beides. Höchstens limit Stück; ohne Erlaubnis (cached nicht true) keine.
   */
  prefetchTargets(dirPaths, limit = PREFETCH_MAX) {
    if (!this.prefetchAllowed) return [];
    const out = [];
    for (const p of dirPaths) {
      if (out.length >= limit) break;
      const known = this.get(p);
      if (!known || known.some((e) => e.type === 'dir' && !this.has(e.path))) out.push(p);
    }
    return out;
  }
}

/**
 * Lädt Ordner im Hintergrund vor (höchstens parallel gleichzeitig). fetchDir(path, signal) liefert die
 * `ls`-Antwort. Laufende Anfragen werden geteilt: Öffnet der Nutzer einen Ordner, der gerade vorausgeladen wird,
 * wartet die Anzeige auf genau diese Anfrage (claim), statt eine zweite zu schicken.
 */
export class TreePrefetcher {
  constructor(cache, fetchDir, { parallel = PREFETCH_PARALLEL } = {}) {
    this.cache = cache;
    this.fetchDir = fetchDir;
    this.parallel = parallel;
    this.queue = [];
    this.running = new Map(); // Pfad → { promise, ctrl, claimed }
    this.owner = null;
    this.scope = null;
  }

  /** Warteschlange durch die Ziele des sichtbaren Ordners ersetzen (owner = Ansicht, die sie angelegt hat). */
  schedule(scope, paths, owner) {
    this.owner = owner;
    this.scope = scope;
    this.queue = paths.filter((p) => !this.running.has(p));
    this.pump();
  }

  pump() {
    while (this.running.size < this.parallel && this.queue.length) {
      const path = this.queue.shift();
      // Bereich gewechselt (gesperrt, anderer Stand) oder inzwischen bekannt (z. B. über eine andere Antwort)
      if (this.scope !== this.cache.scope) {
        this.queue = [];
        return;
      }
      if (!this.cache.prefetchTargets([path]).length) continue;
      this.start(path, this.scope);
    }
  }

  start(path, scope) {
    const ctrl = new AbortController();
    const job = { ctrl, scope, claimed: false, promise: null };
    job.promise = (async () => {
      try {
        const res = await this.fetchDir(path, ctrl.signal);
        return this.cache.ingest(scope, path, res);
      } finally {
        if (this.running.get(path) === job) this.running.delete(path);
        if (!ctrl.signal.aborted) this.pump();
      }
    })();
    job.promise.catch(() => {}); // Hintergrund: Fehler still (eine Anzeige, die wartet, bekommt sie über claim)
    this.running.set(path, job);
    return job;
  }

  /**
   * Läuft für path im Bereich scope gerade eine Anfrage? Dann wird sie nicht mehr abgebrochen; liefert ihr Ergebnis
   * (Einträge), sonst null.
   */
  claim(path, scope) {
    const job = this.running.get(path);
    if (!job || job.scope !== scope) return null;
    job.claimed = true;
    return job.promise;
  }

  /** Vorausladen der Ansicht owner beenden (Warteschlange leeren, nicht beanspruchte Anfragen abbrechen). */
  cancel(owner) {
    if (owner !== undefined && owner !== this.owner) return;
    this.queue = [];
    for (const [path, job] of this.running) {
      if (job.claimed) continue;
      job.ctrl.abort();
      this.running.delete(path);
    }
  }

  /** Alles beenden, auch beanspruchte Anfragen (Sperren, Abmelden, Verlassen des Backup-Bereichs). */
  stop() {
    this.queue = [];
    this.owner = null;
    this.scope = null;
    for (const job of this.running.values()) job.ctrl.abort();
    this.running.clear();
  }
}
