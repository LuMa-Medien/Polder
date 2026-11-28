import { intlTag, labels, t } from './i18n.js';

// Namen, Pfade und Sortierung für „Dateien“ – reine Logik ohne DOM.
// Namensregeln wie der Server (docs/KONZEPT-DATEIEN-BACKUP.md 3.1): NFC, nicht leer, nicht „.“/„..“,
// kein „/“ oder „\“, keine Steuerzeichen, höchstens 255 Byte UTF-8.

export const MAX_NAME_BYTES = 255;

const encoder = new TextEncoder();

export function utf8Length(s) {
  return encoder.encode(s).length;
}

/** Namen für die API vorbereiten: NFC (Unicode-Normalform), Leerraum an den Enden entfernt. */
export function cleanName(name) {
  return String(name ?? '').normalize('NFC').trim();
}

/**
 * Fehlermeldung zu einem Datei- oder Ordnernamen; null = in Ordnung.
 * Erwartet den bereits mit cleanName vorbereiteten Namen.
 */
export function nameError(name) {
  if (typeof name !== 'string' || name === '') return t('files.name.empty');
  if (name === '.' || name === '..') return t('files.name.reserved');
  if (/[/\\]/.test(name)) return t('files.name.slash');
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f-\u009f]/.test(name)) return t('files.name.control');
  if (utf8Length(name) > MAX_NAME_BYTES) return t('files.name.too_long', { n: MAX_NAME_BYTES });
  return null;
}

/**
 * MIME-Typ für POST /files/uploads: nur, was der Server akzeptiert (type/subtype aus a-z 0-9 . + -, höchstens
 * 100 Zeichen). Der Browser liefert bei ungewöhnlichen Endungen auch anderes (Unterstrich, Parameter); ein
 * abgelehnter Wert würde den ganzen Upload mit 422 scheitern lassen. null = Feld weglassen.
 */
export function safeMimeType(type) {
  const t = String(type ?? '').trim();
  return t.length <= 100 && /^[a-z0-9.+-]+\/[a-z0-9.+-]+$/i.test(t) ? t : null;
}

/** Zerlegt „Bericht.final.pdf“ in { base: 'Bericht.final', ext: '.pdf' }; „.bashrc“ hat keine Endung. */
export function splitExt(name) {
  const i = name.lastIndexOf('.');
  if (i <= 0 || i === name.length - 1) return { base: name, ext: '' };
  return { base: name.slice(0, i), ext: name.slice(i) };
}

/** Kleinbuchstaben-Endung ohne Punkt („pdf“), leer ohne Endung. */
export function extOf(name) {
  return splitExt(String(name ?? '')).ext.slice(1).toLowerCase();
}

/** „Name (2).pdf“ wie die Namensvergabe des Servers bei onConflict=rename (Anzeige/Vorschlag). */
export function numberedName(name, n) {
  const { base, ext } = splitExt(name);
  return `${base} (${n})${ext}`;
}

/**
 * Pfad einer hochgeladenen Datei innerhalb des Zielordners prüfen („Urlaub/2024/Strand“).
 * Gibt { path, error } zurück: path ohne führende/abschließende Schrägstriche, error bei ungültigem Segment.
 */
export function checkRelativeDir(dir) {
  const segs = String(dir ?? '').split('/').filter((s) => s !== '');
  const cleaned = [];
  for (const raw of segs) {
    const s = cleanName(raw);
    const err = nameError(s);
    if (err) return { path: '', error: t('files.name.folder_segment', { name: raw, error: err }) };
    cleaned.push(s);
  }
  return { path: cleaned.join('/'), error: null };
}

/**
 * Dateiname aus einem Content-Disposition-Header (filename*=UTF-8''… hat Vorrang), sonst fallback.
 * Pfadanteile werden entfernt.
 */
export function filenameFromDisposition(header, fallback = 'download') {
  const h = String(header ?? '');
  let name = null;
  const star = /filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/i.exec(h);
  if (star) {
    try {
      name = decodeURIComponent(star[1].trim());
    } catch {
      name = null;
    }
  }
  if (!name) {
    const plain = /filename\s*=\s*"((?:[^"\\]|\\.)*)"/i.exec(h) || /filename\s*=\s*([^;]+)/i.exec(h);
    if (plain) name = plain[1].trim().replace(/\\(.)/g, '$1');
  }
  name = (name || '').split(/[/\\]/).pop().trim();
  return name || fallback;
}

