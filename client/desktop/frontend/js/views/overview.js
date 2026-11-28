// Übersicht: Kopplung, Zustand, Backup-Fortschritt, letzte/nächste Sicherung, Hinweise.

import { ApiError, ServiceUnavailable, call, errorText, native, post } from '../api.js';
import { confirmDialog, h, icon, toast } from '../dom.js';
import { copyText } from '../dialogs.js';
import { countdown, describeProgress, describeRestoreProgress, parseTime } from '../format.js';
import * as model from '../overview-model.js';
import { t } from '../i18n/index.js';
import { banner, button, busy, card, pageBody, pageHeader, progressBar, setChildren, spinner, statTile } from '../ui.js';

const FDA_KEY = 'polder.fdaDismissed';

function readFlag(key) {
  try {
    return localStorage.getItem(key) === '1';
  } catch {
    return false;
  }
}
function writeFlag(key) {
  try {
    localStorage.setItem(key, '1');
  } catch {
    // ohne Speicher erscheint der Hinweis eben wieder
  }
}

export function overviewView(ctx) {
  const header = pageHeader(t('ov.title'), '');
  const content = h('div', { class: 'stack' });
  const el = h('div', { class: 'view' }, header, pageBody(content));

  let mode = null; // 'pair' | 'paired'
  let paired = null;
  let pairing = null;

  function update(state) {
    const st = state.status ? parseStatus(state.status) : null;
    if (!st) return;
    header.setSub(st.paired ? [st.deviceName, st.userEmail].filter(Boolean).join(' · ') : t('ov.pairDevice'));
    const want = st.paired ? 'paired' : 'pair';
    if (want !== mode) {
      pairing?.destroy();
      pairing = null;
      mode = want;
      if (want === 'pair') {
        pairing = pairingCard(ctx, st);
        setChildren(content, pairing.el);
        paired = null;
      } else {
        paired = pairedSection(ctx, header);
        setChildren(content, paired.el);
      }
    }
    if (mode === 'pair') pairing.update(st);
    else paired.update(st);
  }

  update(ctx.getState());
  return { el, update, destroy: () => { pairing?.destroy(); paired?.destroy?.(); } };
}

function parseStatus(raw) {
  return typeof raw === 'string' ? JSON.parse(raw) : raw;
}

// --- Kopplung -------------------------------------------------------------------------------------

