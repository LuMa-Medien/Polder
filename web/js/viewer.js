// Einzelansicht (Lightbox): Pfeiltasten, Esc, Zoom (Mausrad/Doppelklick/Ziehen), Videowiedergabe,
// Details-Panel mit Beschreibung, Aktionen (Favorit, Herunterladen, Archiv, Papierkorb).
//
// Bilder: zuerst die (schon geladene) kleine Vorschau, dann das Original (JPEG/PNG/WebP/…) bzw. die
// große Vorschau (RAW/HEIC, die der Browser nicht darstellen kann) – per fetch mit Header als Blob.
// Videos: über den Service Worker (/_sw/stream/<marke>, Range-Anfragen → sofortiger Start, Spulen);
// ohne Service Worker wird das Video ganz geladen und als Blob abgespielt.
// 360°-Aufnahmen (rec.pano): WebGL-Ansicht (panoviewer.js, Werkzeugleiste panotools.js mit Darstellung 360°/
// Rohansicht/Flach/Little Planet und Quelle). Videos spielt panoplay.js: Abspielversion (LRV der Kamera = proxy,
// vom PC erzeugt = generated) als <video>-Textur aus dem Range-Stream, das Original bzw. bei getrennten Linsenspuren
// „Original (volle Qualität)“ über WebCodecs (dualtrack.js). Der Server wandelt nichts um; ohne abspielbare Quelle
// gibt es eine Meldung und „Herunterladen“.

import { api, apiFetch } from './api.js';
import { labels, number, t } from './i18n.js';
import * as actions from './actions.js';
import { clock, dayMonthYear, duration, fullDate, localMillis, offsetLabel, parseIso, dateTime } from './dates.js';
import { h, icon, iconButton, popupMenu, toast } from './dom.js';
import { BACKUP_LABELS, browserCanShowImage, formatBytes } from './media.js';
import { ORIGINAL_DISPLAY_MAX_BYTES } from './config.js';
import { releaseUrl, streamApiUrl, streamUrl, swActive } from './swbridge.js';
import { httpRangeSource } from './dualtrack.js';
import { PanoPlayback } from './panoplay.js';
import { createPano } from './panotools.js';
import { isMp4Container, playbackCandidates, textureSize } from './sphere.js';

const FULL_CACHE = 6;
const TIME_SOURCES = labels('photos.viewer.time', ['exif', 'json', 'mediastore', 'file', 'upload']);

export class Viewer {
  /**
   * @param {{store: import('./store.js').Store, thumbs: import('./thumbs.js').Thumbs, getList: () => any[],
   *          trash?: boolean, navigate: (path:string)=>void, onClose: (id:string|null)=>void}} o
   */
  constructor(o) {
    this.o = o;
    this.list = o.getList();
    this.full = new Map(); // id → objectURL (LRU)
    this.loading = null;
    this.detailsOpen = (() => {
      try {
        return localStorage.getItem('polder.details') === '1';
      } catch {
        return false;
      }
    })();
    this.zoom = { s: 1, x: 0, y: 0 };
    this.build();
    this.onKey = (e) => this.key(e);
    this.onChange = () => this.storeChanged();
    document.addEventListener('keydown', this.onKey, true);
    o.store.addEventListener('change', this.onChange);
  }

  build() {
    this.titleMain = h('div', { class: 'v-title-main' });
    this.titleSub = h('div', { class: 'v-title-sub' });
    this.motionBtn = iconButton('motion', t('photos.viewer.play_motion'), () => this.playMotion(), 'v-motion hidden');
    this.moreBtn = iconButton('more', t('photos.viewer.more'), () => this.more());
    this.top = h('div', { class: 'v-top' },
      iconButton('back', t('photos.viewer.close'), () => this.close()),
      h('div', { class: 'v-title' }, this.titleMain, this.titleSub),
      h('div', { class: 'v-top-actions' }, this.motionBtn, this.moreBtn));
    this.media = h('div', { class: 'v-media' });
    this.status = h('div', { class: 'v-status hidden' });
    this.prevBtn = iconButton('chevronLeft', t('photos.viewer.prev'), () => this.step(-1), 'v-nav v-prev');
    this.nextBtn = iconButton('chevronRight', t('photos.viewer.next'), () => this.step(1), 'v-nav v-next');
    this.stage = h('div', { class: 'v-stage' }, this.media, this.prevBtn, this.nextBtn, this.status);
    this.bar = h('div', { class: 'v-bar' });
    this.details = h('aside', { class: 'v-details', 'aria-label': t('photos.viewer.details') });
    this.main = h('div', { class: 'v-main' }, this.top, this.stage, this.bar);
    this.el = h('div', { class: `viewer${this.detailsOpen ? ' with-details' : ''}`, role: 'dialog', 'aria-modal': 'true', 'aria-label': t('photos.viewer.label') }, this.main, this.details);
    this.stage.addEventListener('wheel', (e) => this.wheel(e), { passive: false });
    this.stage.addEventListener('dblclick', (e) => this.dbl(e));
    this.setupPan();
    document.body.appendChild(this.el);
    document.body.classList.add('viewer-open');
  }