/** Pfad aus Brotkrumen: „Meine Dateien / Belege / 2024“ (nur zur Anzeige). */
export function displayPath(crumbs) {
  return crumbs.map((c) => c.name).join(' / ');
}

/**
 * Brotkrumen für einen Ordner: der Server liefert `path` (ggf. mit dem Ordner selbst als letztem
 * Eintrag); fehlt der Ordner, wird er angehängt.
 * @returns {{id: string|null, name: string}[]} ohne die Wurzel
 */
export function buildCrumbs(path, folder) {
  const list = (Array.isArray(path) ? path : []).filter((p) => p && p.id && p.id !== 'root').map((p) => ({ id: p.id, name: p.name }));
  if (folder?.id && list[list.length - 1]?.id !== folder.id) list.push({ id: folder.id, name: folder.name });
  return list;
}

// --- Sortierung ---------------------------------------------------------------------

export const SORT_KEYS = ['name', 'modified', 'size'];

let collator = null;
let collatorTag = '';
function collate(a, b) {
  const tag = intlTag();
  if (!collator || collatorTag !== tag) {
    collator = new Intl.Collator(tag, { numeric: true, sensitivity: 'base' });
    collatorTag = tag;
  }
  return collator.compare(a, b);
}

/**
 * Vergleich für Listen, die der Client selbst sortiert (Suche, „Für mich freigegeben“):
 * Ordner stehen immer vor Dateien, wie in der Antwort des Servers.
 */
export function compareNodes(a, b, sort = 'name', order = 'asc') {
  if ((a.kind === 'folder') !== (b.kind === 'folder')) return a.kind === 'folder' ? -1 : 1;
  const dir = order === 'desc' ? -1 : 1;
  let r = 0;
  if (sort === 'size') r = (a.size ?? 0) - (b.size ?? 0);
  else if (sort === 'modified') r = (Date.parse(a.modifiedAt || a.updatedAt || '') || 0) - (Date.parse(b.modifiedAt || b.updatedAt || '') || 0);
  if (r === 0) r = collate(a.name || '', b.name || '');
  return r * dir;
}

export function sortNodes(items, sort, order) {
  return [...items].sort((a, b) => compareNodes(a, b, sort, order));
}

/** Nächster Zustand beim Klick auf eine Spaltenüberschrift. */
export function nextSort(current, key) {
  if (current.sort === key) return { sort: key, order: current.order === 'asc' ? 'desc' : 'asc' };
  return { sort: key, order: key === 'name' ? 'asc' : 'desc' };
}

// --- Symbole / Typen --------------------------------------------------------------

const IMAGE_EXT = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'svg']);

/** Kann der Browser die Datei als Bild in einem neuen Tab zeigen? (SVG nicht: könnte Skripte enthalten) */
export function isOpenableImage(node) {
  if (node.kind !== 'file') return false;
  if (/^image\/(jpeg|png|gif|webp|avif|bmp)$/.test(node.mimeType || '')) return true;
  const e = extOf(node.name);
  return IMAGE_EXT.has(e) && e !== 'svg';
}

const IMAGE_MIME = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', webp: 'image/webp', avif: 'image/avif', bmp: 'image/bmp' };

/**
 * Bild-Typ für die Anzeige im neuen Tab – bestimmt allein aus der Endung. Der vom Uploader angegebene
 * MIME-Typ einer Datei (auch von Mitgliedern einer Freigabe) darf nie als Typ der Blob-URL dienen: Eine
 * Datei „x.png“ mit Typ text/html würde sonst als Seite im Ursprung der Oberfläche geöffnet.
 */
export function imageMimeForName(name) {
  return IMAGE_MIME[extOf(name)] || 'image/jpeg';
}

/** Symbolname (icons.js) für einen Knoten. */
export function nodeIcon(node) {
  if (node.kind === 'folder') return node.shared ? 'folderShared' : 'folder';
  if (isOpenableImage(node) || /^image\//.test(node.mimeType || '')) return 'photos';
  if (/^video\//.test(node.mimeType || '')) return 'videos';
  return 'file';
}

/** Rolle → Anzeigetext. */
export const ROLE_LABELS = labels('files.role', ['owner', 'editor', 'viewer']);

/** Was darf die Rolle? (nur Oberfläche; der Server prüft immer selbst) */
export function can(role, action) {
  if (role === 'owner') return true;
  if (role === 'editor') return ['read', 'upload', 'rename', 'move', 'trash', 'download'].includes(action);
  return ['read', 'download'].includes(action);
}
