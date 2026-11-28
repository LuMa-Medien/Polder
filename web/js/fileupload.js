// Hochladen in „Dateien“: Dateien und ganze Ordner (Dateiauswahl, Ordnerauswahl, Drag & Drop).
// Nutzt dieselbe fortsetzbare Übertragung wie die Fotos (Uploader.runUpload: SHA-256 im Worker,
// PATCH-Stücke mit Upload-Offset, Wiederaufnahme, complete) und dieselbe Warteschlange mit
// Fortschritt, Abbrechen und Fehleranzeige – nur das Ziel ist POST /files/uploads.
// Ordnerstrukturen entstehen über POST /files/folders/ensure (auch leere Ordner).

import { api, apiFetch, ApiError } from './api.js';
import { deviceName } from './auth.js';
import { t } from './i18n.js';
import { checkRelativeDir, cleanName, nameError, safeMimeType } from './names.js';
import { Uploader } from './upload.js';
import { hashFile } from './uploadcore.js';

export class FileUploader extends Uploader {
  constructor() {
    super({});
    this.el.classList.add('file-uploads');
    this.el.setAttribute('aria-label', t('files.up.aria'));
    this.input.removeAttribute('accept'); // alle Dateitypen
    this.pendingParent = null;
    this.listeners = new Set();
    this.folderCache = new Map(); // „Eltern-ID\0Pfad“ → Promise<FileNode>
  }

  /** Meldet jede fertig hochgeladene Datei: fn({ node, parentId }). Liefert die Abmeldefunktion. */
  subscribe(fn) {
    this.listeners.add(fn);
    return () => this.listeners.delete(fn);
  }

  /** Dateiauswahl; die Dateien landen im Ordner parentId (null = eigene Wurzel). */
  pickFiles(parentId = null) {
    this.pendingParent = parentId;
    super.pickFiles();
  }

  pickFolder(parentId = null) {
    this.pendingParent = parentId;
    super.pickFolder();
  }

  /** Dateien (mit Unterordnerpfad „dir“) in den Ordner parentId hochladen. */
  addTo(parentId, entries) {
    this.add(entries.map((e) => ({ ...e, parentId })));
  }

  add(entries) {
    super.add(entries.map((e) => ({ ...e, parentId: e.parentId === undefined ? this.pendingParent : e.parentId })));
  }

  precheck(file, dir) {
    const err = nameError(cleanName(file.name));
    if (err) return err;
    const rel = checkRelativeDir(dir);
    return rel.error;
  }

  /** Ordner (Pfad relativ zu parentId) anlegen, falls es sie noch nicht gibt; Ergebnis wird je Pfad gemerkt. */
  ensureFolder(parentId, path, signal) {
    const key = `${parentId ?? 'root'}\u0000${path}`;
    let p = this.folderCache.get(key);
    if (!p) {
      p = api('/files/folders/ensure', { method: 'POST', json: { parentId, path }, signal });
      this.folderCache.set(key, p);
      p.catch(() => this.folderCache.delete(key));
    }
    return p;
  }

  /** Leere Ordner aus einem Drop anlegen (dann gibt es keine Datei, die sie mitbringt). */
  async createEmptyFolders(parentId, dirs) {
    let made = 0;
    for (const dir of dirs) {
      const rel = checkRelativeDir(dir);
      if (rel.error || !rel.path) continue;
      try {
        await this.ensureFolder(parentId, rel.path);
        made++;
      } catch {
        /* wird bei der nächsten Aktualisierung sichtbar */
      }
    }
    if (made) this.emit(null, parentId);
  }

  emit(node, parentId) {
    for (const fn of this.listeners) fn({ node, parentId });
  }

  async process(it) {
    const { file } = it;
    const signal = it.ctrl.signal;
    const name = cleanName(file.name);
    const rel = checkRelativeDir(it.dir);
    const sha = await hashFile(file, (p) => {
      if (it.state === 'hashing') this.set(it, 'hashing', t('files.up.hashing', { pct: Math.round(p * 100) }), 0);
    });
    if (signal.aborted) throw new DOMException(t('files.up.aborted'), 'AbortError');

    let parentId = it.parentId ?? null;
    if (rel.path) {
      this.set(it, 'checking', t('files.up.creating_folders'));
      parentId = (await this.ensureFolder(parentId, rel.path, signal)).id;
    }
    const modified = Number.isFinite(file.lastModified) && file.lastModified > 0 ? file.lastModified : Date.now();
    const body = {
      sha256: sha,
      size: file.size,
      parentId,
      name,
      modifiedAt: new Date(modified).toISOString(),
      ...(safeMimeType(file.type) ? { mimeType: safeMimeType(file.type) } : {}),
      onConflict: 'version',
      origin: 'web',
      deviceName: deviceName(),
    };
    let out;
    try {
      out = await this.runUpload(it, async () => (await apiFetch('/files/uploads', { method: 'POST', json: body, signal })).json());
    } catch (e) {
      if (e instanceof ApiError && e.status === 404) throw new Error(t('files.up.err_target'));
      if (e instanceof ApiError && e.code === 'name_exists') throw new Error(t('files.up.err_name_exists'));
      if (e instanceof ApiError && e.code === 'version_conflict') throw new Error(t('files.up.err_version_conflict'));
      throw e;
    }
    if (out.exists) {
      this.set(it, 'exists', t('files.up.exists'), 1);
      this.emit(out.exists.file, parentId);
    } else {
      this.set(it, 'done', '', 1);
      this.emit(out.done.file, parentId);
    }
  }
}
