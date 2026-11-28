<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Polder\Access\Limits;
use Polder\Access\PermissionGate;
use Polder\Access\Permissions;
use Polder\Access\Policy;

/** Rechte-Katalog: Hierarchie, Mengen der Standardrollen, Limits-Prüfung und Pfad → Recht. */
final class PermissionsTest extends TestCase
{
    public function testEveryParentExistsAndComesBeforeItsChildren(): void
    {
        $seen = [];
        foreach (Permissions::all() as $k) {
            $p = Permissions::parent($k);
            self::assertTrue($p === null || isset($seen[$p]), "$k: Eltern-Recht fehlt oder steht danach");
            $seen[$k] = true;
        }
    }

    /** Die Oberfläche (Mein Konto) führt eine eigene Liste der Limits: Schlüssel, Einheit und Reihenfolge müssen zum Server passen. */
    public function testWebLimitInfoMatchesServerCatalog(): void
    {
        $js = file_get_contents(dirname(__DIR__, 3) . '/web/js/access.js');
        self::assertIsString($js);
        self::assertSame(1, preg_match('/export const LIMIT_INFO = \{(.*?)\n\};/s', $js, $block), 'LIMIT_INFO nicht gefunden');
        preg_match_all("/^\s*(\w+): \{ get label\(\) \{ return t\('[^']*'\); \}, unit: '(\w+)' \},?$/m", $block[1], $m, PREG_SET_ORDER);
        $web = [];
        foreach ($m as $row) {
            $web[$row[1]] = $row[2];
        }
        $server = [];
        foreach (Limits::describe() as $l) {
            $server[$l['key']] = $l['unit'];
        }
        self::assertNotSame([], $server);
        self::assertSame($server, $web, 'LIMIT_INFO (web/js/access.js) und Limits::CATALOG weichen ab');
    }

    public function testOnlyPhotosShareIsReserved(): void
    {
        $reserved = array_column(array_filter(Permissions::describe(), static fn (array $p): bool => $p['reserved']), 'key');
        self::assertSame(['photos.share'], $reserved, 'Reservierte Rechte sind im Katalog gekennzeichnet (Oberfläche: „noch ohne Funktion“)');
    }

    public function testChildWithoutParentIsIneffective(): void
    {
        // Kind ohne Eltern: wirkungslos
        self::assertSame([], Permissions::effective(['dashboard.ops.processes']));
        self::assertSame(['dashboard.view'], Permissions::effective(['dashboard.view', 'dashboard.ops.processes']));
        self::assertSame(['dashboard.view', 'dashboard.ops', 'dashboard.ops.processes'], Permissions::effective(['dashboard.ops.processes', 'dashboard.ops', 'dashboard.view']));
        // Mehrere Ebenen: fehlt die mittlere, fällt das Kind weg
        self::assertSame(['dashboard.view'], Permissions::effective(['dashboard.view', 'dashboard.ops.tls']));
        self::assertSame(['devices.view', 'devices.pair', 'devices.view_org'], Permissions::effective(['devices.pair', 'devices.view', 'devices.view_org', 'backup.configure']));
        self::assertSame([], Permissions::effective(['devices.pair', 'devices.view_org']));
    }

    public function testAncestorsAndChildren(): void
    {
        self::assertSame(['dashboard.ops', 'dashboard.view'], Permissions::ancestors('dashboard.ops.http'));
        self::assertContains('dashboard.ops.processes', Permissions::children('dashboard.ops'));
        self::assertCount(9, Permissions::children('dashboard.ops'));
        self::assertSame(array_values(Permissions::OPS_PARTS), array_values(array_filter(Permissions::all(), static fn (string $k): bool => str_starts_with($k, 'dashboard.ops.'))));
    }

    public function testNormalizeDropsUnknownAndDuplicates(): void
    {
        self::assertSame(['devices.view', 'drive.use'], Permissions::normalize(['drive.use', 'x.y', 'devices.view', 'drive.use', 5]));
    }

    public function testDescribeCarriesDepthForTheTree(): void
    {
        $by = array_column(Permissions::describe(), null, 'key');
        self::assertSame(0, $by['dashboard.view']['depth']);
        self::assertSame(2, $by['dashboard.ops.services']['depth']);
        self::assertSame('dashboard.ops', $by['dashboard.ops.services']['parent']);
        self::assertSame('Processes', $by['dashboard.ops.processes']['label']);
    }

    public function testBuiltinRoleSets(): void
    {
        $std = Permissions::standardSet();
        self::assertSame([], array_filter($std, [Permissions::class, 'isAdminKey']), 'Standard enthält keine Verwaltung');
        self::assertContains('startpage.choose', $std);
        self::assertContains('backup.delete_snapshots', $std);
        self::assertSame($std, Permissions::effective($std), 'jede Rolle ist in sich schlüssig');
        self::assertSame(Permissions::viewerSet(), Permissions::effective(Permissions::viewerSet()));
        self::assertNotContains('backup.configure', Permissions::viewerSet());
        self::assertSame(Permissions::all(), Permissions::everything());
        self::assertSame(['standard', 'betrachter', 'administrator'], array_keys(Policy::builtinRoles()));
    }

    public function testLimitValidation(): void
    {
        [$ok, $err] = Limits::validate(['backupServers' => 3, 'storagePhotosBytes' => null, 'shares' => 0]);
        self::assertSame(['backupServers' => 3, 'storagePhotosBytes' => null, 'shares' => 0], $ok);
        self::assertSame([], $err);
        [, $err] = Limits::validate(['backupServers' => -1, 'x' => 1, 'shares' => '5', 'displayLinks' => 1.5]);
        self::assertSame(['limits.backupServers', 'limits.x', 'limits.shares', 'limits.displayLinks'], array_keys($err));
        self::assertTrue(Limits::exists('uploadKbps'));
        self::assertCount(9, Limits::all());
    }

    public function testPathsMapToPermissions(): void
    {
        $f = PermissionGate::permissionsFor(...);
        self::assertSame(['photos.use'], $f('GET', '/media'));
        self::assertSame(['photos.use'], $f('POST', '/uploads'));
        self::assertSame(['photos.use', 'drive.use'], $f('PATCH', '/uploads/abc'));
        self::assertSame(['drive.use'], $f('GET', '/files/folders/root/children'));
        self::assertSame(['drive.share'], $f('POST', '/files/nodes/abc/shares'));
        self::assertSame(['drive.share'], $f('DELETE', '/files/shares/abc'));
        self::assertSame(['drive.workspaces'], $f('GET', '/workspaces'));
        self::assertSame(['drive.workspaces'], $f('POST', '/workspace-links'));
        self::assertSame(['backup.view', 'devices.pair'], $f('PUT', '/backup/password'));
        self::assertNull($f('GET', '/devices'));
        self::assertNull($f('GET', '/admin/users'));
        self::assertNull($f('GET', '/me'));
        self::assertSame(['photos.use', 'drive.use'], $f('GET', '/devices/self/proxy-jobs'));
    }

    public function testAdminKeysAreRecognised(): void
    {
        self::assertTrue(Permissions::isAdminKey('admin.audit'));
        self::assertFalse(Permissions::isAdminKey('dashboard.view'));
        self::assertSame('devices', Permissions::module('devices.pair'));
        self::assertNull(Permissions::module('startpage.choose'));
    }
}
