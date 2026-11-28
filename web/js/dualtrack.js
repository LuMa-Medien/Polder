// „Original (volle Qualität)“: 360°-Originale direkt im Browser abspielen, die <video> nicht kann – v. a. Insta360
// .insv mit layout two_tracks (je Linse eine HEVC-Spur, 25–30 GB). docs/API.md „360°-Abspielversionen …“.
//
// Ablauf (der Server wandelt nichts um, alles läuft über Range-Abrufe des Originals):
//   1. Index suchen: Kopfzeilen der obersten Boxen lesen (je 16 Byte) bis zum moov (liegt bei Kameras hinter dem
//      mdat), dann ftyp + moov (höchstens MAX_MOOV_BYTES) laden und mit mp4box.js (web/vendor/mp4box, lokal
//      mitgeliefert, BSD-3-Clause) zerlegen. Aus den Sample-Tabellen entstehen schlanke Tabellen (Typed Arrays); die
//      Objekte von mp4box werden danach verworfen.
//   2. Prüfen: VideoDecoder.isConfigSupported für jede Spur mit der genauen Konfiguration (Codec-Zeichenkette und
//      avcC/hvcC aus der Datei); sonst Abbruch → die Ansicht nimmt wieder die Abspielversion.
//   3. Abspielen: Die Samples aller Spuren werden in Dateireihenfolge per Range gelesen (zusammenhängende Stücke bis
//      READ_CHUNK_BYTES, höchstens MAX_AHEAD_BYTES gelesen und noch nicht dekodiert), je Videospur ein
//      VideoDecoder (wenige fertige Bilder je Spur), Ton über AudioDecoder + Web Audio. Die Uhr ist die des
//      AudioContext (läuft er nicht, die Systemuhr); Bilder beider Spuren gehen zur selben Zeit als zwei Texturen an
//      panoviewer.js (takeFrames). Spulen springt zum vorherigen Keyframe (frühester beider Spuren).
//
// Die Klasse DualTrackPlayer verhält sich nach außen wie ein <video> (paused, currentTime, duration, muted, play(),
// pause(), Ereignisse play/pause/timeupdate/durationchange/volumechange/ended/canplay/waiting/playing/seeked/error),
// damit mediactl.js videoControls sie unverändert steuert. Reine Rechnungen sind einzeln exportiert und in
// web/tests/dualtrack.test.mjs mit Attrappen getestet.

import { t as tr } from './i18n.js';
/** Höchstens so viele Byte gelesen und noch nicht dekodiert (ausnahmsweise das Doppelte, wenn eine Spur verhungert). */
export const MAX_AHEAD_BYTES = 64 * 1024 * 1024;
/** Größe eines Range-Abrufs (zusammenhängende Samples). */
export const READ_CHUNK_BYTES = 4 * 1024 * 1024;
/** Größere Lücken zwischen Samples (andere Daten) werden nicht mitgelesen, sondern übersprungen. */
export const MAX_GAP_BYTES = 256 * 1024;
/** Größter Index (moov), der geladen wird. */
export const MAX_MOOV_BYTES = 64 * 1024 * 1024;
/** Fertig dekodierte Bilder je Spur (bei 3840 × 3840 je ~22 MB). */
export const MAX_FRAMES = 3;
/** Ton so weit im Voraus dekodieren und einplanen (Sekunden). */
export const AUDIO_AHEAD_S = 1;
/** Höchstens so viele Kopfzeilen auf der Suche nach dem moov. */
const MAX_TOP_BOXES = 64;
const EPS = 1e-4;

export class DualTrackError extends Error {
  constructor(code, message) {
    super(message);
    this.code = code;
  }
}

// --- Index finden ------------------------------------------------------------------------

/**
 * Kopfzeile einer Box (ISO-BMFF) ab dem Anfang von b; null = keine gültige Box.
 * @param {Uint8Array} b mindestens 8 (bei 64-Bit-Größe 16) Byte
 * @param {number} start Position in der Datei
 * @param {number} fileSize Dateigröße (Größe 0 = bis zum Ende)
 */
export function parseBoxHeader(b, start, fileSize) {
  if (!b || b.length < 8) return null;
  const dv = new DataView(b.buffer, b.byteOffset, b.byteLength);
  let size = dv.getUint32(0);
  const type = String.fromCharCode(b[4], b[5], b[6], b[7]);
  if (!/^[\x20-\x7e]{4}$/.test(type)) return null;
  let header = 8;
  if (size === 1) {
    if (b.length < 16) return null;
    size = Number(dv.getBigUint64(8));
    header = 16;
  } else if (size === 0) {
    size = fileSize - start;
  }
  if (!Number.isSafeInteger(size) || size < header) return null;
  return { type, start, size, header, end: start + size };
}

/**
 * ftyp und moov suchen (oberste Ebene). read(start, end) → Uint8Array. Nach dem moov kommt bei Insta360 noch ein
 * Kamera-Anhang ohne Boxstruktur – gesucht wird daher nur bis zum moov.
 */
export async function locateMoov(read, fileSize) {
  let pos = 0;
  let ftyp = null;
  for (let i = 0; i < MAX_TOP_BOXES && pos + 8 <= fileSize; i++) {
    const box = parseBoxHeader(await read(pos, Math.min(fileSize, pos + 16)), pos, fileSize);
    if (!box || box.end > fileSize) break;
    if (box.type === 'ftyp') ftyp = box;
    if (box.type === 'moov') {
      if (box.size > MAX_MOOV_BYTES) throw new DualTrackError('moov_too_large', tr('photos.dualtrack.moov_too_large'));
      return { ftyp, moov: box };
    }
    pos = box.end;
  }
  throw new DualTrackError('no_moov', tr('photos.dualtrack.no_moov'));
}