  get rec() {
    return this.list[this.idx];
  }

  open(index) {
    this.show(index);
    this.el.focus?.();
  }

  close() {
    const id = this.rec?.id ?? null;
    this.stopMedia();
    document.removeEventListener('keydown', this.onKey, true);
    this.o.store.removeEventListener('change', this.onChange);
    for (const url of this.full.values()) URL.revokeObjectURL(url);
    this.full.clear();
    this.el.remove();
    document.body.classList.remove('viewer-open');
    this.closed = true;
    this.o.onClose(id);
  }

  storeChanged() {
    const cur = this.rec;
    this.list = this.o.getList();
    if (!this.list.length) return this.close();
    const i = cur ? this.list.findIndex((r) => r.id === cur.id) : -1;
    if (i >= 0) {
      this.idx = i;
      this.renderChrome();
    } else {
      // Aktuelles Element ist aus der Ansicht verschwunden (z. B. Papierkorb): nächstes zeigen
      this.show(Math.min(this.idx, this.list.length - 1));
    }
  }

  step(d) {
    const i = this.idx + d;
    if (i < 0 || i >= this.list.length) return;
    this.show(i);
  }

  // --- Anzeige --------------------------------------------------------------------

  stopMedia() {
    this.loading?.abort();
    this.loading = null;
    this.playback?.destroy();
    this.playback = null;
    this.pano?.destroy();
    this.pano = null;
    this.panoTools?.remove();
    this.panoTools = null;
    for (const v of this.media.querySelectorAll('video')) {
      v.pause();
      releaseUrl(v.getAttribute('src'));
      if (v.src.startsWith('blob:')) URL.revokeObjectURL(v.src);
      v.removeAttribute('src');
      v.load();
    }
  }

  setStatus(text, error = false) {
    this.status.classList.toggle('hidden', !text);
    this.status.classList.toggle('error', error);
    this.status.textContent = text || '';
  }

  show(index) {
    this.stopMedia();
    this.idx = Math.max(0, Math.min(index, this.list.length - 1));
    const rec = this.rec;
    if (!rec) return;
    this.zoom = { s: 1, x: 0, y: 0 };
    while (this.media.firstChild) this.media.firstChild.remove();
    this.setStatus('');
    this.renderChrome();
    const ctrl = new AbortController();
    this.loading = ctrl;
    if (rec.pano) this.showPano(rec, ctrl);
    else if (rec.video) this.showVideo(rec, ctrl);
    else this.showImage(rec, ctrl);
    if (this.detailsOpen) this.loadDetails(rec);
    history.replaceState({ ...(history.state || {}), viewer: rec.id }, '');
  }

  renderChrome() {
    const rec = this.rec;
    this.titleMain.textContent = dayMonthYear(rec.lt);
    this.titleSub.textContent = `${clock(rec.lt)}${rec.name ? ' · ' + rec.name : ''}`;
    this.prevBtn.classList.toggle('hidden', this.idx <= 0);
    this.nextBtn.classList.toggle('hidden', this.idx >= this.list.length - 1);
    this.motionBtn.classList.toggle('hidden', !rec.motion);
    while (this.bar.firstChild) this.bar.firstChild.remove();
    const btn = (ic, label, fn, cls = '') => h('button', { type: 'button', class: `v-bar-btn ${cls}`, title: label, onclick: fn }, icon(ic), h('span', null, label));
    if (this.o.trash || rec.trash) {
      this.bar.append(
        btn('restore', t('photos.viewer.restore'), () => actions.restore(this.o.store, [rec.id])),
        btn('info', t('photos.viewer.details'), () => this.toggleDetails(), this.detailsOpen ? 'active' : ''),
        btn('download', t('photos.viewer.download'), () => this.download()),
        btn('deleteForever', t('photos.viewer.delete_forever'), () => actions.purge(this.o.store, [rec.id]), 'danger'),
      );
    } else {
      this.bar.append(
        btn(rec.fav ? 'heart' : 'heartOutline', t('photos.viewer.favorite'), () => actions.setFavorite(this.o.store, [rec.id], !rec.fav), rec.fav ? 'fav' : ''),
        btn('info', t('photos.viewer.details'), () => this.toggleDetails(), this.detailsOpen ? 'active' : ''),
        btn('download', t('photos.viewer.download'), () => this.download()),
        btn(rec.arch ? 'unarchive' : 'archive', rec.arch ? t('photos.viewer.unarchive') : t('photos.viewer.archive'), () => actions.setArchived(this.o.store, [rec.id], !rec.arch)),
        btn('trash', t('photos.viewer.delete'), () => actions.moveToTrash(this.o.store, [rec.id])),
      );
    }
  }

