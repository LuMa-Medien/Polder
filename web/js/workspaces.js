// Workspaces (öffentliche Links zu einem Ordner, docs/API.md „Workspaces“) – reine Logik ohne DOM:
// Formularprüfung (Workspace, Link), Größen und Datumsfelder, sprechende Hinweise, Aktivität,
// Absicherung der Download-/Link-Adressen, Unterordnerpfade beim Hochladen, Auswertung der Warteschlange.

import { ApiError } from './api.js';
import { dateTime, parseIso } from './dates.js';
import { formatBytes, relativeTime } from './fmt.js';
import { t } from './i18n.js';
import { checkRelativeDir, cleanName, extOf, isOpenableImage, nameError } from './names.js';
import { Sha256 } from './sha256.js';

export const MAX_WORKSPACE_NAME = 100;
export const MAX_LINK_LABEL = 100;
export const MIN_LINK_PASSWORD = 8;
export const MAX_LINK_PASSWORD = 200;
export const MAX_UPLOADER_NAME = 100;
export const MAX_RELATIVE_DEPTH = 10;
export const MIB = 1024 * 1024;
export const GIB = 1024 * MIB;
export const MIN_FILE_BYTES = MIB;
export const MAX_FILE_BYTES = 50 * GIB;
export const DEFAULT_FILE_BYTES = 5 * GIB;
export const SIZE_UNITS = { MB: MIB, GB: GIB };

export const WORKSPACE_TOKEN = /^lws_[A-Za-z0-9_-]{43}$/;
export const DOWNLOAD_PREFIX = '/api/v1/public/workspace/dl/';

// eslint-disable-next-line no-control-regex
const CONTROL = /[\u0000-\u001f\u007f-\u009f]/;

/** Länge in Zeichen (Codepunkte, wie der Server zählt). */
const chars = (s) => [...s].length;

/** Freitext 1…max Zeichen ohne Steuerzeichen; Fehlermeldung oder null. */
export function textError(value, { what, max, optional = false }) {
  const s = String(value ?? '').trim();
  const kind = what === 'label' ? 'label' : 'name';
  if (!s) return optional ? null : t(`files.ws.enter_${kind}`);
  if (CONTROL.test(s)) return t(`files.ws.control_${kind}`);
  if (chars(s) > max) return t('files.ws.max_chars', { n: max });
  return null;
}

export const workspaceNameError = (name) => textError(name, { what: 'name', max: MAX_WORKSPACE_NAME });

/** „Dein Name“ auf der öffentlichen Seite: leer erlaubt. */
export const uploaderNameError = (name) => textError(name, { what: 'name', max: MAX_UPLOADER_NAME, optional: true });

/**
 * Formular „Neuer Workspace“.
 * @param {{name: string, target: 'new'|'existing', folder?: {id: string|null, name?: string}|null}} f
 * @returns {{errors: {name?: string, folder?: string}, payload: {name: string, folderId: string|null}|null}}
 */
export function validateWorkspaceForm(f) {
  const errors = {};
  const name = String(f?.name ?? '').trim();
  const nameErr = workspaceNameError(name);
  if (nameErr) errors.name = nameErr;
  let folderId = null;
  if (f?.target === 'existing') {
    if (!f.folder) errors.folder = t('files.ws.pick_folder');
    else if (!f.folder.id) errors.folder = t('files.ws.root_not_allowed');
    else folderId = f.folder.id;
  }
  // Ein neuer Ordner heißt wie der Workspace: dafür gelten zusätzlich die Namensregeln für Ordner
  if (!errors.name && f?.target !== 'existing') {
    const folderErr = nameError(cleanName(name));
    if (folderErr) errors.name = t('files.ws.name_unsuitable', { error: folderErr });
  }
  return { errors, payload: Object.keys(errors).length ? null : { name, folderId } };
}

// --- Größe -------------------------------------------------------------------------------

/** Bytes → Formularwerte: ganze GB, sonst MB (gerundet auf zwei Nachkommastellen). */
export function splitSize(bytes) {
  const b = Number.isFinite(bytes) && bytes > 0 ? bytes : DEFAULT_FILE_BYTES;
  const unit = b >= GIB ? 'GB' : 'MB';
  const value = Math.round((b / SIZE_UNITS[unit]) * 100) / 100;
  return { value: String(value).replace('.', ','), unit };
}

/** Formularwerte → Bytes (ganzzahlig); NaN bei ungültiger Eingabe. Komma und Punkt als Dezimaltrenner. */
export function parseSize(value, unit) {
  const s = String(value ?? '').trim().replace(',', '.');
  if (!/^\d+(\.\d+)?$/.test(s) || !SIZE_UNITS[unit]) return NaN;
  return Math.round(Number(s) * SIZE_UNITS[unit]);
}