let mp4boxModule = null;
/** mp4box.js erst bei Bedarf laden (~360 KB). */
export async function loadMp4box() {
  if (!mp4boxModule) {
    mp4boxModule = import('../vendor/mp4box/mp4box.all.js').then((m) => {
      m.Log?.setLogLevel?.(m.Log.error);
      return m;
    });
  }
  return mp4boxModule;
}

/** ftyp + moov mit mp4box zerlegen (die Sample-Offsets im moov sind absolut, die Lage im Puffer egal). */
export function parseMovie(M, ftypBytes, moovBytes) {
  const total = (ftypBytes?.length || 0) + moovBytes.length;
  const buf = new Uint8Array(total);
  if (ftypBytes) buf.set(ftypBytes, 0);
  buf.set(moovBytes, ftypBytes?.length || 0);
  const file = M.createFile();
  let info = null;
  let error = null;
  file.onReady = (i) => { info = i; };
  file.onError = (e) => { error = e; };
  try {
    file.appendBuffer(M.MP4BoxBuffer.fromArrayBuffer(buf.buffer, 0));
    file.flush();
  } catch (e) {
    error = e?.message || e;
  }
  if (!info) throw new DualTrackError('bad_moov', tr('photos.dualtrack.bad_moov', { detail: error ? ` (${String(error).slice(0, 80)})` : '' }));
  return { file, info };
}

/** Sample-Liste (mp4box) → schlanke Tabelle; Zeiten in Sekunden (cts = Anzeigezeit). */
export function trackTable(samples, timescale) {
  const n = samples.length;
  const ts = timescale > 0 ? timescale : 1;
  const t = {
    n,
    offsets: new Float64Array(n),
    sizes: new Uint32Array(n),
    cts: new Float64Array(n),
    durations: new Float64Array(n),
    sync: new Uint8Array(n),
    duration: 0,
  };
  for (let i = 0; i < n; i++) {
    const s = samples[i];
    t.offsets[i] = s.offset;
    t.sizes[i] = s.size;
    t.cts[i] = s.cts / ts;
    t.durations[i] = s.duration / ts;
    t.sync[i] = s.is_sync ? 1 : 0;
    t.duration = Math.max(t.duration, t.cts[i] + t.durations[i]);
  }
  return t;
}

/** Inhalt einer Konfigurationsbox (avcC/hvcC/vpcC/av1C) ohne Kopfzeile = description für VideoDecoder. */
function boxPayload(M, box) {
  const s = new M.DataStream(undefined, 0, M.Endianness?.BIG_ENDIAN ?? M.DataStream.BIG_ENDIAN);
  box.write(s);
  return new Uint8Array(s.buffer.slice(8, s.getPosition()));
}

/** Genaue VideoDecoder-Konfiguration einer Spur (mp4box trak); description nur für H.264/HEVC (avcC/hvcC). */
export function videoConfig(M, trak) {
  const e = trak.mdia.minf.stbl.stsd.entries[0];
  const box = e.avcC || e.hvcC;
  const cfg = { codec: e.getCodec(), codedWidth: e.width, codedHeight: e.height };
  if (box) cfg.description = boxPayload(M, box);
  return cfg;
}

/** Tonspuren, die AudioDecoder bekommt: AAC (Kameras) und Opus (bis Stereo). */
export function audioCodecUsable(codec) {
  return /^mp4a\.40\.\d+$/.test(codec || '') || /^opus$/i.test(codec || '');
}

/** AudioDecoder-Konfiguration (AAC mit AudioSpecificConfig aus esds, Opus); null = Ton wird ausgelassen. */
export function audioConfig(trak) {
  const e = trak.mdia.minf.stbl.stsd.entries[0];
  const raw = e.getCodec?.() || '';
  if (!audioCodecUsable(raw)) return null;
  const opus = /^opus$/i.test(raw);
  const cfg = { codec: opus ? 'opus' : raw, sampleRate: e.getSampleRate?.() || e.samplerate, numberOfChannels: e.getChannelCount?.() || e.channel_count };
  if (opus && cfg.numberOfChannels > 2) return null; // Mehrkanal-Opus bräuchte die Kanalzuordnung (OpusHead)
  if (!opus) {
    const dcd = e.esds?.esd?.descs?.find((d) => d.tag === 4);
    const dsi = dcd?.descs?.find((d) => d.tag === 5)?.data;
    if (dsi?.length) cfg.description = new Uint8Array(dsi);
  }
  return cfg.sampleRate > 0 && cfg.numberOfChannels > 0 ? cfg : null;
}

// --- Sample- und Keyframe-Auswahl --------------------------------------------------------

/** Letzter Keyframe mit Anzeigezeit ≤ t (sonst der erste Keyframe). */
export function keyframeAtOrBefore(table, t) {
  let best = -1;
  let first = -1;
  for (let i = 0; i < table.n; i++) {
    if (!table.sync[i]) continue;
    if (first < 0) first = i;
    if (table.cts[i] <= t + EPS && (best < 0 || table.cts[i] >= table.cts[best])) best = i;
  }
  return best >= 0 ? best : Math.max(0, first);
}