function pairingCard(ctx, initial) {
  const wrap = h('div', { class: 'stack' });
  let pair = null; // letzter PairingStatus
  let timer = null;
  let tick = null;
  let destroyed = false;
  let starting = false;

  const serverInput = h('input', { type: 'url', class: 'field-input', maxlength: '200', placeholder: t('ov.serverPlaceholder'), 'aria-label': t('ov.serverLabel'), autocomplete: 'url', spellcheck: 'false', value: initial?.serverUrl || '' });
  const nameInput = h('input', { type: 'text', class: 'field-input', maxlength: '80', placeholder: t('ov.namePlaceholder'), 'aria-label': t('ov.nameLabel'), autocomplete: 'off', spellcheck: 'false' });

  async function loadExisting() {
    try {
      pair = await call('GET', '/v1/pair');
    } catch (e) {
      if (e instanceof ServiceUnavailable) return;
      pair = null;
    }
    if (destroyed) return;
    render();
    if (pair?.state === 'pending') schedule();
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(poll, 3000);
  }

  async function poll() {
    if (destroyed) return;
    try {
      pair = await call('GET', '/v1/pair');
    } catch (e) {
      if (e instanceof ServiceUnavailable) return;
      pair = { state: 'error', error: errorText(e) };
    }
    if (destroyed) return;
    if (pair.state === 'approved') {
      toast(t('ov.paired'));
      render();
      // Der Dienst meldet „gekoppelt“ ggf. erst Sekunden später: bis dahin nachfragen
      for (let i = 0; i < 8 && !destroyed; i++) {
        await ctx.refresh();
        if (ctx.getStatus()?.paired) return;
        await new Promise((r) => setTimeout(r, 1000));
      }
      pair = null;
      render();
      return;
    }
    render();
    if (pair.state === 'pending') schedule();
  }

  async function start(force = false) {
    if (starting) return;
    starting = true;
    try {
      const name = nameInput.value.trim();
      const serverUrl = serverInput.value.trim();
      if (!serverUrl) {
        toast(t('ov.enterServer'), { error: true });
        serverInput.focus();
        return;
      }
      pair = await post('/v1/pair', { serverUrl, ...(name ? { name } : {}), ...(force ? { force: true } : {}) });
      render();
      schedule();
      if (pair?.url) native.openUrl(pair.url).catch(() => {});
    } catch (e) {
      if (e instanceof ApiError && e.code === 'already_paired') {
        if (await confirmDialog({ title: t('ov.repair.title'), text: t('ov.repair.text'), confirm: t('ov.repair.confirm') })) return start(true);
      } else {
        toast(errorText(e), { error: true });
      }
    } finally {
      starting = false;
    }
  }

  async function cancel() {
    try {
      await call('DELETE', '/v1/pair');
    } catch (e) {
      toast(errorText(e), { error: true });
    }
    pair = null;
    render();
  }

  function codeBlock() {
    const left = h('span', { class: 'pair-left' });
    const refresh = () => {
      const t = parseTime(pair.expiresAt);
      left.textContent = t ? t('ov.validFor', { time: countdown(pair.expiresAt) }) : '';
    };
    refresh();
    clearInterval(tick);
    tick = setInterval(refresh, 1000);
    return h('div', { class: 'pair-box' },
      h('div', { class: 'pair-label' }, t('ov.yourCode')),
      h('div', { class: 'pair-code', 'aria-live': 'polite' }, pair.code),
      left,
      h('div', { class: 'card-actions center' },
        button(t('ov.openLink'), { iconName: 'openNew', onclick: () => native.openUrl(pair.url).catch((e) => toast(errorText(e), { error: true })) }),
        button(t('ov.copyCode'), { kind: 'tonal', iconName: 'copy', onclick: async () => toast((await copyText(pair.code)) ? t('ov.codeCopied') : t('common.copyFailed'), { timeout: 2500 }) }),
        button(t('common.cancel'), { kind: 'text', onclick: cancel })),
      h('ol', { class: 'steps' },
        h('li', null, t('ov.step1')),
        h('li', null, t('ov.step2')),
        h('li', null, t('ov.step3'))),
      h('p', { class: 'card-note' }, t('ov.linkIs'), h('span', { class: 'mono' }, pair.url)));
  }

  function render() {
    clearInterval(tick);
    const st = ctx.getStatus() || initial;
    const parts = [];
    if (st?.revoked) {
      parts.push(banner({ tone: 'warn', title: t('ov.revoked.title'), text: t('ov.revoked.text') }));
    }
    if (pair?.state === 'pending') {
      parts.push(card(null, codeBlock()));
    } else if (pair?.state === 'approved') {
      parts.push(card(null, spinner(t('ov.pairing'))));
    } else {
      const msg = pair?.state === 'expired'
        ? banner({ tone: 'warn', title: t('ov.expired.title'), text: t('ov.expired.text') })
        : pair?.state === 'error'
          ? banner({ tone: 'bad', title: t('ov.pairFailed'), text: pair.error || t('ov.unknownError') })
          : null;
      parts.push(card(null,
        h('div', { class: 'welcome' },
          h('img', { src: 'img/logo.svg', alt: '', class: 'welcome-logo' }),
          h('h2', null, t('ov.welcome')),
          h('p', { class: 'lead' }, t('ov.welcome.lead'))),
        msg,
        h('label', { class: 'field pair-name' }, h('span', { class: 'field-label' }, t('ov.serverLabel')), serverInput),
        h('label', { class: 'field pair-name' }, h('span', { class: 'field-label' }, t('ov.deviceNameOpt')), nameInput),
        h('div', { class: 'card-actions center' }, button(t('ov.pairDevice'), { iconName: 'link', onclick: () => start(false) }))));
    }
    setChildren(wrap, parts);
  }

  render();
  loadExisting();

  return {
    el: wrap,
    update: (st) => { initial = st; },
    destroy: () => { destroyed = true; clearTimeout(timer); clearInterval(tick); },
  };
}