// --- Datum (Ablauf) ----------------------------------------------------------------------

const pad = (n) => String(n).padStart(2, '0');

/** ISO → Wert für <input type="datetime-local"> in Browserzeit („2026-11-30T18:00“); '' ohne Datum. */
export function toLocalInput(iso) {
  const t = parseIso(iso);
  if (t === null) return '';
  const d = new Date(t);
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** Wert aus <input type="datetime-local"> → ISO (UTC); null bei leer, undefined bei ungültig. */
export function fromLocalInput(value) {
  const s = String(value ?? '').trim();
  if (!s) return null;
  const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?$/.exec(s);
  if (!m) return undefined;
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]), Number(m[6] || 0));
  return Number.isFinite(d.getTime()) ? d.toISOString() : undefined;
}

// --- Link-Formular -----------------------------------------------------------------------

/**
 * Formular „Neuer Link“ bzw. „Link bearbeiten“ prüfen und den Request-Body bauen.
 * Beim Bearbeiten (`link` gesetzt) gehen nur geänderte Felder mit; das Passwort bleibt, wenn der Schutz
 * an ist und nichts eingegeben wurde, `password: null` entfernt den Schutz.
 * @param {{label: string, canUpload: boolean, canView: boolean, protect: boolean, password: string,
 *          expires: string, maxSize: string, maxUnit: 'MB'|'GB'}} f
 * @param {{now?: number, link?: object|null}} o
 * @returns {{errors: Record<string, string>, payload: object|null}}
 */
export function validateLinkForm(f, { now = Date.now(), link = null } = {}) {
  const errors = {};
  const payload = {};
  const label = String(f.label ?? '').trim();
  const labelErr = textError(label, { what: 'label', max: MAX_LINK_LABEL });
  if (labelErr) errors.label = labelErr;
  else if (!link || label !== link.label) payload.label = label;

  const canUpload = !!f.canUpload;
  const canView = !!f.canView;
  if (!canUpload && !canView) errors.access = t('files.ws.need_access');
  if (!link || canUpload !== !!link.canUpload) payload.canUpload = canUpload;
  if (!link || canView !== !!link.canView) payload.canView = canView;

  const pw = String(f.password ?? '');
  const had = !!link?.passwordProtected;
  if (f.protect) {
    if (pw) {
      if (pw.length < MIN_LINK_PASSWORD) errors.password = t('files.ws.pw_min', { n: MIN_LINK_PASSWORD });
      else if (pw.length > MAX_LINK_PASSWORD) errors.password = t('files.ws.max_chars', { n: MAX_LINK_PASSWORD });
      else payload.password = pw;
    } else if (!had) errors.password = t('files.ws.pw_required', { n: MIN_LINK_PASSWORD });
  } else if (had) payload.password = null;

  const expires = String(f.expires ?? '').trim();
  if (!link || expires !== toLocalInput(link.expiresAt)) {
    const iso = fromLocalInput(expires);
    if (iso === undefined) errors.expires = t('files.ws.date_invalid');
    else if (iso !== null && Date.parse(iso) <= now) errors.expires = t('files.ws.date_past');
    else payload.expiresAt = iso;
  }

  if (canUpload) {
    const bytes = parseSize(f.maxSize, f.maxUnit);
    if (!Number.isFinite(bytes)) errors.maxSize = t('files.ws.number_required');
    else if (bytes < MIN_FILE_BYTES || bytes > MAX_FILE_BYTES) errors.maxSize = t('files.ws.size_range');
    else if (!link || bytes !== link.maxFileBytes) payload.maxFileBytes = bytes;
  }
  return { errors, payload: Object.keys(errors).length ? null : payload };
}

// --- Anzeige -----------------------------------------------------------------------------

/** 'revoked' | 'expired' | 'active' */
export function linkState(link, now = Date.now()) {
  if (link?.revokedAt) return 'revoked';
  const exp = parseIso(link?.expiresAt);
  if (exp !== null && exp <= now) return 'expired';
  return 'active';
}

/** Was Gäste mit dem Link können – ein Satz für die Verwaltung. */
export function accessHint(canUpload, canView) {
  if (canUpload && canView) return t('files.ws.hint_both');
  if (canUpload) return t('files.ws.hint_upload');
  if (canView) return t('files.ws.hint_view');
  return t('files.ws.need_access');
}

