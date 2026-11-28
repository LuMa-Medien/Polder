// Hochladen per Drag & Drop oder Dateiauswahl über den fortsetzbaren Upload der API:
// SHA-256 im Web Worker → POST /uploads („exists“ oder Upload-ID + Offset) → PATCH-Stücke
// (8 MiB, mit Upload-Offset, Fortsetzung nach Abbrüchen) → POST /uploads/{id}/complete.
// Danach wird – wenn der Browser das Format lesen kann – sofort eine Vorschau (thumb, 320 px WebP)
// erzeugt und hochgeladen; sonst erzeugt sie der Server.

import { api, apiFetch, ApiError } from './api.js';
import { UPLOAD_CHUNK_BYTES } from './config.js';
import { h, icon, iconButton, toast } from './dom.js';
import { labels, t } from './i18n.js';
import { CAMERA_360_EXT, fileExt, formatBytes, typeForFilename } from './media.js';
import { dirOf, hashFile, MAX_ATTEMPTS, PARALLEL, patchChunk, RETRIABLE, sleep } from './uploadcore.js';

function once(target, event, ms) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error(t('photos.upload.timeout'))), ms);
    target.addEventListener(event, () => { clearTimeout(timer); resolve(); }, { once: true });
    target.addEventListener('error', () => { clearTimeout(timer); reject(new Error(t('photos.upload.unreadable'))); }, { once: true });
  });
}

/** Vorschau wie die App: längste Seite 320 px, WebP. null, wenn der Browser die Datei nicht lesen kann. */
async function makeThumb(file, video) {
  let source;
  let w;
  let ht;
  let cleanup = () => {};
  if (video) {
    const url = URL.createObjectURL(file);
    const v = document.createElement('video');
    v.muted = true;
    v.preload = 'auto';
    v.playsInline = true;
    v.src = url;
    cleanup = () => {
      v.removeAttribute('src');
      v.load();
      URL.revokeObjectURL(url);
    };
    try {
      await once(v, 'loadeddata', 10_000);
      v.currentTime = Math.min(1, (v.duration || 0) / 10);
      await once(v, 'seeked', 10_000);
    } catch {
      cleanup();
      return null;
    }
    source = v;
    w = v.videoWidth;
    ht = v.videoHeight;
  } else {
    if (file.size > 80 * 1024 * 1024) return null;
    let bmp;
    try {
      bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
      return null; // HEIC, RAW, TIFF …: erzeugt der Server
    }
    source = bmp;
    w = bmp.width;
    ht = bmp.height;
    cleanup = () => bmp.close();
  }
  try {
    if (!w || !ht) return null;
    const scale = Math.min(1, 320 / Math.max(w, ht));
    const cw = Math.max(1, Math.round(w * scale));
    const ch = Math.max(1, Math.round(ht * scale));
    const canvas = document.createElement('canvas');
    canvas.width = cw;
    canvas.height = ch;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(source, 0, 0, cw, ch);
    let blob = await new Promise((r) => canvas.toBlob(r, 'image/webp', 0.75));
    if (!blob || blob.type !== 'image/webp') blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', 0.8));
    return blob ? { blob, width: cw, height: ch } : null;
  } finally {
    cleanup();
  }
}

const STATE_TEXT = labels('photos.upload.state', ['queued', 'hashing', 'checking', 'uploading', 'finishing', 'done', 'exists', 'skipped', 'error', 'cancelled']);

