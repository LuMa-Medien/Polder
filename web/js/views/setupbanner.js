// Hinweis am Gerät, solange die Backup-Einstellungen nicht bestätigt sind (neuer Server): Kurz-Checkliste
// (Zeitfenster, Was wird gesichert, Ausschlüsse, Datenbanken) und die Knöpfe „Sicherung aktivieren“ bzw.
// „Erste Sicherung jetzt starten“ (docs/API.md „Erste Sicherung erst nach Bestätigung“).

import { h, icon } from '../dom.js';
import { setupChecklist } from '../firstbackup.js';
import { t } from '../i18n.js';

/**
 * @param {{ device: object, busy?: boolean, onConfirm: () => void, onStartNow: () => void, onJump: (key: string) => void }} o
 */
export function setupBanner({ device, busy = false, onConfirm, onStartNow, onJump }) {
  const items = setupChecklist(device);
  return h('div', { class: 'warn-box inline setup-box', role: 'alert' }, icon('warning'),
    h('div', { class: 'setup-main' },
      h('strong', null, t('backup.setup.title')),
      h('p', null, t('backup.setup.text')),
      h('ul', { class: 'setup-list' }, items.map((it) => h('li', { class: it.warn ? 'warn' : '' },
        h('button', { type: 'button', class: 'link-btn', onclick: () => onJump(it.key) }, it.title),
        h('span', null, ` – ${it.value}`)))),
      h('p', { class: 'setup-note' }, t('backup.setup.note')),
      h('div', { class: 'setup-actions' },
        h('button', { type: 'button', class: 'btn', disabled: busy, onclick: onConfirm }, icon('cloudDone'), h('span', null, t('backup.setup.confirm'))),
        h('button', { type: 'button', class: 'btn btn-tonal', disabled: busy || !device.online, title: device.online ? '' : t('backup.device.is_offline'), onclick: onStartNow }, h('span', null, t('backup.setup.start_now'))))));
}
