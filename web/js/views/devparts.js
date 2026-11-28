// Gemeinsame Bausteine der Geräte-Ansichten: Online-Punkt, Status, Fortschritt, Backup-Zeile.

import { t } from '../i18n.js';
import { h, icon } from '../dom.js';
import { KIND_LABELS, PLATFORM_LABELS, STATE_LABELS, backupLine, describeProgress, formatBytes, isRevoked, relativeTime } from '../fmt.js';

export { isRevoked };

export function onlineDot(device) {
  return h('span', { class: `status-dot ${device.online ? 'on' : 'off'}`, role: 'img', 'aria-label': device.online ? t('dev.online_lc') : t('dev.offline_lc'), title: device.online ? t('dev.online') : t('dev.offline_since', { when: relativeTime(device.lastSeenAt) }) });
}

/** Fortschrittsbalken + Text eines laufenden Vorgangs (null, wenn nichts läuft). */
export function progressBlock(device) {
  const st = device.status;
  if (!st || st.state === 'idle' || isRevoked(device)) return null; // zuletzt gemeldeter Stand eines entfernten Geräts ist veraltet
  const { percent, text } = describeProgress(st.progress);
  const running = ['backing_up', 'syncing', 'restoring'].includes(st.state);
  const label = STATE_LABELS[st.state] || st.state;
  return h('div', { class: `dev-progress ${st.state === 'error' ? 'bad' : ''}` },
    h('div', { class: 'dev-progress-label' }, st.state === 'error' ? icon('warning', 'fl-mini') : null, label, st.message ? ` – ${st.message}` : ''),
    running ? h('div', { class: 'progress small', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': percent === null ? null : String(Math.round(percent)), 'aria-label': label },
      h('div', { class: `progress-fill${percent === null ? ' indeterminate' : ''}`, style: percent === null ? {} : { width: `${percent}%` } })) : null,
    text ? h('div', { class: 'dev-progress-text' }, text) : null,
    st.progress?.currentFile ? h('div', { class: 'dev-progress-file', title: st.progress.currentFile }, st.progress.currentFile) : null);
}

/** Kurze Beschriftungen (Plattform · Art) für Chips. */
export function platformLabel(device) {
  return [PLATFORM_LABELS[device.platform] || device.platform, KIND_LABELS[device.kind] && KIND_LABELS[device.kind] !== PLATFORM_LABELS[device.platform] ? KIND_LABELS[device.kind] : null].filter(Boolean).join(' · ');
}

/** Zeilen „Letztes Backup / Belegung“ für Karten und Kopf. */
export function backupFacts(device) {
  const b = device.backup;
  const facts = [backupLine(device)];
  if (isRevoked(device)) facts.unshift(t('dev.removed_backups_kept'));
  if (b?.sizeBytes !== undefined && b?.sizeBytes !== null) facts.push(t('dev.used', { size: formatBytes(b.sizeBytes) }));
  if (b?.snapshotCount) facts.push(t('dev.snapshots', { n: b.snapshotCount }));
  return facts;
}