/** Letztes Sample mit Anzeigezeit ≤ t (Ton: aufsteigende Zeiten, binäre Suche). */
export function sampleAtOrBefore(table, t) {
  let lo = 0;
  let hi = table.n - 1;
  if (hi < 0 || table.cts[0] > t) return 0;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (table.cts[mid] <= t + EPS) lo = mid;
    else hi = mid - 1;
  }
  return lo;
}

/**
 * Alle Samples aller Spuren in Dateireihenfolge (nach Offset). pos[spur][sample] = Stelle in der Reihenfolge.
 * @param {ReturnType<typeof trackTable>[]} tables
 */
export function mergeOrder(tables) {
  const total = tables.reduce((s, t) => s + t.n, 0);
  const keys = [];
  for (let tr = 0; tr < tables.length; tr++) for (let i = 0; i < tables[tr].n; i++) keys.push([tables[tr].offsets[i], tr, i]);
  keys.sort((a, b) => a[0] - b[0] || a[1] - b[1] || a[2] - b[2]);
  const order = { length: total, track: new Uint8Array(total), index: new Uint32Array(total), pos: tables.map((t) => new Uint32Array(t.n)) };
  keys.forEach(([, tr, i], k) => {
    order.track[k] = tr;
    order.index[k] = i;
    order.pos[tr][i] = k;
  });
  return order;
}

/**
 * Nächster Range-Abruf ab Stelle `from` der Reihenfolge: zusammenhängende Samples bis maxBytes (ein einzelnes
 * größeres Sample allein), Lücken über maxGap beenden den Abruf. → { start, end (exklusiv), next }
 */
export function planRead(order, tables, from, { maxBytes = READ_CHUNK_BYTES, maxGap = MAX_GAP_BYTES } = {}) {
  const at = (k) => {
    const t = tables[order.track[k]];
    const i = order.index[k];
    return [t.offsets[i], t.offsets[i] + t.sizes[i]];
  };
  let [start, end] = at(from);
  let k = from + 1;
  for (; k < order.length; k++) {
    const [o, e] = at(k);
    if (o - end > maxGap || o < start) break;
    if (Math.max(end, e) - start > maxBytes) break;
    end = Math.max(end, e);
  }
  return { start, end, next: k };
}

/** Darf weiter gelesen werden? Über der Grenze nur, wenn eine Videospur sonst verhungert (bis zum Doppelten). */
export function mayFetch({ bytesAhead, maxAhead = MAX_AHEAD_BYTES, starving = false }) {
  return bytesAhead < maxAhead || (starving && bytesAhead < maxAhead * 2);
}

// --- Bildauswahl und Uhr -----------------------------------------------------------------

/** Welches fertige Bild ist zur Zeit t dran? ts aufsteigend (Sekunden). → { take: Index|-1, drop: davor zu schließen } */
export function selectFrame(ts, t) {
  let take = -1;
  for (let i = 0; i < ts.length && ts[i] <= t + EPS; i++) take = i;
  return { take, drop: take > 0 ? take : 0 };
}

/**
 * Bilder beider Spuren gemeinsam wählen. queues[i] = Zeiten der fertigen Bilder, shown[i] = Zeit des angezeigten
 * Bilds (null = seit dem Spulen noch keins). Nach dem Spulen erst, wenn jede Spur ein Bild hat (sonst stünde eine
 * Linse noch auf dem alten Bild); danach wird jede Spur aktualisiert, sobald ihr nächstes Bild dran ist.
 * @returns {null|{take: number, drop: number}[]} null = nichts zu tun
 */
export function syncDecision(queues, shown, t) {
  const picks = queues.map((q) => selectFrame(q, t));
  if (picks.every((p) => p.take < 0)) return null;
  if (picks.some((p, i) => p.take < 0 && shown[i] === null)) return null;
  return picks;
}

/** Medienuhr über einer Zeitquelle now() (AudioContext.currentTime bzw. Systemuhr, Sekunden). */
export class MediaClock {
  constructor(now) {
    this.now = now;
    this.base = 0;
    this.anchor = now();
    this.running = false;
  }

  time() {
    return this.running ? this.base + (this.now() - this.anchor) : this.base;
  }

  play() {
    if (this.running) return;
    this.anchor = this.now();
    this.running = true;
  }

  pause() {
    if (!this.running) return;
    this.base = this.time();
    this.running = false;
  }

  seek(t) {
    this.base = t;
    this.anchor = this.now();
  }

  /** Andere Zeitquelle (z. B. sobald der AudioContext läuft) – ohne Sprung der Medienzeit. */
  setSource(now) {
    const t = this.time();
    this.now = now;
    this.base = t;
    this.anchor = now();
  }

  /** Zeitpunkt der Zeitquelle, zu dem die Medienzeit t dran ist (gilt, solange die Uhr läuft). */
  sourceTimeFor(t) {
    return this.anchor + (t - this.base);
  }
}

/**
 * Einplanen eines Tonstücks: soll es zur Zeit `when` der Audio-Uhr beginnen, ist aber schon (teilweise) vorbei,
 * startet es sofort mit Versatz; ganz vorbei → null.
 */
export function audioPlacement(when, duration, ctxNow, lead = 0.005) {
  const earliest = ctxNow + lead;
  if (when >= earliest) return { when, offset: 0 };
  const offset = earliest - when;
  if (offset >= duration) return null;
  return { when: earliest, offset };
}

// --- Unterstützung prüfen ----------------------------------------------------------------

