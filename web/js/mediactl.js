// Gemeinsame Bausteine der Einzelansichten (Mediathek viewer.js, Dateien/Workspaces fileviewer.js):
// Dekodierbarkeit einer Videoquelle prüfen und die schlanke Steuerung für das unsichtbare Textur-Video
// der 360°-Ansicht.

import { duration } from './dates.js';
import { h, icon } from './dom.js';
import { contentType } from './sphere.js';
import { t } from './i18n.js';

/**
 * Kann der Browser diese Quelle (flüssig) dekodieren? MediaCapabilities, sonst canPlayType.
 * @param {{codec?: string|null, width?: number|null, height?: number|null}} c
 * @returns {Promise<{supported: boolean, smooth: boolean}>}
 */
export async function canDecode(c) {
  const type = contentType(c.codec);
  if (navigator.mediaCapabilities?.decodingInfo && c.width && c.height) {
    try {
      const r = await navigator.mediaCapabilities.decodingInfo({
        type: 'file',
        video: { contentType: type, width: c.width, height: c.height, bitrate: 20_000_000, framerate: 30 },
      });
      return { supported: r.supported, smooth: r.smooth };
    } catch {
      /* unbekannter Typ → canPlayType */
    }
  }
  const p = document.createElement('video').canPlayType(type);
  return { supported: p !== '', smooth: p === 'probably' };
}

/**
 * Schlanke Steuerung für das unsichtbare Textur-Video: Abspielen/Pause, Zeitleiste, Ton. v ist ein <video> oder
 * ein Objekt mit derselben Schnittstelle (dualtrack.js DualTrackPlayer).
 * @param {{autoplay?: boolean}} [o] autoplay: sofort starten (Standard; false z. B. beim Quellenwechsel in der Pause)
 */
export function videoControls(v, { autoplay = true } = {}) {
  const play = h('button', { type: 'button', class: 'v-pano-btn', title: t('photos.mediactl.play'), 'aria-label': t('photos.mediactl.play_pause') }, icon('play'));
  const mute = h('button', { type: 'button', class: 'v-pano-btn', title: t('photos.mediactl.mute'), 'aria-label': t('photos.mediactl.mute_toggle') }, icon('volume'));
  const seek = h('input', { type: 'range', class: 'v-pano-seek', min: '0', max: '1000', value: '0', 'aria-label': t('photos.mediactl.position') });
  const time = h('span', { class: 'v-pano-time' }, '0:00');
  let seeking = false;
  const sync = () => {
    play.replaceChildren(icon(v.paused ? 'play' : 'pause'));
    play.title = v.paused ? t('photos.mediactl.play') : t('photos.mediactl.pause');
    mute.replaceChildren(icon(v.muted ? 'volumeOff' : 'volume'));
    if (v.duration > 0 && !seeking) seek.value = String(Math.round((v.currentTime / v.duration) * 1000));
    time.textContent = `${duration(v.currentTime * 1000) || '0:00'} / ${duration((v.duration || 0) * 1000) || '0:00'}`;
  };
  play.addEventListener('click', () => (v.paused || v.ended ? v.play().catch(() => {}) : v.pause()));
  mute.addEventListener('click', () => {
    v.muted = !v.muted;
    sync();
  });
  seek.addEventListener('pointerdown', () => { seeking = true; });
  seek.addEventListener('change', () => { seeking = false; });
  seek.addEventListener('input', () => {
    if (v.duration > 0) v.currentTime = (Number(seek.value) / 1000) * v.duration;
  });
  for (const ev of ['play', 'pause', 'timeupdate', 'durationchange', 'volumechange', 'ended']) v.addEventListener(ev, sync);
  // Wie normale Videos sofort starten; wird Autoplay mit Ton blockiert, stumm starten
  v.addEventListener('canplay', () => {
    if (!autoplay || !v.paused || v.ended) return;
    v.play().catch(() => {
      v.muted = true;
      v.play().catch(() => {});
      sync();
    });
  }, { once: true });
  return h('div', { class: 'v-pano-player' }, play, seek, time, mute);
}