// --- gekoppelt --------------------------------------------------------------------------------------

function pairedSection(ctx) {
  const heroIcon = h('div', { class: 'hero-icon' });
  const heroTitle = h('div', { class: 'hero-title' });
  const heroSub = h('div', { class: 'hero-sub' });
  const pill = h('span', { class: 'pill' });
  const actions = h('div', { class: 'hero-actions' });
  const heroCard = h('section', { class: 'card hero' }, heroIcon, h('div', { class: 'hero-text' }, heroTitle, heroSub, h('div', { class: 'hero-pill' }, pill)), actions);

  const backupBar = progressBar(null);
  const backupText = h('div', { class: 'prog-text' });
  const backupFile = h('div', { class: 'prog-file mono' });
  const backupCard = h('section', { class: 'card hidden' }, h('h2', { class: 'card-title' }, t('ov.backupProgress')), backupBar, backupText, backupFile);

  const restoreBar = progressBar(null);
  const restoreText = h('div', { class: 'prog-text' });
  const restoreCard = h('section', { class: 'card hidden' },
    h('div', { class: 'card-head' }, h('h2', { class: 'card-title' }, t('ov.restoreRunning')), button(t('ov.show'), { kind: 'text', small: true, onclick: () => ctx.navigate('restore') })),
    restoreBar, restoreText);

  const tLast = statTile(t('ov.lastBackup'), '–');
  const tNext = statTile(t('ov.nextBackup'), '–');
  const tServer = statTile(t('ov.polder'), '–');
  const tService = statTile(t('ov.service'), '–');
  const stats = h('div', { class: 'stats' }, tLast, tNext, tServer, tService);

  const hintsEl = h('div', { class: 'stack tight' });
  let hintsKey = '';

  const syncLine = h('span', { class: 'sync-line' });
  const syncCard = h('section', { class: 'card row-card' },
    icon('sync', 'row-icon'),
    h('div', { class: 'row-text' }, h('div', { class: 'row-title' }, t('ov.syncFolders')), syncLine),
    button(t('ov.open'), { kind: 'tonal', small: true, onclick: () => ctx.navigate('sync') }));

  const webLink = button(t('ov.openWeb'), { kind: 'text', iconName: 'openNew', onclick: () => {
    const url = ctx.getStatus()?.serverUrl;
    if (url) native.openUrl(url).catch((e) => toast(errorText(e), { error: true }));
  } });

  const el = h('div', { class: 'stack' }, heroCard, backupCard, restoreCard, hintsEl, stats, syncCard, h('div', { class: 'foot-actions' }, webLink));

  let lastActionsKey = '';

  async function startBackup(btn) {
    await busy(btn, async () => {
      try {
        await post('/v1/backup/now');
        toast(t('ov.backupStarted'));
      } catch (e) {
        if (e instanceof ApiError && e.code === 'backup_running') toast(t('ov.alreadyRunning'));
        else toast(errorText(e), { error: true });
      }
    });
  }

  async function cancelBackup(btn) {
    if (!(await confirmDialog({ title: t('ov.cancel.title'), text: t('ov.cancel.text'), confirm: t('ov.cancel.confirm'), cancel: t('ov.cancel.keep'), danger: true }))) return;
    await busy(btn, async () => {
      try {
        await post('/v1/backup/cancel');
        toast(t('ov.cancelling'));
      } catch (e) {
        if (e instanceof ApiError && e.code === 'not_running') toast(t('ov.notRunning'));
        else toast(errorText(e), { error: true });
      }
    });
  }

  function update(st) {
    const now = Date.now();
    const hr = model.hero(st, now);
    heroIcon.className = `hero-icon ${hr.tone}`;
    setChildren(heroIcon, icon(hr.icon));
    heroTitle.textContent = hr.title;
    heroSub.textContent = hr.sub;
    pill.className = `pill ${st.online ? 'ok' : 'offline'}`;
    pill.textContent = st.online ? t('ov.online') : t('ov.offline');

    const running = st.state === 'backing_up' || st.backup?.running;
    const key = running ? 'cancel' : 'start';
    if (key !== lastActionsKey) {
      lastActionsKey = key;
      if (running) {
        const b = button(t('ov.cancelBtn'), { kind: 'tonal', iconName: 'close', onclick: (e) => cancelBackup(e.currentTarget) });
        setChildren(actions, b);
      } else {
        const b = button(t('ov.backupNow'), { iconName: 'upload', onclick: (e) => startBackup(e.currentTarget) });
        setChildren(actions, b);
      }
    }

    // Fortschritt der Sicherung
    const showBackup = running;
    backupCard.classList.toggle('hidden', !showBackup);
    if (showBackup) {
      const d = describeProgress(st.backup?.progress);
      backupBar.set(d.percent);
      backupText.textContent = d.text || t('ov.preparingBackup');
      backupFile.textContent = st.backup?.progress?.currentFile || '';
      backupFile.classList.toggle('hidden', !st.backup?.progress?.currentFile);
    }

    const rr = model.runningRestore(st);
    restoreCard.classList.toggle('hidden', !rr);
    if (rr) {
      const d = describeRestoreProgress(rr.progress);
      restoreBar.set(d.percent);
      restoreText.textContent = d.text || t('ov.preparing');
    }

    const last = model.lastBackup(st, now);
    tLast.set(last.main, last.sub, last.tone === 'bad' ? 'bad' : last.tone === 'ok' ? 'ok' : '');
    const next = model.nextBackup(st, now);
    tNext.set(next.main, next.sub);
    let host = st.serverUrl || '';
    try {
      host = new URL(st.serverUrl).host;
    } catch {
      // unverändert anzeigen
    }
    tServer.set(st.online ? t('ov.connected') : t('ov.offline'), host, st.online ? 'ok' : 'bad');
    tService.set(st.agentVersion || '–', st.restic?.version ? `restic ${st.restic.version}` : st.restic?.error ? t('ov.resticMissing') : '');

    // Hinweise nur neu aufbauen, wenn sich etwas ändert
    const hs = model.hints(st, { fdaDismissed: readFlag(FDA_KEY) });
    const k = JSON.stringify(hs.map((x) => [x.id, x.text]));
    if (k !== hintsKey) {
      hintsKey = k;
      setChildren(hintsEl, hs.map((x) => banner({ tone: x.tone, title: x.title, text: x.text, actions: x.actions.map((a) => hintAction(a, ctx, () => { hintsKey = ''; update(ctx.getStatus() || st); })) })));
    }

    const sync = model.syncSummary(st);
    syncLine.textContent = sync.text;
    syncLine.className = `sync-line ${sync.tone}`;
  }

  return { el, update };
}

function hintAction(id, ctx, redraw) {
  switch (id) {
    case 'web-password':
      return button(t('ov.setInWeb'), { small: true, iconName: 'openNew', onclick: () => {
        const base = ctx.getStatus()?.serverUrl;
        if (base) native.openUrl(`${base.replace(/\/+$/, '')}/#/einstellungen`).catch((e) => toast(errorText(e), { error: true }));
      } });
    case 'fda':
      return button(t('ov.openSysSettings'), { small: true, iconName: 'settings', onclick: () => native.openFullDiskAccess().catch((e) => toast(errorText(e), { error: true })) });
    case 'fda-dismiss':
      return button(t('ov.done'), { small: true, kind: 'text', onclick: () => { writeFlag(FDA_KEY); redraw(); } });
    default:
      return h('span');
  }
}