/** Allgemeine HEVC-Zeichenkette (Main) mit passender Stufe für die Vorprüfung (vor dem Lesen des Index). */
export function hevcCodec(w, h) {
  const ps = (w || 3840) * (h || 3840);
  const level = ps <= 2_228_224 ? 123 : ps <= 8_912_896 ? 153 : 183;
  return `hvc1.1.6.L${level}.B0`;
}

/** Allgemeine H.264-Zeichenkette (High) mit passender Stufe. */
export function avcCodec(w, h) {
  const mbs = Math.ceil((w || 3840) / 16) * Math.ceil((h || 3840) / 16);
  const level = mbs <= 8192 ? 0x29 : mbs <= 22_080 ? 0x32 : mbs <= 36_864 ? 0x33 : 0x3d;
  return `avc1.6400${level.toString(16)}`;
}

/** Größe einer Spur aus den Angaben des Originals (two_tracks: Breite = beide Spuren nebeneinander). */
export function trackSize(width, height, twoTracks) {
  const w = Number.isFinite(width) && width > 0 ? width : null;
  const h = Number.isFinite(height) && height > 0 ? height : null;
  return { width: w && twoTracks ? Math.round(w / 2) : w, height: h };
}

/**
 * „Original (volle Qualität)“ anbieten? Nur für MP4-Container und nur, wenn <video> das Original nicht abspielen kann
 * (getrennte Linsenspuren bzw. Codec/Größe) – sonst ist das Original schon als normale Quelle da.
 */
export function offerFullOriginal({ twoTracks = false, mp4 = false, originalPlayable = false }) {
  return !!mp4 && (!!twoTracks || !originalPlayable);
}

/** Gibt es WebCodecs überhaupt? */
export function webCodecsAvailable(g = globalThis) {
  return typeof g.VideoDecoder === 'function' && typeof g.EncodedVideoChunk === 'function' && typeof g.VideoDecoder.isConfigSupported === 'function';
}

/**
 * Vorprüfung, ob „Original (volle Qualität)“ angeboten wird: isConfigSupported für jede Spur mit einer allgemeinen
 * Konfiguration aus Codec und Größe (ohne Codec – Workspaces – HEVC oder H.264). Die genaue Prüfung folgt nach dem
 * Lesen des Index (DualTrackPlayer.load).
 * @param {{codec?: string|null, width?: number|null, height?: number|null, twoTracks?: boolean}} o
 */
export async function precheck(o, VD = globalThis.VideoDecoder) {
  if (typeof VD?.isConfigSupported !== 'function') return false;
  const { width, height } = trackSize(o.width, o.height, !!o.twoTracks);
  const codecs = o.codec === 'hevc' || o.codec === 'h265' ? ['hevc'] : o.codec === 'h264' ? ['h264'] : o.codec ? [] : ['hevc', 'h264'];
  for (const c of codecs) {
    const cfg = { codec: c === 'hevc' ? hevcCodec(width, height) : avcCodec(width, height) };
    if (width && height) Object.assign(cfg, { codedWidth: width, codedHeight: height });
    let ok = true;
    for (let i = 0; i < (o.twoTracks ? 2 : 1) && ok; i++) {
      try {
        ok = (await VD.isConfigSupported(cfg))?.supported === true;
      } catch {
        ok = false;
      }
    }
    if (ok) return true;
  }
  return false;
}

// --- Range-Zugriff -----------------------------------------------------------------------

export function rangeHeader(start, end) {
  return `bytes=${start}-${end - 1}`;
}

/** Antwort auf einen Range-Abruf prüfen: 206 (bzw. 200, wenn die ganze Datei verlangt war) und genaue Länge. */
export function checkRange(status, length, start, end, size) {
  const whole = start === 0 && end >= size;
  if (status !== 206 && !(status === 200 && whole)) throw new DualTrackError('range', tr('photos.dualtrack.range'));
  if (length !== end - start) throw new DualTrackError('range', tr('photos.dualtrack.range_incomplete'));
}

/**
 * Range-Quelle über HTTP. fetchRange(headers, signal) → Response (eigener Weg je Bereich: API mit Bearer-Header bzw.
 * signierte Workspace-Adresse).
 */
export function httpRangeSource(size, fetchRange) {
  return {
    size,
    async read(start, end, signal) {
      const res = await fetchRange({ Range: rangeHeader(start, end) }, signal);
      const buf = new Uint8Array(await res.arrayBuffer());
      checkRange(res.status, buf.length, start, end, size);
      return buf;
    },
  };
}

const sleep = (ms, signal) => new Promise((resolve, reject) => {
  const id = setTimeout(resolve, ms);
  signal?.addEventListener('abort', () => { clearTimeout(id); reject(new DOMException('Abgebrochen', 'AbortError')); }, { once: true });
});

/** Vorübergehende Fehler (Netz, 5xx, 429) zweimal wiederholen. */
async function readRetry(source, start, end, signal) {
  for (let attempt = 0; ; attempt++) {
    try {
      return await source.read(start, end, signal);
    } catch (e) {
      const transient = e?.name !== 'AbortError' && (e?.status === 0 || e?.status === 429 || e?.status >= 500 || e instanceof TypeError);
      if (!transient || attempt >= 2 || signal?.aborted) throw e;
      await sleep(1000 * (attempt + 1), signal);
    }
  }
}

// --- Wiedergabe ---------------------------------------------------------------------------

/**
 * Wiedergabe eines Originals mit einer oder zwei Videospuren über WebCodecs.
 * @property {number} tracks Anzahl der Videospuren (Texturen)
 */
