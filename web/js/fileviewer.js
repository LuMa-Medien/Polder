// Einzelansicht für Dateien (Dateien-Bereich und Workspace-Seite): Bilder, Videos und 360°-Aufnahmen mit
// Blättern zwischen den Dateien eines Ordners. Gleiche Oberfläche wie die Mediathek (viewer.js, CSS „.viewer“),
// aber ohne Mediathek-Aktionen; woher die Daten kommen, entscheidet die Quelle (`source`):
//
//   thumbUrl(node)                      → Object-URL des Vorschaubilds (schon geladen) oder null
//   image(node, variant, signal, onProgress) → Blob (wird hier zur Object-URL) oder eine Adresse (signierte URL)
//                                          variant: 'large' (große Vorschau) | 'original' (nur darstellbare Formate)
//   video(node, signal, onProgress, playback?) → { src, release?(), renew?() → neue src } für <video>
//                                          playback: Abspielversion (filepreview.js fileCandidates, playbackId) oder
//                                          null = Original
//   range(node)                         → Range-Quelle des Originals {size, read(start, end, signal)} für
//                                          „Original (volle Qualität)“ (dualtrack.js); optional
//   download(node)                      → Promise
//
// Was gezeigt wird, entscheidet filepreview.js (viewerPlan): Bilder in der großen Vorschau (RAW/HEIC nur so), das
// Original nur, wenn der Browser es kann; 360°-Fotos/-Videos in der WebGL-Ansicht (panoviewer.js, Werkzeugleiste
// panotools.js mit Darstellung und Quelle). 360°-Videos spielt panoplay.js: Abspielversion (LRV, vom PC erzeugt),
// Original bzw. bei getrennten Linsenspuren (two_tracks) „Original (volle Qualität)“ über WebCodecs; ohne jede
// abspielbare Quelle Standbild, Hinweis und „Herunterladen“.
// Dateinamen kommen ggf. von Fremden (Workspaces, Freigaben): nur als Text (dom.js h(), nie innerHTML).
//
// Urhebernennung (wsconsent.js nodeCredit – angemeldet aus workspaceUpload, öffentlich aus attribution): Leiste
// unter der Kopfzeile „Veröffentlichung nur mit Urhebernennung: …“ mit Profil-Links (nur für gültige Benutzernamen)
// und „Credit kopieren“. Auch diese Angaben stammen von Fremden: nur Textknoten.

import { dateTime, parseIso } from './dates.js';
import { copyText } from './dialogs.js';
import { h, icon, iconButton, toast } from './dom.js';
import { t } from './i18n.js';
import { previewFacts, previewKey, viewerPlan } from './filepreview.js';
import { formatBytes } from './fmt.js';
import { PanoPlayback } from './panoplay.js';
import { createPano } from './panotools.js';
import { textureSize } from './sphere.js';
import { creditBar, nodeCredit } from './wsconsent.js';

const FULL_CACHE = 6;

export class FileViewer {
  /**
   * @param {{nodes: object[], source: object, onClose?: (node: object|null) => void, prefetch?: number}} o
   *   nodes: anzeigbare Dateien des Ordners (Reihenfolge der Liste); prefetch: Nachbarn vorab laden (0 = aus)
   */
  constructor(o) {
    this.o = o;
    this.list = o.nodes;
    this.source = o.source;
    this.full = new Map(); // Schlüssel → Object-URL bzw. Adresse (LRU)
    this.blobUrls = new Set();
    this.loading = null;
    this.videoHandle = null;
    this.zoom = { s: 1, x: 0, y: 0 };
    this.build();
    this.onKey = (e) => this.key(e);
    document.addEventListener('keydown', this.onKey, true);
  }

