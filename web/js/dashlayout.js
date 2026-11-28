// Dashboard auf einer Bildschirmseite – reine Logik ohne DOM (getestet in tests/dashlayout.test.mjs).
// Vertrag: docs/API.md „Dashboard-Anzeige ohne Anmeldung (Web-Displays) …“: alle Server und Storage Boxen
// passen ohne Scrollen auf eine Seite; bei mehr Objekten werden die Kacheln kleiner (und zeigen weniger),
// statt dass die Seite scrollt. Darstellung: views/dashtiles.js, css/dashboard.css.

import { parseIso } from './dates.js';
import { intlTag, t } from './i18n.js';

/**
 * Kachelgrößen in CSS-Pixeln bei Schriftgröße 16 px (Maßstab 1) je Detailstufe. Die Kacheln sind in em
 * gestaltet und wachsen/schrumpfen mit dem Maßstab; die Werte hier sind der Platz, den der Inhalt braucht.
 * full: alles inkl. 24-h-Kurve, compact: ohne Kurve, weniger Zeilen, minimal: nur aktuelle Werte und das vollste
 * Dateisystem. Die Zeile der Betriebsdaten je Server (.dv-t-services) kommt mit OPS_ROW_H hinzu, sobald ein Server
 * sie meldet; bei „full“ gibt die Kurve, die sich nach der freien Höhe richtet, einen Teil ab.
 */
export const TILE_SIZES = {
  full: { server: { w: 340, h: 352 }, box: { w: 600, h: 124 } },
  compact: { server: { w: 320, h: 252 }, box: { w: 540, h: 120 } },
  minimal: { server: { w: 290, h: 164 }, box: { w: 440, h: 112 } },
};
export const LEVELS = ['full', 'compact', 'minimal'];

/**
 * Zusätzliche Höhe der Server-Kachel für die Zeile der Betriebsdaten (.dv-t-services, höchstens zwei Zeilen mit
 * Kennzeichen), wenn mindestens ein Server sie meldet. Bei „full“ gibt die Kurve einen Teil ihres Platzes ab.
 */
export const OPS_ROW_H = { full: 28, compact: 46, minimal: 46 };

/**
 * Zusätzliche Höhe der Server-Kachel für die Platten-Anzeige: in schmalen Kacheln (Mindestbreite) brechen die fünf
 * Kennzahlen in zwei Zeilen um. Bei „minimal“ entfällt die Anzeige.
 */
export const DISK_ROW_H = { full: 54, compact: 54, minimal: 0 };

/** Kachelgrößen einer Stufe, mit bzw. ohne Zeile der Betriebsdaten und Platten-Anzeige. */
export function tileSize(level, opsRow = false, diskRow = false) {
  const size = TILE_SIZES[level];
  const extra = (opsRow ? OPS_ROW_H[level] : 0) + (diskRow ? DISK_ROW_H[level] : 0);
  return extra ? { server: { w: size.server.w, h: size.server.h + extra }, box: size.box } : size;
}

/** Mindestmaßstab, ab dem eine Stufe gewählt wird (sonst die nächst knappere). */
const MIN_SCALE = { full: 0.8, compact: 0.72, minimal: 0 };
/** Unter dieser Breite (px) werden die Kacheln gestapelt und die Seite scrollt (Handy). */
export const STACK_BELOW = 560;
const GAP = 10;

/**
 * Raster für Server und Storage Boxen in einer Fläche width × height.
 * @param {{width:number, height:number, servers:number, boxes:number, maxScale?:number, minScale?:number, opsRow?:boolean, diskRow?:boolean}} o
 * @returns {{mode:'grid'|'stack', level:string, scale:number, gap:number,
 *   serverCols:number, serverRows:number, boxCols:number, boxRows:number, serverWeight:number, boxHeight:number}}
 */
