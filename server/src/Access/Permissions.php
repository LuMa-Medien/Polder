<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\I18n\Translator;

/**
 * Katalog der Rechte (docs/API.md „Rechte, Rollen und Limits“): hierarchische Schlüssel als Punkt-Pfade mit
 * Beschriftung. Server (Prüfung, /me), Weboberfläche (Rechtebaum) und Dokumentation lesen diese eine Liste.
 *
 * Hierarchie: ein Recht gilt nur, wenn auch sein Eltern-Recht gilt („dashboard.ops.processes“ setzt „dashboard.ops“
 * und „dashboard.view“ voraus). Ein Kind-Recht ohne Eltern-Recht ist wirkungslos – effective() erzwingt das.
 * „module“ nennt das Modul, ohne das ein Recht wirkungslos ist (null = immer; „devices“ = Basis, aktiv bei backup oder dashboard).
 */
final class Permissions
{
    public const DEVICES_VIEW = 'devices.view';
    public const DEVICES_PAIR = 'devices.pair';
    public const DEVICES_REMOVE = 'devices.remove';
    public const DEVICES_VIEW_ORG = 'devices.view_org';
    public const BACKUP_VIEW = 'backup.view';
    public const BACKUP_CONFIGURE = 'backup.configure';
    public const BACKUP_RESTORE = 'backup.restore';
    public const BACKUP_DELETE_SNAPSHOTS = 'backup.delete_snapshots';
    public const DASHBOARD_VIEW = 'dashboard.view';
    public const DASHBOARD_METRICS = 'dashboard.metrics';
    public const DASHBOARD_OPS = 'dashboard.ops';
    public const DASHBOARD_ARRANGE = 'dashboard.arrange';
    public const DASHBOARD_DISPLAYS = 'dashboard.displays';
    public const PHOTOS_USE = 'photos.use';
    public const PHOTOS_SHARE = 'photos.share';
    public const DRIVE_USE = 'drive.use';
    public const DRIVE_SHARE = 'drive.share';
    public const DRIVE_WORKSPACES = 'drive.workspaces';
    public const STARTPAGE_CHOOSE = 'startpage.choose';
    public const ADMIN_USERS = 'admin.users';
    public const ADMIN_ORGS = 'admin.orgs';
    public const ADMIN_SETTINGS = 'admin.settings';
    public const ADMIN_MODULES = 'admin.modules';
    public const ADMIN_STORAGE = 'admin.storage';
    public const ADMIN_CLIENTS = 'admin.clients';
    public const ADMIN_AUDIT = 'admin.audit';

    /** Einzelbereiche der Betriebsdetails (Kinder von dashboard.ops): Teil => Schlüssel. */
    public const OPS_PARTS = [
        'services' => 'dashboard.ops.services',
        'updates' => 'dashboard.ops.updates',
        'tls' => 'dashboard.ops.tls',
        'software' => 'dashboard.ops.software',
        'system' => 'dashboard.ops.system',
        'processes' => 'dashboard.ops.processes',
        'dbload' => 'dashboard.ops.dbload',
        'http' => 'dashboard.ops.http',
        'availability' => 'dashboard.ops.availability',
    ];

