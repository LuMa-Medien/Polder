// Rechte, Rollen und Limits – reine Logik ohne DOM (getestet in tests/access.test.mjs).
//
// Der Server liefert den Katalog (GET /admin/access): permissions = [{key, label, description, parent, depth, module}] in
// Anzeigereihenfolge (Eltern vor Kindern), limits = [{key, label, unit, description}]. Hierarchie: ein Recht gilt nur, wenn
// auch sein Eltern-Recht gilt; die Oberfläche lässt ein Kind ohne Eltern gar nicht erst anhaken.

import { intlTag, t } from './i18n.js';

/** Rollen in einer Organisation (Wert → Beschriftung, Erklärung). */
export const ORG_ROLES = {
  owner: { get label() { return t('admin.orgrole.owner'); }, get hint() { return t('admin.orgrole.owner_hint'); } },
  admin: { get label() { return t('admin.orgrole.admin'); }, get hint() { return t('admin.orgrole.admin_hint'); } },
  member: { get label() { return t('admin.orgrole.member'); }, get hint() { return t('admin.orgrole.member_hint'); } },
  viewer: { get label() { return t('admin.orgrole.viewer'); }, get hint() { return t('admin.orgrole.viewer_hint'); } },
};

/**
 * Limits für „Mein Konto“ (Nutzer sehen den Verwaltungs-Katalog nicht): Schlüssel → Beschriftung und Einheit, wie
 * Polder\Access\Limits auf dem Server (Test: tests/access.test.mjs).
 */
export const LIMIT_INFO = {
  backupServers: { get label() { return t('admin.limit.backupServers'); }, unit: 'count' },
  backupDesktops: { get label() { return t('admin.limit.backupDesktops'); }, unit: 'count' },
  storageBackupBytes: { get label() { return t('admin.limit.storageBackupBytes'); }, unit: 'bytes' },
  storagePhotosBytes: { get label() { return t('admin.limit.storagePhotosBytes'); }, unit: 'bytes' },
  storageDriveBytes: { get label() { return t('admin.limit.storageDriveBytes'); }, unit: 'bytes' },
  displayLinks: { get label() { return t('admin.limit.displayLinks'); }, unit: 'count' },
  shares: { get label() { return t('admin.limit.shares'); }, unit: 'count' },
  retentionDays: { get label() { return t('admin.limit.retentionDays'); }, unit: 'days' },
  uploadKbps: { get label() { return t('admin.limit.uploadKbps'); }, unit: 'kbps' },
};

/** Limits eines Kontos aus /me für die Anzeige: nur gesetzte (nicht unbegrenzte), in Katalogreihenfolge. */
export function accountLimits(me) {
  return Object.entries(LIMIT_INFO)
    .map(([key, info]) => ({ key, ...info, limit: me?.limits?.[key]?.limit ?? null, used: me?.limits?.[key]?.used ?? null }))
    .filter((l) => l.limit !== null);
}

/** Schlüssel aller Nachfahren (Kinder, Enkel …) eines Rechts. */
export function descendantsOf(catalog, key) {
  const out = [];
  const walk = (k) => {
    for (const p of catalog) {
      if (p.parent === k) {
        out.push(p.key);
        walk(p.key);
      }
    }
  };
  walk(key);
  return out;
}

/** Schlüssel der Vorfahren (nächster zuerst). */
export function ancestorsOf(catalog, key) {
  const by = new Map(catalog.map((p) => [p.key, p]));
  const out = [];
  for (let p = by.get(key)?.parent; p; p = by.get(p)?.parent) out.push(p);
  return out;
}

/** Wirksame Rechte: nur solche, deren Eltern-Kette vollständig vergeben ist (wie der Server). */
export function effectiveSet(catalog, granted) {
  const have = new Set(granted);
  const out = new Set();
  for (const p of catalog) {
    if (have.has(p.key) && (!p.parent || out.has(p.parent))) out.add(p.key);
  }
  return out;
}

/** Darf das Recht angehakt werden? Nur wenn das Eltern-Recht wirksam vergeben ist (Wurzeln immer). */
export function canCheck(catalog, granted, key) {
  const p = catalog.find((x) => x.key === key);
  if (!p) return false;
  return !p.parent || effectiveSet(catalog, granted).has(p.parent);
}

/**
 * Recht an- oder abhaken. Abhaken nimmt alle Nachfahren mit; Anhaken ohne wirksames Eltern-Recht ändert nichts.
 * @returns {Set<string>} neue Menge (die Eingabe bleibt unverändert)
 */
export function toggleKey(catalog, granted, key, on) {
  const next = new Set(effectiveSet(catalog, granted));
  if (on) {
    if (canCheck(catalog, next, key)) next.add(key);
  } else {
    next.delete(key);
    for (const d of descendantsOf(catalog, key)) next.delete(d);
  }
  return next;
}

/** Rechte in Katalogreihenfolge als Liste (für den Server). */
export function orderedKeys(catalog, set) {
  return catalog.filter((p) => set.has(p.key)).map((p) => p.key);
}

/**
 * Zustand eines Rechts für ein Konto mit Rolle und Überschreibungen: 'allow' | 'deny' | 'inherit'.
 * overrides: { key: true|false } (fehlend = erbt).
 */
export function overrideState(overrides, key) {
  const v = overrides?.[key];
  return v === true ? 'allow' : v === false ? 'deny' : 'inherit';
}