export class Uploader {
  /** @param {{store: import('./store.js').Store, thumbs: import('./thumbs.js').Thumbs}} o */
  constructor(o) {
    this.o = o;
    this.items = [];
    this.running = 0;
    this.collapsed = false;
    this.input = h('input', { type: 'file', multiple: true, class: 'hidden', accept: 'image/*,video/*,.dng,.cr2,.cr3,.nef,.arw,.orf,.rw2,.raf,.pef,.srw,.heic,.heif,.mts,.m2ts,.mkv' });
    this.input.addEventListener('change', () => {
      this.add([...this.input.files].map((file) => ({ file, dir: '' })));
      this.input.value = '';
    });
    this.dirInput = h('input', { type: 'file', multiple: true, class: 'hidden', webkitdirectory: true });
    this.dirInput.addEventListener('change', () => {
      this.add([...this.dirInput.files].map((file) => ({ file, dir: dirOf(file.webkitRelativePath) })));
      this.dirInput.value = '';
    });
    this.summary = h('div', { class: 'up-summary' });
    this.bar = h('div', { class: 'up-total' }, h('div', { class: 'up-total-fill' }));
    this.list = h('div', { class: 'up-list' });
    this.toggleBtn = iconButton('chevronLeft', t('photos.upload.collapse'), () => this.toggle(), 'up-toggle');
    this.closeBtn = iconButton('close', t('photos.upload.close'), () => this.dismiss(), 'up-close');
    this.el = h('section', { class: 'uploads hidden', 'aria-label': t('photos.upload.label') },
      h('div', { class: 'up-head' }, icon('upload', 'up-icon'), this.summary, this.toggleBtn, this.closeBtn), this.bar, this.list, this.input, this.dirInput);
    window.addEventListener('beforeunload', (e) => {
      if (this.active()) {
        e.preventDefault();
        e.returnValue = '';
      }
    });
  }

  pickFiles() {
    this.input.click();
  }

  pickFolder() {
    this.dirInput.click();
  }

  active() {
    return this.items.some((it) => !['done', 'exists', 'skipped', 'error', 'cancelled'].includes(it.state));
  }

  toggle() {
    this.collapsed = !this.collapsed;
    this.el.classList.toggle('collapsed', this.collapsed);
  }

  dismiss() {
    if (this.active()) {
      this.toggle();
      return;
    }
    this.items = [];
    while (this.list.firstChild) this.list.firstChild.remove();
    this.el.classList.add('hidden');
  }

  /** @param {{file: File, dir: string}[]} entries */
  add(entries) {
    if (!entries.length) return;
    for (const { file, dir, ...extra } of entries) {
      const it = { file, dir, ...extra, state: 'queued', progress: 0, message: '', ctrl: new AbortController() };
      it.fill = h('div', { class: 'up-fill' });
      it.status = h('div', { class: 'up-status' }, STATE_TEXT.queued);
      it.action = h('div', { class: 'up-action' });
      it.el = h('div', { class: 'up-item' },
        h('div', { class: 'up-name', title: (dir ? dir + '/' : '') + file.name }, file.name),
        h('div', { class: 'up-meta' }, it.status, it.action),
        h('div', { class: 'up-bar' }, it.fill));
      this.items.push(it);
      this.list.appendChild(it.el);
      const skip = this.precheck(file, dir);
      if (skip) this.set(it, 'skipped', skip);
      else this.set(it, 'queued');
    }
    this.el.classList.remove('hidden', 'collapsed');
    this.collapsed = false;
    this.pump();
  }

  /** Meldung, wenn die Datei übersprungen wird (Foto-Upload: nur Bilder/Videos, keine leeren Dateien); sonst null. */
  precheck(file) {
    if (!typeForFilename(file.name)) return t('photos.upload.unsupported');
    if (file.size === 0) return t('photos.upload.empty_file');
    return null;
  }

  set(it, state, message = '', progress = null) {
    it.state = state;
    it.message = message;
    if (progress !== null) it.progress = progress;
    it.el.className = `up-item s-${state}`;
    it.status.textContent = message || STATE_TEXT[state];
    it.fill.style.width = `${Math.round((['done', 'exists'].includes(state) ? 1 : it.progress) * 100)}%`;
    while (it.action.firstChild) it.action.firstChild.remove();
    if (state === 'error') it.action.append(iconButton('refresh', t('photos.upload.retry'), () => this.retry(it)));
    else if (!['done', 'exists', 'skipped', 'cancelled'].includes(state)) it.action.append(iconButton('close', t('photos.upload.cancel'), () => this.cancel(it)));
    this.updateSummary();
  }

