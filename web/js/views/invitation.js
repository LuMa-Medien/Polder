// Einladungsseite #/einladung/<token>: Link aus der E-Mail. Nach der Anmeldung wird die Einladung
// angenommen (POST /invitations/accept-token) und der geteilte Ordner geöffnet. Das Token gilt
// einmal – deshalb merkt sich die Seite das laufende Annehmen je Token und ersetzt danach die
// Adresse, damit das Token nicht in der Adresszeile oder im Verlauf bleibt.

import { ApiError } from '../api.js';
import { replaceChildren } from '../dialogs.js';
import { h, icon, toast } from '../dom.js';
import { t } from '../i18n.js';
import { acceptToken } from '../filesapi.js';
import { filesRoute } from '../routes.js';

const running = new Map(); // Token → Promise<FileNode>

export function invitationView(ctx, { token }) {
  const card = h('div', { class: 'login-card invite-card' });
  const el = h('section', { class: 'view invite' }, h('div', { class: 'invite-wrap' }, card));
  let destroyed = false;

  function showWorking() {
    replaceChildren(card, h('div', { class: 'spinner' }), h('h1', null, t('files.inv.working')), h('p', { class: 'login-sub' }, t('files.inv.moment')));
  }

  function showError(e) {
    const gone = e instanceof ApiError && [404, 410, 422].includes(e.status);
    replaceChildren(card, icon('warning', 'login-state-icon'),
      h('h1', null, gone ? t('files.inv.invalid') : t('files.inv.failed')),
      h('p', { class: 'login-sub' }, gone ? t('files.inv.gone') : (e?.message || t('files.inv.accept_failed'))),
      h('div', { class: 'card-actions' },
        !gone ? h('button', { type: 'button', class: 'btn', onclick: start }, t('files.inv.retry')) : null,
        h('button', { type: 'button', class: 'btn btn-tonal', onclick: () => ctx.navigate('/dateien/freigaben', { replace: true }) }, t('files.inv.to_shared'))));
  }

  function start() {
    showWorking();
    let p = running.get(token);
    if (!p) {
      p = acceptToken(token);
      running.set(token, p);
      p.catch(() => running.delete(token));
    }
    p.then((node) => {
      ctx.invites?.refresh();
      if (destroyed) return;
      toast(t('files.inv.accepted', { name: node.name }));
      ctx.navigate(filesRoute(node.id), { replace: true });
      setTimeout(() => running.delete(token), 5000);
    }, (e) => {
      if (!destroyed) showError(e);
    });
  }

  start();
  return { el, destroy() { destroyed = true; } };
}
