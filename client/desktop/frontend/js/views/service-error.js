// Fehlerseite: Dienst nicht erreichbar bzw. Token nicht lesbar – mit klaren Hinweisen.

import { native } from '../api.js';
import { h, icon, toast } from '../dom.js';
import { copyText } from '../dialogs.js';
import { button } from '../ui.js';
import { t } from '../i18n/index.js';

/** Titel und Erklärung je Art des Problems. */
export function describeUnavailable(u, platform) {
  const where = { windows: 'Windows', macos: 'macOS', linux: 'Linux' }[platform] || '';
  switch (u?.kind) {
    case 'no_token':
      return {
        title: t('svc.noToken.title'),
        text: t('svc.noToken.text'),
        steps: [
          t('svc.noToken.step1'),
          t('svc.noToken.step2', { where: where ? t('svc.noToken.where', { os: where }) : '' }),
        ],
        showInstall: true,
      };
    case 'token_denied':
      return {
        title: t('svc.denied.title'),
        text: t('svc.denied.text'),
        steps: [t('svc.denied.step')],
        showInstall: true,
      };
    case 'rejected':
      return {
        title: t('svc.rejected.title'),
        text: t('svc.rejected.text'),
        steps: [t('svc.rejected.step')],
        showService: true,
      };
    default:
      return {
        title: t('svc.down.title'),
        text: t('svc.down.text'),
        steps: [t('svc.down.step1'), t('svc.down.step2')],
        showService: true,
      };
  }
}

function command(text) {
  return h('div', { class: 'cmd-row' },
    h('code', { class: 'cmd' }, text),
    h('button', { type: 'button', class: 'icon-btn', title: t('common.copy'), 'aria-label': t('svc.copyCmd'), onclick: async () => toast((await copyText(text)) ? t('common.copied') : t('common.copyFailed'), { timeout: 2000 }) }, icon('copy')));
}

export function serviceErrorView(ctx, unavailable) {
  const info = ctx.info;
  const d = describeUnavailable(unavailable, info.platform);
  const hints = [];
  if (d.showService) {
    const how = info.platform === 'windows' ? t('svc.how.windows') : info.platform === 'macos' ? t('svc.how.macos') : t('svc.how.linux');
    hints.push(h('p', null, how), command(info.serviceHint));
  }
  if (d.showInstall) hints.push(command(info.installHint));

  const retry = button(t('common.retry'), { iconName: 'refresh', onclick: async (e) => {
    e.currentTarget.disabled = true;
    try { await ctx.refresh(); } finally { e.currentTarget.disabled = false; }
  } });

  const el = h('div', { class: 'view' },
    h('div', { class: 'error-page' },
      icon('cloudOff', 'error-icon'),
      h('h1', null, d.title),
      h('p', { class: 'lead' }, d.text),
      h('ol', { class: 'steps' }, d.steps.map((s) => h('li', null, s))),
      hints.length ? h('div', { class: 'hints' }, hints) : null,
      h('div', { class: 'card-actions center' }, retry),
      h('p', { class: 'card-note' }, t('svc.autoRetry')),
      h('details', { class: 'tech' },
        h('summary', null, t('svc.tech')),
        h('dl', null,
          h('dt', null, t('svc.tech.message')), h('dd', { class: 'mono' }, unavailable?.detail || unavailable?.message || '–'),
          h('dt', null, t('svc.tech.interface')), h('dd', { class: 'mono' }, `http://${unavailable?.addr || '127.0.0.1:47613'}/v1/`),
          h('dt', null, t('svc.tech.tokenFile')), h('dd', { class: 'mono' }, unavailable?.tokenPath || '–'),
          h('dt', null, t('svc.tech.gui')), h('dd', { class: 'mono' }, `${info.guiVersion} · ${info.exe}`),
          h('dt', null, t('svc.tech.guiLog')), h('dd', { class: 'mono' }, info.logPath)))));
  void native;
  return { el, update() {}, destroy() {} };
}
