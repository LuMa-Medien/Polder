// Entsperr-Token für Backups (docs/API.md „Snapshots und Wiederherstellung“): Backups durchsuchen
// geht erst nach Eingabe des Backup-Passworts. POST /backup/unlock liefert ein Token (15 Minuten,
// bei Nutzung verlängert, an die Sitzung gebunden). Es steht nur im Arbeitsspeicher – nie in
// localStorage oder einer URL – und geht als Header „X-Backup-Unlock“ mit; den Download-Weg über den
// Service Worker setzt den Header ebenfalls (swbridge.js / sw.js).

import { api, ApiError } from './api.js';
import { field, openModal } from './dialogs.js';
import { h, icon } from './dom.js';
import { t } from './i18n.js';

const VALID_MS = 15 * 60_000;
const SAFETY_MS = 20_000;

let token = null;
let validUntil = 0;
let expiryTimer = null;
const lockListeners = new Set();

/**
 * fn wird aufgerufen, sobald die Freischaltung endet (Sperren, Abmelden, Ablauf, vom Server abgelehnt) – z. B. um
 * zwischengespeicherte Backup-Inhalte zu verwerfen. Liefert eine Funktion zum Abmelden des Beobachters.
 */
export function onLock(fn) {
  lockListeners.add(fn);
  return () => lockListeners.delete(fn);
}

export function clearUnlock() {
  token = null;
  validUntil = 0;
  clearTimeout(expiryTimer);
  expiryTimer = null;
  for (const fn of lockListeners) {
    try {
      fn();
    } catch {
      /* ein Beobachter darf das Sperren nicht verhindern */
    }
  }
}

/** Beim Ablauf (ohne weitere Nutzung) gilt die Freischaltung als beendet – auch ohne neue Anfrage. */
function scheduleExpiry() {
  clearTimeout(expiryTimer);
  if (!token) return;
  const ms = Math.max(1000, validUntil - SAFETY_MS - Date.now());
  expiryTimer = setTimeout(() => {
    expiryTimer = null;
    if (token && Date.now() >= validUntil - SAFETY_MS) clearUnlock();
    else scheduleExpiry();
  }, ms);
  expiryTimer?.unref?.();
}

/** Gültiges Entsperr-Token oder null (kurz vor Ablauf schon null, damit Downloads nicht scheitern). */
export function unlockToken() {
  return token && Date.now() < validUntil - SAFETY_MS ? token : null;
}

export function isUnlocked() {
  return unlockToken() !== null;
}

/** Nach jeder erfolgreichen Nutzung verlängert der Server das Token; hier ebenso. */
export function touchUnlock() {
  if (token) {
    validUntil = Date.now() + VALID_MS;
    scheduleExpiry();
  }
}

export function unlockHeaders() {
  const t = unlockToken();
  return t ? { 'X-Backup-Unlock': t } : {};
}

/** POST /backup/unlock; wirft ApiError (backup_password_wrong, rate_limited …). */
export async function unlock(password) {
  const res = await api('/backup/unlock', { method: 'POST', json: { password }, retries: 0 });
  token = res.unlockToken;
  const exp = Date.parse(res.expiresAt || '');
  validUntil = Number.isFinite(exp) ? exp : Date.now() + VALID_MS;
  scheduleExpiry();
  return res;
}

let pending = null;

/** Passwortdialog; true, wenn entsperrt wurde. Mehrere gleichzeitige Aufrufe teilen sich einen Dialog. */
export function askUnlock({ reason = '' } = {}) {
  pending ??= new Promise((resolve) => {
    const input = h('input', { type: 'password', class: 'field-input', autocomplete: 'current-password', spellcheck: 'false', 'aria-label': t('backup.list.password') });
    const f = field(t('backup.list.password'), input);
    const status = h('div', { class: 'field-error hidden', role: 'alert' });
    const ok = h('button', { type: 'submit', class: 'dlg-btn' }, t('backup.unlock.unlock'));
    let result = false;
    const form = h('form', { class: 'dlg-form', onsubmit: async (e) => {
      e.preventDefault();
      if (!input.value) return f.setError(t('backup.unlock.enter_password'));
      f.setError('');
      status.classList.add('hidden');
      ok.disabled = true;
      m.setBusy(true);
      try {
        await unlock(input.value);
        input.value = '';
        result = true;
        m.setBusy(false);
        m.close();
      } catch (err) {
        m.setBusy(false);
        ok.disabled = false;
        if (err instanceof ApiError && err.code === 'backup_password_wrong') f.setError(t('backup.unlock.wrong'));
        else if (err instanceof ApiError && err.code === 'rate_limited') f.setError(t('backup.unlock.rate_limited'));
        else {
          status.textContent = err?.message || t('backup.unlock.failed');
          status.classList.remove('hidden');
        }
        input.select();
      }
    } },
    h('p', { class: 'dlg-text left' }, icon('lock', 'inline-icon'), reason || t('backup.unlock.default_reason')),
    f, status,
    h('div', { class: 'dlg-actions' }, h('button', { type: 'button', class: 'dlg-btn', onclick: () => m.close() }, t('common.cancel')), ok));
    const m = openModal({ title: t('backup.unlock.title'), content: form, onClose: () => { pending = null; resolve(result); } });
  });
  return pending;
}

/** Wirft, wenn der Nutzer den Passwortdialog abbricht. */
export class UnlockCancelled extends Error {
  constructor() {
    super(t('backup.unlock.cancelled'));
    this.name = 'UnlockCancelled';
  }
}

/** Stellt sicher, dass entsperrt ist (fragt sonst nach). true = entsperrt. */
export async function ensureUnlocked(opts) {
  return isUnlocked() || askUnlock(opts);
}

/**
 * Führt fn aus; verlangt der Server die Freischaltung (403 backup_locked), wird das Passwort abgefragt und fn
 * erneut ausgeführt. Anders als withUnlock fragt es nicht vorab – für Aktionen, die nur manchmal die Freischaltung
 * brauchen (z. B. Einstellungen speichern: nur wenn die Aufbewahrung kürzer wird).
 */
export async function withUnlockIfNeeded(fn, opts) {
  for (let attempt = 0; ; attempt++) {
    try {
      const result = await fn(unlockHeaders());
      if (isUnlocked()) touchUnlock();
      return result;
    } catch (e) {
      if (e instanceof ApiError && e.code === 'backup_locked' && attempt < 2) {
        clearUnlock();
        if (!(await askUnlock(opts))) throw new UnlockCancelled();
        continue;
      }
      throw e;
    }
  }
}

/**
 * Führt fn aus; bei 403 backup_locked wird das Passwort abgefragt und fn einmal erneut ausgeführt.
 * Ist vorab bekannt, dass nicht entsperrt ist, wird gleich gefragt (spart eine Anfrage).
 */
export async function withUnlock(fn, opts) {
  if (!isUnlocked() && !(await askUnlock(opts))) throw new UnlockCancelled();
  for (let attempt = 0; ; attempt++) {
    try {
      const result = await fn(unlockHeaders());
      touchUnlock();
      return result;
    } catch (e) {
      if (e instanceof ApiError && e.code === 'backup_locked' && attempt < 2) {
        clearUnlock();
        if (!(await askUnlock(opts))) throw new UnlockCancelled();
        continue;
      }
      throw e;
    }
  }
}