  updateSummary() {
    const total = this.items.length;
    const finished = this.items.filter((i) => ['done', 'exists'].includes(i.state)).length;
    const uploaded = this.items.filter((i) => i.state === 'done').length;
    const exists = finished - uploaded;
    const failed = this.items.filter((i) => i.state === 'error').length;
    const skipped = this.items.filter((i) => i.state === 'skipped' || i.state === 'cancelled').length;
    const bytesAll = this.items.filter((i) => i.state !== 'skipped' && i.state !== 'cancelled').reduce((s, i) => s + i.file.size, 0);
    const bytesDone = this.items.reduce((s, i) => s + (['done', 'exists'].includes(i.state) ? i.file.size : i.state === 'uploading' || i.state === 'finishing' ? i.progress * i.file.size : 0), 0);
    let text = this.active() ? t('photos.upload.summary_active', { done: finished, total: total - skipped }) : t('photos.upload.summary_done', { n: uploaded });
    if (!this.active() && exists) text += t('photos.upload.summary_exists', { n: exists });
    if (failed) text += t('photos.upload.summary_failed', { n: failed });
    if (skipped) text += t('photos.upload.summary_skipped', { n: skipped });
    this.summary.textContent = text;
    this.bar.firstChild.style.width = `${bytesAll ? Math.round((bytesDone / bytesAll) * 100) : 100}%`;
    this.el.classList.toggle('busy', this.active());
  }

  cancel(it) {
    it.ctrl.abort();
    this.set(it, 'cancelled');
  }

  retry(it) {
    it.ctrl = new AbortController();
    this.set(it, 'queued', '', 0);
    this.pump();
  }

  pump() {
    while (this.running < PARALLEL) {
      const it = this.items.find((i) => i.state === 'queued');
      if (!it) break;
      this.running++;
      this.set(it, 'hashing', '', 0);
      this.process(it)
        .catch((e) => {
          if (e?.name === 'AbortError' || it.ctrl.signal.aborted) {
            if (it.state !== 'cancelled') this.set(it, 'cancelled');
          } else this.set(it, 'error', e?.message || t('photos.upload.upload_error'));
        })
        .finally(() => {
          this.running--;
          this.pump();
          if (!this.active()) this.finished();
        });
    }
  }

  finished() {
    const done = this.items.filter((i) => i.state === 'done').length;
    const exists = this.items.filter((i) => i.state === 'exists').length;
    if (done || exists) toast(t('photos.upload.toast', { n: done }) + (exists ? t('photos.upload.toast_exists', { n: exists }) : ''));
  }

  async process(it) {
    const { file } = it;
    const signal = it.ctrl.signal;
    const type = typeForFilename(file.name);
    const sha = await hashFile(file, (p) => {
      if (it.state === 'hashing') this.set(it, 'hashing', t('photos.upload.hashing_pct', { p: Math.round(p * 100) }), 0);
    });
    if (signal.aborted) throw new DOMException('Aborted', 'AbortError');

    const modified = Number.isFinite(file.lastModified) && file.lastModified > 0 ? file.lastModified : null;
    const folder = it.dir ? it.dir.split('/').filter(Boolean).pop() : null;
    const body = {
      sha256: sha,
      size: file.size,
      source: {
        originalFilename: file.name,
        ...(it.dir ? { relativePath: `${it.dir}/` } : {}),
        bucketDisplayName: folder || 'Web-Upload',
        ...(modified ? { dateModified: Math.floor(modified / 1000) } : {}),
      },
      meta: {
        mediaType: type,
        // Schwache Quelle „file“: der Server übernimmt beim Auslesen das EXIF-Datum
        ...(modified
          ? { takenAt: new Date(modified).toISOString(), takenAtSource: 'file', takenAtOffsetMin: -new Date(modified).getTimezoneOffset() }
          : {}),
      },
    };

    const out = await this.runUpload(it, async () => (await apiFetch('/uploads', { method: 'POST', json: body, signal })).json());
    if (out.exists) {
      this.o.store.upsertMedia([out.exists.media]);
      this.set(it, 'exists', out.exists.media.trashedAt ? t('photos.upload.exists_trash') : '', 1);
      return;
    }
    this.o.store.upsertMedia([out.done.media]);
    this.set(it, 'done', '', 1);
    // 360°-Originale (Dual-Fisheye): die Vorschau rechnet der Server equirektangular um
    if (!out.done.media.previews?.thumb && !CAMERA_360_EXT.includes(fileExt(file.name))) this.uploadThumb(out.done.media.id, file, type === 'video');
  }