  build() {
    this.titleMain = h('div', { class: 'v-title-main' });
    this.titleSub = h('div', { class: 'v-title-sub' });
    this.top = h('div', { class: 'v-top' },
      iconButton('back', t('files.fv.close'), () => this.close()),
      h('div', { class: 'v-title' }, this.titleMain, this.titleSub));
    this.creditEl = h('div', { class: 'v-credit hidden', role: 'note', 'aria-label': t('files.fv.credit_aria') });
    this.media = h('div', { class: 'v-media' });
    this.status = h('div', { class: 'v-status hidden', role: 'status' });
    this.prevBtn = iconButton('chevronLeft', t('files.fv.prev'), () => this.step(-1), 'v-nav v-prev');
    this.nextBtn = iconButton('chevronRight', t('files.fv.next'), () => this.step(1), 'v-nav v-next');
    this.stage = h('div', { class: 'v-stage' }, this.media, this.prevBtn, this.nextBtn, this.status);
    this.bar = h('div', { class: 'v-bar' });
    this.main = h('div', { class: 'v-main' }, this.top, this.creditEl, this.stage, this.bar);
    this.el = h('div', { class: 'viewer fv', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('files.fv.aria'), tabindex: '-1' }, this.main);
    this.stage.addEventListener('wheel', (e) => this.wheel(e), { passive: false });
    this.stage.addEventListener('dblclick', (e) => this.dbl(e));
    this.setupPan();
    document.body.appendChild(this.el);
    document.body.classList.add('viewer-open');
  }

  get node() {
    return this.list[this.idx];
  }

  open(index) {
    this.show(index);
    this.el.focus?.();
  }

  close() {
    if (this.closed) return;
    const node = this.node ?? null;
    this.stopMedia();
    document.removeEventListener('keydown', this.onKey, true);
    for (const url of this.blobUrls) URL.revokeObjectURL(url);
    this.blobUrls.clear();
    this.full.clear();
    this.el.remove();
    if (!document.querySelector('.viewer')) document.body.classList.remove('viewer-open');
    this.closed = true;
    this.o.onClose?.(node);
  }

  step(d) {
    const i = this.idx + d;
    if (i < 0 || i >= this.list.length) return;
    this.show(i);
  }

