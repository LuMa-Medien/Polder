// Hinweis auf eine neuere Polder-Version für Administratoren (GET /admin/update, täglich vom Server geprüft).
// Es wird nichts automatisch aktualisiert: Der Hinweis nennt die Version, die Versionshinweise und den Befehl.

import { copyText, openModal, closeAction } from './dialogs.js';
import { h, icon, toast } from './dom.js';
import { t } from './i18n.js';

/** Aus der Antwort von GET /admin/update: null oder { version, installed, url, command } (getestet). */
export function updateHint(status) {
  if (!status || status.enabled === false || status.updateAvailable !== true) return null;
  const version = typeof status.latest?.version === 'string' ? status.latest.version : null;
  if (!version) return null;
  const url = typeof status.latest?.url === 'string' && /^https:\/\//.test(status.latest.url) ? status.latest.url : null;
  return { version, installed: status.installed || null, url, command: status.command || 'polder-update' };
}

/** Dialog mit Version, Link zu den Versionshinweisen und dem Update-Befehl. */
export function showUpdateDialog(hint) {
  let modal = null;
  const copy = h('button', { type: 'button', class: 'btn btn-text btn-small', title: t('admin.settings.copy_command'),
    onclick: async () => toast((await copyText(hint.command)) ? t('admin.settings.command_copied') : t('admin.settings.copy_failed')) }, h('code', null, hint.command));
  modal = openModal({
    title: t('shell.update.title', { version: hint.version }),
    content: [
      h('p', null, t('shell.update.installed', { installed: hint.installed || '–', version: hint.version })),
      hint.url ? h('p', null, h('a', { href: hint.url, target: '_blank', rel: 'noopener noreferrer' }, t('shell.update.notes'))) : null,
      h('p', null, t('shell.update.how')),
      h('div', { class: 'kv' }, h('span', null, t('shell.update.command')), copy),
      h('p', { class: 'field-hint' }, t('shell.update.hint')),
    ],
    actions: closeAction(() => modal),
  });
  return modal;
}

/** Kleiner Hinweis in der Seitenleiste; null, wenn es nichts zu melden gibt. */
export function updateChip(status) {
  const hint = updateHint(status);
  if (!hint) return null;
  return h('button', { type: 'button', class: 'update-chip', title: t('shell.update.title', { version: hint.version }), onclick: () => showUpdateDialog(hint) },
    icon('info'), h('span', null, t('shell.update.chip', { version: hint.version })));
}
