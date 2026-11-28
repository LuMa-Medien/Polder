// Reiter im Bereich „Dateien“: Meine Dateien · Für mich freigegeben · Workspaces · Papierkorb.

import { h } from '../dom.js';
import { t } from '../i18n.js';
import { filesRoute, routeToUrl, workspacesRoute } from '../routes.js';

/** @param {'folder'|'shared'|'workspaces'|'trash'|null} active */
export function filesTabs(ctx, active) {
  return h('nav', { class: 'files-tabs', 'aria-label': t('files.tabs.aria') },
    ...[
      [t('files.tabs.mine'), filesRoute(null), active === 'folder'],
      [t('files.tabs.shared'), '/dateien/freigaben', active === 'shared'],
      [t('files.tabs.workspaces'), workspacesRoute(), active === 'workspaces'],
      [t('files.tabs.trash'), '/dateien/papierkorb', active === 'trash'],
    ].map(([label, to, on]) => h('a', { class: `files-tab${on ? ' active' : ''}`, href: routeToUrl(to), 'aria-current': on ? 'page' : null, onclick: (e) => { e.preventDefault(); ctx.navigate(to); } }, label)));
}
