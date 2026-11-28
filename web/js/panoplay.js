// Wiedergabe von 360°-Videos in beiden Einzelansichten (Mediathek viewer.js, Dateien/Workspaces fileviewer.js).
// Quellen in der Reihenfolge von docs/API.md „360°-Abspielversionen“: Abspielversion der Kamera (LRV), vom PC erzeugte
// Abspielversion, Original als <video> (nicht bei getrennten Linsenspuren) – gewählt wird die erste, die das Gerät
// flüssig dekodiert (sphere.js pickSource). Dazu optional „Original (volle Qualität)“ über WebCodecs (dualtrack.js),
// wenn <video> das Original nicht kann (two_tracks bzw. Codec) und die Vorprüfung beider Spuren gelingt; ohne andere
// Quelle startet es von selbst. Die Werkzeugleiste zeigt die laufende Quelle und bietet die anderen an; ein Wechsel
// setzt an derselben Stelle fort. Scheitert eine Quelle, kommt die nächste; ohne jede Quelle meldet noSource().

import { h } from './dom.js';
import { DualTrackPlayer, offerFullOriginal, precheck, webCodecsAvailable } from './dualtrack.js';
import { formatBytes } from './fmt.js';
import { canDecode, videoControls } from './mediactl.js';
import { SOURCE_LABELS, pickSource } from './sphere.js';
import { t } from './i18n.js';

const FULL = 'webcodecs';

export class PanoPlayback {
  /**
   * @param {{
   *   pano: import('./panoviewer.js').PanoViewer, tools: import('./panotools.js').PanoTools, media: HTMLElement,
   *   signal: AbortSignal, setStatus: (text: string, error?: boolean) => void, flash: (text: string, ms?: number) => void,
   *   candidates: object[],
   *   attach: (c: object, signal: AbortSignal, onProgress: (p: number, total?: number) => void) => Promise<{src: string, release?: () => void, renew?: () => Promise<string>}>,
   *   original?: null|{codec: string|null, width: number|null, height: number|null, twoTracks: boolean, mp4: boolean,
   *                    projection: string, params: object, range: () => {size: number, read: Function}},
   *   onReady?: () => void,
   *   noSource: (reason: 'none'|'unsupported'|'failed') => void,
   * }} o
   *   candidates: <video>-Quellen (beste zuerst); attach: Adresse für <video> (Service Worker bzw. signierte URL);
   *   original: Angaben für „Original (volle Qualität)“ (null = nicht möglich)
   */
  constructor(o) {
    this.o = o;
    this.tried = new Set();
    this.fullOk = false;
    this.player = null;
    this.current = null;
    this.handle = null;
    this.destroyed = false;
  }

  get aborted() {
    return this.destroyed || this.o.signal.aborted;
  }

  async start() {
    const o = this.o;
    const pick = await pickSource(o.candidates, (c) => canDecode(c), o.pano.maxTexture);
    if (this.aborted) return;
    this.fullOk = await this.checkFull();
    if (this.aborted) return;
    if (pick) return this.playVideo(pick.source, null, pick.smooth);
    if (this.fullOk) return this.playFull(null);
    this.renderSources();
    o.noSource(o.candidates.length ? 'unsupported' : 'none');
  }

  /** Gibt es „Original (volle Qualität)“? (two_tracks bzw. <video> kann das Original nicht; Vorprüfung beider Spuren) */
  async checkFull() {
    const f = this.o.original;
    if (!f || !webCodecsAvailable()) return false;
    const plain = this.o.candidates.find((c) => c.kind === 'original');
    let playable = false;
    if (plain) playable = (await canDecode(plain).catch(() => ({ supported: false }))).supported;
    if (!offerFullOriginal({ twoTracks: f.twoTracks, mp4: f.mp4, originalPlayable: playable })) return false;
    return precheck(f).catch(() => false);
  }

