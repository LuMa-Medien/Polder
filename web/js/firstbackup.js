// Erste Sicherung erst nach Bestätigung (docs/API.md „Erste Sicherung erst nach Bestätigung“): neu gekoppelte
// Server sichern erst, wenn die Backup-Einstellungen bestätigt sind (`backupConfirmedAt`). Reine Logik ohne DOM:
// ob ein Gerät wartet und die Kurz-Checkliste aus seinen aktuellen Einstellungen.

import { describeSchedule, withDefaults } from './devsettings.js';
import { formatLimit } from './fmt.js';
import { number, t } from './i18n.js';

/**
 * Wartet das Gerät auf die Bestätigung der Einstellungen? Nur aktive Agents mit `backupConfirmedAt: null`;
 * fehlt das Feld (älterer Server), gilt das Gerät als bestätigt.
 */
export function awaitingConfirmation(device) {
  return !!device && device.type === 'agent' && !device.revokedAt && device.backupConfirmedAt === null;
}

const MODES = { full: 'backup.first.mode_full', structure: 'backup.first.mode_structure', skip: 'backup.first.mode_skip' };

/**
 * Kurz-Checkliste vor der ersten Sicherung: je Punkt der aktuelle Stand und ob er einen Blick verdient
 * (`warn`: Standardwert, der auf einem Server mit Kundenverkehr oft nicht passt).
 *
 * @returns {{ key: 'window'|'scope'|'excludes'|'databases', title: string, value: string, warn: boolean }[]}
 */
export function setupChecklist(device) {
  const s = withDefaults(device?.settings);
  const raw = device?.settings && typeof device.settings === 'object' ? device.settings : {};
  const items = [];

  const upload = formatLimit(s.uploadLimitKBps);
  items.push({
    key: 'window',
    title: t('backup.first.window'),
    value: s.window
      ? t('backup.first.window_set', { from: s.window.from, to: s.window.to, schedule: describeSchedule(s), upload })
      : t('backup.first.window_none', { schedule: describeSchedule(s), upload }),
    warn: !s.window,
  });

  const includes = s.includePaths.length;
  items.push({
    key: 'scope',
    title: t('backup.first.scope'),
    value: s.scope === 'folders'
      ? t('backup.first.scope_folders', { n: includes })
      : t(includes ? 'backup.first.scope_all_extra' : 'backup.first.scope_all', { n: includes }),
    warn: s.scope !== 'folders',
  });

  const parts = [];
  if (s.excludePaths.length) parts.push(t('backup.first.n_folders', { n: s.excludePaths.length }));
  if (s.excludePatterns.length) parts.push(t('backup.first.n_patterns', { n: s.excludePatterns.length }));
  if (s.excludeLargerThanMB > 0) parts.push(t('backup.first.files_over', { n: number(s.excludeLargerThanMB) }));
  items.push({
    key: 'excludes',
    title: t('backup.first.excludes'),
    value: parts.length
      ? t('backup.first.excluded', { list: parts.join(', ') })
      : t('backup.first.excludes_default'),
    warn: parts.length === 0,
  });

  const db = raw.databases && typeof raw.databases === 'object' ? raw.databases : null;
  const enabled = db ? db.enabled !== false : s.databaseDumps;
  const rules = Array.isArray(db?.rules) ? db.rules.length : 0;
  items.push({
    key: 'databases',
    title: t('backup.first.databases'),
    value: enabled
      ? t(rules ? 'backup.first.dumps_on_rules' : 'backup.first.dumps_on_all', { mode: t(MODES[db?.defaultMode] || MODES.full), n: rules })
      : t('backup.first.dumps_off'),
    warn: enabled && rules === 0,
  });
  return items;
}

/** Hinweis nach dem Aktivieren: wann die erste Sicherung startet. */
export function firstBackupHint(device) {
  const s = withDefaults(device?.settings);
  if (s.paused) return t('backup.first.hint_paused');
  return s.window
    ? t('backup.first.hint_window', { from: s.window.from })
    : t('backup.first.hint_soon');
}