/**
 * Wirksamer Zustand eines Rechts für ein Konto: Rolle + Überschreibungen + Hierarchie.
 * @returns {Set<string>}
 */
export function accountEffective(catalog, roleKeys, overrides) {
  const granted = new Set(roleKeys);
  for (const [k, v] of Object.entries(overrides || {})) {
    if (v === true) granted.add(k);
    else if (v === false) granted.delete(k);
  }
  return effectiveSet(catalog, granted);
}

/** Körper für PATCH …/access: nur geänderte Überschreibungen (null = erben). */
export function overridesPatch(before, after) {
  const out = {};
  const keys = new Set([...Object.keys(before || {}), ...Object.keys(after || {})]);
  for (const k of keys) {
    const b = before?.[k] ?? null;
    const a = after?.[k] ?? null;
    if (a !== b) out[k] = a;
  }
  return out;
}

// --- Limits -----------------------------------------------------------------------------------

const BYTE_UNITS = [['TB', 1e12], ['GB', 1e9], ['MB', 1e6]];

/** Einheiten, die ein Limit in der Oberfläche anbietet: [{id, label, factor}]. */
export function unitChoices(unit) {
  if (unit === 'bytes') return BYTE_UNITS.map(([id, factor]) => ({ id, label: id, factor }));
  if (unit === 'days') return [{ id: 'days', label: t('admin.limit.days'), factor: 1 }];
  if (unit === 'kbps') return [{ id: 'kbps', label: 'KB/s', factor: 1 }];
  return [{ id: 'count', label: t('admin.limit.pieces'), factor: 1 }];
}

/** Wert eines Limits für das Formular: { text, unit } (null = unbegrenzt = leeres Feld). */
export function limitToForm(unit, value) {
  const choices = unitChoices(unit);
  if (value === null || value === undefined) return { text: '', unit: choices[choices.length > 1 ? 1 : 0].id };
  if (unit !== 'bytes') return { text: String(value), unit: choices[0].id };
  for (const c of choices) {
    if (value >= c.factor && value % c.factor === 0) return { text: String(value / c.factor), unit: c.id };
  }
  for (const c of choices) {
    if (value >= c.factor) return { text: String(Math.round((value / c.factor) * 100) / 100), unit: c.id };
  }
  return { text: String(Math.round((value / 1e6) * 100) / 100), unit: 'MB' };
}

/**
 * Formularwert → Limit: leer = null (unbegrenzt), sonst ganze Zahl ≥ 0 (Bytes: Dezimalzahl mal Einheit).
 * @returns {{value: number|null} | {error: string}}
 */
export function formToLimit(unit, text, unitId) {
  const raw = String(text ?? '').trim().replace(',', '.');
  if (raw === '') return { value: null };
  if (!/^\d+(\.\d+)?$/.test(raw)) return { error: t('admin.limit.err_number') };
  const factor = unitChoices(unit).find((c) => c.id === unitId)?.factor ?? 1;
  const n = Number(raw) * factor;
  if (!Number.isFinite(n) || n > Number.MAX_SAFE_INTEGER) return { error: t('admin.limit.err_too_large') };
  if (unit !== 'bytes' && !Number.isInteger(n)) return { error: t('admin.limit.err_integer') };
  return { value: Math.round(n) };
}

/** Anzeige eines Limits bzw. einer Nutzung: „unbegrenzt“, „3“, „500 GB“, „90 Tage“, „250 KB/s“. */
export function formatLimit(unit, value) {
  if (value === null || value === undefined) return t('common.unlimited');
  if (unit === 'bytes') return formatBytes(value);
  if (unit === 'days') return t('admin.limit.n_days', { n: value });
  if (unit === 'kbps') return `${value} KB/s`;
  return String(value);
}

/** Bytes dezimal lesbar („1,5 GB“). */
export function formatBytes(n) {
  const v = Number(n) || 0;
  for (const [id, f] of [['TB', 1e12], ['GB', 1e9], ['MB', 1e6], ['KB', 1e3]]) {
    if (v >= f) return `${(Math.round((v / f) * 10) / 10).toLocaleString(intlTag(), { maximumFractionDigits: 1 })} ${id}`;
  }
  return `${v} B`;
}

/**
 * Nutzung gegen Limit: { used, limit, percent (null ohne Limit), state: 'ok' | 'warn' | 'over' | 'free' }.
 * Über dem Limit (z. B. nach einer Absenkung) bleiben Daten bestehen – nur Neues ist blockiert.
 */
export function usageState(limit, used) {
  if (limit === null || limit === undefined) return { used, limit: null, percent: null, state: 'free' };
  if (limit === 0) return { used, limit, percent: used > 0 ? 100 : 0, state: used > 0 ? 'over' : 'warn' };
  const percent = Math.round((used / limit) * 100);
  return { used, limit, percent, state: used > limit ? 'over' : percent >= 90 ? 'warn' : 'ok' };
}

/** Körper-Teil „limits“ für PATCH …/access: nur geänderte (null = unbegrenzt, 'inherit' = Wert der Rolle). */
export function limitOverridesPatch(before, after) {
  const out = {};
  for (const k of new Set([...Object.keys(before || {}), ...Object.keys(after || {})])) {
    const b = k in (before || {}) ? before[k] : 'inherit';
    const a = k in (after || {}) ? after[k] : 'inherit';
    if (a !== b) out[k] = a;
  }
  return out;
}