    /**
     * Schlüssel => Beschriftung, Erklärung, Eltern, Modul. Die Reihenfolge ist die der Anzeige (Eltern vor Kindern).
     *
     * @var array<string, array{label: string, description: string, parent: ?string, module: ?string, reserved?: bool}>
     */
    private const CATALOG = [
        'devices.view' => ['label' => 'perm.devices.view.label', 'description' => 'perm.devices.view.description', 'parent' => null, 'module' => 'devices'],
        'devices.pair' => ['label' => 'perm.devices.pair.label', 'description' => 'perm.devices.pair.description', 'parent' => 'devices.view', 'module' => 'devices'],
        'devices.remove' => ['label' => 'perm.devices.remove.label', 'description' => 'perm.devices.remove.description', 'parent' => 'devices.view', 'module' => 'devices'],
        'devices.view_org' => ['label' => 'perm.devices.view_org.label', 'description' => 'perm.devices.view_org.description', 'parent' => 'devices.view', 'module' => 'devices'],
        'backup.view' => ['label' => 'perm.backup.view.label', 'description' => 'perm.backup.view.description', 'parent' => null, 'module' => 'backup'],
        'backup.configure' => ['label' => 'perm.backup.configure.label', 'description' => 'perm.backup.configure.description', 'parent' => 'backup.view', 'module' => 'backup'],
        'backup.restore' => ['label' => 'perm.backup.restore.label', 'description' => 'perm.backup.restore.description', 'parent' => 'backup.view', 'module' => 'backup'],
        'backup.delete_snapshots' => ['label' => 'perm.backup.delete_snapshots.label', 'description' => 'perm.backup.delete_snapshots.description', 'parent' => 'backup.view', 'module' => 'backup'],
        'dashboard.view' => ['label' => 'perm.dashboard.view.label', 'description' => 'perm.dashboard.view.description', 'parent' => null, 'module' => 'dashboard'],
        'dashboard.metrics' => ['label' => 'perm.dashboard.metrics.label', 'description' => 'perm.dashboard.metrics.description', 'parent' => 'dashboard.view', 'module' => 'dashboard'],
        'dashboard.ops' => ['label' => 'perm.dashboard.ops.label', 'description' => 'perm.dashboard.ops.description', 'parent' => 'dashboard.view', 'module' => 'dashboard'],
        'dashboard.ops.services' => ['label' => 'perm.dashboard.ops.services.label', 'description' => 'perm.dashboard.ops.services.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.updates' => ['label' => 'perm.dashboard.ops.updates.label', 'description' => 'perm.dashboard.ops.updates.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.tls' => ['label' => 'perm.dashboard.ops.tls.label', 'description' => 'perm.dashboard.ops.tls.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.software' => ['label' => 'perm.dashboard.ops.software.label', 'description' => 'perm.dashboard.ops.software.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.system' => ['label' => 'perm.dashboard.ops.system.label', 'description' => 'perm.dashboard.ops.system.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.processes' => ['label' => 'perm.dashboard.ops.processes.label', 'description' => 'perm.dashboard.ops.processes.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.dbload' => ['label' => 'perm.dashboard.ops.dbload.label', 'description' => 'perm.dashboard.ops.dbload.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.http' => ['label' => 'perm.dashboard.ops.http.label', 'description' => 'perm.dashboard.ops.http.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.ops.availability' => ['label' => 'perm.dashboard.ops.availability.label', 'description' => 'perm.dashboard.ops.availability.description', 'parent' => 'dashboard.ops', 'module' => 'dashboard'],
        'dashboard.arrange' => ['label' => 'perm.dashboard.arrange.label', 'description' => 'perm.dashboard.arrange.description', 'parent' => 'dashboard.view', 'module' => 'dashboard'],
        'dashboard.displays' => ['label' => 'perm.dashboard.displays.label', 'description' => 'perm.dashboard.displays.description', 'parent' => 'dashboard.view', 'module' => 'dashboard'],
        'photos.use' => ['label' => 'perm.photos.use.label', 'description' => 'perm.photos.use.description', 'parent' => null, 'module' => 'photos'],
        'photos.share' => ['label' => 'perm.photos.share.label', 'description' => 'perm.photos.share.description', 'parent' => 'photos.use', 'module' => 'photos', 'reserved' => true],
        'drive.use' => ['label' => 'perm.drive.use.label', 'description' => 'perm.drive.use.description', 'parent' => null, 'module' => 'drive'],
        'drive.share' => ['label' => 'perm.drive.share.label', 'description' => 'perm.drive.share.description', 'parent' => 'drive.use', 'module' => 'drive'],
        'drive.workspaces' => ['label' => 'perm.drive.workspaces.label', 'description' => 'perm.drive.workspaces.description', 'parent' => 'drive.use', 'module' => 'drive'],
        'startpage.choose' => ['label' => 'perm.startpage.choose.label', 'description' => 'perm.startpage.choose.description', 'parent' => null, 'module' => null],
        'admin.users' => ['label' => 'perm.admin.users.label', 'description' => 'perm.admin.users.description', 'parent' => null, 'module' => null],
        'admin.orgs' => ['label' => 'perm.admin.orgs.label', 'description' => 'perm.admin.orgs.description', 'parent' => null, 'module' => null],
        'admin.settings' => ['label' => 'perm.admin.settings.label', 'description' => 'perm.admin.settings.description', 'parent' => null, 'module' => null],
        'admin.modules' => ['label' => 'perm.admin.modules.label', 'description' => 'perm.admin.modules.description', 'parent' => null, 'module' => null],
        'admin.storage' => ['label' => 'perm.admin.storage.label', 'description' => 'perm.admin.storage.description', 'parent' => null, 'module' => null],
        'admin.clients' => ['label' => 'perm.admin.clients.label', 'description' => 'perm.admin.clients.description', 'parent' => null, 'module' => null],
        'admin.audit' => ['label' => 'perm.admin.audit.label', 'description' => 'perm.admin.audit.description', 'parent' => null, 'module' => null],
    ];

    /** @return list<string> alle Schlüssel in Anzeigereihenfolge */
    public static function all(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function exists(string $key): bool
    {
        return isset(self::CATALOG[$key]);
    }

    public static function parent(string $key): ?string
    {
        return self::CATALOG[$key]['parent'] ?? null;
    }

    public static function module(string $key): ?string
    {
        return self::CATALOG[$key]['module'] ?? null;
    }

    public static function isAdminKey(string $key): bool
    {
        return str_starts_with($key, 'admin.');
    }

    /** @return list<string> direkte Kinder */
    public static function children(string $key): array
    {
        return array_values(array_filter(array_keys(self::CATALOG), static fn (string $k): bool => self::CATALOG[$k]['parent'] === $key));
    }

    /** @return list<string> Eltern-Kette (nächster zuerst) */
    public static function ancestors(string $key): array
    {
        $out = [];
        for ($p = self::parent($key); $p !== null; $p = self::parent($p)) {
            $out[] = $p;
        }
        return $out;
    }

    /**
     * Katalog für API und Oberfläche.
     *
     * @return list<array{key: string, label: string, description: string, parent: ?string, module: ?string, depth: int, reserved: bool}>
     */
    public static function describe(): array
    {
        $out = [];
        foreach (self::CATALOG as $key => $p) {
            $out[] = ['key' => $key, 'label' => Translator::render($p['label']), 'description' => Translator::render($p['description']), 'parent' => $p['parent'], 'module' => $p['module'], 'depth' => count(self::ancestors($key)), 'reserved' => $p['reserved'] ?? false];
        }
        return $out;
    }

    /**
     * Nur bekannte Schlüssel, ohne Doppelte, in Katalogreihenfolge.
     *
     * @param array<mixed> $keys
     * @return list<string>
     */
    public static function normalize(array $keys): array
    {
        $given = array_flip(array_filter($keys, 'is_string'));
        return array_values(array_filter(array_keys(self::CATALOG), static fn (string $k): bool => isset($given[$k])));
    }

    /**
     * Hierarchie erzwingen: nur Rechte, deren Eltern-Kette vollständig vergeben ist, bleiben übrig.
     *
     * @param list<string> $granted
     * @return list<string>
     */
    public static function effective(array $granted): array
    {
        $set = array_flip($granted);
        $out = [];
        foreach (self::CATALOG as $key => $p) {
            if (isset($set[$key]) && ($p['parent'] === null || isset($out[$p['parent']]))) {
                $out[$key] = true;
            }
        }
        return array_keys($out);
    }

    /** Rechte der Rolle „Administrator“. @return list<string> */
    public static function everything(): array
    {
        return self::all();
    }

    /** Rechte der Standardrolle: alles außer Verwaltung – exakt, was normale Konten vor Phase 3 durften. @return list<string> */
    public static function standardSet(): array
    {
        return array_values(array_filter(self::all(), static fn (string $k): bool => !self::isAdminKey($k)));
    }

    /** Rechte der Rolle „Betrachter“: ansehen, nichts ändern. @return list<string> */
    public static function viewerSet(): array
    {
        return ['devices.view', 'devices.view_org', 'backup.view', 'dashboard.view', 'dashboard.metrics', 'photos.use', 'drive.use'];
    }
}
