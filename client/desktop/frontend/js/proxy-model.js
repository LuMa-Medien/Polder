// 360°-Videos vorbereiten (vom PC erzeugte Abspielversionen): reine Logik für die Einstellungsseite – Texte zum
// Zustand des Dienstes (GET /v1/proxy-jobs bzw. proxyJobs in GET /v1/status) und Prüfen der Eingaben.

import { formatBytes } from './format.js';
import { t } from './i18n/index.js';

export const PHASES = {
  get download() { return t('proxy.phase.download'); },
  get encode() { return t('proxy.phase.encode'); },
  get upload() { return t('proxy.phase.upload'); },
};

/** „HH:MM“ (00:00–23:59, auch 24:00 als Ende) prüfen. */
export function validTime(s) {
  const m = /^(\d{1,2}):(\d{2})$/.exec(String(s ?? '').trim());
  if (!m) return false;
  const hh = Number(m[1]);
  const mm = Number(m[2]);
  return (hh < 24 && mm < 60) || (hh === 24 && mm === 0);
}

/** Zeitfenster als Text („22:00–07:00 Uhr“ bzw. „jederzeit“). */
export function windowLabel(w) {
  return w && w.from && w.to ? t('proxy.window', { from: w.from, to: w.to }) : t('proxy.anytime');
}

/** Änderung der Einstellungen für POST /v1/proxy-jobs/settings aus dem Formular; liefert { body } oder { error }. */
export function settingsPatch({ enabled, useWindow, from, to, onlyOnAC }) {
  const body = { enabled: !!enabled, onlyOnAC: !!onlyOnAC };
  if (useWindow) {
    if (!validTime(from) || !validTime(to)) return { error: t('proxy.err.time') };
    if (from.trim() === to.trim()) return { error: t('proxy.err.same') };
    body.window = { from: from.trim(), to: to.trim() };
  } else {
    body.window = { from: '', to: '' };
  }
  return { body };
}

/** Wert des Schalters: lokal nicht ausgeschaltet. */
export function localSwitch(view) {
  return view?.local?.enabled !== false;
}

/**
 * Zustand als { tone, title, text, percent, showProgress } für die Anzeige.
 * tone: ok | warn | bad | info | neutral
 */
export function describeStatus(st) {
  if (!st) return { tone: 'neutral', title: t('proxy.unknown'), text: '', percent: null, showProgress: false };
  const reason = st.reason || st.settings?.reason || '';
  switch (st.state) {
    case 'working': {
      const j = st.job || {};
      const phase = PHASES[j.phase] || t('proxy.phase.working');
      const pct = Number.isFinite(j.percent) ? Math.max(0, Math.min(100, j.percent)) : null;
      const parts = [j.name || ''];
      if (j.size) parts.push(formatBytes(j.size));
      if (j.encoder && j.phase === 'encode') parts.push(j.encoder === 'libx264' ? t('proxy.cpu') : t('proxy.gpu', { encoder: j.encoder }));
      if (j.note) parts.push(j.note);
      return { tone: 'info', title: pct === null ? phase : `${phase} – ${Math.floor(pct)} %`, text: parts.filter(Boolean).join(' · '), percent: pct, showProgress: true };
    }
    case 'preparing':
      return { tone: 'info', title: t('proxy.preparing'), text: reason, percent: null, showProgress: true };
    case 'idle':
      return { tone: 'ok', title: t('proxy.ready'), text: reason || t('proxy.nothing'), percent: null, showProgress: false };
    case 'waiting':
      return { tone: 'neutral', title: t('proxy.waiting'), text: reason, percent: null, showProgress: false };
    case 'error':
      return { tone: 'bad', title: t('proxy.notPossible'), text: reason, percent: null, showProgress: false };
    default:
      return { tone: 'neutral', title: t('proxy.off'), text: reason, percent: null, showProgress: false };
  }
}

/** Hinweis, wenn die Funktion im Web ausgeschaltet ist (lokal aber nicht). */
export function webHint(view) {
  if (!view || !localSwitch(view)) return null;
  if (!view.server) return t('proxy.hint.noServer');
  if (!view.server.enabled) return t('proxy.hint.off');
  return null;
}
