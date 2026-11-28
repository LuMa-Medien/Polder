// Vorschaubilder und Kennzeichnung (Video mit Dauer, „360°“) an den Symbolen einer Dateiliste (filelist.js).
// Geladen wird nur, was sichtbar ist (IntersectionObserver mit etwas Vorlauf), von oben nach unten; verlässt ein
// Eintrag den sichtbaren Bereich, bevor seine Anfrage begonnen hat, wird sie verworfen und nicht nachgeholt.
// Bilder kommen aus NodeThumbs (Object-URLs).

import { h, icon } from './dom.js';
import { previewBadges } from './filepreview.js';

export class ThumbAttacher {
  /**
   * @param {import('./nodethumbs.js').NodeThumbs} thumbs
   * @param {{root?: Element|null, margin?: string}} [o] root = scrollender Bereich (sonst das Fenster)
   */
  constructor(thumbs, { root = null, margin = '300px' } = {}) {
    this.thumbs = thumbs;
    this.pending = new Map(); // Symbol-Element → Knoten
    this.observer = typeof IntersectionObserver === 'function'
      ? new IntersectionObserver((entries) => this.onIntersect(entries), { root, rootMargin: margin })
      : null;
  }

  /** Für FileList({thumb}): Kennzeichnung setzen und – falls es ein Vorschaubild gibt – laden, sobald sichtbar. */
  attach(node, iconEl) {
    if (node?.kind !== 'file') return;
    const b = previewBadges(node);
    if (b.pano) iconEl.append(h('span', { class: 'fl-badge fl-badge-360', title: '360°-Aufnahme' }, '360°'));
    if (b.video) iconEl.append(h('span', { class: 'fl-badge fl-badge-video', title: b.duration ? `Video, ${b.duration}` : 'Video' }, b.duration ? h('span', null, b.duration) : null, icon('playCircle')));
    if (b.pano || b.video) iconEl.classList.add('has-badge');
    const cached = this.thumbs.get(node);
    if (cached) {
      this.thumbs.pin(node);
      this.show(iconEl, cached);
      return;
    }
    if (!this.thumbs.wants(node)) return;
    this.thumbs.pin(node);
    if (!this.observer) {
      this.load(node, iconEl);
      return;
    }
    this.pending.set(iconEl, node);
    this.observer.observe(iconEl);
  }

  onIntersect(entries) {
    // von oben nach unten (bzw. links nach rechts) einreihen – die Warteschlange der Drosselung arbeitet der Reihe nach
    const ordered = [...entries].sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top || a.boundingClientRect.left - b.boundingClientRect.left);
    for (const e of ordered) {
      const node = this.pending.get(e.target);
      if (!node) {
        this.observer.unobserve(e.target);
        continue;
      }
      if (e.isIntersecting) this.load(node, e.target);
      else this.thumbs.cancel(node); // nicht mehr sichtbar: wartende Anfrage verwerfen (beim Wiederkehren neu)
    }
  }

  async load(node, iconEl) {
    const url = await this.thumbs.load(node);
    if (!url || !iconEl.isConnected) return;
    this.pending.delete(iconEl);
    this.observer?.unobserve(iconEl);
    this.show(iconEl, url);
  }

  show(iconEl, url) {
    if (iconEl.querySelector('.fl-thumb')) return;
    const img = h('img', { class: 'fl-thumb', alt: '', src: url, decoding: 'async', draggable: 'false' });
    img.addEventListener('load', () => iconEl.classList.add('has-thumb'), { once: true });
    img.addEventListener('error', () => img.remove(), { once: true });
    iconEl.prepend(img);
  }

  /** Vor dem Neuaufbau der Liste: Beobachtung beenden, Wartendes verwerfen. */
  reset() {
    this.observer?.disconnect();
    this.pending.clear();
    this.thumbs.cancelAll();
    this.thumbs.unpinAll();
  }

  destroy() {
    this.reset();
  }
}