export function boardLayout({ width, height, servers, boxes, maxScale = 1.25, minScale = 0.42, opsRow = false, diskRow = false }) {
  const nS = Math.max(0, servers | 0);
  const nB = Math.max(0, boxes | 0);
  if (!(width > 0) || !(height > 0) || width < STACK_BELOW) {
    return { mode: 'stack', level: 'full', scale: 1, gap: 12, serverCols: 1, serverRows: nS, boxCols: 1, boxRows: nB, serverWeight: 1, boxHeight: 0 };
  }
  // ausführlichste Stufe, die noch groß genug darstellt (minimal immer als letzte)
  let chosen = null;
  for (const level of LEVELS) {
    chosen = bestGrid(level, width, height, nS, nB, opsRow, diskRow);
    if (chosen.scale >= MIN_SCALE[level]) break;
  }
  const scale = Math.max(minScale, Math.min(maxScale, chosen.scale));
  const size = tileSize(chosen.level, opsRow, diskRow);
  return {
    mode: 'grid',
    level: chosen.level,
    scale: Math.round(scale * 1000) / 1000,
    gap: GAP,
    serverCols: chosen.cS,
    serverRows: chosen.rS,
    boxCols: chosen.cB,
    boxRows: chosen.rB,
    serverWeight: chosen.rS * size.server.h,
    // Höhe des Box-Bereichs in px: so viel, wie die Boxen beim gewählten Maßstab brauchen, höchstens ihr Anteil
    boxHeight: chosen.rB ? Math.min(chosen.rB * size.box.h * scale + (chosen.rB - 1) * GAP,
      ((height - (chosen.rS + chosen.rB - 1) * GAP) * chosen.rB * size.box.h) / (chosen.rS * size.server.h + chosen.rB * size.box.h) + (chosen.rB - 1) * GAP) : 0,
  };
}

/** Bestes Raster einer Stufe: größter Maßstab, bei Gleichstand Kacheln näher am Querformat 4:3. */
function bestGrid(level, W, H, nS, nB, opsRow, diskRow) {
  const size = tileSize(level, opsRow, diskRow);
  let best = null;
  const sCols = nS ? range(1, nS) : [0];
  const bCols = nB ? range(1, nB) : [0];
  for (const cS of sCols) {
    const rS = cS ? Math.ceil(nS / cS) : 0;
    // keine halbleeren Zeilen, wenn weniger Spalten dasselbe leisten
    if (cS && rS > 0 && Math.ceil(nS / rS) < cS) continue;
    for (const cB of bCols) {
      const rB = cB ? Math.ceil(nB / cB) : 0;
      if (cB && rB > 0 && Math.ceil(nB / rB) < cB) continue;
      const rows = rS + rB;
      const gapsY = Math.max(0, rows - 1) * GAP;
      const limits = [];
      if (cS) limits.push((W - (cS - 1) * GAP) / (cS * size.server.w));
      if (cB) limits.push((W - (cB - 1) * GAP) / (cB * size.box.w));
      const needH = rS * size.server.h + rB * size.box.h;
      if (needH > 0) limits.push((H - gapsY) / needH);
      const scale = limits.length ? Math.min(...limits) : 1;
      // Seitenverhältnis der Server-Kachel nach dem Strecken (Breite / Höhe)
      const tileW = cS ? (W - (cS - 1) * GAP) / cS : 0;
      const tileH = rows ? ((H - gapsY) * (rS * size.server.h)) / Math.max(1, needH) / Math.max(1, rS) : 0;
      const aspect = tileH > 0 ? tileW / tileH : 1;
      const cand = { level, scale, cS, rS, cB, rB, aspectPenalty: Math.abs(Math.log(aspect / (4 / 3))) };
      // größter Maßstab; bei (fast) gleichem: Boxen in weniger Zeilen (breite Kacheln), dann Server-Kacheln näher an 4:3
      const better = !best || cand.scale > best.scale * 1.02
        || (cand.scale > best.scale * 0.98 && (cand.rB < best.rB || (cand.rB === best.rB && cand.aspectPenalty < best.aspectPenalty)));
      if (better) best = cand;
    }
  }
  return best;
}