  /**
   * Gemeinsamer Ablauf für Fotos und Dateien: start() legt den Upload an (POST) und liefert die
   * Antwort der API: „exists“ → fertig (kein Upload nötig), sonst Upload-ID + Offset; danach
   * PATCH-Stücke mit Fortsetzung nach Abbrüchen und POST /uploads/{id}/complete.
   * @returns {Promise<{exists: object}|{done: object}>} Antwort von start bzw. von complete
   */
  async runUpload(it, start) {
    const { file } = it;
    const signal = it.ctrl.signal;
    const ep = this.uploadEndpoint();
    const req = { auth: ep.auth, headers: ep.headers };
    let restarts = 0;
    for (;;) {
      this.set(it, 'checking');
      const data = await this.withRetry(it, start);
      if (data.status === 'exists') return { exists: data };
      const uploadId = data.uploadId;
      let offset = data.offset || 0;
      const chunk = Math.min(data.chunkSize || UPLOAD_CHUNK_BYTES, 16 * 1024 * 1024);
      try {
        for (;;) {
          while (offset < file.size) {
            const from = offset;
            this.set(it, 'uploading', t('photos.upload.uploading_pct', { p: Math.round((from / file.size) * 100) }), from / file.size);
            try {
              offset = await this.withRetry(it, () =>
                patchChunk(uploadId, from, file.slice(from, Math.min(file.size, from + chunk)), (n) => {
                  it.progress = n / file.size;
                  it.fill.style.width = `${Math.round(it.progress * 100)}%`;
                  it.status.textContent = t('photos.upload.uploading_pct_size', { p: Math.round(it.progress * 100), size: formatBytes(file.size) });
                }, signal, ep), async () => {
                // Nach einer Unterbrechung den Stand des Servers holen
                const st = await api(`${ep.base}/${uploadId}`, { signal, ...req });
                return st.offset;
              });
            } catch (e) {
              if (e instanceof ApiError && e.code === 'offset_mismatch' && Number.isFinite(e.extra.offset)) {
                offset = e.extra.offset;
                continue;
              }
              throw e;
            }
          }
          this.set(it, 'finishing', '', 1);
          try {
            const done = await this.withRetry(it, () => api(`${ep.base}/${uploadId}/complete`, { method: 'POST', signal, ...req }));
            return { done };
          } catch (e) {
            if (e instanceof ApiError && e.code === 'upload_incomplete' && Number.isFinite(e.extra.offset)) {
              offset = e.extra.offset;
              continue;
            }
            if (e instanceof ApiError && e.code === 'hash_mismatch') throw new Error(t('photos.upload.changed'));
            throw e;
          }
        }
      } catch (e) {
        // Upload abgelaufen/verworfen: einmal neu beginnen
        if (e instanceof ApiError && e.status === 404 && restarts++ < 1) continue;
        if (signal.aborted && ep.cancel !== false) apiFetch(`${ep.base}/${uploadId}`, { method: 'DELETE', ...req }).catch(() => {});
        throw e;
      }
    }
  }

  /**
   * Basis-Pfad und Kopfzeilen der Upload-Endpunkte (PATCH-Stücke, Stand, complete, Abbruch).
   * Workspace-Links überschreiben das: eigener Pfad, Token im Header statt Anmeldung, kein DELETE.
   * @returns {{base: string, auth: boolean, headers: object, cancel?: boolean}}
   */
  uploadEndpoint() {
    return { base: '/uploads', auth: true, headers: {} };
  }

  /**
   * Lohnt ein neuer Versuch? (Netzwerk, 429/503/507 – höchstens MAX_ATTEMPTS Versuche). Storage Box weg
   * (storage_unavailable, z. B. mitten in einer sehr großen Datei): ohne Grenze weiter versuchen – der Server hat den
   * bestätigten Stand, nach der Wartezeit geht es dort weiter (Abbrechen jederzeit möglich).
   */
  isRetriable(e, attempt) {
    return e instanceof ApiError && RETRIABLE.has(e.code) && (attempt < MAX_ATTEMPTS || e.code === 'storage_unavailable');
  }

