// 360°-Ansicht mit Werkzeugleiste für beide Einzelansichten (Mediathek viewer.js, Dateien/Workspaces fileviewer.js):
// Darstellung (Menü: 360°, Rohansicht, Flach, Little Planet – gemerkt in localStorage, sphere.js DISPLAY_KEY),
// Quelle (Abspielversion LRV/PC, Original, Original in voller Qualität – Menü, sobald es eine Wahl gibt),
// Zurücksetzen, Vollbild und bei Videos die Wiedergabesteuerung (mediactl.js).

import { h, icon, popupMenu } from './dom.js';
import { PanoViewer } from './panoviewer.js';
import { DISPLAY_MODES, displayLabel, readDisplayPref, writeDisplayPref } from './sphere.js';
import { t } from './i18n.js';

function localStore() {
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

/**
 * 360°-Ansicht samt Werkzeugleiste anlegen; ohne WebGL null (die Meldung geht an onError).
 * @param {{media: HTMLElement, stage: HTMLElement, onError: (msg: string) => void, onFullscreen: () => void}} o
 * @returns {{pano: PanoViewer, tools: PanoTools}|null}
 */
export function createPano(o) {
  let tools = null;
  let pano;
  try {
    pano = new PanoViewer(o.media, {
      onError: (msg) => o.onError(msg),
      display: readDisplayPref(localStore()),
      onDisplay: (mode) => {
        writeDisplayPref(localStore(), mode);
        tools?.renderDisplay();
      },
    });
  } catch (e) {
    o.onError(t('photos.panotools.webgl', { msg: e?.message || t('photos.panotools.webgl_unavailable') }));
    return null;
  }
  tools = new PanoTools(pano, { onFullscreen: o.onFullscreen });
  o.stage.appendChild(tools.el);
  pano.canvas.title = t('photos.panotools.canvas_title');
  return { pano, tools };
}

export class PanoTools {
  /**
   * @param {PanoViewer} pano
   * @param {{onFullscreen: () => void}} o
   */
  constructor(pano, o) {
    this.pano = pano;
    const tool = (ic, label, fn) => h('button', { type: 'button', class: 'v-pano-btn', title: label, 'aria-label': label, onclick: fn }, icon(ic));
    this.displayText = h('span', null, '');
    this.displayBtn = h('button', {
      type: 'button', class: 'v-pano-menu', title: t('photos.panotools.display_title'), 'aria-haspopup': 'menu', onclick: () => this.displayMenu(),
    }, icon('pano360'), this.displayText, icon('dropDown'));
    this.sourceText = h('span', null, '');
    this.sourceCaret = icon('dropDown');
    this.sourceBtn = h('button', {
      type: 'button', class: 'v-pano-menu hidden', title: t('photos.panotools.source'), 'aria-haspopup': 'menu', onclick: () => this.sourceMenu(),
    }, icon('videos'), this.sourceText, this.sourceCaret);
    this.playerSlot = h('div', { class: 'v-pano-slot' });
    this.el = h('div', { class: 'v-pano-tools' },
      this.displayBtn,
      this.sourceBtn,
      tool('refresh', t('photos.panotools.reset'), () => this.pano.reset()),
      tool('fullscreen', t('photos.panotools.fullscreen'), () => o.onFullscreen()),
      this.playerSlot);
    this.sources = [];
    this.renderDisplay();
  }

  renderDisplay() {
    this.displayText.textContent = displayLabel(this.pano.display);
    this.displayBtn.setAttribute('aria-label', t('photos.panotools.display_aria', { label: displayLabel(this.pano.display) }));
  }

  displayMenu() {
    popupMenu(this.displayBtn, DISPLAY_MODES.map((m) => ({
      label: m.label,
      icon: m.id === this.pano.display ? 'check' : null,
      onClick: () => this.pano.setDisplay(m.id),
    })));
  }

  /**
   * Angezeigte Quelle und Auswahl. list: [{key, label}]; current: key der laufenden Quelle (null = keine).
   * @param {{key: string, label: string}[]} list
   * @param {string|null} current
   * @param {(key: string) => void} onPick
   */
  setSources(list, current, onPick) {
    this.sources = list;
    this.currentSource = current;
    this.onPick = onPick;
    const cur = list.find((s) => s.key === current);
    this.sourceBtn.classList.toggle('hidden', !cur);
    if (!cur) return;
    const choice = list.length > 1;
    this.sourceText.textContent = cur.label;
    this.sourceCaret.classList.toggle('hidden', !choice);
    this.sourceBtn.disabled = !choice;
    this.sourceBtn.title = choice ? t('photos.panotools.source_choose') : t('photos.panotools.source');
    this.sourceBtn.setAttribute('aria-label', t('photos.panotools.source_aria', { label: cur.label }));
  }

  sourceMenu() {
    if (this.sources.length < 2) return;
    popupMenu(this.sourceBtn, this.sources.map((s) => ({
      label: s.label,
      icon: s.key === this.currentSource ? 'check' : null,
      onClick: () => { if (s.key !== this.currentSource) this.onPick?.(s.key); },
    })));
  }

  /** Wiedergabesteuerung einsetzen bzw. entfernen (null). */
  setPlayer(el) {
    this.playerSlot.replaceChildren(...(el ? [el] : []));
  }

  remove() {
    this.el.remove();
  }
}
