// Einstellungen → „360°-Videos vorbereiten“: Der Dienst erzeugt auf diesem PC Abspielversionen großer 360°-Videos
// (z. B. Insta360 mit zwei Videospuren), damit sie im Web und in der App flüssig laufen. Schalter, Zeitfenster und
// „nur am Netzteil“ gelten lokal und sofort; ausgeschaltet gewinnt immer gegenüber dem Web.

import { errorText, get, post } from '../api.js';
import { h, toast } from '../dom.js';
import { formatDateTime } from '../format.js';
import { describeStatus, localSwitch, settingsPatch, webHint, windowLabel } from '../proxy-model.js';
import { badge, banner, button, busy, card, kv, progressBar, setChildren } from '../ui.js';
import { t, tn } from '../i18n/index.js';

/** Liefert { el, update(status), destroy } – el ist leer, solange die Funktion nicht verfügbar ist (kein PC). */
export function proxyVideosCard({ openWeb }) {
  const el = h('div', { class: 'stack' });
  let view = null;
  let destroyed = false;

  const enabled = h('input', { type: 'checkbox', 'aria-label': t('px.enabled') });
  const useWindow = h('input', { type: 'checkbox', 'aria-label': t('px.window') });
  const from = h('input', { type: 'time', class: 'field-input compact', 'aria-label': t('px.start'), value: '22:00' });
  const to = h('input', { type: 'time', class: 'field-input compact', 'aria-label': t('px.end'), value: '07:00' });
  const onlyOnAC = h('input', { type: 'checkbox', 'aria-label': t('px.onlyAC') });
  const formError = h('p', { class: 'field-error', hidden: true });
  const webNote = h('div');
  const sourceNote = h('p', { class: 'field-hint' });
  const statusBox = h('div', { class: 'stack' });
  const saveBtn = button(t('px.apply'), { kind: 'tonal', small: true, onclick: () => busy(saveBtn, save) });
  const resetBtn = button(t('px.asWeb'), { kind: 'text', small: true, onclick: () => busy(resetBtn, reset) });

  useWindow.addEventListener('change', () => { from.disabled = to.disabled = !useWindow.checked; });
  enabled.addEventListener('change', async () => {
    enabled.disabled = true;
    try {
      apply(await post('/v1/proxy-jobs/settings', { enabled: enabled.checked }));
      toast(enabled.checked ? t('px.started') : t('px.stopped'), { timeout: 2500 });
    } catch (e) {
      enabled.checked = !enabled.checked;
      toast(errorText(e), { error: true });
    }
    enabled.disabled = false;
  });

  async function save() {
    const { body, error } = settingsPatch({ enabled: enabled.checked, useWindow: useWindow.checked, from: from.value, to: to.value, onlyOnAC: onlyOnAC.checked });
    formError.hidden = !error;
    formError.textContent = error || '';
    if (error) return;
    try {
      apply(await post('/v1/proxy-jobs/settings', body));
      toast(t('px.saved'), { timeout: 2000 });
    } catch (e) {
      toast(errorText(e), { error: true });
    }
  }

  async function reset() {
    try {
      apply(await post('/v1/proxy-jobs/settings', { window: null, onlyOnAC: null }));
      toast(t('px.resetDone'), { timeout: 2500 });
    } catch (e) {
      toast(errorText(e), { error: true });
    }
  }

  function apply(v) {
    if (destroyed || !v) return;
    view = v;
    if (!v.available) {
      setChildren(el);
      return;
    }
    const eff = v.status?.settings || {};
    enabled.checked = localSwitch(v);
    const w = eff.window;
    useWindow.checked = !!(w && w.from && w.to);
    if (useWindow.checked) {
      from.value = w.from;
      to.value = w.to;
    }
    from.disabled = to.disabled = !useWindow.checked;
    onlyOnAC.checked = !!eff.onlyOnAC;
    const web = v.server ? t('px.webInfo', { state: v.server.enabled ? t('px.on') : t('px.off'), window: windowLabel(v.server.window), power: v.server.onlyOnAC === false ? t('px.alsoBattery') : t('px.acOnly') }) : '';
    const local = eff.windowLocal || eff.onlyOnACLocal ? t('px.localFixed') : t('px.localWeb');
    sourceNote.textContent = web + local;
    resetBtn.hidden = !(eff.windowLocal || eff.onlyOnACLocal);
    const hint = webHint(v);
    setChildren(webNote, hint ? banner({ tone: 'warn', title: t('px.webOff.title'), text: hint, actions: openWeb ? [button(t('px.openWeb'), { small: true, iconName: 'openNew', onclick: openWeb })] : [] }) : null);
    if (!el.firstChild) render();
    renderStatus(v.status);
  }

  function render() {
    setChildren(el, card(t('px.card'),
      h('label', { class: 'check-row' }, enabled, h('span', null, h('strong', null, t('px.enabled')), h('br'),
        h('span', { class: 'field-hint' }, t('px.desc')))),
      webNote,
      h('label', { class: 'check-row' }, useWindow, h('span', null, h('strong', null, t('px.window')))),
      h('div', { class: 'card-actions flush' }, h('span', null, t('px.from')), from, h('span', null, t('px.to')), to),
      h('label', { class: 'check-row' }, onlyOnAC, h('span', null, h('strong', null, t('px.onlyAC')), h('br'), h('span', { class: 'field-hint' }, t('px.acHint')))),
      formError, sourceNote,
      h('div', { class: 'card-actions' }, saveBtn, resetBtn),
      statusBox));
  }

  function renderStatus(st) {
    if (!view?.available || !st) return;
    const d = describeStatus(st);
    const rows = [kv(t('px.state'), badge(d.title, d.tone))];
    if (d.text) rows.push(h('p', { class: 'card-note flush' }, d.text));
    const parts = [h('div', { class: 'kvs' }, rows)];
    if (d.showProgress) parts.push(progressBar(d.percent, 'ok'));
    const facts = [];
    if (st.lastDone) facts.push(kv(t('px.lastDone'), `${st.lastDone.name} (${formatDateTime(st.lastDone.at)})`));
    if (st.doneCount) facts.push(kv(t('px.sinceStart'), tn('px.videos', st.doneCount)));
    if (st.ffmpeg?.version) facts.push(kv('ffmpeg', `${st.ffmpeg.version}${st.ffmpeg.encoder ? ` · ${st.ffmpeg.encoder}` : ''}`));
    if (facts.length) parts.push(h('div', { class: 'kvs' }, facts));
    if (st.lastError) parts.push(banner({ tone: 'bad', title: t('px.lastError'), text: `${st.lastError}${st.lastErrorAt ? ` (${formatDateTime(st.lastErrorAt)})` : ''}` }));
    setChildren(statusBox, parts);
  }

  async function load() {
    try {
      apply(await get('/v1/proxy-jobs'));
    } catch {
      // ältere Dienste ohne die Funktion: Karte bleibt leer
    }
  }

  load();
  return {
    el,
    update(status) {
      if (!view?.available || !status?.proxyJobs) return;
      view.status = status.proxyJobs;
      renderStatus(status.proxyJobs);
    },
    destroy() { destroyed = true; },
  };
}