  renderSources() {
    const list = this.o.candidates.map((c) => ({ key: c.key, label: c.label }));
    if (this.fullOk) list.push({ key: FULL, label: SOURCE_LABELS.webcodecs });
    this.o.tools.setSources(list, this.current, (key) => this.switchTo(key));
  }

  /** Andere Quelle an derselben Stelle (und im selben Zustand: läuft/Pause). */
  switchTo(key) {
    const resume = this.position();
    if (key === FULL) return this.playFull(resume, true);
    const c = this.o.candidates.find((x) => x.key === key);
    if (c) this.playVideo(c, resume, true, true);
  }

  position() {
    const p = this.player;
    if (!p) return null;
    return { at: Number(p.currentTime) || 0, playing: !p.paused, from: this.current };
  }

  /** Laufende Quelle beenden (Textur bleibt stehen, bis die neue ein Bild liefert). */
  teardown() {
    const p = this.player;
    this.player = null;
    this.local?.abort();
    this.local = null;
    if (p instanceof DualTrackPlayer) p.destroy();
    else if (p) {
      p.pause();
      p.removeAttribute('src');
      p.load();
      p.remove();
    }
    this.handle?.release?.();
    this.handle = null;
    this.o.tools.setPlayer(null);
  }

  localSignal() {
    const ctrl = new AbortController();
    const outer = this.o.signal;
    if (outer.aborted) ctrl.abort();
    else outer.addEventListener('abort', () => ctrl.abort(), { once: true });
    this.local = ctrl;
    return ctrl.signal;
  }

  /** Nächste noch nicht gescheiterte Quelle (an derselben Stelle), sonst Meldung. */
  async fallback(resume) {
    const rest = this.o.candidates.filter((c) => !this.tried.has(c.key));
    const pick = await pickSource(rest, (c) => canDecode(c), this.o.pano.maxTexture);
    if (this.aborted) return;
    if (pick) return this.playVideo(pick.source, resume, pick.smooth);
    if (this.fullOk && !this.tried.has(FULL)) return this.playFull(resume);
    this.teardown();
    this.current = null;
    this.renderSources();
    this.o.noSource('failed');
  }

  playVideo(c, resume, smooth = true, chosen = false) {
    const o = this.o;
    this.teardown();
    this.current = c.key;
    this.renderSources();
    const signal = this.localSignal();
    // unsichtbar: dient nur als Textur der 360°-Ansicht (Range-Streaming wie normale Videos)
    const v = h('video', { class: 'v-pano-video', playsInline: true, preload: 'auto' });
    o.media.appendChild(v);
    o.pano.setVideo(v, c.projection, c.params);
    this.player = v;
    const loading = c.kind === 'original' ? t('photos.panoplay.loading') : t('photos.panoplay.loading_src', { label: c.label });
    o.setStatus(loading);
    v.addEventListener('canplay', () => {
      if (signal.aborted) return;
      o.onReady?.();
      const notice = this.notice;
      this.notice = null;
      if (notice) o.flash(notice, 6000); // Grund des Wechsels (z. B. Original im Browser gescheitert)
      else if (!smooth) o.flash(t('photos.panoplay.demanding'), 5000);
      else if (chosen || c.kind === 'original') o.setStatus('');
      else o.flash(t('photos.panoplay.lighter', { label: c.label }), 4000);
    }, { once: true });
    this.wireBuffering(v, signal, () => v.currentTime > 0);
    v.addEventListener('seeked', () => { o.pano.dirty = true; });
    if (resume) v.addEventListener('loadedmetadata', () => { if (resume.at > 0) v.currentTime = resume.at; }, { once: true });
    let renewedAt = 0;
    v.addEventListener('error', async () => {
      if (signal.aborted || !v.getAttribute('src')) return;
      // Signierte Workspace-Adresse abgelaufen (10 min): neue holen und an derselben Stelle weiter
      const renew = this.handle?.renew;
      if (renew && v.currentTime > 0 && Date.now() - renewedAt > 30_000) {
        renewedAt = Date.now();
        const at = v.currentTime;
        const wasPlaying = !v.paused;
        try {
          const src = await renew();
          if (signal.aborted || !src) return;
          v.src = src;
          v.currentTime = at;
          if (wasPlaying) v.play().catch(() => {});
          return;
        } catch {
          /* dann wie jeder andere Fehler */
        }
      }
      const pos = { at: v.currentTime || resume?.at || 0, playing: resume ? resume.playing : true };
      this.tried.add(c.key);
      this.fallback(pos);
    });
    o.tools.setPlayer(videoControls(v, { autoplay: resume ? resume.playing : true }));
    o.attach(c, signal, (p, total) => o.setStatus(t('photos.panoplay.loading_pct', { loading, p: Math.round(p * 100), size: total ? t('photos.panoplay.loading_size', { size: formatBytes(total) }) : '' })))
      .then((handle) => {
        if (signal.aborted) {
          handle?.release?.();
          return;
        }
        this.handle = handle;
        if (handle?.src) v.src = handle.src;
      })
      .catch((e) => {
        if (signal.aborted || e?.name === 'AbortError') return;
        this.tried.add(c.key);
        o.setStatus(e?.message || t('photos.panoplay.load_failed'), true);
        this.fallback(resume);
      });
  }