function range(a, b) {
  const out = [];
  for (let i = a; i <= b; i++) out.push(i);
  return out;
}

/** Wie viele Dateisysteme bzw. Höchstwert-Zeilen eine Server-Kachel je Stufe zeigt. */
export const TILE_LIMITS = {
  full: { filesystems: 3, peakRows: 3, spark: true },
  compact: { filesystems: 2, peakRows: 2, spark: false },
  minimal: { filesystems: 1, peakRows: 0, spark: false },
};

/**
 * Wichtigste Dateisysteme einer Server-Kachel: die vollsten zuerst (Warnungen fallen so immer auf),
 * bei Gleichstand der kürzere Einhängepunkt.
 */
export function topFilesystems(server, limit) {
  const list = (server?.current?.filesystems || []).filter((f) => f && typeof f.mount === 'string');
  const pct = (f) => (typeof f.usedPercent === 'number' && Number.isFinite(f.usedPercent) ? f.usedPercent : -1);
  return [...list].sort((a, b) => pct(b) - pct(a) || a.mount.length - b.mount.length || a.mount.localeCompare(b.mount)).slice(0, Math.max(0, limit));
}

// Netzlaufwerke (Typen wie im Agent; fuse.* außer fuseblk zählt dazu)
const NETWORK_FS = new Set(['cifs', 'smb3', 'smbfs', 'nfs', 'nfs4', 'sshfs', 'davfs', 'glusterfs', 'ceph']);

/** Netzlaufwerk oder Storage Box? (Flag `network` vom Server, sonst nach Typ bzw. Storage-Box-Kennung.) */
export function isNetworkFs(f) {
  if (!f || typeof f !== 'object') return false;
  if (typeof f.network === 'boolean') return f.network;
  const t = typeof f.fsType === 'string' ? f.fsType.toLowerCase() : '';
  return !!f.storageBoxId || NETWORK_FS.has(t) || (t.startsWith('fuse.') && t !== 'fuseblk');
}

/**
 * Dateisystem für die Platten-Anzeige der Kachel – Regel: das am stärksten belegte LOKALE Dateisystem (Netzlaufwerke
 * und Storage Boxes zählen nicht: sie haben eigene Anzeigen). So fällt ein volles /var/backup auf, auch wenn „/“ leer
 * ist. Bei Gleichstand gewinnt „/“, dann der kürzere Einhängepunkt. Ohne lokales Dateisystem: null (keine Anzeige).
 */
export function diskGaugeFs(server) {
  const list = (server?.current?.filesystems || []).filter((f) => f && typeof f.mount === 'string' && Number.isFinite(f.usedPercent) && !isNetworkFs(f));
  if (!list.length) return null;
  const rank = (f) => (f.mount === '/' ? 0 : 1);
  return [...list].sort((a, b) => b.usedPercent - a.usedPercent || rank(a) - rank(b) || a.mount.length - b.mount.length || a.mount.localeCompare(b.mount))[0];
}

/** Schlüssel eines Eintrags: `ref` (Display), Geräte-ID (Server) bzw. Kennung (Box). */
export function entryKey(entry) {
  return String(entry?.ref ?? entry?.device?.id ?? entry?.id ?? '');
}

// --- Display-Seite ---------------------------------------------------------------------------

/** Display-Token im Fragment: „ldd_“ + 43 Zeichen base64url (docs/API.md). */
export const DISPLAY_TOKEN = /^ldd_[A-Za-z0-9_-]{43}$/;
export const isDisplayToken = (s) => typeof s === 'string' && DISPLAY_TOKEN.test(s);