export class DualTrackPlayer extends EventTarget {
  /**
   * @param {{size: number, read: (start: number, end: number, signal?: AbortSignal) => Promise<Uint8Array>}} source
   * @param {{tracks?: number, maxAhead?: number, chunk?: number, now?: () => number, api?: object}} [o]
   *   tracks: 2 bei two_tracks (Spur 0 = vordere Linse), sonst 1; api: WebCodecs/Web Audio (Tests: Attrappen)
   */
  constructor(source, o = {}) {
    super();
    this.source = source;
    this.wantTracks = o.tracks === 2 ? 2 : 1;
    this.maxAhead = o.maxAhead ?? MAX_AHEAD_BYTES;
    this.chunk = o.chunk ?? READ_CHUNK_BYTES;
    const g = globalThis;
    this.api = {
      VideoDecoder: g.VideoDecoder, EncodedVideoChunk: g.EncodedVideoChunk, AudioDecoder: g.AudioDecoder,
      EncodedAudioChunk: g.EncodedAudioChunk, AudioContext: g.AudioContext, loadMp4box, ...(o.api || {}),
    };
    this.perfNow = o.now || (() => performance.now() / 1000);
    this.clock = new MediaClock(this.perfNow);
    this.paused = true;
    this.ended = false;
    this.duration = NaN;
    this.readyState = 0;
    this.error = null;
    this._muted = false;
    this.video = [];
    this.audio = null;
    this.gen = 0;
    this.destroyed = false;
    this.lastTimeupdate = 0;
  }

  get tracks() {
    return this.video.length;
  }

  emit(type) {
    this.dispatchEvent(new Event(type));
  }

  read(start, end, signal) {
    return readRetry(this.source, start, end, signal);
  }

  /** Index lesen, Spuren und Decoder prüfen. Wirft DualTrackError (z. B. unsupported) bei Misserfolg. */
  async load(signal) {
    const size = this.source.size;
    const { ftyp, moov } = await locateMoov((s, e) => this.read(s, e, signal), size);
    const head = ftyp ? await this.read(ftyp.start, ftyp.end, signal) : null;
    const body = await this.read(moov.start, moov.end, signal);
    const M = await this.api.loadMp4box();
    const { file, info } = parseMovie(M, head, body);
    const vids = (info.videoTracks || info.tracks.filter((t) => t.video)).slice().sort((a, b) => a.id - b.id);
    if (vids.length < this.wantTracks) throw new DualTrackError('tracks', tr('photos.dualtrack.tracks'));
    this.video = vids.slice(0, this.wantTracks).map((t) => {
      const trak = file.getTrackById(t.id);
      const table = trackTable(trak.samples || [], t.timescale);
      return { config: videoConfig(M, trak), table, frameDur: table.n ? table.duration / table.n : 1 / 30 };
    });
    if (this.video.some((v) => !v.table.n)) throw new DualTrackError('tracks', tr('photos.dualtrack.track_empty'));
    const VD = this.api.VideoDecoder;
    for (const v of this.video) {
      let ok = false;
      try {
        ok = (await VD.isConfigSupported(v.config))?.supported === true;
      } catch {
        ok = false;
      }
      if (!ok) throw new DualTrackError('unsupported', tr('photos.dualtrack.unsupported', { codec: v.config.codec, w: v.config.codedWidth, h: v.config.codedHeight }));
    }
    // Ton: erste AAC-/Opus-Spur, wenn der Browser sie dekodiert (sonst ohne Ton)
    const at = (info.audioTracks || []).find((t) => audioCodecUsable(t.codec));
    if (at && this.api.AudioDecoder && this.api.EncodedAudioChunk && this.api.AudioContext) {
      const trak = file.getTrackById(at.id);
      const cfg = audioConfig(trak);
      let ok = false;
      try {
        ok = !!cfg && (await this.api.AudioDecoder.isConfigSupported(cfg))?.supported === true;
      } catch {
        ok = false;
      }
      if (ok) this.audio = { config: cfg, table: trackTable(trak.samples || [], at.timescale) };
    }
    this.tables = [...this.video.map((v) => v.table), ...(this.audio ? [this.audio.table] : [])];
    this.order = mergeOrder(this.tables);
    this.duration = Math.max(...this.video.map((v) => v.table.duration));
    this.readyState = 1;
    this.setupDecoders();
    this.audioStateChanged();
    this.emit('loadedmetadata');
    this.emit('durationchange');
  }

  setupDecoders() {
    this.vdec = [];
    this.adec = null;
    this.frames = this.video.map(() => []);
    this.shown = this.video.map(() => null);
    this.sources = new Set();
    this.audioQueue = [];
    if (this.audio) {
      try {
        this.ctx = new this.api.AudioContext({ latencyHint: 'playback' });
        this.gain = this.ctx.createGain();
        this.gain.connect(this.ctx.destination);
        this.ctxNow = () => this.ctx.currentTime;
        this.ctx.addEventListener?.('statechange', () => this.audioStateChanged());
      } catch {
        this.ctx = null;
        this.audioBroken = true;
      }
    }
  }