  async playFull(resume, chosen = false) {
    const o = this.o;
    const f = o.original;
    this.teardown();
    this.current = FULL;
    this.renderSources();
    const signal = this.localSignal();
    const player = new DualTrackPlayer(f.range(), { tracks: f.twoTracks ? 2 : 1 });
    this.player = player;
    o.setStatus(t('photos.panoplay.preparing'));
    try {
      await player.load(signal);
    } catch (e) {
      if (this.player === player) this.player = null;
      player.destroy();
      if (signal.aborted || e?.name === 'AbortError') return;
      this.tried.add(FULL);
      this.fullOk = false;
      const why = e?.message || t('photos.panoplay.unknown_error');
      // zurück zur vorherigen Quelle bzw. zur nächsten Abspielversion
      const back = chosen && resume?.from ? o.candidates.find((c) => c.key === resume.from) : null;
      if (back) {
        this.notice = t('photos.panoplay.full_failed', { why });
        this.playVideo(back, resume, true, true);
      } else if (o.candidates.some((c) => !this.tried.has(c.key))) {
        this.notice = t('photos.panoplay.full_failed', { why });
        await this.fallback(resume);
      } else {
        this.current = null;
        this.renderSources();
        o.noSource('failed');
        o.setStatus(t('photos.panoplay.full_failed_dl', { why }), true);
      }
      return;
    }
    if (signal.aborted || this.player !== player) {
      player.destroy();
      return;
    }
    o.pano.setFrameSource(player, f.projection, f.params);
    player.addEventListener('canplay', () => {
      if (signal.aborted) return;
      o.onReady?.();
      o.setStatus('');
    }, { once: true });
    this.wireBuffering(player, signal, () => true);
    player.addEventListener('error', () => {
      if (signal.aborted) return;
      const pos = this.position() || resume;
      this.tried.add(FULL);
      this.fullOk = false;
      this.notice = t('photos.panoplay.full_aborted', { why: player.error?.message || t('photos.panoplay.error') });
      o.flash(this.notice, 6000);
      this.fallback(pos);
    });
    o.tools.setPlayer(videoControls(player, { autoplay: resume ? resume.playing : true }));
    player.start(resume?.at ?? 0, resume ? resume.playing : true);
  }

  /** „Puffert …“ zeigen, solange die Quelle wartet – und nur diesen Hinweis wieder entfernen. */
  wireBuffering(p, signal, relevant) {
    let shown = false;
    p.addEventListener('waiting', () => {
      if (signal.aborted || !relevant()) return;
      shown = true;
      this.o.setStatus(t('photos.panoplay.buffering'));
    });
    p.addEventListener('playing', () => {
      if (signal.aborted || !shown) return;
      shown = false;
      this.o.setStatus('');
    });
  }

  destroy() {
    this.destroyed = true;
    this.teardown();
  }
}
