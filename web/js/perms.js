// Bedienelemente nach Rechten – reine Logik ohne DOM (getestet in tests/perms.test.mjs).
//
// Der Server prüft jedes Recht ohnehin (403/404); die Oberfläche blendet nur aus, was ohne das wirksame Recht aus /me
// (user.permissions) ins Leere liefe. Ältere Server ohne permissions: alles Normale erlaubt (nav.js, permissionsOf).

import { t } from './i18n.js';
import { permissionsOf } from './nav.js';

/** Reiter der Betriebsdetails → Recht (Polder\Access\Permissions::OPS_PARTS; „changes“ gehört zu Software). */
export const OPS_TAB_PERMISSION = {
  tls: 'dashboard.ops.tls',
  updates: 'dashboard.ops.updates',
  units: 'dashboard.ops.services',
  software: 'dashboard.ops.software',
  changes: 'dashboard.ops.software',
  system: 'dashboard.ops.system',
  http: 'dashboard.ops.http',
  db: 'dashboard.ops.dbload',
  procs: 'dashboard.ops.processes',
  avail: 'dashboard.ops.availability',
};

/**
 * Was ein Konto in Geräte-, Backup- und Dashboard-Ansichten tun darf.
 * @param {any} user Konto aus /me (mit permissions)
 */
export function abilities(user) {
  const p = permissionsOf(user);
  const has = (k) => p.has(k);
  const ops = has('dashboard.view') && has('dashboard.ops');
  return {
    has,
    devicesPair: has('devices.pair'),
    devicesRemove: has('devices.remove'),
    /** Umbenennen, Einstellungen, „Jetzt sichern“, Einrichtung bestätigen, Ordnerwahl, Datenbank-Scan. */
    backupView: has('backup.view'),
    backupConfigure: has('backup.configure'),
    backupRestore: has('backup.restore'),
    /** Kürzere Aufbewahrung und Backups eines Geräts löschen. */
    backupDeleteSnapshots: has('backup.delete_snapshots'),
    /** Backups eines entfernten Geräts endgültig löschen: Gerät entfernen und Sicherungen löschen. */
    backupDeleteRepo: has('devices.remove') && has('backup.delete_snapshots'),
    dashboardMetrics: has('dashboard.view') && has('dashboard.metrics'),
    dashboardOps: ops,
    dashboardArrange: has('dashboard.view') && has('dashboard.arrange'),
    dashboardDisplays: has('dashboard.view') && has('dashboard.displays'),
  };
}

/**
 * Wie abilities(), aber ohne Konto (Tests, Seiten vor dem Laden von /me) ist alles erlaubt – der Server prüft ohnehin.
 * @param {any} user
 */
export function uiAbilities(user) {
  const all = abilities({ permissions: [] });
  if (user) return abilities(user);
  return Object.fromEntries(Object.entries(all).map(([k, v]) => [k, typeof v === 'function' ? () => true : true]));
}

/**
 * Darf das Konto diese Einstellungen so speichern? Kürzere Aufbewahrung löscht ältere Sicherungen und verlangt
 * backup.delete_snapshots (Server: DeviceController). Liefert die Fehlermeldung oder null.
 */
export function retentionBlocked(user, before, after) {
  if (!retentionShortened(before, after)) return null;
  return uiAbilities(user).backupDeleteSnapshots ? null : t('backup.perm.retention_blocked');
}

/** Reiter der Betriebsdetails, die das Konto sehen darf (ohne dashboard.ops keiner). */
export function visibleOpsTabs(user, tabs) {
  const p = permissionsOf(user);
  if (!(p.has('dashboard.view') && p.has('dashboard.ops'))) return [];
  return tabs.filter((t) => !OPS_TAB_PERMISSION[t.key] || p.has(OPS_TAB_PERMISSION[t.key]));
}

/** Wird eine Aufbewahrungsstufe kürzer? (wie Polder\Backup\DeviceSettings::retentionShortened) */
export function retentionShortened(before, after) {
  for (const k of ['keepWithinDays', 'dailyDays', 'weeklyDays', 'monthlyDays']) {
    if (Number.isInteger(after?.[k]) && Number.isInteger(before?.[k]) && after[k] < before[k]) return true;
  }
  return false;
}