/** Neu laden alle 30 s; nach Fehlern früher erneut versuchen (10 s, 30 s, dann jede Minute); ungültiger Link: alle 5 min. */
export const DISPLAY_REFRESH_MS = 30_000;
export function retryDelay(failures, status = 0) {
  if (status === 401) return 5 * 60_000;
  if (failures <= 0) return DISPLAY_REFRESH_MS;
  return [10_000, 30_000, 60_000][Math.min(failures, 3) - 1];
}

/** Verlaufslinien (CPU 24 h) höchstens alle 5 Minuten neu laden. */
export const SPARK_REFRESH_MS = 5 * 60_000;

/** „aktualisiert vor 12 s“ / „vor 3 Min.“ / „vor 2 Std.“ – Sekunden genau, damit ein Display zeigt, dass es lebt. */
export function formatAgo(value, now = Date.now()) {
  const ms = typeof value === 'number' ? value : parseIso(value);
  if (ms === null || ms === undefined || !Number.isFinite(ms)) return t('ago.never');
  const s = Math.max(0, Math.round((now - ms) / 1000));
  if (s < 5) return t('time.just_now');
  if (s < 60) return t('ago.s', { n: s });
  const min = Math.floor(s / 60);
  if (min < 60) return t('time.min_ago', { n: min });
  const hrs = Math.floor(min / 60);
  if (hrs < 48) return t('time.hours_ago', { n: hrs });
  return t('time.days_ago', { n: Math.floor(hrs / 24) });
}

/** Uhrzeit für das Display: „14:05“. */
export function formatClock(ts = Date.now()) {
  return new Intl.DateTimeFormat(intlTag(), { hour: '2-digit', minute: '2-digit' }).format(ts);
}

/** Datum für das Display: „Sa., 17.10.“. */
export function formatDisplayDate(ts = Date.now()) {
  return new Intl.DateTimeFormat(intlTag(), { weekday: 'short', day: '2-digit', month: '2-digit' }).format(ts);
}

/**
 * Antwort von GET /display/dashboard für die Kacheln aufbereiten: Boxen bekommen ihre `ref` als `id`
 * (die Kacheln brauchen einen Schlüssel); unbekannte Felder bleiben unbeachtet.
 */
export function normalizeDisplayDashboard(res) {
  const servers = Array.isArray(res?.servers) ? res.servers.filter((s) => s && typeof s === 'object') : [];
  const boxes = Array.isArray(res?.storageBoxes) ? res.storageBoxes.filter((b) => b && typeof b === 'object').map((b) => ({ ...b, id: b.ref })) : [];
  const rot = res?.rotation && typeof res.rotation === 'object' ? res.rotation : {};
  const per = Number.isInteger(rot.perPage) && rot.perPage > 0 ? rot.perPage : null;
  const secs = Number.isInteger(rot.seconds) && rot.seconds >= 5 ? rot.seconds : 30;
  return { generatedAt: res?.generatedAt ?? null, label: typeof res?.label === 'string' ? res.label : '', servers, storageBoxes: boxes,
    rotation: { perPage: per, seconds: secs } };
}

/**
 * Seiten eines Displays: erst die Server, dann die Storage Boxen, je höchstens perPage Kacheln (null = alles auf einer
 * Seite). Immer mindestens eine (ggf. leere) Seite.
 * @param {{servers: object[], storageBoxes: object[]}} data
 * @param {number|null} perPage
 * @returns {{servers: object[], storageBoxes: object[]}[]}
 */
export function displayPages(data, perPage) {
  const items = [...data.servers.map((x) => ['s', x]), ...data.storageBoxes.map((x) => ['b', x])];
  const per = Number.isInteger(perPage) && perPage > 0 ? perPage : Math.max(1, items.length);
  const pages = [];
  for (let i = 0; i < items.length; i += per) {
    const chunk = items.slice(i, i + per);
    pages.push({ servers: chunk.filter(([t]) => t === 's').map(([, x]) => x), storageBoxes: chunk.filter(([t]) => t === 'b').map(([, x]) => x) });
  }
  return pages.length ? pages : [{ servers: [], storageBoxes: [] }];
}