  thumbImg(rec) {
    const url = this.o.thumbs.get(rec.id);
    if (!url) return null;
    return h('img', { class: 'v-img v-thumb', src: url, alt: '', draggable: 'false' });
  }

  /** Quelle der vollen Ansicht: Original (wenn darstellbar und nicht riesig), sonst große Vorschau. */
  fullSource(rec) {
    const canOriginal = browserCanShowImage(rec);
    if (canOriginal && rec.size <= ORIGINAL_DISPLAY_MAX_BYTES) return { path: `/media/${rec.id}/original`, original: true };
    if (rec.large) return { path: `/media/${rec.id}/previews/large`, original: false };
    if (canOriginal) return { path: `/media/${rec.id}/original`, original: true };
    return null;
  }

  async fetchFull(rec, signal, onProgress) {
    const cached = this.full.get(rec.id);
    if (cached) {
      this.full.delete(rec.id);
      this.full.set(rec.id, cached);
      return cached;
    }
    const src = this.fullSource(rec);
    if (!src) return null;
    const res = await apiFetch(src.path, { signal, cache: 'default' });
    const total = Number(res.headers.get('Content-Length')) || rec.size;
    let blob;
    if (onProgress && res.body && total > 2_000_000) {
      const reader = res.body.getReader();
      const parts = [];
      let got = 0;
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        parts.push(value);
        got += value.length;
        onProgress(got / total);
      }
      blob = new Blob(parts, { type: res.headers.get('Content-Type') || rec.mime });
    } else {
      blob = await res.blob();
    }
    const url = URL.createObjectURL(blob);
    this.full.set(rec.id, url);
    while (this.full.size > FULL_CACHE) {
      const [oldId, oldUrl] = this.full.entries().next().value;
      if (oldId === this.rec?.id) break;
      URL.revokeObjectURL(oldUrl);
      this.full.delete(oldId);
    }
    return url;
  }

  async showImage(rec, ctrl) {
    const thumb = this.thumbImg(rec);
    if (thumb) this.media.appendChild(thumb);
    else this.media.appendChild(h('div', { class: 'spinner v-spinner' }));
    const src = this.fullSource(rec);
    if (!src) {
      if (!thumb) {
        this.media.firstChild?.remove();
        this.media.appendChild(icon('photos', 'v-placeholder'));
      }
      this.setStatus(t('photos.viewer.download_hint'));
      return;
    }
    let slow = setTimeout(() => this.setStatus(t('photos.viewer.loading')), 600);
    try {
      const url = await this.fetchFull(rec, ctrl.signal, (p) => this.setStatus(t('photos.viewer.loading_pct', { p: Math.round(p * 100) })));
      const img = h('img', { class: 'v-img', alt: rec.name || '', draggable: 'false' });
      img.src = url;
      await img.decode().catch(() => {});
      if (ctrl.signal.aborted) return;
      clearTimeout(slow);
      slow = null;
      while (this.media.firstChild) this.media.firstChild.remove();
      this.media.appendChild(img);
      this.applyZoom();
      this.setStatus(src.original ? '' : t('photos.viewer.large_preview'));
      if (!src.original) setTimeout(() => { if (this.rec === rec) this.setStatus(''); }, 3500);
      this.prefetch();
    } catch (e) {
      if (e?.name === 'AbortError') return;
      this.setStatus(e?.message || t('photos.viewer.image_failed'), true);
    } finally {
      if (slow) clearTimeout(slow);
    }
  }

  prefetch() {
    for (const d of [1, -1]) {
      const r = this.list[this.idx + d];
      if (r && !r.video && !this.full.has(r.id) && r.size <= 25_000_000) {
        this.fetchFull(r, this.loading?.signal).catch(() => {});
      }
    }
  }

  async showVideo(rec, ctrl, target = rec) {
    const poster = this.o.thumbs.get(rec.id);
    const v = h('video', { class: 'v-video', controls: true, autoplay: true, playsInline: true, preload: 'metadata' });
    if (poster) v.poster = poster;
    v.addEventListener('error', () => {
      if (ctrl.signal.aborted || !v.getAttribute('src')) return;
      this.setStatus(t('photos.viewer.video_unplayable'), true);
    });
    this.media.appendChild(v);
    if (swActive()) {
      v.src = streamUrl(target.id);
      return;
    }
    // Rückfall ohne Service Worker: ganze Datei laden
    try {
      this.setStatus(t('photos.viewer.video_loading'));
      const res = await apiFetch(`/media/${target.id}/original`, { signal: ctrl.signal, cache: 'default' });
      const total = Number(res.headers.get('Content-Length')) || target.size;
      const reader = res.body.getReader();
      const parts = [];
      let got = 0;
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        parts.push(value);
        got += value.length;
        this.setStatus(t('photos.viewer.video_loading_pct', { p: Math.round((got / total) * 100) }));
      }
      if (ctrl.signal.aborted) return;
      v.src = URL.createObjectURL(new Blob(parts, { type: target.mime || 'video/mp4' }));
      this.setStatus('');
    } catch (e) {
      if (e?.name !== 'AbortError') this.setStatus(e?.message || t('photos.viewer.video_load_failed'), true);
    }
  }

  // --- 360° ------------------------------------------------------------------------

  /** 360°-Ansicht mit Werkzeugleiste (panotools.js) anlegen; ohne WebGL null (dann normale Ansicht). */
  createPano() {
    const r = createPano({ media: this.media, stage: this.stage, onError: (msg) => this.setStatus(msg, true), onFullscreen: () => this.toggleFullscreen() });
    if (!r) return null;
    this.pano = r.pano;
    this.panoTools = r.tools;
    return this.pano;
  }

  toggleFullscreen() {
    if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
    else this.el.requestFullscreen?.().catch(() => toast(t('photos.viewer.fullscreen_unavailable'), { error: true }));
  }

  async showPano(rec, ctrl) {
    if (rec.video) return this.showPanoVideo(rec, ctrl);
    const thumb = this.thumbImg(rec);
    if (thumb) {
      thumb.classList.add('v-pano-wait');
      this.media.appendChild(thumb);
    } else this.media.appendChild(h('div', { class: 'spinner v-spinner' }));
    const full = this.fullSource(rec);
    if (!full) {
      this.setStatus(t('photos.viewer.download_hint'));
      return;
    }
    // Die große Vorschau von Dual-Fisheye-Fotos rechnet der Server schon equirektangular um (inkl. Drehung)
    const asEquirect = !full.original && rec.pano === 'dual_fisheye';
    let slow = setTimeout(() => this.setStatus(t('photos.viewer.loading')), 600);
    try {
      const url = await this.fetchFull(rec, ctrl.signal, (p) => this.setStatus(t('photos.viewer.pano_loading_pct', { p: Math.round(p * 100) })));
      const img = new Image();
      img.src = url;
      await img.decode();
      if (ctrl.signal.aborted) return;
      const pano = this.createPano(rec);
      if (!pano) {
        // ohne WebGL: flach anzeigen
        while (this.media.firstChild) this.media.firstChild.remove();
        img.className = 'v-img';
        this.media.appendChild(img);
        return;
      }
      // Große Fotos (z. B. 72 MP) auf die Texturgrenze des Geräts verkleinern – spart Grafikspeicher
      const [tw, th] = textureSize(img.naturalWidth, img.naturalHeight, Math.min(pano.maxTexture, 8192));
      let source = img;
      if (tw < img.naturalWidth && typeof createImageBitmap === 'function') {
        source = await createImageBitmap(img, { resizeWidth: tw, resizeHeight: th, resizeQuality: 'high' });
      }
      if (ctrl.signal.aborted || this.pano !== pano) {
        source.close?.();
        return;
      }
      pano.setImage(source, asEquirect ? 'equirectangular' : rec.pano, asEquirect ? {} : rec.panoParams);
      source.close?.();
      clearTimeout(slow);
      slow = null;
      thumb?.remove();
      this.media.querySelector('.v-spinner')?.remove();
      this.setStatus('');
      this.prefetch();
    } catch (e) {
      if (e?.name === 'AbortError') return;
      this.setStatus(e?.message || t('photos.viewer.pano_load_failed'), true);
    } finally {
      if (slow) clearTimeout(slow);
    }
  }

  async showPanoVideo(rec, ctrl) {
    const poster = this.thumbImg(rec);
    if (poster) {
      poster.classList.add('v-pano-wait');
      this.media.appendChild(poster);
    }
    const twoTracks = rec.panoParams?.layout === 'two_tracks';
    const candidates = playbackCandidates(rec);
    if (!this.createPano()) {
      // ohne WebGL: Original wie ein normales Video (ohne Umsehen)
      poster?.remove();
      return this.showVideo(rec, ctrl);
    }
    this.playback = new PanoPlayback({
      pano: this.pano,
      tools: this.panoTools,
      media: this.media,
      signal: ctrl.signal,
      setStatus: (text, error) => { if (this.rec === rec) this.setStatus(text, error); },
      flash: (text, ms = 4000) => {
        if (this.rec !== rec) return;
        this.setStatus(text);
        setTimeout(() => { if (this.rec === rec && this.status.textContent === text) this.setStatus(''); }, ms);
      },
      candidates,
      attach: (c, signal, onProgress) => this.attachPano(c, signal, onProgress),
      original: isMp4Container(rec.ext, rec.mime) ? {
        codec: rec.codec || null, width: rec.w, height: rec.h, twoTracks, mp4: true, projection: rec.pano, params: rec.panoParams || {},
        range: () => httpRangeSource(rec.size, (headers, signal) => apiFetch(`/media/${rec.id}/original`, { headers, signal, cache: 'no-store', retries: 1 })),
      } : null,
      onReady: () => this.media.querySelector('.v-pano-wait')?.remove(),
      noSource: (reason) => this.panoNoSource(rec, reason, twoTracks, candidates),
    });
    this.playback.start();
  }

  /** Keine abspielbare Quelle: 360°-Ansicht weg, Vorschaubild, Meldung (Herunterladen in der Leiste). */
  panoNoSource(rec, reason, twoTracks, candidates) {
    if (this.rec !== rec) return;
    this.playback?.destroy();
    this.playback = null;
    this.pano?.destroy();
    this.pano = null;
    this.panoTools?.remove();
    this.panoTools = null;
    const poster = this.media.querySelector('.v-pano-wait');
    poster?.classList.remove('v-pano-wait');
    if (!this.media.querySelector('.v-img')) {
      const thumb = this.thumbImg(rec);
      this.media.appendChild(thumb || icon('videos', 'v-placeholder'));
    }
    const k = rec.w && rec.h ? t('photos.viewer.k_prefix', { n: Math.round(Math.max(rec.w, rec.h) / 1000) }) : '';
    this.setStatus(reason === 'failed'
      ? t('photos.viewer.pano_failed')
      : candidates.length
        ? t('photos.viewer.pano_no_video', { k })
        : t('photos.viewer.pano_no_original', { k, tracks: twoTracks ? t('photos.viewer.two_tracks') : '' }), true);
  }

  /** Adresse für <video>: Service Worker (Range), sonst die ganze Datei als Blob. */
  async attachPano(c, signal, onProgress) {
    if (swActive()) {
      const src = streamApiUrl(c.path);
      return { src, release: () => releaseUrl(src) };
    }
    const res = await apiFetch(c.path.replace(/^\/api\/v1/, ''), { signal, cache: 'default' });
    const total = Number(res.headers.get('Content-Length')) || c.size || 0;
    const reader = res.body.getReader();
    const parts = [];
    let got = 0;
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      parts.push(value);
      got += value.length;
      onProgress(got / Math.max(1, total), total);
    }
    const src = URL.createObjectURL(new Blob(parts, { type: 'video/mp4' }));
    return { src, release: () => URL.revokeObjectURL(src) };
  }

  /** 360°-Darstellung korrigieren (PATCH /media/{id}) und neu anzeigen. */
  async changeProjection(patch, done) {
    const rec = this.rec;
    try {
      await actions.setProjection(this.o.store, rec.id, patch);
      toast(done);
      if (this.rec?.id === rec.id) this.show(this.idx);
    } catch (e) {
      toast(e?.message || t('photos.viewer.change_failed'), { error: true });
    }
  }

  playMotion() {
    const rec = this.rec;
    const motion = rec?.motion && this.o.store.get(rec.motion);
    if (!motion) return toast(t('photos.viewer.motion_missing'), { error: true });
    this.stopMedia();
    while (this.media.firstChild) this.media.firstChild.remove();
    const ctrl = new AbortController();
    this.loading = ctrl;
    this.showVideo(rec, ctrl, motion).then(() => {
      const v = this.media.querySelector('video');
      if (v) {
        v.loop = false;
        v.addEventListener('ended', () => { if (this.rec === rec) this.show(this.idx); });
      }
    });
  }

  download() {
    actions.downloadOriginal(this.rec).catch((e) => toast(e?.message || t('photos.viewer.download_failed'), { error: true }));
  }

  more() {
    const rec = this.rec;
    const items = [{ label: t('photos.viewer.download_original'), icon: 'download', onClick: () => this.download() }];
    if (rec.rawPair) {
      const raw = this.o.store.get(rec.rawPair);
      if (raw) items.push({ label: t('photos.viewer.download_raw'), icon: 'download', onClick: () => actions.downloadOriginal(raw) });
    }
    if (rec.editedFrom && this.o.store.get(rec.editedFrom)) {
      items.push({ label: t('photos.viewer.show_unedited'), icon: 'photos', onClick: () => this.showSpecial(rec.editedFrom) });
    }
    if (rec.motion) items.push({ label: t('photos.viewer.play_motion'), icon: 'motion', onClick: () => this.playMotion() });
    if (!this.o.trash && !rec.trash) {
      if (rec.pano) {
        const roll = Number(rec.panoParams?.rollDeg) || 0;
        items.push({ label: t('photos.viewer.flip360'), icon: 'pano360', onClick: () => this.changeProjection({ projectionParams: { rollDeg: roll + 180 } }, t('photos.viewer.orientation_saved')) });
        items.push({ label: t('photos.viewer.not360'), icon: 'photos', onClick: () => this.changeProjection({ projection: null }, t('photos.viewer.shown_normal')) });
      } else if (rec.w && rec.h && Math.abs(rec.w / rec.h - 2) < 0.06) {
        // 2:1-Panorama ohne Metadaten: nur auf Wunsch als 360° (keine Fehlalarme)
        items.push({ label: t('photos.viewer.as360'), icon: 'pano360', onClick: () => this.changeProjection({ projection: 'equirectangular' }, t('photos.viewer.shown_360')) });
      }
    }
    items.push({ label: this.detailsOpen ? t('photos.viewer.hide_details') : t('photos.viewer.show_details'), icon: 'info', onClick: () => this.toggleDetails() });
    popupMenu(this.moreBtn, items);
  }

  /** Ein verknüpftes Medium (z. B. unbearbeitetes Original) an Ort und Stelle zeigen. */
  showSpecial(id) {
    const rec = this.o.store.get(id);
    if (!rec) return;
    this.stopMedia();
    while (this.media.firstChild) this.media.firstChild.remove();
    const ctrl = new AbortController();
    this.loading = ctrl;
    this.o.thumbs.request([rec]);
    if (rec.pano) this.showPano(rec, ctrl);
    else if (rec.video) this.showVideo(rec, ctrl);
    else this.showImage(rec, ctrl);
    this.titleSub.textContent = `${t('photos.viewer.unedited_original')}${rec.name ? ' · ' + rec.name : ''}`;
  }

  // --- Zoom und Verschieben ---------------------------------------------------------

  applyZoom() {
    const img = this.media.querySelector('.v-img:not(.v-thumb)') || this.media.querySelector('.v-img');
    if (!img) return;
    const { s, x, y } = this.zoom;
    img.style.transform = s === 1 ? '' : `translate(${x}px, ${y}px) scale(${s})`;
    this.stage.classList.toggle('zoomed', s > 1);
  }

  zoomAt(factor, clientX, clientY) {
    if (this.rec?.video) return;
    const rect = this.stage.getBoundingClientRect();
    const cx = rect.left + rect.width / 2;
    const cy = rect.top + rect.height / 2;
    const s0 = this.zoom.s;
    const s1 = Math.max(1, Math.min(8, s0 * factor));
    if (s1 === 1) {
      this.zoom = { s: 1, x: 0, y: 0 };
    } else {
      const qx = (clientX ?? cx) - cx;
      const qy = (clientY ?? cy) - cy;
      this.zoom = { s: s1, x: qx - (s1 / s0) * (qx - this.zoom.x), y: qy - (s1 / s0) * (qy - this.zoom.y) };
    }
    this.applyZoom();
  }

  wheel(e) {
    if (this.rec?.video) return;
    e.preventDefault();
    const factor = Math.exp(-e.deltaY * (e.deltaMode === 1 ? 0.05 : 0.0018));
    this.zoomAt(factor, e.clientX, e.clientY);
  }

  dbl(e) {
    if (this.rec?.video || e.target.closest('button')) return;
    if (this.zoom.s > 1) {
      this.zoom = { s: 1, x: 0, y: 0 };
      this.applyZoom();
    } else this.zoomAt(2.5, e.clientX, e.clientY);
  }

  setupPan() {
    let start = null;
    this.stage.addEventListener('pointerdown', (e) => {
      if (this.zoom.s <= 1 || e.button !== 0 || e.target.closest('button')) return;
      start = { x: e.clientX, y: e.clientY, zx: this.zoom.x, zy: this.zoom.y };
      this.stage.setPointerCapture(e.pointerId);
      this.stage.classList.add('panning');
    });
    this.stage.addEventListener('pointermove', (e) => {
      if (!start) return;
      this.zoom.x = start.zx + (e.clientX - start.x);
      this.zoom.y = start.zy + (e.clientY - start.y);
      this.applyZoom();
    });
    const end = () => {
      start = null;
      this.stage.classList.remove('panning');
    };
    this.stage.addEventListener('pointerup', end);
    this.stage.addEventListener('pointercancel', end);
  }

  // --- Tastatur -----------------------------------------------------------------------

  key(e) {
    if (document.querySelector('.dlg-overlay, .menu-overlay')) return;
    const tg = e.target;
    if (tg instanceof HTMLElement && (tg.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(tg.tagName))) {
      if (e.key === 'Escape') tg.blur();
      return;
    }
    if (tg instanceof HTMLVideoElement && (e.key === ' ' || e.key === 'ArrowLeft' || e.key === 'ArrowRight')) return;
    // 360°-Ansicht mit Fokus (nach Klick hinein): Pfeile drehen statt zu blättern, +/− zoomen, P, 0
    if (this.pano && tg === this.pano.canvas && !e.ctrlKey && !e.metaKey && !e.altKey && this.pano.key(e)) {
      e.preventDefault();
      e.stopPropagation();
      return;
    }
    if (e.key === ' ' && this.playback?.player) {
      const v = this.playback.player;
      if (v.paused) v.play().catch(() => {});
      else v.pause();
      e.preventDefault();
      return;
    }
    let handled = true;
    switch (e.key) {
      case 'Escape':
        if (this.zoom.s > 1) {
          this.zoom = { s: 1, x: 0, y: 0 };
          this.applyZoom();
        } else this.close();
        break;
      case 'ArrowLeft':
        this.step(-1);
        break;
      case 'ArrowRight':
        this.step(1);
        break;
      case 'Home':
        this.show(0);
        break;
      case 'End':
        this.show(this.list.length - 1);
        break;
      case '+':
      case '=':
        this.zoomAt(1.5);
        break;
      case '-':
        this.zoomAt(1 / 1.5);
        break;
      case '0':
        this.zoom = { s: 1, x: 0, y: 0 };
        this.applyZoom();
        break;
      case 'i':
        this.toggleDetails();
        break;
      case 'f':
        if (!this.rec.trash) actions.setFavorite(this.o.store, [this.rec.id], !this.rec.fav);
        break;
      case 'Delete':
        if (this.rec.trash) actions.purge(this.o.store, [this.rec.id]);
        else actions.moveToTrash(this.o.store, [this.rec.id]);
        break;
      default:
        handled = false;
    }
    if (handled) {
      e.preventDefault();
      e.stopPropagation();
    }
  }

  // --- Details --------------------------------------------------------------------

  toggleDetails() {
    this.detailsOpen = !this.detailsOpen;
    try {
      localStorage.setItem('polder.details', this.detailsOpen ? '1' : '0');
    } catch {
      /* egal */
    }
    this.el.classList.toggle('with-details', this.detailsOpen);
    this.renderChrome();
    if (this.detailsOpen) this.loadDetails(this.rec);
  }

  async loadDetails(rec) {
    const d = this.details;
    while (d.firstChild) d.firstChild.remove();
    d.append(h('div', { class: 'v-details-head' }, h('h2', null, t('photos.viewer.details')), iconButton('close', t('photos.viewer.close_details'), () => this.toggleDetails())));
    const body = h('div', { class: 'v-details-body' }, h('div', { class: 'spinner' }));
    d.append(body);
    let m;
    try {
      m = await api(`/media/${rec.id}`);
    } catch (e) {
      body.textContent = e?.message || t('photos.viewer.details_failed');
      return;
    }
    if (this.rec?.id !== rec.id || !this.detailsOpen) return;
    while (body.firstChild) body.firstChild.remove();
    body.append(...this.detailSections(m, rec));
  }

  detailSections(m, rec) {
    const out = [];
    const row = (ic, main, ...sub) =>
      h('div', { class: 'd-row' }, icon(ic, 'd-icon'), h('div', { class: 'd-text' }, h('div', { class: 'd-main' }, main), ...sub.filter(Boolean).map((s) => h('div', { class: 'd-sub' }, s))));

    // Beschreibung
    const ta = h('textarea', { class: 'd-desc', rows: '2', maxlength: '10000', placeholder: t('photos.viewer.add_description'), 'aria-label': t('photos.viewer.description') });
    ta.value = m.description || '';
    const save = h('button', { type: 'button', class: 'btn btn-small hidden' }, t('photos.viewer.save'));
    ta.addEventListener('input', () => save.classList.toggle('hidden', ta.value === (m.description || '')));
    save.addEventListener('click', async () => {
      save.disabled = true;
      try {
        m = await actions.saveDescription(this.o.store, m.id, ta.value.trim());
        ta.value = m.description || '';
        save.classList.add('hidden');
        toast(t('photos.viewer.description_saved'));
      } catch (e) {
        toast(e?.message || t('photos.viewer.save_failed'), { error: true });
      } finally {
        save.disabled = false;
      }
    });
    out.push(h('div', { class: 'd-desc-wrap' }, ta, save));

    const taken = parseIso(m.takenAt);
    const lt = localMillis(taken, m.takenAtOffsetMin);
    out.push(row('event', fullDate(lt), `${clock(lt)} ${offsetLabel(m.takenAtOffsetMin)}`.trim(), TIME_SOURCES[m.takenAtSource]));

    const primary = m.sources.find((s) => s.isPrimary) || m.sources[0];
    const dims = m.width && m.height
      ? (m.mediaType === 'image'
        ? t('photos.viewer.dims_mp', { w: m.width, h: m.height, mp: number((m.width * m.height) / 1e6, undefined, 1) })
        : t('photos.viewer.dims', { w: m.width, h: m.height }))
      : null;
    out.push(row(m.mediaType === 'video' ? 'videos' : 'photos', primary?.originalFilename || m.id,
      [formatBytes(m.size), dims, m.durationMs ? duration(m.durationMs) : null].filter(Boolean).join(' · '),
      `${m.mimeType}${m.isRaw ? ' · RAW' : ''}`));

    if (m.latitude !== null && m.longitude !== null) {
      const lat = m.latitude.toFixed(5);
      const lon = m.longitude.toFixed(5);
      const osm = `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lon}#map=15/${lat}/${lon}`;
      out.push(h('div', { class: 'd-row' }, icon('place', 'd-icon'), h('div', { class: 'd-text' },
        h('div', { class: 'd-main' }, `${lat}, ${lon}`),
        m.altitude !== null ? h('div', { class: 'd-sub' }, t('photos.viewer.altitude', { m: Math.round(m.altitude) })) : null,
        h('a', { class: 'd-link', href: osm, target: '_blank', rel: 'noopener noreferrer' }, t('photos.viewer.osm')))));
    }

    if (m.albumIds?.length) {
      const links = m.albumIds.map((id) => {
        const a = this.o.store.albums.get(id);
        return a ? h('a', { class: 'd-chip', href: `/alben/${id}`, onclick: (e) => { e.preventDefault(); this.close(); this.o.navigate(`/alben/${id}`); } }, a.title) : null;
      });
      out.push(h('div', { class: 'd-row' }, icon('albums', 'd-icon'), h('div', { class: 'd-text' }, h('div', { class: 'd-main' }, t('photos.viewer.albums')), h('div', { class: 'd-chips' }, links))));
    }
    if (m.personIds?.length) {
      const links = m.personIds.map((id) => {
        const p = this.o.store.people.get(id);
        return p ? h('a', { class: 'd-chip', href: `/personen/${id}`, onclick: (e) => { e.preventDefault(); this.close(); this.o.navigate(`/personen/${id}`); } }, p.name) : null;
      });
      out.push(h('div', { class: 'd-row' }, icon('person', 'd-icon'), h('div', { class: 'd-text' }, h('div', { class: 'd-main' }, t('photos.viewer.people')), h('div', { class: 'd-chips' }, links))));
    }

    for (const s of m.sources) {
      const google = s.origin === 'google_takeout';
      out.push(row(google ? 'google' : 'devices',
        google ? t('photos.viewer.google_takeout') : s.deviceName || t('photos.viewer.device'),
        google ? s.takeoutAlbum || s.takeoutDeviceFolder || s.takeoutPath : [s.relativePath, s.bucketDisplayName && !s.relativePath ? s.bucketDisplayName : null].filter(Boolean).join(' '),
        s.originalFilename !== primary?.originalFilename ? s.originalFilename : null,
        t('photos.viewer.added', { date: dateTime(parseIso(s.createdAt)) }) + (s.isPrimary && m.sources.length > 1 ? t('photos.viewer.first_source') : '')));
    }

    const links = [];
    if (rec.rawPair) links.push(t('photos.viewer.note_raw'));
    if (rec.editedFrom) links.push(t('photos.viewer.note_edited'));
    if (rec.motion) links.push(t('photos.viewer.note_motion'));
    if (m.projection) {
      const kind = m.projection === 'dual_fisheye' ? t('photos.viewer.cap_dual') : t('photos.viewer.cap_equi');
      const cam = m.projectionParams?.camera ? ` · ${m.projectionParams.camera}` : '';
      const src = m.projectionSource === 'manual' ? t('photos.viewer.cap_manual') : '';
      links.push(t('photos.viewer.cap_text', { kind, cam, src }));
      if (m.playback?.some((p) => p.source === 'proxy')) links.push(t('photos.viewer.note_proxy'));
      if (m.playback?.some((p) => p.source === 'generated')) links.push(t('photos.viewer.note_generated'));
    }
    for (const l of links) out.push(row('info', l));

    out.push(row('cloudDone', BACKUP_LABELS[m.backupState] || m.backupState));
    if (m.trashedAt) out.push(row('trash', t('photos.viewer.in_trash_since', { date: dateTime(parseIso(m.trashedAt)) }), m.purgeAt ? t('photos.viewer.purge_on', { date: dateTime(parseIso(m.purgeAt)) }) : null));
    if (m.archivedAt) out.push(row('archive', t('photos.viewer.archived_since', { date: dateTime(parseIso(m.archivedAt)) })));
    return out;
  }
}