/** Statistik eines Links: „12 Uploads · 1,2 GB · zuletzt benutzt vor 3 Std.“ */
export function linkStats(link, now = Date.now()) {
  const n = link?.uploadCount ?? 0;
  const parts = [t('files.ws.uploads', { n })];
  if (link?.uploadBytes) parts.push(formatBytes(link.uploadBytes));
  parts.push(link?.lastUsedAt ? t('files.ws.last_used', { when: relativeTime(link.lastUsedAt, now) }) : t('files.ws.never_used'));
  return parts.join(' · ');
}

/** Kurzinfo zu Ablauf und Größe: „läuft ab 30.11.2026, 18:00 · höchstens 5 GB je Datei“. */
export function linkLimits(link, now = Date.now()) {
  const parts = [];
  const exp = parseIso(link?.expiresAt);
  if (exp === null) parts.push(t('files.ws.no_expiry'));
  else parts.push(t(exp <= now ? 'files.ws.expired_at' : 'files.ws.expires_at', { date: dateTime(exp) }));
  if (link?.canUpload && link?.maxFileBytes) parts.push(t('files.ws.max_per_file', { size: formatBytes(link.maxFileBytes) }));
  return parts.join(' · ');
}

const ACTION_TEXT = {
  upload: (i) => (i.name ? t('files.ws.act_upload_named', { name: i.name }) : t('files.ws.act_upload')),
  download: (i) => (i.name ? t('files.ws.act_download_named', { name: i.name }) : t('files.ws.act_download')),
  zip: (i) => (i.name ? t('files.ws.act_zip_named', { name: i.name }) : t('files.ws.act_zip')),
  unlock_failed: () => t('files.ws.act_unlock_failed'),
};

/** Eintrag der Aktivität → { title, sub, icon } (reiner Text; Namen kommen von Fremden). */
export function activityText(item, now = Date.now()) {
  const fn = ACTION_TEXT[item?.action];
  const title = fn ? fn(item) : t('files.ws.act_access');
  const sub = [
    relativeTime(item?.at, now),
    item?.linkLabel ? t('files.ws.act_link', { label: item.linkLabel }) : null,
    item?.uploaderName ? t('files.ws.act_by', { name: item.uploaderName }) : null,
    Number.isFinite(item?.size) && item.size > 0 ? formatBytes(item.size) : null,
  ].filter(Boolean).join(' · ');
  const icon = { upload: 'upload', download: 'download', zip: 'zip', unlock_failed: 'warning' }[item?.action] || 'info';
  return { title, sub, icon, warn: item?.action === 'unlock_failed' };
}

// --- Adressen ----------------------------------------------------------------------------

/**
 * Signierte Download-Adresse aus POST …/download prüfen: nur ein Pfad unter /api/v1/public/workspace/dl/
 * auf dem eigenen Ursprung (relativ oder absolut mit gleichem Ursprung), ohne „..“-Segmente.
 * @returns {string|null} Pfad + Query (relativ) oder null
 */
export function safeDownloadUrl(url, origin = 'https://polder.invalid') {
  if (typeof url !== 'string' || !url || url.length > 4096 || /[\s\\]/.test(url)) return null;
  if (!url.startsWith('/') && !url.startsWith(`${origin}/`)) return null;
  if (url.startsWith('//')) return null;
  let u;
  try {
    u = new URL(url, origin);
  } catch {
    return null;
  }
  if (u.origin !== origin || !u.pathname.startsWith(DOWNLOAD_PREFIX) || u.hash) return null;
  const rest = u.pathname.slice(DOWNLOAD_PREFIX.length);
  if (!rest || rest.split('/').some((s) => s === '' || s === '.' || s === '..' || s.startsWith('%2e') || s.startsWith('%2E'))) return null;
  return u.pathname + u.search;
}

/** Vorschau im Browser: „?inline=1“ anhängen (nur Bilder, Videos, PDF – das prüft der Server). */
export function inlineUrl(url) {
  return `${url}${url.includes('?') ? '&' : '?'}inline=1`;
}

/** Link-Adresse aus der Verwaltung zum Öffnen: nur http(s) mit Fragment „#/w/lws_…“. */
export function isWorkspaceLinkUrl(url) {
  try {
    const u = new URL(String(url ?? ''));
    return (u.protocol === 'https:' || u.protocol === 'http:') && !u.username && !u.password && /^#\/w\/lws_[A-Za-z0-9_-]{43}$/.test(u.hash);
  } catch {
    return false;
  }
}

/** Schlüssel für die Link-Sitzung in sessionStorage: aus dem Token abgeleitet, enthält es aber nicht. */
export function sessionKey(token) {
  return `polder.ws.${new Sha256().update(new TextEncoder().encode(String(token))).hex().slice(0, 32)}`;
}

