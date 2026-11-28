// Ableitung der Übersicht aus GET /v1/status – reine Logik ohne DOM, getestet mit node --test.

import { BACKUP_STATUS, formatDateTime, relativeTime } from './format.js';
import { t, tn } from './i18n/index.js';

/** Meldung des Dienstes: als Code + Parameter übersetzt, sonst der (englische) Text. */
export function statusMessage(st) {
  const m = st?.messageCode;
  if (m?.code) {
    if (m.code === 'resticError' || m.code === 'backupError') return m.args?.text || st.message || '';
    return t(`msg.${m.code}`, m.args);
  }
  return st?.message || '';
}

/** Begründung der nächsten Sicherung aus nextDueCode (Code der lokalen Schnittstelle). */
export function dueReason(b) {
  switch (b?.nextDueCode) {
    case 'paused': case 'power': case 'awaiting': case 'module': return t(`due.${b.nextDueCode}`);
    case 'next': return '';
    default: return b?.nextDueReason || '';
  }
}

/**
 * Ist das Modul (backup, dashboard, photos, drive) laut Server aktiv? Der Dienst liefert status.modules; fehlt die
 * Angabe (älterer Dienst), gilt alles als aktiv.
 */
export function hasModule(st, name) {
  return !Array.isArray(st?.modules) || st.modules.includes(name);
}

/**
 * Kopfbereich der Übersicht: Symbol, Ton, Titel, Untertitel.
 * @returns {{ icon: string, tone: 'ok'|'busy'|'warn'|'bad'|'offline', title: string, sub: string }}
 */
export function hero(st, now = Date.now()) {
  if (!st.paired) {
    return st.revoked
      ? { icon: 'warning', tone: 'warn', title: t('hero.revoked.title'), sub: t('hero.revoked.sub') }
      : { icon: 'link', tone: 'warn', title: t('hero.unpaired.title'), sub: t('hero.unpaired.sub') };
  }
  switch (st.state) {
    case 'backing_up':
      return { icon: 'upload', tone: 'busy', title: t('hero.backingUp.title'), sub: st.backup?.manual ? t('hero.backingUp.manual') : t('hero.backingUp.auto') };
    case 'restoring':
      return { icon: 'history', tone: 'busy', title: t('hero.restoring.title'), sub: t('hero.restoring.sub') };
    case 'syncing':
      return { icon: 'sync', tone: 'busy', title: t('hero.syncing.title'), sub: t('hero.syncing.sub') };
    case 'error':
      return { icon: 'warning', tone: 'bad', title: t('hero.error.title'), sub: statusMessage(st) || st.error || t('hero.error.sub') };
    default:
  }
  if (!st.online) {
    return { icon: 'cloudOff', tone: 'offline', title: t('hero.offline.title'), sub: st.error || t('hero.offline.sub') };
  }
  if (!hasModule(st, 'backup')) {
    return { icon: 'pause', tone: 'warn', title: t('hero.moduleOff.title'), sub: t('hero.moduleOff.sub') };
  }
  const b = st.backup || {};
  if (b.paused) return { icon: 'pause', tone: 'warn', title: t('hero.paused.title'), sub: t('hero.paused.sub') };
  if (b.lastRunStatus === 'error') return { icon: 'warning', tone: 'bad', title: t('hero.lastFailed.title'), sub: b.lastError || statusMessage(st) || t('hero.lastFailed.sub') };
  if (b.lastRunStatus === 'warning') return { icon: 'cloudDone', tone: 'warn', title: t('hero.warn.title'), sub: t('hero.lastBackup', { when: relativeTime(b.lastSuccessAt, now) }) };
  if (b.lastSuccessAt) return { icon: 'cloudDone', tone: 'ok', title: t('hero.ok.title'), sub: t('hero.lastBackup', { when: relativeTime(b.lastSuccessAt, now) }) };
  return { icon: 'cloud', tone: 'ok', title: t('hero.ready.title'), sub: t('hero.ready.sub') };
}