  /**
   * Neue Decoder je Spulvorgang: Ausgaben alter Decoder (noch unterwegs) verfallen über die Generation, statt in den
   * neuen Warteschlangen zu landen.
   */
  makeDecoders(gen) {
    const { VideoDecoder: VD, AudioDecoder: AD } = this.api;
    for (const d of [...this.vdec, this.adec]) {
      try {
        if (d && d.state !== 'closed') d.close();
      } catch {
        /* egal */
      }
    }
    this.vdec = this.video.map((v, i) => {
      const d = new VD({ output: (f) => (gen === this.gen ? this.onFrame(i, f) : f.close()), error: (e) => { if (gen === this.gen) this.fail(e); } });
      d.configure(v.config);
      return d;
    });
    this.adec = null;
    if (this.audio && this.ctx && !this.audioBroken) {
      try {
        this.adec = new AD({ output: (d) => (gen === this.gen ? this.onAudio(d) : d.close()), error: () => { if (gen === this.gen) this.dropAudio(); } });
        this.adec.configure(this.audio.config);
      } catch {
        this.dropAudio();
      }
    }
  }

  /** Ton fällt aus (Decoder-Fehler): Wiedergabe ohne Ton weiter. */
  dropAudio() {
    this.audioBroken = true;
    this.stopAudio(false);
    try {
      if (this.adec && this.adec.state !== 'closed') this.adec.close();
    } catch {
      /* schon zu */
    }
    this.adec = null;
    if (this.clock.now !== this.perfNow) this.clock.setSource(this.perfNow);
    this.emit('volumechange');
  }

  /** Läuft der AudioContext (Autoplay-Regeln), folgt die Uhr ihm – Bild und Ton bleiben so beisammen. */
  audioStateChanged() {
    if (!this.ctx || this.destroyed) return;
    if (this.ctx.state === 'running' && !this.audioBroken && this.clock.now !== this.ctxNow) {
      this.clock.setSource(this.ctxNow);
      this.scheduleAudio();
    } else if (this.ctx.state !== 'running' && this.clock.now === this.ctxNow) {
      this.stopAudio(true);
      this.clock.setSource(this.perfNow);
    }
  }

  /** Wiedergabe ab Zeit `at` vorbereiten (vorheriger Keyframe) und ggf. starten. */
  start(at = 0, autoplay = true) {
    this.seekTo(at);
    if (autoplay) this.play();
  }

  // --- <video>-artige Schnittstelle ---------------------------------------------------------

  get currentTime() {
    const t = this.pendingSeek ?? this.clock.time();
    return Number.isFinite(this.duration) ? Math.max(0, Math.min(this.duration, t)) : t;
  }

  set currentTime(t) {
    if (!Number.isFinite(t) || !this.readyState) return;
    // Beim Ziehen am Regler nicht jede Zwischenstellung anfahren
    this.pendingSeek = Math.max(0, Math.min(this.duration || t, t));
    clearTimeout(this.seekTimer);
    this.seekTimer = setTimeout(() => {
      const x = this.pendingSeek;
      this.pendingSeek = null;
      if (x !== null && !this.destroyed) this.seekTo(x);
    }, 120);
    this.emit('timeupdate');
  }

  get muted() {
    return this._muted || !this.audio || !this.ctx || this.audioBroken || this.ctx.state !== 'running';
  }

  set muted(v) {
    this._muted = !!v;
    if (this.gain) this.gain.gain.value = this._muted ? 0 : 1;
    // Ton einschalten ist eine Nutzeraktion: jetzt darf der AudioContext starten
    if (!this._muted && this.ctx && this.ctx.state !== 'running') {
      this.ctx.resume().then(() => { this.audioStateChanged(); this.emit('volumechange'); }).catch(() => {});
    }
    this.emit('volumechange');
  }

  play() {
    if (this.destroyed || !this.readyState) return Promise.resolve();
    if (this.ended) {
      this.ended = false;
      this.seekTo(0);
    }
    if (this.paused) {
      this.paused = false;
      this.emit('play');
    }
    if (this.ctx && !this.audioBroken && this.ctx.state !== 'running') {
      this.ctx.resume().then(() => this.audioStateChanged()).catch(() => {});
    }
    if (!this.waiting) {
      this.clock.play();
      this.emit('playing');
    }
    return Promise.resolve();
  }

  pause() {
    if (this.paused) return;
    this.paused = true;
    this.clock.pause();
    this.stopAudio(true);
    this.emit('pause');
  }

  // --- Spulen und Lesen -------------------------------------------------------------------

  /** Zum Keyframe vor t springen (frühester der Videospuren) und ab dort lesen. */
  seekTo(t) {
    if (!this.readyState || this.destroyed) return;
    const gen = ++this.gen;
    this.fetchAbort?.abort();
    this.fetchAbort = new AbortController();
    this.spaceWaiter?.();
    this.spaceWaiter = null;
    this.makeDecoders(gen);
    for (const q of this.frames) for (const f of q.splice(0)) f.close();
    this.shown = this.video.map(() => null);
    this.stopAudio(false);
    this.audioQueue = [];
    const kf = this.video.map((v) => keyframeAtOrBefore(v.table, t));
    const target = Math.min(...kf.map((k, i) => this.video[i].table.cts[k]));
    this.startIdx = this.video.map((v) => keyframeAtOrBefore(v.table, target));
    if (this.audio) this.startIdx.push(sampleAtOrBefore(this.audio.table, target));
    this.orderPos = Math.min(...this.startIdx.map((idx, tr) => this.order.pos[tr][idx]));
    this.pending = this.tables.map(() => []);
    this.bytesAhead = 0;
    this.fetchDone = false;
    this.flushing = this.video.map(() => false);
    this.trackDone = this.video.map(() => false);
    this.audioFedUntil = target;
    this.ended = false;
    this.clock.pause();
    this.clock.seek(target);
    this.waiting = true;
    this.seeking = true;
    this.emit('seeking');
    this.emit('timeupdate');
    this.fetchLoop(gen);
  }