  /**
   * Wiederholt bei Netzwerkfehlern, 429/503/507 mit wachsender Wartezeit.
   * resync() liefert ggf. einen neuen Offset (Ergebnis des Versuchs).
   */
  async withRetry(it, fn, resync = null) {
    for (let attempt = 1; ; attempt++) {
      try {
        return await fn();
      } catch (e) {
        if (e?.name === 'AbortError' || it.ctrl.signal.aborted) throw e;
        if (!this.isRetriable(e, attempt)) throw e;
        // Retry-After des Servers (503/429) gilt, höchstens 5 min; sonst wachsend bis 60 s
        const wait = (e.retryAfter > 0 ? Math.min(300, e.retryAfter) : Math.min(60, 2 ** attempt)) * 1000;
        this.set(it, it.state, t('photos.upload.retrying', { msg: e.message, s: Math.round(wait / 1000) }));
        await sleep(wait);
        if (it.ctrl.signal.aborted) throw new DOMException('Aborted', 'AbortError');
        if (resync) {
          try {
            return await resync();
          } catch (e2) {
            if (!(e2 instanceof ApiError) || !RETRIABLE.has(e2.code)) throw e2;
          }
        }
      }
    }
  }

  async uploadThumb(mediaId, file, video) {
    try {
      const thumb = await makeThumb(file, video);
      if (!thumb) return;
      await apiFetch(`/media/${mediaId}/previews/thumb`, {
        method: 'PUT',
        body: thumb.blob,
        headers: { 'Content-Type': thumb.blob.type, 'X-Width': String(thumb.width), 'X-Height': String(thumb.height) },
        retries: 1,
      });
      this.o.thumbs.putBlob(mediaId, thumb.blob);
      this.o.store.patchRec(mediaId, { thumb: true });
    } catch {
      /* Server erzeugt die Vorschau selbst (preview.ensure) */
    }
  }
}

/**
 * Drag & Drop auf das ganze Fenster: Hinweis-Overlay, dann hochladen.
 * `target.drop(dataTransfer)` nimmt den Drop entgegen; `target.hint()` liefert optional
 * { title, sub } für das Overlay (je nach Ansicht: Fotos oder Dateien in einen Ordner).
 * @param {{drop: (dt: DataTransfer) => any, hint?: () => ({title: string, sub?: string}|null)}} target
 */
export function installDropZone(target) {
  const defaultHint = () => ({ title: t('photos.upload.drop_title'), sub: t('photos.upload.drop_sub') });
  const titleEl = h('div', null, defaultHint().title);
  const subEl = h('div', { class: 'drop-sub' }, defaultHint().sub);
  const overlay = h('div', { class: 'drop-overlay hidden' }, h('div', { class: 'drop-box' }, icon('upload', 'drop-icon'), titleEl, subEl));
  document.body.appendChild(overlay);
  const showHint = () => {
    const hint = target.hint?.() || defaultHint();
    titleEl.textContent = hint.title;
    subEl.textContent = hint.sub || '';
  };
  let depth = 0;
  const hasFiles = (e) => [...(e.dataTransfer?.types || [])].includes('Files');
  const blocked = () => document.body.classList.contains('viewer-open');
  const handlers = {
    dragenter: (e) => {
      if (!hasFiles(e) || blocked()) return;
      depth++;
      showHint();
      overlay.classList.remove('hidden');
    },
    dragover: (e) => {
      if (!hasFiles(e)) return;
      e.preventDefault();
      e.dataTransfer.dropEffect = blocked() ? 'none' : 'copy';
    },
    dragleave: (e) => {
      if (!hasFiles(e)) return;
      depth = Math.max(0, depth - 1);
      if (!depth) overlay.classList.add('hidden');
    },
    drop: async (e) => {
      if (!hasFiles(e)) return;
      e.preventDefault();
      depth = 0;
      overlay.classList.add('hidden');
      if (blocked()) return;
      await target.drop(e.dataTransfer);
    },
  };
  for (const [type, fn] of Object.entries(handlers)) window.addEventListener(type, fn);
  return () => {
    for (const [type, fn] of Object.entries(handlers)) window.removeEventListener(type, fn);
    overlay.remove();
  };
}
