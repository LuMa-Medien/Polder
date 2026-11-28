// Hinweisseite für einen Bereich, dessen Modul auf dieser Instanz nicht aktiviert ist (Direktaufruf einer Adresse).

import { t } from '../i18n.js';
import { h, icon } from '../dom.js';
import { needsLabel } from '../modules.js';

/**
 * @param {any} ctx
 * @param {{needs: string[], area?: string}} n Module, von denen eines für die Seite aktiv sein muss
 */
export function moduleDisabledView(ctx, n) {
  const label = needsLabel(n.needs);
  const admin = !!ctx.session.user?.isAdmin;
  const actions = h('div', { class: 'card-actions' },
    h('button', { type: 'button', class: 'btn', onclick: () => ctx.navigate('/') }, icon('back'), h('span', null, t('disabled.home'))),
    admin ? h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.navigate('/admin/modules') }, icon('apps'), h('span', null, t('disabled.manage'))) : null);
  const el = h('section', { class: 'view settings' },
    h('header', { class: 'toolbar' }, h('div', { class: 'tb-titles' }, h('h1', { class: 'tb-title' }, t('disabled.title')))),
    h('div', { class: 'settings-scroll' }, h('div', { class: 'settings-body' },
      h('div', { class: 'card module-off', role: 'status' },
        icon('info', 'module-off-icon'),
        h('h2', { class: 'card-title' }, t('disabled.not_enabled', { area: label })),
        h('p', { class: 'card-note flush' }, admin
          ? t('disabled.admin_hint')
          : t('disabled.user_hint')),
        actions))));
  return { el, destroy() {} };
}