  /** Verhungert eine Videospur (weder Bilder noch Daten, obwohl noch welche kommen)? */
  starving() {
    return this.video.some((_, i) => !this.trackDone[i] && !this.frames[i].length && !this.pending[i].length);
  }

  async fetchLoop(gen) {
    const signal = this.fetchAbort.signal;
    try {
      while (gen === this.gen && this.orderPos < this.order.length) {
        if (!mayFetch({ bytesAhead: this.bytesAhead, maxAhead: this.maxAhead, starving: this.starving() })) {
          await new Promise((resolve) => { this.spaceWaiter = resolve; });
          continue;
        }
        const plan = planRead(this.order, this.tables, this.orderPos, { maxBytes: this.chunk });
        this.maxBuffered = Math.max(this.maxBuffered || 0, this.bytesAhead + plan.end - plan.start);
        const data = await this.read(plan.start, plan.end, signal);
        if (gen !== this.gen) return;
        for (let k = this.orderPos; k < plan.next; k++) {
          const tr = this.order.track[k];
          const idx = this.order.index[k];
          if (idx < this.startIdx[tr]) continue;
          const tb = this.tables[tr];
          const off = tb.offsets[idx] - plan.start;
          this.pending[tr].push({ idx, data: data.subarray(off, off + tb.sizes[idx]) });
          this.bytesAhead += tb.sizes[idx];
        }
        this.orderPos = plan.next;
        this.pump();
      }
      if (gen === this.gen) {
        this.fetchDone = true;
        this.pump();
      }
    } catch (e) {
      if (gen !== this.gen || e?.name === 'AbortError') return;
      this.fail(e);
    }
  }

  /** Decoder füttern (wenige Bilder je Spur, Ton höchstens AUDIO_AHEAD_S voraus) und Lesen freigeben. */
  pump() {
    if (this.destroyed || !this.readyState || !this.pending) return;
    const gen = this.gen;
    const { EncodedVideoChunk: EVC, EncodedAudioChunk: EAC } = this.api;
    this.video.forEach((v, i) => {
      const d = this.vdec[i];
      const q = this.pending[i];
      const tb = v.table;
      while (q.length && d.state === 'configured' && d.decodeQueueSize < 2 && this.frames[i].length + d.decodeQueueSize < MAX_FRAMES) {
        const s = q.shift();
        this.bytesAhead -= tb.sizes[s.idx];
        d.decode(new EVC({ type: tb.sync[s.idx] ? 'key' : 'delta', timestamp: Math.round(tb.cts[s.idx] * 1e6), duration: Math.round(tb.durations[s.idx] * 1e6), data: s.data }));
      }
      if (this.fetchDone && !q.length && !this.flushing[i] && d.state === 'configured') {
        this.flushing[i] = true;
        d.flush().then(() => { if (gen === this.gen) this.trackDone[i] = true; }, () => {});
      }
    });
    if (this.audio) {
      const A = this.video.length;
      const q = this.pending[A];
      const tb = this.audio.table;
      const now = this.clock.time();
      while (q.length && (!this.adec || this.adec.decodeQueueSize < 8) && this.audioFedUntil - now < AUDIO_AHEAD_S) {
        const s = q.shift();
        this.bytesAhead -= tb.sizes[s.idx];
        this.audioFedUntil = tb.cts[s.idx] + tb.durations[s.idx];
        if (this.adec?.state === 'configured') {
          this.adec.decode(new EAC({ type: 'key', timestamp: Math.round(tb.cts[s.idx] * 1e6), duration: Math.round(tb.durations[s.idx] * 1e6), data: s.data }));
        }
      }
      // ohne Ton (Decoder weg) verfallen die Daten, damit das Lesen weitergeht
      if (!this.adec) {
        for (const s of q.splice(0)) this.bytesAhead -= tb.sizes[s.idx];
      }
    }
    if (this.spaceWaiter && mayFetch({ bytesAhead: this.bytesAhead, maxAhead: this.maxAhead, starving: this.starving() })) {
      const w = this.spaceWaiter;
      this.spaceWaiter = null;
      w();
    }
  }

  onFrame(i, frame) {
    if (this.destroyed || !this.frames) {
      frame.close();
      return;
    }
    const q = this.frames[i];
    let k = q.length;
    while (k > 0 && q[k - 1].timestamp > frame.timestamp) k--;
    q.splice(k, 0, frame);
    this.pump();
  }

  onAudio(data) {
    if (this.destroyed || !this.ctx) {
      data.close();
      return;
    }
    try {
      const n = data.numberOfFrames;
      const buf = this.ctx.createBuffer(data.numberOfChannels, n, data.sampleRate);
      const tmp = new Float32Array(n);
      for (let c = 0; c < data.numberOfChannels; c++) {
        data.copyTo(tmp, { planeIndex: c, format: 'f32-planar' });
        buf.copyToChannel(tmp, c);
      }
      this.audioQueue.push({ t: data.timestamp / 1e6, buf });
    } catch {
      /* einzelnes Stück unlesbar: auslassen */
    } finally {
      data.close();
    }
    this.scheduleAudio();
  }