/** Text zur nächsten Sicherung. */
export function nextBackup(st, now = Date.now(), opts = {}) {
  const b = st.backup || {};
  if (!st.paired) return { main: '–', sub: '' };
  if (!hasModule(st, 'backup')) return { main: t('next.moduleOff'), sub: t('next.moduleOffSub') };
  if (b.running) return { main: t('next.running'), sub: '' };
  if (b.paused) return { main: t('next.paused'), sub: t('next.pausedSub') };
  if (!b.nextDueAt) return { main: t('next.asap'), sub: dueReason(b) };
  const tm = Date.parse(b.nextDueAt);
  const main = tm <= now ? t('next.due') : relativeTime(b.nextDueAt, now, opts);
  const reason = dueReason(b);
  const sub = reason || (tm <= now ? '' : formatDateTime(b.nextDueAt, opts));
  return { main, sub };
}

/** Letzte Sicherung: Haupttext, Zusatz und Ton. */
export function lastBackup(st, now = Date.now(), opts = {}) {
  const b = st.backup || {};
  if (!st.paired) return { main: '–', sub: '', tone: 'neutral' };
  if (!b.lastRunAt && !b.lastSuccessAt) return { main: t('last.none'), sub: '', tone: 'neutral' };
  const status = BACKUP_STATUS[b.lastRunStatus];
  const at = b.lastSuccessAt || b.lastRunAt;
  return {
    main: relativeTime(at, now, opts),
    sub: [formatDateTime(at, opts), status && b.lastRunStatus !== 'success' ? status.label : ''].filter(Boolean).join(' · '),
    tone: status?.tone || 'neutral',
  };
}

/**
 * Hinweise, die unter dem Kopfbereich stehen.
 * @param {object} st Antwort von /v1/status
 * @param {{ fdaDismissed?: boolean }} opts
 * @returns {Array<{ id: string, tone: 'warn'|'bad'|'info', title: string, text: string, actions: string[] }>}
 */
export function hints(st, { fdaDismissed = false } = {}) {
  const out = [];
  if (!st.paired) return out;
  const b = st.backup || {};
  if (!st.online) {
    out.push({ id: 'offline', tone: 'info', title: t('hint.offline.title'), text: t('hint.offline.text'), actions: [] });
  }
  if (b.passwordMissing) {
    out.push({
      id: 'password',
      tone: 'warn',
      title: t('hint.password.title'),
      text: t('hint.password.text'),
      actions: ['web-password'],
    });
  }
  if (st.restic?.error) {
    out.push({ id: 'restic', tone: 'bad', title: t('hint.restic.title'), text: t('hint.restic.text', { error: st.restic.error }), actions: [] });
  }
  if (st.platform === 'macos' && !fdaDismissed && (b.lastRunStatus === 'warning' || b.lastRunStatus === 'error' || !b.lastSuccessAt)) {
    out.push({
      id: 'fda',
      tone: 'info',
      title: t('hint.fda.title'),
      text: t('hint.fda.text'),
      actions: ['fda', 'fda-dismiss'],
    });
  }
  if (b.lastRunStatus === 'error' && b.lastError && st.state === 'idle') {
    out.push({ id: 'last-error', tone: 'bad', title: t('hint.lastError.title'), text: b.lastError, actions: [] });
  }
  if (b.failures > 1 && st.state === 'idle') {
    out.push({ id: 'failures', tone: 'warn', title: t('hint.failures.title', { n: b.failures }), text: t('hint.failures.text'), actions: [] });
  }
  return out;
}

/** Zusammenfassung der Sync-Paare für die Übersicht. */
export function syncSummary(st) {
  const list = st.sync || [];
  if (list.length === 0) return { count: 0, text: t('syncSummary.none'), tone: 'neutral' };
  const bad = list.filter((p) => p.state === 'error').length;
  const busy = list.filter((p) => p.state === 'syncing' || p.state === 'starting').length;
  const label = tn('syncSummary.folders', list.length);
  if (bad) return { count: list.length, text: `${label} · ${tn('syncSummary.errors', bad)}`, tone: 'bad' };
  if (busy) return { count: list.length, text: t('syncSummary.syncing', { label }), tone: 'info' };
  return { count: list.length, text: t('syncSummary.upToDate', { label }), tone: 'ok' };
}

/** Laufende Wiederherstellung (die zuletzt gestartete) oder null. */
export function runningRestore(st) {
  const r = (st.restores || []).filter((x) => x.state === 'running');
  return r.length ? r[r.length - 1] : null;
}
