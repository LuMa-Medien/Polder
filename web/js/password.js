// Backup-Passwort: Stärke-Hinweis, Prüfung und Vorschlag. Reine Logik (getestet).
// Das Passwort schützt alle Backups; ohne Passwort ist keine Wiederherstellung möglich.

import { t } from './i18n.js';

export const MIN_BACKUP_PASSWORD = 12;

const LABELS = ['too_weak', 'weak', 'fair', 'good', 'very_good'];

/** Geschätzte Entropie in Bit (grob: Zeichenvielfalt × Länge, Wiederholungen und Folgen abgewertet). */
export function estimateEntropy(pw) {
  const s = String(pw ?? '');
  if (!s) return 0;
  let pool = 0;
  if (/[a-zäöüß]/.test(s)) pool += 26;
  if (/[A-ZÄÖÜ]/.test(s)) pool += 26;
  if (/\d/.test(s)) pool += 10;
  if (/[^A-Za-z0-9äöüßÄÖÜ]/.test(s)) pool += 32;
  if (!pool) pool = 10;
  // Wiederholte Zeichen und lückenlose Folgen (abc, 123) zählen kaum
  let effective = 0;
  let prev = '';
  let prevDelta = null;
  const seen = new Map();
  for (const ch of s) {
    const n = (seen.get(ch) || 0) + 1;
    seen.set(ch, n);
    const delta = prev ? ch.codePointAt(0) - prev.codePointAt(0) : null;
    const sequential = delta !== null && (delta === 1 || delta === -1 || delta === 0) && delta === prevDelta;
    effective += n > 2 || sequential || (delta === 0) ? 0.25 : 1;
    prev = ch;
    prevDelta = delta;
  }
  return Math.round(effective * Math.log2(pool));
}

/**
 * Stärke 0 … 4 mit Beschriftung und Hinweisen.
 * @returns {{score: number, label: string, bits: number, tips: string[]}}
 */
export function passwordStrength(pw) {
  const s = String(pw ?? '');
  const bits = estimateEntropy(s);
  const tips = [];
  let score;
  if (s.length < MIN_BACKUP_PASSWORD) {
    score = 0;
    tips.push(t('backup.pw.tip_min', { min: MIN_BACKUP_PASSWORD, left: MIN_BACKUP_PASSWORD - s.length }));
  } else if (bits < 45) score = 1;
  else if (bits < 62) score = 2;
  else if (bits < 80) score = 3;
  else score = 4;
  if (s.length >= MIN_BACKUP_PASSWORD && score < 3) {
    tips.push(t('backup.pw.tip_longer'));
    if (!/\d/.test(s) || !/[^A-Za-z0-9]/.test(s)) tips.push(t('backup.pw.tip_mix'));
  }
  return { score, label: t(`backup.pw.strength_${LABELS[score]}`), bits, tips };
}

/** Gibt eine Fehlermeldung zurück, wenn das Passwort nicht gesetzt werden darf. */
export function passwordError(pw, repeat) {
  if (String(pw ?? '').length < MIN_BACKUP_PASSWORD) return t('backup.pw.err_min', { min: MIN_BACKUP_PASSWORD });
  if (repeat !== undefined && pw !== repeat) return t('backup.pw.err_mismatch');
  return null;
}

const ALPHABET = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

/** Zufälliges, gut abschreibbares Passwort (ohne l, I, O, 0, 1), in Vierergruppen. */
export function generatePassword(groups = 6, groupSize = 4, random = (n) => globalThis.crypto.getRandomValues(new Uint8Array(n))) {
  const total = groups * groupSize;
  const limit = 256 - (256 % ALPHABET.length); // Verwerfen vermeidet Verzerrung
  const out = [];
  while (out.length < total) {
    for (const b of random(total * 2)) {
      if (b < limit && out.length < total) out.push(ALPHABET[b % ALPHABET.length]);
    }
  }
  const parts = [];
  for (let i = 0; i < total; i += groupSize) parts.push(out.slice(i, i + groupSize).join(''));
  return parts.join('-');
}