  // --- Anzeige ------------------------------------------------------------------------------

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
      v.removeAttribute('src');
      v.load();
    }
    this.videoHandle?.release?.();
    this.videoHandle = null;
  }

  setStatus(text, error = false) {
    this.status.classList.toggle('hidden', !text);
    this.status.classList.toggle('error', error);
    this.status.textContent = text || '';
  }

  /** Hinweis, der nach ein paar Sekunden verschwindet (sofern er noch steht). */
  flash(text, ms = 4000) {
    this.setStatus(text);
    const node = this.node;
    setTimeout(() => { if (this.node === node && this.status.textContent === text) this.setStatus(''); }, ms);
  }

  show(index, { variant = null } = {}) {
    this.stopMedia();
    this.idx = Math.max(0, Math.min(index, this.list.length - 1));
    const node = this.node;
    if (!node) return this.close();
    this.zoom = { s: 1, x: 0, y: 0 };
    this.stage.classList.remove('zoomed');
    while (this.media.firstChild) this.media.firstChild.remove();
    this.setStatus('');
    this.plan = viewerPlan(node);
    this.shown = null; // gerade angezeigte Bildquelle
    this.renderChrome();
    const ctrl = new AbortController();
    this.loading = ctrl;
    const plan = this.plan;
    if (!plan) {
      this.placeholder('file');
      this.setStatus(t('files.fv.no_preview'));
    } else if (plan.kind === 'video') this.showVideo(node, plan, ctrl);
    else if (plan.kind === 'pano-video') this.showPanoVideo(node, plan, ctrl);
    else this.showImage(node, plan, ctrl, variant);
  }

  renderChrome() {
    const node = this.node;
    const plan = this.plan;
    this.titleMain.textContent = node.name || '';
    const sub = [formatBytes(node.size ?? 0), ...previewFacts(node)];
    const at = parseIso(node.modifiedAt);
    if (at) sub.push(dateTime(at));
    if (this.list.length > 1) sub.push(t('files.fv.position', { i: this.idx + 1, n: this.list.length }));
    this.titleSub.textContent = sub.join(' · ');
    this.renderCredit(node);
    this.prevBtn.classList.toggle('hidden', this.idx <= 0);
    this.nextBtn.classList.toggle('hidden', this.idx >= this.list.length - 1);
    while (this.bar.firstChild) this.bar.firstChild.remove();
    const btn = (ic, label, fn, cls = '') => h('button', { type: 'button', class: `v-bar-btn ${cls}`.trim(), title: label, onclick: fn }, icon(ic), h('span', null, label));
    // Große Vorschau angezeigt, das Original kann der Browser aber auch: auf Wunsch in voller Auflösung
    const original = plan?.sources?.find((s) => s.variant === 'original');
    if (original && this.shown && this.shown.variant !== 'original') {
      this.bar.append(btn('zoomIn', t('files.fv.show_original'), () => this.show(this.idx, { variant: 'original' })));
    }
    this.bar.append(btn('download', t('files.fv.download'), () => this.download()));
  }

  /** Leiste zur Urhebernennung der angezeigten Datei (leer und verborgen ohne Angaben). */
  renderCredit(node) {
    const bar = creditBar(nodeCredit(node));
    const el = this.creditEl;
    while (el.firstChild) el.firstChild.remove();
    el.classList.toggle('hidden', !bar);
    if (!bar) return;
    el.classList.toggle('required', bar.required);
    const parts = bar.parts.flatMap((p, i) => {
      const value = p.href
        ? h('a', { href: p.href, target: '_blank', rel: 'noopener noreferrer nofollow', title: t('files.fv.profile_open', { label: p.label }) }, p.text)
        : h('span', null, p.text);
      const item = h('span', { class: 'v-credit-part' }, p.label ? `${p.label} ` : '', value);
      return i ? [h('span', { class: 'v-credit-sep', 'aria-hidden': 'true' }, ' · '), item] : [item];
    });
    el.append(
      h('span', { class: 'v-credit-sign', 'aria-hidden': 'true' }, bar.required ? '©' : icon('person')),
      h('span', { class: 'v-credit-text' }, h('strong', null, bar.parts.length ? `${bar.heading}: ` : bar.heading), ...parts));
    if (bar.copy) {
      const copy = bar.copy;
      el.append(h('button', { type: 'button', class: 'v-credit-copy', title: copy, onclick: async () => {
        const ok = await copyText(copy);
        toast(ok ? t('files.fv.credit_copied') : t('files.fv.copy_failed'), { error: !ok });
      } }, icon('copy'), h('span', null, t('files.fv.copy_credit'))));
    }
  }

  placeholder(ic) {
    if (this.media.querySelector('.v-thumb, .v-img, .v-pano')) return;
    this.media.querySelector('.v-spinner')?.remove();
    this.media.appendChild(icon(ic, 'v-placeholder'));
  }

  thumbImg(node) {
    const url = this.source.thumbUrl?.(node);
    if (!url) return null;
    return h('img', { class: 'v-img v-thumb', src: url, alt: '', draggable: 'false' });
  }

  /** Bildquelle laden (Zwischenspeicher je Datei und Variante; Blobs werden zu Object-URLs). */
  async fetchImage(node, variant, signal, onProgress) {
    const key = `${previewKey(node)}:${variant}`;
    const cached = this.full.get(key);
    if (cached) {
      this.full.delete(key);
      this.full.set(key, cached);
      return cached;
    }
    const got = await this.source.image(node, variant, signal, onProgress);
    if (!got) return null;
    let url = got;
    if (typeof got !== 'string') {
      url = URL.createObjectURL(got);
      this.blobUrls.add(url);
    }
    if (this.closed) {
      if (this.blobUrls.delete(url)) URL.revokeObjectURL(url);
      return null;
    }
    this.full.set(key, url);
    while (this.full.size > FULL_CACHE) {
      const [oldKey, oldUrl] = this.full.entries().next().value;
      if (oldKey.startsWith(`${previewKey(this.node)}:`)) break;
      if (this.blobUrls.delete(oldUrl)) URL.revokeObjectURL(oldUrl);
      this.full.delete(oldKey);
    }
    return url;
  }

  async showImage(node, plan, ctrl, wanted) {
    const thumb = this.thumbImg(node);
    if (thumb) {
      if (plan.kind === 'pano-image') thumb.classList.add('v-pano-wait');
      this.media.appendChild(thumb);
    } else this.media.appendChild(h('div', { class: 'spinner v-spinner' }));
    const sources = plan.sources || [];
    const src = (wanted && sources.find((s) => s.variant === wanted)) || sources[0];
    if (!src) {
      this.placeholder('photos');
      this.setStatus(plan.thumb
        ? t('files.fv.large_pending')
        : t('files.fv.format_unsupported'));
      return;
    }
    const label = plan.kind === 'pano-image' ? t('files.fv.label_pano') : src.variant === 'original' ? t('files.fv.label_original') : t('files.fv.label_image');
    let slow = setTimeout(() => this.setStatus(t('files.fv.loading')), 600);
    try {
      const url = await this.fetchImage(node, src.variant, ctrl.signal, (p) => this.setStatus(t('files.fv.img_loading', { label, pct: Math.round(p * 100) })));
      if (ctrl.signal.aborted) return;
      if (!url) {
        this.placeholder('photos');
        this.setStatus(t('files.fv.no_preview_yet'));
        return;
      }
      const img = h('img', { class: 'v-img', alt: node.name || '', draggable: 'false' });
      img.src = url;
      await img.decode();
      if (ctrl.signal.aborted) return;
      clearTimeout(slow);
      slow = null;
      this.shown = src;
      if (src.projection && (await this.showPanoImage(img, src, ctrl))) {
        thumb?.remove();
        this.media.querySelector('.v-spinner')?.remove();
      } else {
        if (ctrl.signal.aborted) return;
        while (this.media.firstChild) this.media.firstChild.remove();
        this.media.appendChild(img);
        this.applyZoom();
      }
      this.setStatus('');
      this.renderChrome();
      if (src.variant === 'large' && !plan.sources.some((s) => s.variant === 'original') && plan.kind === 'image') {
        this.flash(t('files.fv.flash_large'), 3500);
      }
      this.prefetch();
    } catch (e) {
      if (e?.name === 'AbortError' || ctrl.signal.aborted) return;
      this.placeholder('photos');
      const text = e?.status === 404 ? t('files.fv.err_404')
        : e?.name === 'EncodingError' ? t('files.fv.err_encoding')
          : e?.message || t('files.fv.err_image');
      this.setStatus(text, true);
    } finally {
      if (slow) clearTimeout(slow);
    }
  }

  /** 360°-Foto in die WebGL-Ansicht; false = ohne WebGL (dann flach). */
  async showPanoImage(img, src, ctrl) {
    const pano = this.createPano();
    if (!pano) return false;
    // Große Fotos (z. B. 72 MP) auf die Texturgrenze des Geräts verkleinern – spart Grafikspeicher
    const [tw, th] = textureSize(img.naturalWidth, img.naturalHeight, Math.min(pano.maxTexture, 8192));
    let bitmap = img;
    if (tw < img.naturalWidth && typeof createImageBitmap === 'function') {
      bitmap = await createImageBitmap(img, { resizeWidth: tw, resizeHeight: th, resizeQuality: 'high' });
    }
    if (ctrl.signal.aborted || this.pano !== pano) {
      bitmap.close?.();
      return true;
    }
    pano.setImage(bitmap, src.projection, src.params);
    bitmap.close?.();
    return true;
  }

  prefetch() {
    const n = this.o.prefetch ?? 1;
    if (!n) return;
    for (const d of n > 1 ? [1, -1] : [1]) {
      const next = this.list[this.idx + d];
      const plan = next && viewerPlan(next);
      const src = plan?.sources?.[0];
      if (!src || src.variant !== 'large') continue; // nur die kleinen großen Vorschauen, nie Originale
      this.fetchImage(next, 'large', this.loading?.signal).catch(() => {});
    }
  }

  // --- Videos -------------------------------------------------------------------------------

  /** Standbild (Vorschaubild sofort, dann große Vorschau) als Platzhalter bzw. Poster. */
  async still(node, plan, signal) {
    const thumb = this.source.thumbUrl?.(node) || null;
    if (!plan.still) return thumb;
    try {
      return (await this.fetchImage(node, 'large', signal)) || thumb;
    } catch {
      return thumb;
    }
  }

  async showVideo(node, plan, ctrl) {
    const v = h('video', { class: 'v-video', controls: true, autoplay: true, playsInline: true, preload: 'metadata' });
    const poster = this.source.thumbUrl?.(node);
    if (poster) v.poster = poster;
    if (!plan.playable) {
      this.showStill(node, plan, ctrl);
      this.setStatus(t('files.fv.video_format'));
      return;
    }
    this.media.appendChild(v);
    this.wireVideo(v, node, ctrl, () => this.setStatus(t('files.fv.video_error'), true));
    this.still(node, plan, ctrl.signal).then((url) => { if (url && !ctrl.signal.aborted && !v.currentTime) v.poster = url; });
    await this.attachVideo(v, node, ctrl);
  }

  async showStill(node, plan, ctrl) {
    const thumb = this.thumbImg(node);
    if (thumb) this.media.appendChild(thumb);
    const url = await this.still(node, plan, ctrl.signal);
    if (ctrl.signal.aborted) return;
    if (!url) return this.placeholder('videos');
    if (thumb && url === thumb.src) return;
    const img = h('img', { class: 'v-img', alt: node.name || '', src: url, draggable: 'false' });
    while (this.media.firstChild) this.media.firstChild.remove();
    this.media.appendChild(img);
  }

  /**
   * Fehlerbehandlung eines Videos: Läuft die Adresse ab (signierte Workspace-URL, 10 min), holt renew() eine neue
   * und setzt an derselben Stelle fort; sonst failed().
   */
  wireVideo(v, node, ctrl, failed) {
    let renewedAt = 0;
    v.addEventListener('error', async () => {
      if (ctrl.signal.aborted || !v.getAttribute('src')) return;
      const renew = this.videoHandle?.renew;
      if (renew && v.currentTime > 0 && Date.now() - renewedAt > 30_000) {
        renewedAt = Date.now();
        const at = v.currentTime;
        const wasPlaying = !v.paused;
        try {
          const src = await renew();
          if (ctrl.signal.aborted || !src) return;
          v.src = src;
          v.currentTime = at;
          if (wasPlaying) v.play().catch(() => {});
          return;
        } catch {
          /* dann wie jeder andere Fehler */
        }
      }
      failed();
    });
  }

  async attachVideo(v, node, ctrl) {
    try {
      const handle = await this.source.video(node, ctrl.signal, (p, total) => this.setStatus(total ? t('files.fv.video_loading_of', { pct: Math.round(p * 100), size: formatBytes(total) }) : t('files.fv.video_loading', { pct: Math.round(p * 100) })));
      if (ctrl.signal.aborted) {
        handle?.release?.();
        return;
      }
      if (!handle?.src) return;
      this.videoHandle = handle;
      v.src = handle.src;
      if (this.status.textContent.startsWith(t('files.fv.video_loading_prefix'))) this.setStatus('');
    } catch (e) {
      if (e?.name === 'AbortError' || ctrl.signal.aborted) return;
      this.setStatus(e?.message || t('files.fv.video_load_failed'), true);
    }
  }

  // --- 360° ---------------------------------------------------------------------------------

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
    else this.el.requestFullscreen?.().catch(() => toast(t('files.fv.no_fullscreen'), { error: true }));
  }

  async showPanoVideo(node, plan, ctrl) {
    const poster = this.thumbImg(node);
    if (poster) {
      poster.classList.add('v-pano-wait');
      this.media.appendChild(poster);
    }
    // „Original (volle Qualität)“ (WebCodecs) nur mit Range-Zugriff der Quelle und MP4-Container
    const full = this.source.range && plan.mp4 && plan.projection;
    if (!plan.candidates.length && !full) return this.panoNoSource(node, plan, ctrl, 'none');
    if (!this.createPano()) {
      // ohne WebGL: wie ein normales Video (ohne Umsehen), sofern der Browser das Format kann
      poster?.remove();
      if (plan.playable && !plan.twoTracks) return this.showVideo(node, { ...plan, kind: 'video' }, ctrl);
      return this.panoNoSource(node, plan, ctrl, 'none');
    }
    this.playback = new PanoPlayback({
      pano: this.pano,
      tools: this.panoTools,
      media: this.media,
      signal: ctrl.signal,
      setStatus: (text, error) => this.setStatus(text, error),
      flash: (text, ms) => this.flash(text, ms),
      candidates: plan.candidates,
      attach: (c, signal, onProgress) => this.attachSource(node, c, signal, onProgress),
      original: full ? {
        codec: plan.codec, width: plan.width, height: plan.height, twoTracks: plan.twoTracks, mp4: plan.mp4,
        projection: plan.projection, params: plan.params, range: () => this.source.range(node),
      } : null,
      onReady: () => this.media.querySelector('.v-pano-wait')?.remove(),
      noSource: (reason) => this.panoNoSource(node, plan, ctrl, reason),
    });
    this.playback.start();
  }

  /** Adresse einer 360°-Quelle für <video> (Abspielversion bzw. Original). */
  attachSource(node, c, signal, onProgress) {
    return this.source.video(node, signal, onProgress, c.playbackId ? c : null);
  }

  /** Keine abspielbare Quelle: 360°-Ansicht weg, Standbild, Hinweis und „Herunterladen“. */
  panoNoSource(node, plan, ctrl, reason) {
    if (ctrl.signal.aborted) return;
    this.playback?.destroy();
    this.playback = null;
    this.pano?.destroy();
    this.pano = null;
    this.panoTools?.remove();
    this.panoTools = null;
    const poster = this.media.querySelector('.v-pano-wait');
    poster?.classList.remove('v-pano-wait');
    if (!this.media.querySelector('.v-thumb, .v-img')) this.showStill(node, plan, ctrl);
    const p = plan.candidates[0] || plan;
    const k = p.width && p.height ? `${Math.round(Math.max(p.width, p.height) / 1000)}K-` : '';
    let text;
    if (reason === 'failed') text = t('files.fv.pano_failed');
    else if (plan.twoTracks && !plan.candidates.length) {
      text = t('files.fv.pano_two_tracks');
    } else if (reason === 'unsupported') text = t('files.fv.pano_unsupported', { k });
    else text = t('files.fv.video_format');
    this.setStatus(text, true);
  }

  download() {
    const node = this.node;
    if (!node) return;
    Promise.resolve(this.source.download(node)).catch((e) => toast(e?.message || t('files.fv.download_failed'), { error: true }));
  }

  // --- Zoom und Verschieben (nur flache Bilder) ----------------------------------------------

  zoomable() {
    return !this.pano && !!this.media.querySelector('.v-img:not(.v-thumb)');
  }

  applyZoom() {
    const img = this.media.querySelector('.v-img:not(.v-thumb)');
    if (!img) return;
    const { s, x, y } = this.zoom;
    img.style.transform = s === 1 ? '' : `translate(${x}px, ${y}px) scale(${s})`;
    this.stage.classList.toggle('zoomed', s > 1);
  }

  zoomAt(factor, clientX, clientY) {
    if (!this.zoomable()) return;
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
    if (!this.zoomable()) return;
    e.preventDefault();
    this.zoomAt(Math.exp(-e.deltaY * (e.deltaMode === 1 ? 0.05 : 0.0018)), e.clientX, e.clientY);
  }

  dbl(e) {
    if (!this.zoomable() || e.target.closest('button')) return;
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

  // --- Tastatur -------------------------------------------------------------------------------

  key(e) {
    if (this.closed || document.querySelector('.dlg-overlay, .menu-overlay')) return;
    const t = e.target;
    if (t instanceof HTMLElement && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)) && !this.el.contains(t)) return;
    if (t instanceof HTMLVideoElement && (e.key === ' ' || e.key === 'ArrowLeft' || e.key === 'ArrowRight')) return;
    if (t instanceof HTMLInputElement && t.type === 'range' && e.key !== 'Escape') return;
    // 360°-Ansicht mit Fokus (nach Klick hinein): Pfeile drehen statt zu blättern, +/− zoomen, P, 0
    if (this.pano && t === this.pano.canvas && !e.ctrlKey && !e.metaKey && !e.altKey && this.pano.key(e)) {
      e.preventDefault();
      e.stopPropagation();
      return;
    }
    const player = this.playback?.player;
    if (e.key === ' ' && player) {
      const v = player;
      if (v.paused) v.play().catch(() => {});
      else v.pause();
      e.preventDefault();
      e.stopPropagation();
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
        if (this.pano) this.pano.reset();
        else {
          this.zoom = { s: 1, x: 0, y: 0 };
          this.applyZoom();
        }
        break;
      default:
        // Die Ansicht liegt über der Liste: keine Taste (z. B. Entf) darf dort etwas auslösen
        handled = false;
        e.stopPropagation();
    }
    if (handled) {
      e.preventDefault();
      e.stopPropagation();
    }
  }
}
