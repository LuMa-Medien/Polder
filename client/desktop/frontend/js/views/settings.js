// Einstellungen: Server-Einstellungen (nur Anzeige), 360°-Videos vorbereiten, lokale Optionen, Protokoll, Version.

import { ApiError, ServiceUnavailable, errorText, get, native, post } from '../api.js';
import { confirmDialog, h, toast } from '../dom.js';
import { copyText, openModal } from '../dialogs.js';
import { PLATFORM_NAMES, describeInterval, describeLimit, formatDate, formatDateTime, plural } from '../format.js';
import { describeRetention, oldestRestorable, retentionLabel } from '../history-model.js';
import { badge, banner, button, card, kv, pageBody, pageHeader, setChildren, spinner } from '../ui.js';
import { proxyVideosCard } from './proxy-videos.js';
import { LANGUAGES, locale, t } from '../i18n/index.js';
import { select } from '../ui.js';

/** Zeitfenster „01:00–06:00“ oder „jederzeit“. */
function windowText(w) {
  return w && w.from && w.to ? t('set.window', { from: w.from, to: w.to }) : t('set.anytime');
}

function retentionText(r) {
  if (!r) return '–';
  const parts = [t('set.ret.within', { n: r.keepWithinDays })];
  if (r.dailyDays) parts.push(t('set.ret.daily', { n: r.dailyDays }));
  if (r.weeklyDays) parts.push(t('set.ret.weekly', { n: r.weeklyDays }));
  if (r.monthlyDays) parts.push(t('set.ret.monthly', { n: r.monthlyDays }));
  return parts.join(', ');
}