/** Gespeicherte Sitzung lesen: { session, expiresAt } oder null (fehlt, kaputt oder abgelaufen). */
export function parseStoredSession(raw, now = Date.now()) {
  try {
    const s = JSON.parse(raw || 'null');
    if (!s || typeof s.session !== 'string' || !/^lwss_[A-Za-z0-9_-]{8,200}$/.test(s.session)) return null;
    const exp = parseIso(s.expiresAt);
    if (exp !== null && exp <= now) return null;
    return { session: s.session, expiresAt: s.expiresAt ?? null };
  } catch {
    return null;
  }
}

// --- Dateien ansehen ---------------------------------------------------------------------

const VIDEO_PREVIEW = new Set(['mp4', 'm4v', 'webm', 'mov']);

/** Welche Vorschau kann der Browser zeigen? 'image' | 'video' | 'pdf' | null */
export function previewKind(node) {
  if (node?.kind !== 'file') return null;
  if (isOpenableImage(node)) return 'image';
  const ext = extOf(node.name);
  const mime = String(node.mimeType || '');
  if (/^video\/(mp4|webm|quicktime)$/.test(mime) || VIDEO_PREVIEW.has(ext)) return 'video';
  if (mime === 'application/pdf' || ext === 'pdf') return 'pdf';
  return null;
}

const THUMB_EXT = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'heic', 'heif', 'tif', 'tiff', 'dng', 'mp4', 'm4v', 'mov', 'webm', 'mkv', '3gp']);

/** Lohnt eine Vorschau (GET …/thumb)? Nur Bilder und Videos. */
export function wantsThumb(node) {
  if (node?.kind !== 'file') return false;
  return /^(image|video)\//.test(String(node.mimeType || '')) || THUMB_EXT.has(extOf(node.name));
}

// --- Hochladen ---------------------------------------------------------------------------

/**
 * Unterordnerpfad einer Datei aus Drag & Drop bzw. Ordnerauswahl („Urlaub/2024“) für `relativePath`.
 * @returns {{path: string|null, error: string|null}} path null = direkt in den Zielordner
 */
export function relativePathFor(dir) {
  const rel = checkRelativeDir(dir);
  if (rel.error) return { path: null, error: rel.error };
  if (!rel.path) return { path: null, error: null };
  if (rel.path.split('/').length > MAX_RELATIVE_DEPTH) return { path: null, error: t('files.ws.max_depth', { n: MAX_RELATIVE_DEPTH }) };
  return { path: rel.path, error: null };
}

/** Datei größer als erlaubt? (maxBytes fehlt → keine eigene Prüfung, der Server entscheidet) */
export function tooLarge(size, maxBytes) {
  return Number.isFinite(maxBytes) && maxBytes > 0 && size > maxBytes;
}

/** Verständliche Meldung zu einem fehlgeschlagenen Upload über einen Workspace-Link. */
export function uploadErrorText(e, maxBytes = null) {
  if (e instanceof ApiError) {
    if (e.status === 413 || e.code === 'payload_too_large') return maxBytes ? t('files.ws.err_too_big_max', { size: formatBytes(maxBytes) }) : t('files.ws.err_too_big');
    if (e.status === 429) return t('files.ws.err_rate');
    if (e.status === 507 || e.code === 'insufficient_storage') return t('files.ws.err_storage');
    if (e.status === 401) return t('files.ws.err_session');
    if (e.status === 403) return t('files.ws.err_forbidden');
    if (e.status === 404) return t('files.ws.err_gone');
    if (e.code === 'hash_mismatch') return t('files.ws.err_changed');
    if (e.code === 'validation_failed') return (e.extra?.fields && Object.values(e.extra.fields)[0]) || e.message || t('files.ws.err_invalid');
  }
  return e?.message || t('files.ws.err_upload');
}

/**
 * Stand der Warteschlange: { total, done, failed, skipped, active, renamed: [{from, to}] }.
 * Einträge: { state, file: {name}, finalName? }.
 */
export function summarizeQueue(items) {
  const out = { total: items.length, done: 0, failed: 0, skipped: 0, active: 0, renamed: [] };
  for (const it of items) {
    if (it.state === 'done') {
      out.done++;
      if (it.finalName && it.finalName !== it.file?.name) out.renamed.push({ from: it.file?.name, to: it.finalName });
    } else if (it.state === 'error') out.failed++;
    else if (it.state === 'skipped' || it.state === 'cancelled') out.skipped++;
    else out.active++;
  }
  return out;
}