  /** Fertige Tonstücke zur Uhrzeit einplanen (nur, wenn die Uhr dem laufenden AudioContext folgt). */
  scheduleAudio() {
    const ctx = this.ctx;
    if (!ctx || !this.gain || ctx.state !== 'running' || !this.clock.running || this.clock.now !== this.ctxNow) return;
    const now = ctx.currentTime;
    const t = this.clock.time();
    while (this.audioQueue.length) {
      const a = this.audioQueue[0];
      if (a.t > t + AUDIO_AHEAD_S) break;
      this.audioQueue.shift();
      const p = audioPlacement(this.clock.sourceTimeFor(a.t), a.buf.duration, now);
      if (!p) continue;
      const node = ctx.createBufferSource();
      node.buffer = a.buf;
      node.connect(this.gain);
      node.start(p.when, p.offset);
      const entry = { node, t: a.t, buf: a.buf };
      this.sources.add(entry);
      node.onended = () => this.sources.delete(entry);
    }
  }

  /** Eingeplanten Ton anhalten; requeue = noch nicht Gehörtes zurück in die Warteschlange (Pause/Puffern). */
  stopAudio(requeue) {
    if (!this.sources) return;
    const t = this.clock.time();
    const back = [];
    for (const e of this.sources) {
      try {
        e.node.onended = null;
        e.node.stop();
        e.node.disconnect();
      } catch {
        /* schon zu Ende */
      }
      if (requeue && e.t + e.buf.duration > t) back.push({ t: e.t, buf: e.buf });
    }
    this.sources.clear();
    if (back.length) this.audioQueue = [...back, ...this.audioQueue].sort((a, b) => a.t - b.t);
  }

  // --- Bilder für die Ansicht -----------------------------------------------------------------

  /**
   * Neue Bilder zur aktuellen Zeit (für panoviewer.js, je Darstellungsschritt): [Spur 0, Spur 1] mit null für Spuren
   * ohne neues Bild, oder null. Die Ansicht schließt die gelieferten Bilder nach dem Hochladen.
   */
  takeFrames() {
    if (this.destroyed || !this.frames || !this.readyState) return null;
    const t = this.clock.time();
    this.updateWaiting(t);
    const picks = syncDecision(this.frames.map((q) => q.map((f) => f.timestamp / 1e6)), this.shown, t);
    let out = null;
    if (picks) {
      out = picks.map((p, i) => {
        if (p.take < 0) return null;
        const q = this.frames[i];
        for (const f of q.splice(0, p.drop)) f.close();
        const f = q.shift();
        this.shown[i] = f.timestamp / 1e6;
        return f;
      });
    }
    this.pump();
    this.scheduleAudio();
    this.checkEnded(t);
    const now = this.perfNow();
    if (!this.paused && now - this.lastTimeupdate > 0.25) {
      this.lastTimeupdate = now;
      this.emit('timeupdate');
    }
    return out;
  }

  /** Puffern: fehlt einer Spur das nächste Bild, hält die Uhr an; sind alle Spuren wieder versorgt, läuft sie weiter. */
  updateWaiting(t) {
    const ready = (i) => this.trackDone[i] || this.frames[i].length >= (this.shown[i] === null ? 1 : 2);
    if (this.waiting) {
      if (!this.video.every((_, i) => ready(i))) return;
      this.waiting = false;
      if (this.readyState < 3) {
        this.readyState = 3;
        this.emit('canplay');
      }
      if (this.seeking) {
        this.seeking = false;
        this.emit('seeked');
      }
      if (!this.paused) {
        this.clock.play();
        this.scheduleAudio();
        this.emit('playing');
      }
      return;
    }
    if (this.paused) return;
    const late = this.video.some((v, i) => !this.trackDone[i] && !this.frames[i].length && this.shown[i] !== null && t > this.shown[i] + 2 * v.frameDur);
    if (late) {
      this.waiting = true;
      this.clock.pause();
      this.stopAudio(true);
      this.emit('waiting');
    }
  }

  checkEnded(t) {
    if (this.ended || this.waiting) return;
    if (!this.video.every((_, i) => this.trackDone[i] && !this.frames[i].length)) return;
    if (t + EPS < Math.max(...this.shown.map((s) => s ?? 0))) return;
    this.ended = true;
    this.clock.pause();
    this.stopAudio(false);
    if (!this.paused) {
      this.paused = true;
      this.emit('pause');
    }
    this.emit('ended');
  }

  fail(e) {
    if (this.destroyed || this.error) return;
    this.error = { code: e?.code || 'decode', message: e?.message || 'Wiedergabe des Originals fehlgeschlagen' };
    this.gen++;
    this.fetchAbort?.abort();
    this.paused = true;
    this.clock.pause();
    this.stopAudio(false);
    this.emit('error');
  }

  /** Alles freigeben: Decoder, Bilder, Ton, gelesene Daten. */
  destroy() {
    if (this.destroyed) return;
    this.destroyed = true;
    this.gen++;
    clearTimeout(this.seekTimer);
    this.fetchAbort?.abort();
    this.spaceWaiter?.();
    this.spaceWaiter = null;
    for (const d of [...(this.vdec || []), this.adec]) {
      try {
        if (d && d.state !== 'closed') d.close();
      } catch {
        /* egal */
      }
    }
    for (const q of this.frames || []) for (const f of q.splice(0)) f.close();
    this.stopAudio(false);
    this.audioQueue = [];
    this.ctx?.close?.().catch?.(() => {});
    this.pending = null;
    this.tables = null;
    this.order = null;
    this.video = [];
    this.audio = null;
  }
}