export function settingsView(ctx) {
  const header = pageHeader(t('set.title'), '');
  const serverCard = h('div', { class: 'stack' }, spinner(t('set.loading')));
  const localCard = h('div', { class: 'stack' });
  const infoCard = h('div', { class: 'stack' });
  const proxy = proxyVideosCard({ openWeb: () => openWeb() });
  const el = h('div', { class: 'view' }, header, pageBody(serverCard, proxy.el, localCard, infoCard));
  let destroyed = false;
  let webUrl = '';

  // ---------- Server-Einstellungen (nur lesen)
  async function loadServer() {
    try {
      const res = await get('/v1/settings');
      if (destroyed) return;
      webUrl = res.webUrl || '';
      header.setSub(res.device?.name || '');
      renderServer(res);
    } catch (e) {
      if (destroyed || e instanceof ServiceUnavailable) return;
      const notPaired = e instanceof ApiError && e.code === 'not_paired';
      setChildren(serverCard, card(t('set.backupSettings'),
        notPaired ? h('p', { class: 'muted' }, t('set.notPaired'))
          : banner({ tone: 'bad', title: t('set.loadFailed'), text: errorText(e), actions: [button(t('common.retry'), { small: true, onclick: loadServer })] })));
    }
  }

  function renderServer(res) {
    const s = res.settings || {};
    const d = res.device || {};
    const rows = [
      kv(t('set.device'), d.name || '–'),
      kv(t('set.backup'), s.paused ? badge(t('set.paused'), 'warn') : badge(t('set.active'), 'ok')),
      kv(t('set.interval'), describeInterval(s.intervalHours)),
      kv(t('set.timeWindow'), windowText(s.window)),
      kv(t('set.onlyAC'), s.onlyOnAC ? t('common.yes') : t('common.no')),
      kv(t('set.upLimit'), describeLimit(s.uploadLimitKBps)),
      kv(t('set.downLimit'), describeLimit(s.downloadLimitKBps)),
      kv(t('set.scope'), s.scope === 'folders' ? t('set.scope.folders') : t('set.scope.all')),
    ];
    if (s.includePaths?.length) rows.push(kv(s.scope === 'folders' ? t('set.folders') : t('set.extraPaths'), pathList(s.includePaths)));
    if (s.excludePatterns?.length) rows.push(kv(t('set.extraExcludes'), pathList(s.excludePatterns)));
    if (s.excludeLargerThanMB) rows.push(kv(t('set.largerThan'), t('set.excludeMB', { n: s.excludeLargerThanMB.toLocaleString(locale()) })));
    if (d.kind === 'server') rows.push(kv(t('set.dbDumps'), (s.databases ? s.databases.enabled : s.databaseDumps) ? t('common.yes') : t('common.no')));
    rows.push(kv(t('set.retention'), `${retentionLabel(s.retention) || '–'} (${retentionText(s.retention)})`));
    rows.push(kv(t('set.syncFolders'), plural((s.syncFolders || []).length, 'unit.folder')));
    rows.push(kv(t('set.password'), res.passwordSet ? badge(t('set.password.set'), 'ok') : badge(t('set.password.unset'), 'warn')));
    setChildren(serverCard, card(t('set.backupSettings'),
      h('p', { class: 'card-note flush' }, t('set.webNote')),
      h('div', { class: 'kvs' }, rows),
      h('div', { class: 'card-actions' }, button(t('set.editWeb'), { iconName: 'openNew', onclick: openWeb }))),
    historyCard(s, d));
  }

  /** Versionen & Historie: wie lange jeder Stand wiederherstellbar ist (Einstellung im Web). */
  function historyCard(s, d) {
    const o = oldestRestorable({ retention: s.retention, oldestSnapshotAt: d.backup?.oldestSnapshotAt, lastSnapshotAt: d.backup?.lastSuccessAt });
    // ältere Server liefern oldestSnapshotAt nicht: dann ohne Datum
    const oldest = o.at !== null ? formatDate(o.at) : d.backup?.snapshotCount ? '–' : t('set.noBackupYet');
    return card(t('set.history'),
      h('p', { class: 'card-note flush' }, t('set.history.note')),
      h('div', { class: 'kvs' },
        kv(t('set.restorable'), retentionLabel(s.retention) || '–'),
        kv(t('set.rule'), describeRetention(s.retention) || '–'),
        kv(t('set.cadence'), describeInterval(s.intervalHours)),
        kv(t('set.oldest'), oldest)),
      o.pending ? h('p', { class: 'card-note' }, t('set.pending')) : null,
      h('div', { class: 'card-actions' }, button(t('set.changeWeb'), { kind: 'tonal', iconName: 'openNew', onclick: openWeb })));
  }

  function pathList(list) {
    return h('div', { class: 'path-list' }, list.slice(0, 8).map((p) => h('div', { class: 'mono' }, p)), list.length > 8 ? h('div', { class: 'muted' }, t('set.andMore', { n: list.length - 8 })) : null);
  }

  function openWeb() {
    const url = webUrl || ctx.getStatus()?.serverUrl;
    if (!url) return toast(t('set.noWebUrl'), { error: true });
    native.openUrl(url).catch((e) => toast(errorText(e), { error: true }));
  }

  // ---------- Lokale Optionen
  async function renderLocal() {
    const info = ctx.info;
    const platformName = PLATFORM_NAMES[info.platform] || info.platform;
    const autostartLabel = info.platform === 'windows' ? t('set.autostart.windows') : t('set.autostart.signin');
    const check = h('input', { type: 'checkbox', 'aria-label': autostartLabel, disabled: true });
    const autoNote = h('span', { class: 'field-hint' }, info.tray ? t('set.autostart.noteTray') : t('set.autostart.note'));
    check.addEventListener('change', async () => {
      check.disabled = true;
      try {
        await native.setAutostart(check.checked);
        toast(check.checked ? t('set.autostart.on') : t('set.autostart.off'), { timeout: 2500 });
      } catch (e) {
        check.checked = !check.checked;
        toast(errorText(e), { error: true });
      }
      check.disabled = false;
    });
    native.getAutostart().then((on) => { check.checked = !!on; check.disabled = false; }).catch(() => { autoNote.textContent = t('set.autostart.unreadable'); });

    // Sprache der App: System | English | Deutsch (Auswahl wird in der Konfiguration der Oberfläche gespeichert)
    const langNames = { en: 'English', de: 'Deutsch' };
    const langSelect = select([{ value: 'system', label: t('lang.system') }, ...LANGUAGES.map((l) => ({ value: l, label: langNames[l] }))], 'system', async (v) => {
      try {
        await native.setLanguage(v);
        window.location.reload();
      } catch (e) {
        toast(errorText(e), { error: true });
      }
    });
    native.getLanguage().then((l) => { langSelect.value = l?.preference || 'system'; }).catch(() => {});

    const parts = [
      card(t('lang.title'),
        h('label', { class: 'field' }, h('span', { class: 'field-label' }, t('lang.label')), langSelect),
        h('p', { class: 'card-note' }, t('lang.hint'))),
      card(t('set.thisApp'),
        h('label', { class: 'check-row' }, check, h('span', null, h('strong', null, autostartLabel), h('br'), autoNote)),
        h('p', { class: 'card-note' }, info.tray ? t('set.closeTray') : t('set.closeNoTray'))),
    ];
    if (info.platform === 'macos') {
      parts.push(card(t('set.fda.title'),
        h('p', { class: 'lead' }, t('set.fda.lead')),
        h('ol', { class: 'steps' },
          h('li', null, t('set.fda.step1')),
          h('li', null, t('set.fda.step2')),
          h('li', null, t('set.fda.step3'))),
        h('div', { class: 'card-actions' },
          button(t('set.openSystemSettings'), { iconName: 'settings', onclick: () => native.openFullDiskAccess().catch((e) => toast(errorText(e), { error: true })) }),
          button(t('set.copyPath'), { kind: 'tonal', iconName: 'copy', onclick: async () => toast((await copyText('/Library/Application Support/Polder Agent/polder-agent')) ? t('set.pathCopied') : t('common.copyFailed'), { timeout: 2500 }) }))));
    }
    parts.push(card(t('set.logPairing'),
      h('div', { class: 'card-actions flush' },
        button(t('set.showLog'), { kind: 'tonal', iconName: 'article', onclick: showLog }),
        button(t('set.repair'), { kind: 'text', iconName: 'link', onclick: repair }))));
    setChildren(localCard, parts);
    void platformName;
  }

  async function repair() {
    const ok = await confirmDialog({ title: t('set.repair.title'), text: t('set.repair.text'), confirm: t('set.repair.confirm') });
    if (!ok) return;
    try {
      const p = await post('/v1/pair', { force: true });
      ctx.navigate('overview');
      if (p?.url) native.openUrl(p.url).catch(() => {});
    } catch (e) {
      toast(errorText(e), { error: true });
    }
  }

  // ---------- Protokoll
  function showLog() {
    const pre = h('pre', { class: 'log mono', tabindex: '0', 'aria-label': t('set.log.aria') }, t('common.loading'));
    const copyBtn = h('button', { type: 'button', class: 'dlg-btn', onclick: async () => toast((await copyText(pre.textContent)) ? t('set.log.copied') : t('common.copyFailed'), { timeout: 2500 }) }, t('common.copy'));
    const reload = h('button', { type: 'button', class: 'dlg-btn', onclick: load }, t('set.log.reload'));
    const close = h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.close'));
    const m = openModal({ title: t('set.log.title'), content: pre, wide: true, actions: [reload, copyBtn, close] });
    m.el.classList.add('dlg-log');
    async function load() {
      try {
        const res = await get('/v1/logs?lines=400');
        pre.textContent = (res.lines || []).join('\n') || t('common.empty');
        pre.scrollTop = pre.scrollHeight;
      } catch (e) {
        pre.textContent = errorText(e);
      }
    }
    load();
  }

  // ---------- Version und Dienst
  let infoKey = '';
  function renderInfo(st) {
    const key = JSON.stringify([st?.agentVersion, st?.restic, st?.serverUrl, st?.userEmail, st?.platform, st?.lastContactAt]);
    if (key === infoKey) return; // nicht bei jeder Statusmeldung neu aufbauen
    infoKey = key;
    const info = ctx.info;
    const rows = [
      kv(t('set.gui'), info.guiVersion),
      kv(t('set.service'), st?.agentVersion || '–'),
      kv('restic', st?.restic?.version ? `${st.restic.version}` : st?.restic?.error ? t('set.notFound') : '–'),
      kv(t('set.server'), st?.serverUrl || '–'),
      kv(t('set.account'), st?.userEmail || '–'),
      kv(t('set.os'), PLATFORM_NAMES[st?.platform || info.platform] || '–'),
      kv(t('set.localApi'), info.addr),
      kv(t('set.lastContact'), st?.lastContactAt ? formatDateTime(st.lastContactAt) : '–'),
    ];
    setChildren(infoCard, card(t('set.versionService'), h('div', { class: 'kvs' }, rows)));
  }

  function update() {
    renderInfo(ctx.getStatus());
    proxy.update(ctx.getStatus());
  }

  renderLocal();
  update();
  loadServer();
  return { el, update, destroy: () => { destroyed = true; proxy.destroy(); } };
}

