<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Access\Permissions;
use Polder\Metrics\MetricsStore;
use Psr\Http\Message\ResponseInterface;

/**
 * Rechte, Rollen, Organisationen und Limits (docs/API.md „Rechte, Rollen und Limits“): Vererbung Rolle → Konto,
 * Hierarchie, Module, Geräte (eigene, fremde, Organisation), Dashboard-Bereiche, Backups, Verwaltung, Displays,
 * Limits je Art (auch mit Daten über dem Limit), Agent-Konfiguration, Protokoll.
 */
final class AccessTest extends BackupTestCase
{
    private int $now;
    private int $admin;
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $mounts = POLDER_TEST_TMP . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $this->c->set(MetricsStore::class, new MetricsStore($this->db, fn (): int => $this->now, $mounts));
        $this->admin = $this->createUser('active', 'admin@example.org', true);
        $this->adminToken = $this->login($this->admin);
    }

    // --- Hilfen -----------------------------------------------------------------------------------------

    /** @return array{0: int, 1: string} */
    private function user(string $email, ?array $perms = null, ?array $limits = null, bool $admin = false): array
    {
        $id = $this->createUser('active', $email, $admin);
        if ($perms !== null || $limits !== null) {
            $role = $this->role('Rolle ' . $email, $perms ?? Permissions::standardSet(), $limits ?? []);
            $this->patchAccess($id, ['roleId' => $role['id']]);
        }
        return [$id, $this->login($id)];
    }

    /** @return array<string, mixed> */
    private function role(string $name, array $perms, array $limits = []): array
    {
        $res = $this->request('POST', '/admin/roles', ['name' => $name, 'permissions' => $perms, 'limits' => (object) $limits], [], $this->adminToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return array<string, mixed> */
    private function patchAccess(int $user, array $body): array
    {
        $res = $this->request('PATCH', "/admin/users/$user/access", $body, [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return array<string, mixed> */
    private function me(string $token): array
    {
        return $this->json($this->request('GET', '/me', null, [], $token));
    }

    private function assertDenied(ResponseInterface $res, string $permission): void
    {
        $this->assertError($res, 403, 'permission_denied');
        self::assertSame($permission, $this->json($res)['error']['permission'] ?? null);
    }

    private function assertLimit(ResponseInterface $res, string $limit, int $value): void
    {
        $this->assertError($res, 409, 'limit_reached');
        $e = $this->json($res)['error'];
        self::assertSame($limit, $e['limit']);
        self::assertSame($value, $e['value']);
        self::assertArrayHasKey('used', $e);
    }

    /** @param array<string, mixed>|null $ops */
    private function beat(string $token, ?array $ops = null, bool $metrics = true): void
    {
        $this->now += 30;
        $body = ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.9.0'];
        if ($metrics) {
            $body['metrics'] = [
                'sampledAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now), 'intervalSeconds' => 20,
                'cpu' => ['percent' => 12.5, 'max' => 20.0, 'cores' => 2], 'load' => [0.4, 0.3, 0.2],
                'memory' => ['totalBytes' => 4_000_000_000, 'usedBytes' => 2_000_000_000, 'maxUsedBytes' => 3_000_000_000, 'swapTotalBytes' => 0, 'swapUsedBytes' => 0],
                'network' => ['rxBps' => 1200, 'txBps' => 3400, 'maxRxBps' => 9000, 'maxTxBps' => 12000],
                'disk' => ['readBps' => 1, 'writeBps' => 4096], 'uptimeSeconds' => 123456, 'processCount' => 180,
                'filesystems' => [['mount' => '/', 'source' => '/dev/sda1', 'fsType' => 'ext4', 'totalBytes' => 100_000_000_000, 'usedBytes' => 40_000_000_000,
                    'inodesTotal' => 1000, 'inodesUsed' => 10]],
            ];
        }
        if ($ops !== null) {
            $body['ops'] = $ops;
        }
        $res = $this->request('POST', '/agent/heartbeat', $body, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function opsPayload(): array
    {
        return [
            'services' => ['units' => [['name' => 'nginx', 'unit' => 'nginx.service', 'state' => 'active']], 'failedCount' => 0, 'failedUnits' => []],
            'tls' => ['certificates' => 1, 'earliestExpiry' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 5 * 86400), 'domain' => 'a.example.org'],
            'updates' => ['pending' => 2, 'security' => 1, 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now)],
            'rebootRequired' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function dashServer(string $token, string $deviceId): array
    {
        $res = $this->request('GET', '/dashboard', null, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        foreach ($this->json($res)['servers'] as $s) {
            if ($s['device']['id'] === $deviceId) {
                return $s;
            }
        }
        self::fail('Server fehlt im Dashboard');
    }

    // --- Rechte: Vererbung, Hierarchie, Module --------------------------------------------------------------

    public function testStandardUserKeepsTheBehaviourOfBefore(): void
    {
        [, $token] = $this->user('u@example.org');
        $me = $this->me($token);
        self::assertSame(Permissions::standardSet(), $me['permissions']);
        self::assertSame('standard', $me['role']['key']);
        self::assertTrue($me['userMayChooseStartPage']);
        self::assertSame(array_fill_keys(\Polder\Access\Limits::all(), ['limit' => null, 'used' => 0]), $this->limitsOnly($me['limits']));
        self::assertSame([], $me['orgs']);
        // Verwaltung bleibt unsichtbar
        foreach (['/admin/users', '/admin/settings', '/admin/modules', '/admin/storage', '/admin/roles', '/admin/orgs', '/admin/audit', '/admin/access'] as $p) {
            $this->assertError($this->request('GET', $p, null, [], $token), 404, 'not_found');
        }
        self::assertSame(200, $this->request('GET', '/devices', null, [], $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/dashboard', null, [], $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/clients', null, [], $token)->getStatusCode());
    }

    /** @param array<string, array{limit: int|null, used: int|null}> $l @return array<string, array{limit: int|null, used: int|null}> */
    private function limitsOnly(array $l): array
    {
        // retentionDays und uploadKbps haben keine Nutzung (null), alle anderen 0
        foreach (['retentionDays', 'uploadKbps'] as $k) {
            $l[$k]['used'] = 0;
        }
        return $l;
    }

    public function testInstanceAdminHasEverything(): void
    {
        $me = $this->me($this->adminToken);
        self::assertSame(Permissions::all(), $me['permissions']);
        self::assertSame('administrator', $me['role']['key'], 'Administrator ohne eigene Rolle wird als Administrator geführt');
    }

    public function testRoleOverridesInheritAndHierarchyIsEnforced(): void
    {
        $role = $this->role('Dashboard-Leser', ['devices.view', 'dashboard.view', 'dashboard.ops', 'dashboard.ops.processes']);
        [$id, $token] = $this->user('u@example.org');
        $this->patchAccess($id, ['roleId' => $role['id']]);
        self::assertSame(['devices.view', 'dashboard.view', 'dashboard.ops', 'dashboard.ops.processes'], $this->me($token)['permissions']);

        // erlauben: Kind einer vorhandenen Eltern-Recht
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => true]]);
        self::assertContains('dashboard.metrics', $this->me($token)['permissions']);
        // Kind-Recht ohne Eltern ist wirkungslos: backup.configure ohne backup.view
        $this->patchAccess($id, ['permissions' => ['backup.configure' => true]]);
        self::assertNotContains('backup.configure', $this->me($token)['permissions']);
        // verbieten: ein Eltern-Recht nimmt alle Kinder mit
        $this->patchAccess($id, ['permissions' => ['dashboard.ops' => false]]);
        $p = $this->me($token)['permissions'];
        self::assertContains('dashboard.view', $p);
        self::assertNotContains('dashboard.ops', $p);
        self::assertNotContains('dashboard.ops.processes', $p);
        // erben (null): wieder wie die Rolle
        $this->patchAccess($id, ['permissions' => ['dashboard.ops' => null, 'dashboard.metrics' => null, 'backup.configure' => null]]);
        self::assertSame(['devices.view', 'dashboard.view', 'dashboard.ops', 'dashboard.ops.processes'], $this->me($token)['permissions']);
        // Rolle ändern wirkt auf alle Konten
        $this->request('PATCH', '/admin/roles/' . $role['id'], ['permissions' => ['devices.view']], [], $this->adminToken);
        self::assertSame(['devices.view'], $this->me($token)['permissions']);
        // Eingaben prüfen
        $res = $this->request('PATCH', "/admin/users/$id/access", ['permissions' => ['gibt.es.nicht' => true]], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
        $res = $this->request('PATCH', "/admin/users/$id/access", ['roleId' => 99999], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
    }

    public function testRoleLimitsAreInheritedAndOverridable(): void
    {
        $role = $this->role('Begrenzt', Permissions::standardSet(), ['backupServers' => 2, 'displayLinks' => 5]);
        [$id, $token] = $this->user('u@example.org');
        $this->patchAccess($id, ['roleId' => $role['id']]);
        $l = $this->me($token)['limits'];
        self::assertSame(2, $l['backupServers']['limit']);
        self::assertSame(5, $l['displayLinks']['limit']);
        self::assertNull($l['shares']['limit']);
        // Überschreibung: Zahl, null = unbegrenzt, inherit = zurück zur Rolle
        $this->patchAccess($id, ['limits' => ['backupServers' => 10, 'displayLinks' => null]]);
        $l = $this->me($token)['limits'];
        self::assertSame(10, $l['backupServers']['limit']);
        self::assertNull($l['displayLinks']['limit']);
        $this->patchAccess($id, ['limits' => ['backupServers' => 'inherit', 'displayLinks' => 'inherit']]);
        $l = $this->me($token)['limits'];
        self::assertSame(2, $l['backupServers']['limit']);
        self::assertSame(5, $l['displayLinks']['limit']);
        $this->assertError($this->request('PATCH', "/admin/users/$id/access", ['limits' => ['backupServers' => -3]], [], $this->adminToken), 422, 'validation_failed');
    }

    public function testRightsOfADisabledModuleAreIneffective(): void
    {
        [, $token] = $this->user('u@example.org');
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['MODULES' => ['drive']]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $p = $this->me($token)['permissions'];
        self::assertSame(['drive.use', 'drive.share', 'drive.workspaces', 'startpage.choose'], $p);
        $adm = $this->me($this->adminToken)['permissions'];
        self::assertNotContains('dashboard.view', $adm);
        self::assertContains('admin.users', $adm);
        $this->request('PATCH', '/admin/settings', ['settings' => ['MODULES' => ['backup', 'dashboard', 'photos', 'drive']]], [], $this->adminToken);
        self::assertSame(Permissions::standardSet(), $this->me($token)['permissions']);
    }

    public function testStartPageNeedsThePermission(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $this->patchAccess($id, ['permissions' => ['startpage.choose' => false]]);
        $this->assertError($this->request('PATCH', '/me', ['startPage' => 'drive'], [], $token), 403, 'start_page_locked');
        self::assertFalse($this->me($token)['userMayChooseStartPage']);
    }

    // --- Geräte ---------------------------------------------------------------------------------------------

    public function testDevicePermissions(): void
    {
        [, $owner] = $this->user('owner@example.org');
        $pc = $this->pairAgent($owner, 'PC');
        [$viewerId, $viewer] = $this->user('viewer@example.org', Permissions::viewerSet());
        [, $nothing] = $this->user('none@example.org', ['drive.use']);

        $this->assertError($this->request('GET', '/devices', null, [], $nothing), 403, 'permission_denied');
        self::assertSame(200, $this->request('GET', '/devices', null, [], $viewer)->getStatusCode());
        // koppeln: Recht devices.pair
        $res = $this->request('POST', '/devices/pair', ['name' => 'X', 'platform' => 'linux', 'kind' => 'desktop']);
        $code = $this->json($res)['code'];
        $this->assertDenied($this->request('POST', '/devices/pair/approve', ['code' => $code], [], $viewer), 'devices.pair');
        // Gerät und Backups ändern und entfernen
        $own = $this->pairAgentFor($viewerId, $viewer);
        $this->assertDenied($this->request('PATCH', "/devices/$own", ['name' => 'Neu'], [], $viewer), 'backup.configure');
        $this->assertDenied($this->request('POST', "/devices/$own/commands", ['type' => 'backup_now'], [], $viewer), 'backup.configure');
        $this->assertDenied($this->request('POST', "/devices/$own/confirm-backup", [], [], $viewer), 'backup.configure');
        $this->assertDenied($this->request('DELETE', "/devices/$own", null, [], $viewer), 'devices.remove');
        // Fremde Geräte gibt es nicht
        $this->assertError($this->request('GET', "/devices/{$pc['device']}", null, [], $viewer), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/{$pc['device']}/runs", null, [], $viewer), 404, 'not_found');
        $this->assertError($this->request('PATCH', "/devices/{$pc['device']}", ['name' => 'x'], [], $viewer), 404, 'not_found');
        $this->assertError($this->request('DELETE', "/devices/{$pc['device']}", null, [], $viewer), 404, 'not_found');
        // mit allen Rechten (Überschreibung) klappt es
        $this->patchAccess($viewerId, ['permissions' => ['backup.configure' => true, 'devices.remove' => true]]);
        self::assertSame(200, $this->request('PATCH', "/devices/$own", ['name' => 'Neu'], [], $viewer)->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "/devices/$own", null, [], $viewer)->getStatusCode());
    }

    private function pairAgentFor(int $userId, string $token, string $kind = 'desktop'): string
    {
        // Kopplung ohne Rechteprüfung des Testnutzers: Konto bekommt kurz das Recht
        $this->patchAccess($userId, ['permissions' => ['devices.pair' => true]]);
        $id = $this->pairAgent($token, 'Eigenes Gerät', $kind)['device'];
        $this->patchAccess($userId, ['permissions' => ['devices.pair' => null]]);
        return $id;
    }

    public function testOrganisationDevices(): void
    {
        $org = $this->json($this->request('POST', '/admin/orgs', ['name' => 'Acme'], [], $this->adminToken))['id'];
        [$ownerId, $owner] = $this->user('owner@example.org');
        [$orgAdminId, $orgAdmin] = $this->user('oadmin@example.org');
        [$viewerId, $viewer] = $this->user('oview@example.org');
        [$memberId, $member] = $this->user('omember@example.org');
        [, $outsider] = $this->user('out@example.org');
        foreach ([[$ownerId, 'member'], [$orgAdminId, 'admin'], [$viewerId, 'viewer'], [$memberId, 'member']] as [$u, $r]) {
            self::assertSame(204, $this->request('PUT', "/admin/orgs/$org/members/$u", ['role' => $r], [], $this->adminToken)->getStatusCode());
        }
        $pc = $this->pairAgent($owner, 'Org-PC');
        $dev = $pc['device'];
        // Zuordnung nur durch den Eigentümer (Mitglied der Organisation)
        $this->assertError($this->request('PATCH', "/devices/$dev", ['orgId' => $org], [], $outsider), 404, 'not_found');
        $res = $this->request('PATCH', "/devices/$dev", ['orgId' => 99999], [], $owner);
        $this->assertError($res, 422, 'validation_failed');
        $res = $this->request('PATCH', "/devices/$dev", ['orgId' => $org], [], $owner);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($org, $this->json($res)['orgId']);

        $ids = static fn (array $r): array => array_column($r['devices'], 'id');
        self::assertContains($dev, $ids($this->json($this->request('GET', '/devices', null, [], $orgAdmin))));
        self::assertContains($dev, $ids($this->json($this->request('GET', '/devices', null, [], $viewer))));
        self::assertNotContains($dev, $ids($this->json($this->request('GET', '/devices', null, [], $member))), 'Mitglieder sehen nur ihre eigenen');
        self::assertNotContains($dev, $ids($this->json($this->request('GET', '/devices', null, [], $outsider))));
        // Organisations-Administrator verwaltet, Betrachter sieht nur
        self::assertSame(200, $this->request('GET', "/devices/$dev", null, [], $orgAdmin)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/devices/$dev/runs", null, [], $orgAdmin)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/devices/$dev", null, [], $viewer)->getStatusCode());
        $this->assertError($this->request('GET', "/devices/$dev", null, [], $member), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$dev", null, [], $outsider), 404, 'not_found');
        self::assertSame(200, $this->request('PATCH', "/devices/$dev", ['name' => 'Umbenannt'], [], $orgAdmin)->getStatusCode());
        self::assertSame('Umbenannt', $this->json($this->request('GET', "/devices/$dev", null, [], $owner))['name']);
        self::assertSame(202, $this->request('POST', "/devices/$dev/commands", ['type' => 'backup_now'], [], $orgAdmin)->getStatusCode());
        $this->assertDenied($this->request('PATCH', "/devices/$dev", ['name' => 'Nein'], [], $viewer), 'org.manage');
        $this->assertDenied($this->request('POST', "/devices/$dev/commands", ['type' => 'backup_now'], [], $viewer), 'org.manage');
        $this->assertDenied($this->request('DELETE', "/devices/$dev", null, [], $viewer), 'org.manage');
        // Die Organisation legt nur der Eigentümer fest
        $this->assertDenied($this->request('PATCH', "/devices/$dev", ['orgId' => null], [], $orgAdmin), 'org.manage');
        // Sicherungen bleiben beim Eigentümer (mit dessen Backup-Passwort verschlüsselt)
        $res = $this->request('GET', "/devices/$dev/snapshots", null, [], $orgAdmin);
        self::assertContains($res->getStatusCode(), [403, 404], 'kein Zugriff auf die Sicherungen eines anderen Kontos');
        $this->setBackupPassword($orgAdmin);
        $res = $this->request('GET', "/devices/$dev/snapshots", null, $this->unlockHeaders($orgAdmin), $orgAdmin);
        $this->assertError($res, 404, 'not_found');
        // ohne das Recht devices.view_org sieht auch der Organisations-Administrator nichts
        $this->patchAccess($orgAdminId, ['permissions' => ['devices.view_org' => false]]);
        $this->assertError($this->request('GET', "/devices/$dev", null, [], $orgAdmin), 404, 'not_found');
        self::assertNotContains($dev, $ids($this->json($this->request('GET', '/devices', null, [], $orgAdmin))));
        // Mitglied entfernen: Geräte werden wieder persönlich
        self::assertSame(204, $this->request('DELETE', "/admin/orgs/$org/members/$ownerId", null, [], $this->adminToken)->getStatusCode());
        self::assertNull($this->json($this->request('GET', "/devices/$dev", null, [], $owner))['orgId']);
    }

    public function testOrganisationServersShowInTheDashboard(): void
    {
        $org = $this->json($this->request('POST', '/admin/orgs', ['name' => 'Acme'], [], $this->adminToken))['id'];
        [$ownerId, $owner] = $this->user('owner@example.org');
        [$viewerId, $viewer] = $this->user('oview@example.org');
        $this->request('PUT', "/admin/orgs/$org/members/$ownerId", ['role' => 'member'], [], $this->adminToken);
        $this->request('PUT', "/admin/orgs/$org/members/$viewerId", ['role' => 'viewer'], [], $this->adminToken);
        $srv = $this->pairAgent($owner, 'Org-Server', 'server');
        $this->beat($srv['token'], $this->opsPayload());
        $ids = fn (string $t): array => array_column(array_column($this->json($this->request('GET', '/dashboard', null, [], $t))['servers'], 'device'), 'id');
        self::assertNotContains($srv['device'], $ids($viewer));
        $this->request('PATCH', "/devices/{$srv['device']}", ['orgId' => $org], [], $owner);
        self::assertContains($srv['device'], $ids($viewer));
        $res = $this->request('GET', "/dashboard/series?device={$srv['device']}&metric=cpuPercent&range=24h", null, [], $viewer);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(200, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $viewer)->getStatusCode());
    }

    // --- Dashboard-Bereiche ---------------------------------------------------------------------------------

    public function testDiskSizesAndFilesystemsFollowTheSystemRight(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $srv = $this->pairAgent($token, 'Web', 'server');
        $gb = 1_000_000_000;
        $this->beat($srv['token'], $this->opsPayload() + ['details' => ['system' => [
            'checkedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now),
            'blocks' => [['name' => 'nvme0n1', 'kind' => 'nvme', 'model' => 'SSD', 'sizeBytes' => 512 * $gb, 'rotational' => false]],
            'filesystems' => [['mount' => '/', 'fsType' => 'ext4', 'device' => 'nvme0n1p2', 'totalBytes' => 100 * $gb, 'usedBytes' => 40 * $gb]],
        ]]]);
        $sys = $this->json($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token))['system'];
        self::assertSame(512 * $gb, $sys['blocks'][0]['sizeBytes']);
        self::assertSame('/', $sys['filesystems'][0]['mount']);

        $this->patchAccess($id, ['permissions' => ['dashboard.ops.system' => false]]);
        self::assertNull($this->json($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token))['system']);
        $other = $this->user('other@example.org');
        self::assertSame(404, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $other[1])->getStatusCode());
    }

    public function testDashboardSectionsFollowThePermissions(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $srv = $this->pairAgent($token, 'Web', 'server');
        $this->beat($srv['token'], $this->opsPayload());
        $s = $this->dashServer($token, $srv['device']);
        self::assertNotNull($s['current']);
        self::assertNotNull($s['ops']['updates']);
        self::assertContains('security_updates', $s['ops']['alerts']);
        self::assertContains('reboot_required', $s['ops']['alerts']);
        self::assertNotNull($s['connectivity']);

        // einzelner Bereich: Updates
        $this->patchAccess($id, ['permissions' => ['dashboard.ops.updates' => false]]);
        $s = $this->dashServer($token, $srv['device']);
        self::assertNull($s['ops']['updates']);
        self::assertNull($s['ops']['rebootRequired']);
        self::assertNotNull($s['ops']['services']);
        self::assertNotContains('security_updates', $s['ops']['alerts']);
        self::assertNotContains('reboot_required', $s['ops']['alerts']);
        self::assertSame([], $this->json($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token))['updates']);
        // TLS und Dienste
        $this->patchAccess($id, ['permissions' => ['dashboard.ops.tls' => false, 'dashboard.ops.services' => false, 'dashboard.ops.availability' => false]]);
        $s = $this->dashServer($token, $srv['device']);
        self::assertNull($s['ops']['tls']);
        self::assertNull($s['ops']['services']);
        self::assertNull($s['connectivity']);
        $d = $this->json($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token));
        self::assertNull($d['availability']);
        self::assertSame([], $d['tls']);
        // Pakete: Bereich Software
        self::assertSame(200, $this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $token)->getStatusCode());
        $this->patchAccess($id, ['permissions' => ['dashboard.ops.software' => false]]);
        $this->assertDenied($this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $token), 'dashboard.ops.software');
        // alle Betriebsdetails
        $this->patchAccess($id, ['permissions' => ['dashboard.ops' => false]]);
        self::assertNull($this->dashServer($token, $srv['device'])['ops']);
        $this->assertDenied($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token), 'dashboard.ops');
        $this->assertDenied($this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => []], [], $token), 'dashboard.ops.tls');
        // Auslastung und Verlauf
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => false]]);
        $s = $this->dashServer($token, $srv['device']);
        self::assertNull($s['current']);
        self::assertSame([], $s['peaks']);
        $this->assertDenied($this->request('GET', "/dashboard/series?device={$srv['device']}&metric=cpuPercent", null, [], $token), 'dashboard.metrics');
        // Anordnen, Display-Links
        $this->patchAccess($id, ['permissions' => ['dashboard.arrange' => false, 'dashboard.displays' => false]]);
        $this->assertDenied($this->request('PUT', '/dashboard/server-order', ['deviceIds' => [$srv['device']]], [], $token), 'dashboard.arrange');
        $this->assertDenied($this->request('DELETE', '/dashboard/server-order', null, [], $token), 'dashboard.arrange');
        $this->assertDenied($this->request('PATCH', '/dashboard/storage-boxes/u1', ['name' => 'x'], [], $token), 'dashboard.arrange');
        $this->assertDenied($this->request('POST', '/dashboard/displays', ['label' => 'x'], [], $token), 'dashboard.displays');
        $this->assertDenied($this->request('GET', '/dashboard/displays', null, [], $token), 'dashboard.displays');
        // gesamtes Dashboard
        $this->patchAccess($id, ['permissions' => ['dashboard.view' => false]]);
        $this->assertDenied($this->request('GET', '/dashboard', null, [], $token), 'dashboard.view');
        $this->assertDenied($this->request('GET', "/devices/{$srv['device']}/ops", null, [], $token), 'dashboard.view');
    }

    public function testDisplaysShowOnlyWhatTheCreatorMaySeeNow(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $srv = $this->pairAgent($token, 'Web', 'server');
        $this->beat($srv['token'], $this->opsPayload());
        $link = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'TV'], [], $token));
        $show = fn () => $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $link['token']]);
        $d = $this->json($show());
        self::assertNotEmpty($d['servers']);
        // dem Ersteller werden Bereiche entzogen: das Display folgt zum Abrufzeitpunkt
        $with = json_encode($d);
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => false]]);
        $without = json_encode($this->json($show()));
        self::assertNotSame($with, $without);
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => null, 'dashboard.ops' => false]]);
        foreach ($this->json($show())['servers'] as $s) {
            self::assertEmpty($s['ops'] ?? null);
        }
        $this->patchAccess($id, ['permissions' => ['dashboard.ops' => null, 'dashboard.view' => false]]);
        $this->assertError($show(), 403, 'permission_denied');
        // Reihen: Verlauf braucht dashboard.metrics
        $this->patchAccess($id, ['permissions' => ['dashboard.view' => null]]);
        self::assertSame(200, $show()->getStatusCode());
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => false]]);
        $ref = $this->json($show())['servers'][0]['ref'] ?? 'x';
        $res = $this->request('GET', '/display/series?ref=' . $ref . '&metric=cpuPercent', null, ['X-Display-Token' => $link['token']]);
        self::assertContains($res->getStatusCode(), [403, 404]);
    }

    // --- Backups --------------------------------------------------------------------------------------------

    public function testBackupPermissions(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $dev = $this->pairAgent($token, 'PC')['device'];
        $snap = '/devices/' . $dev . '/snapshots';
        $this->patchAccess($id, ['permissions' => ['backup.restore' => false]]);
        $this->assertDenied($this->request('GET', "$snap/abcdef12/download?path=/x", null, [], $token), 'backup.restore');
        $this->assertDenied($this->request('GET', "/devices/$dev/versions?path=/x", null, [], $token), 'backup.restore');
        $this->assertDenied($this->request('GET', "/devices/$dev/database-dumps", null, [], $token), 'backup.restore');
        $this->patchAccess($id, ['permissions' => ['backup.configure' => false]]);
        $this->assertDenied($this->request('POST', "/devices/$dev/browse", ['path' => ''], [], $token), 'backup.configure');
        $this->assertDenied($this->request('POST', "/devices/$dev/databases/scan", [], [], $token), 'backup.configure');
        $this->assertDenied($this->request('PUT', "/devices/$dev/databases/credentials", [], [], $token), 'backup.configure');
        $this->assertDenied($this->request('DELETE', "/devices/$dev/databases/credentials", null, [], $token), 'backup.configure');
        $this->patchAccess($id, ['permissions' => ['backup.view' => false]]);
        $this->assertDenied($this->request('GET', $snap, null, [], $token), 'backup.view');
        $this->assertDenied($this->request('GET', "$snap/abcdef12/ls", null, [], $token), 'backup.view');
        $this->assertDenied($this->request('GET', "/devices/$dev/databases", null, [], $token), 'backup.view');
        $this->assertDenied($this->request('GET', "/devices/$dev/runs", null, [], $token), 'backup.view');
        // Geräteliste bleibt (devices.view)
        self::assertSame(200, $this->request('GET', '/devices', null, [], $token)->getStatusCode());
    }

    public function testShorteningRetentionAndDeletingBackupsNeedTheirPermission(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $dev = $this->pairAgent($token, 'PC')['device'];
        $this->patchAccess($id, ['permissions' => ['backup.delete_snapshots' => false]]);
        $this->assertDenied($this->request('DELETE', "/devices/$dev?deleteBackups=true", null, [], $token), 'backup.delete_snapshots');
        $settings = $this->json($this->request('GET', "/devices/$dev", null, [], $token))['settings'];
        $settings['retention'] = ['keepWithinDays' => 1, 'dailyDays' => 1, 'weeklyDays' => 1, 'monthlyDays' => 1];
        $this->assertDenied($this->request('PATCH', "/devices/$dev", ['settings' => $settings], [], $token), 'backup.delete_snapshots');
    }

    public function testAgentFollowsTheOwnersBackupRight(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $this->setBackupPassword($token);
        $pc = $this->pairAgent($token, 'PC');
        $repo = $this->createRepo($pc['token']);
        $auth = fn (string $m): ResponseInterface => $this->request('GET', '/internal/restic-auth', null, [
            'X-Original-URI' => "/restic/$repo/data/" . str_repeat('ab', 32), 'X-Original-Method' => $m,
            'Authorization' => 'Basic ' . base64_encode($pc['device'] . ':' . $pc['token']),
        ]);
        self::assertSame(204, $auth('POST')->getStatusCode());
        $this->patchAccess($id, ['permissions' => ['backup.view' => false]]);
        self::assertSame(403, $auth('POST')->getStatusCode());
        self::assertSame(403, $auth('GET')->getStatusCode());
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $pc['token']));
        self::assertFalse($cfg['allowed']['backup']);
    }

    // --- Verwaltung -----------------------------------------------------------------------------------------

    public function testAdminAreasAreSeparatePermissions(): void
    {
        $map = [
            'admin.users' => ['/admin/users'], 'admin.orgs' => ['/admin/orgs', '/admin/roles'], 'admin.settings' => ['/admin/settings'],
            'admin.modules' => ['/admin/modules'], 'admin.storage' => ['/admin/storage'], 'admin.audit' => ['/admin/audit'],
        ];
        $all = array_merge(...array_values($map));
        $i = 0;
        foreach ($map as $perm => $paths) {
            [, $t] = $this->user('p' . $i++ . '@example.org', array_merge(Permissions::standardSet(), [$perm]));
            foreach ($all as $p) {
                $res = $this->request('GET', $p, null, [], $t);
                if (in_array($p, $paths, true)) {
                    self::assertSame(200, $res->getStatusCode(), "$perm → $p: " . $res->getBody());
                } elseif ($p === '/admin/roles' && $perm === 'admin.users') {
                    self::assertSame(200, $res->getStatusCode());
                } else {
                    $this->assertError($res, 404, 'not_found');
                }
            }
        }
        // /clients: Koppeln oder Client-Verwaltung
        [, $onlyClients] = $this->user('c@example.org', ['admin.clients']);
        self::assertSame(200, $this->request('GET', '/clients', null, [], $onlyClients)->getStatusCode());
        [, $none] = $this->user('n@example.org', ['drive.use']);
        $this->assertError($this->request('GET', '/clients', null, [], $none), 403, 'permission_denied');
    }

    public function testNoPrivilegeEscalationThroughAccountManagement(): void
    {
        [$mid, $mgr] = $this->user('mgr@example.org', array_merge(Permissions::standardSet(), ['admin.users', 'admin.orgs']));
        [$tid] = $this->user('target@example.org');
        // Administrator-Recht und Instanz-Administratoren bleiben Instanz-Administratoren vorbehalten
        $this->assertDenied($this->request('PATCH', "/admin/users/$tid", ['isAdmin' => true], [], $mgr), 'instance_admin');
        $this->assertDenied($this->request('POST', '/admin/users', ['email' => 'x@example.org', 'password' => 'xxxxxxxxxxxxx', 'isAdmin' => true], [], $mgr), 'instance_admin');
        $this->assertDenied($this->request('PATCH', "/admin/users/{$this->admin}", ['status' => 'blocked'], [], $mgr), 'instance_admin');
        $this->assertDenied($this->request('POST', "/admin/users/{$this->admin}/password", ['password' => 'xxxxxxxxxxxxx'], [], $mgr), 'instance_admin');
        $this->assertDenied($this->request('PATCH', "/admin/users/{$this->admin}/access", ['roleId' => 1], [], $mgr), 'instance_admin');
        // nur Rechte vergeben, die man selbst hat
        $res = $this->request('PATCH', "/admin/users/$tid/access", ['permissions' => ['admin.settings' => true]], [], $mgr);
        $this->assertDenied($res, 'admin.settings');
        $res = $this->request('PATCH', "/admin/users/$tid/access", ['permissions' => ['admin.audit' => true]], [], $mgr);
        $this->assertDenied($res, 'admin.audit');
        $this->patchAccess($mid, ['permissions' => ['admin.audit' => true]]);
        $res = $this->request('PATCH', "/admin/users/$tid/access", ['permissions' => ['admin.audit' => true]], [], $mgr);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $admRole = array_values(array_filter($this->json($this->request('GET', '/admin/roles', null, [], $mgr))['roles'], fn ($r) => $r['key'] === 'administrator'))[0];
        $this->assertError($this->request('PATCH', "/admin/users/$tid/access", ['roleId' => $admRole['id']], [], $mgr), 403, 'permission_denied');
        $this->assertError($this->request('POST', '/admin/roles', ['name' => 'Mächtig', 'permissions' => ['admin.settings']], [], $mgr), 403, 'permission_denied');
        // eigene Rechte darf er weitergeben
        $res = $this->request('POST', '/admin/roles', ['name' => 'Gleich', 'permissions' => ['devices.view', 'admin.audit']], [], $mgr);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testRolesCrudAndProtection(): void
    {
        $roles = $this->json($this->request('GET', '/admin/roles', null, [], $this->adminToken))['roles'];
        self::assertSame(['standard', 'betrachter', 'administrator'], array_column($roles, 'key'));
        self::assertSame(Permissions::standardSet(), $roles[0]['permissions']);
        // anlegen: unbekannte Rechte → 422, Kind ohne Eltern wird entfernt
        $this->assertError($this->request('POST', '/admin/roles', ['name' => 'X', 'permissions' => ['nope']], [], $this->adminToken), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/admin/roles', ['permissions' => []], [], $this->adminToken), 422, 'validation_failed');
        $r = $this->role('Prozess-Beobachter', ['dashboard.ops.processes', 'devices.view'], ['backupServers' => 1]);
        self::assertSame(['devices.view'], $r['permissions']);
        self::assertSame('prozess-beobachter', $r['key']);
        $same = $this->role('Prozess Beobachter', []);
        self::assertSame('prozess-beobachter-2', $same['key']);
        // ändern
        $res = $this->request('PATCH', '/admin/roles/' . $r['id'], ['name' => 'Beobachter', 'permissions' => ['devices.view', 'dashboard.view'], 'limits' => ['shares' => 3]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $u = $this->json($res);
        self::assertSame('Beobachter', $u['name']);
        self::assertSame(['devices.view', 'dashboard.view'], $u['permissions']);
        self::assertEquals(['shares' => 3], (array) $u['limits']);
        // Schutz: mitgelieferte nicht löschbar, benutzte nicht löschbar
        $this->assertError($this->request('DELETE', '/admin/roles/' . $roles[0]['id'], null, [], $this->adminToken), 409, 'builtin_role');
        [$uid] = $this->user('u@example.org');
        $this->patchAccess($uid, ['roleId' => $r['id']]);
        $this->assertError($this->request('DELETE', '/admin/roles/' . $r['id'], null, [], $this->adminToken), 409, 'role_in_use');
        $this->patchAccess($uid, ['roleId' => $roles[0]['id']]);
        self::assertSame(204, $this->request('DELETE', '/admin/roles/' . $r['id'], null, [], $this->adminToken)->getStatusCode());
        $this->assertError($this->request('DELETE', '/admin/roles/' . $r['id'], null, [], $this->adminToken), 404, 'not_found');
        // Katalog
        $cat = $this->json($this->request('GET', '/admin/access', null, [], $this->adminToken));
        self::assertSame(Permissions::all(), array_column($cat['permissions'], 'key'));
        self::assertSame(['owner', 'admin', 'member', 'viewer'], $cat['orgRoles']);
    }

    public function testOrganisationsAdmin(): void
    {
        $org = $this->json($this->request('POST', '/admin/orgs', ['name' => '  Acme  '], [], $this->adminToken));
        self::assertSame('Acme', $org['name']);
        $this->assertError($this->request('POST', '/admin/orgs', ['name' => ''], [], $this->adminToken), 422, 'validation_failed');
        self::assertSame(204, $this->request('PATCH', '/admin/orgs/' . $org['id'], ['name' => 'Acme AG'], [], $this->adminToken)->getStatusCode());
        [$a] = $this->user('a@example.org');
        [$b] = $this->user('b@example.org');
        $put = fn (int $u, string $r): ResponseInterface => $this->request('PUT', "/admin/orgs/{$org['id']}/members/$u", ['role' => $r], [], $this->adminToken);
        self::assertSame(204, $put($a, 'owner')->getStatusCode());
        self::assertSame(204, $put($b, 'member')->getStatusCode());
        $this->assertError($put($b, 'chef'), 422, 'validation_failed');
        $this->assertError($this->request('PUT', "/admin/orgs/{$org['id']}/members/99999", ['role' => 'member'], [], $this->adminToken), 404, 'not_found');
        $members = $this->json($this->request('GET', "/admin/orgs/{$org['id']}/members", null, [], $this->adminToken))['members'];
        self::assertSame([['a@example.org', 'owner'], ['b@example.org', 'member']], array_map(fn ($m) => [$m['email'], $m['role']], $members));
        // letzter Eigentümer bleibt
        $this->assertError($put($a, 'member'), 409, 'last_owner');
        $this->assertError($this->request('DELETE', "/admin/orgs/{$org['id']}/members/$a", null, [], $this->adminToken), 409, 'last_owner');
        // Konto-Detail zeigt Mitgliedschaften; /me ebenso
        $acc = $this->json($this->request('GET', "/admin/users/$b/access", null, [], $this->adminToken));
        self::assertSame([['orgId' => $org['id'], 'name' => 'Acme AG', 'role' => 'member']], $acc['orgs']);
        $list = $this->json($this->request('GET', '/admin/orgs', null, [], $this->adminToken))['orgs'];
        self::assertSame(2, $list[0]['members']);
        // Löschen: Geräte werden wieder persönlich
        self::assertSame(204, $this->request('DELETE', '/admin/orgs/' . $org['id'], null, [], $this->adminToken)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', '/admin/orgs', null, [], $this->adminToken))['orgs']);
    }

    public function testChangesAreWrittenToTheAuditLog(): void
    {
        $role = $this->role('Neu', ['devices.view']);
        $this->request('PATCH', '/admin/roles/' . $role['id'], ['permissions' => ['devices.view', 'backup.view']], [], $this->adminToken);
        [$uid] = $this->user('u@example.org');
        $this->patchAccess($uid, ['roleId' => $role['id'], 'permissions' => ['drive.use' => true], 'limits' => ['shares' => 2]]);
        $org = $this->json($this->request('POST', '/admin/orgs', ['name' => 'O'], [], $this->adminToken))['id'];
        $this->request('PATCH', "/admin/orgs/$org", ['name' => 'O2'], [], $this->adminToken);
        $this->request('PUT', "/admin/orgs/$org/members/$uid", ['role' => 'owner'], [], $this->adminToken);
        $this->request('DELETE', "/admin/roles/{$role['id']}", null, [], $this->adminToken);
        $entries = $this->json($this->request('GET', '/admin/audit?limit=100', null, [], $this->adminToken))['entries'];
        $events = array_column($entries, 'event');
        foreach (['role_created', 'role_changed', 'user_access_changed', 'org_created', 'org_renamed', 'org_member_set'] as $e) {
            self::assertContains($e, $events, $e);
        }
        $changed = array_values(array_filter($entries, fn ($e) => $e['event'] === 'role_changed'))[0];
        self::assertSame(['backup.view'], $changed['details']['permissions']['added']);
        self::assertSame($this->admin, $changed['userId']);
        $acc = array_values(array_filter($entries, fn ($e) => $e['event'] === 'user_access_changed'))[0];
        self::assertSame($uid, $acc['details']['target']);
        // Filter und Seiten
        $only = $this->json($this->request('GET', '/admin/audit?event=org_created', null, [], $this->adminToken))['entries'];
        self::assertSame(['org_created'], array_unique(array_column($only, 'event')));
        $page = $this->json($this->request('GET', '/admin/audit?limit=2', null, [], $this->adminToken))['entries'];
        self::assertCount(2, $page);
        $older = $this->json($this->request('GET', '/admin/audit?limit=2&before=' . $page[1]['id'], null, [], $this->adminToken))['entries'];
        self::assertLessThan($page[1]['id'], $older[0]['id']);
    }

    public function testCreatingAndPromotingAccountsKeepsRolesInSync(): void
    {
        $res = $this->request('POST', '/admin/users', ['email' => 'neu@example.org', 'password' => 'xxxxxxxxxxxxx'], [], $this->adminToken);
        $id = $this->json($res)['id'];
        self::assertSame('standard', $this->json($this->request('GET', "/admin/users/$id/access", null, [], $this->adminToken))['roleKey']);
        $this->request('PATCH', "/admin/users/$id", ['isAdmin' => true], [], $this->adminToken);
        self::assertSame('administrator', $this->json($this->request('GET', "/admin/users/$id/access", null, [], $this->adminToken))['roleKey']);
        $this->request('PATCH', "/admin/users/$id", ['isAdmin' => false], [], $this->adminToken);
        self::assertSame('standard', $this->json($this->request('GET', "/admin/users/$id/access", null, [], $this->adminToken))['roleKey']);
        $list = $this->json($this->request('GET', '/admin/users', null, [], $this->adminToken))['users'];
        self::assertArrayHasKey('roleId', $list[0]);
    }

    // --- Fotos und Dateien -------------------------------------------------------------------------------------

    public function testPhotosAndDriveRoutesNeedTheirPermissions(): void
    {
        [, $none] = $this->user('none@example.org', ['devices.view']);
        foreach (['/media', '/albums', '/trash/empty', '/sync/state', '/people'] as $p) {
            $m = $p === '/trash/empty' ? 'POST' : 'GET';
            $this->assertDenied($this->request($m, $p, null, [], $none), 'photos.use');
        }
        $this->assertDenied($this->request('GET', '/files/folders/root/children', null, [], $none), 'drive.use');
        $this->assertDenied($this->request('GET', '/files/usage', null, [], $none), 'drive.use');
        $this->assertDenied($this->request('GET', '/invitations', null, [], $none), 'drive.use');
        $this->assertDenied($this->request('GET', '/workspaces', null, [], $none), 'drive.workspaces');
        [, $drive] = $this->user('drive@example.org', ['drive.use']);
        self::assertSame(200, $this->request('GET', '/files/folders/root/children', null, [], $drive)->getStatusCode());
        $this->assertDenied($this->request('GET', '/workspaces', null, [], $drive), 'drive.workspaces');
        $this->assertDenied($this->request('POST', '/files/nodes/' . '11111111-1111-4111-8111-111111111111' . '/shares', ['email' => 'a@example.org', 'role' => 'viewer'], [], $drive), 'drive.share');
        $this->assertDenied($this->request('POST', '/uploads', ['sha256' => str_repeat('a', 64), 'size' => 3], [], $drive), 'photos.use');
        [, $photos] = $this->user('photos@example.org', ['photos.use']);
        self::assertSame(200, $this->request('GET', '/media', null, [], $photos)->getStatusCode());
        $this->assertDenied($this->request('GET', '/files/folders/root/children', null, [], $photos), 'drive.use');
    }

    // --- Limits ---------------------------------------------------------------------------------------------

    public function testDeviceCountLimitsAreSeparateForServersAndPcs(): void
    {
        [$id, $token] = $this->user('u@example.org', null, ['backupServers' => 1, 'backupDesktops' => 2]);
        $s1 = $this->pairAgent($token, 'S1', 'server');
        // zweiter Server: Limit erreicht
        $res = $this->request('POST', '/devices/pair', ['name' => 'S2', 'platform' => 'linux', 'kind' => 'server']);
        $code = $this->json($res)['code'];
        $res = $this->request('POST', '/devices/pair/approve', ['code' => $code], [], $token);
        $this->assertLimit($res, 'backupServers', 1);
        self::assertSame(1, $this->json($res)['error']['used']);
        // PCs zählen getrennt
        $this->pairAgent($token, 'PC1', 'desktop');
        $this->pairAgent($token, 'PC2', 'desktop');
        $res = $this->request('POST', '/devices/pair', ['name' => 'PC3', 'platform' => 'linux', 'kind' => 'desktop']);
        $this->assertLimit($this->request('POST', '/devices/pair/approve', ['code' => $this->json($res)['code']], [], $token), 'backupDesktops', 2);
        // Ersetzen eines Geräts zählt nicht zusätzlich
        $new = $this->pairAgent($token, 'S1 neu', 'server', null, $s1['device']);
        self::assertNotSame($s1['device'], $new['device']);
        // Gerät entfernen schafft Platz
        $this->request('DELETE', '/devices/' . $new['device'], null, [], $token);
        self::assertSame(200, $this->request('POST', '/devices/pair/approve', ['code' => $code], [], $token)->getStatusCode());
        // /me zeigt Limit und Nutzung
        $l = $this->me($token)['limits'];
        self::assertSame(['limit' => 1, 'used' => 1], $l['backupServers']);
        self::assertSame(['limit' => 2, 'used' => 2], $l['backupDesktops']);
    }

    public function testExistingDevicesStayWhenTheLimitIsLowered(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $a = $this->pairAgent($token, 'A', 'server');
        $b = $this->pairAgent($token, 'B', 'server');
        $this->patchAccess($id, ['limits' => ['backupServers' => 1]]);
        $ids = array_column($this->json($this->request('GET', '/devices', null, [], $token))['devices'], 'id');
        self::assertContains($a['device'], $ids);
        self::assertContains($b['device'], $ids);
        self::assertSame(200, $this->request('GET', '/agent/config', null, [], $b['token'])->getStatusCode());
        // neu koppeln gleicher Installation (Weiterverwendung) bleibt möglich, ein neues Gerät nicht
        $res = $this->request('POST', '/devices/pair', ['name' => 'C', 'platform' => 'linux', 'kind' => 'server']);
        $this->assertLimit($this->request('POST', '/devices/pair/approve', ['code' => $this->json($res)['code']], [], $token), 'backupServers', 1);
        // Limit 0 sperrt jede neue Kopplung
        $this->patchAccess($id, ['limits' => ['backupDesktops' => 0]]);
        $res = $this->request('POST', '/devices/pair', ['name' => 'P', 'platform' => 'linux', 'kind' => 'desktop']);
        $this->assertLimit($this->request('POST', '/devices/pair/approve', ['code' => $this->json($res)['code']], [], $token), 'backupDesktops', 0);
    }

    public function testDisplayLinkLimit(): void
    {
        [$id, $token] = $this->user('u@example.org', null, ['displayLinks' => 1]);
        $first = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'A'], [], $token));
        $this->assertLimit($this->request('POST', '/dashboard/displays', ['label' => 'B'], [], $token), 'displayLinks', 1);
        $this->request('DELETE', '/dashboard/displays/' . $first['id'], null, [], $token);
        self::assertSame(201, $this->request('POST', '/dashboard/displays', ['label' => 'B'], [], $token)->getStatusCode());
        // bestehende Links über einem gesenkten Limit bleiben nutzbar
        $this->patchAccess($id, ['limits' => ['displayLinks' => 0]]);
        $active = array_filter($this->json($this->request('GET', '/dashboard/displays', null, [], $token))['displays'], fn ($d) => ($d['revokedAt'] ?? null) === null);
        self::assertCount(1, $active);
        $this->assertLimit($this->request('POST', '/dashboard/displays', ['label' => 'C'], [], $token), 'displayLinks', 0);
    }

    public function testRetentionLimitBlocksOnlyLongerRetention(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $dev = $this->pairAgent($token, 'PC')['device'];
        $settings = $this->json($this->request('GET', "/devices/$dev", null, [], $token))['settings'];
        $max = max($settings['retention']);
        $this->patchAccess($id, ['limits' => ['retentionDays' => 100]]);
        // unverändert speichern ist erlaubt (bestehende Daten über dem Limit bleiben)
        self::assertSame(200, $this->request('PATCH', "/devices/$dev", ['settings' => $settings], [], $token)->getStatusCode());
        // kürzer: erlaubt (Unlock nötig, falls verkürzt wird – hier wird nur gekürzt, wenn ein Passwort gesetzt ist)
        // länger als gespeichert und über dem Limit: blockiert
        $longer = $settings;
        $longer['retention']['monthlyDays'] = $max + 100;
        $this->assertLimit($this->request('PATCH', "/devices/$dev", ['settings' => $longer], [], $token), 'retentionDays', 100);
        // mit größerem Limit klappt es
        $this->patchAccess($id, ['limits' => ['retentionDays' => $max + 100]]);
        self::assertSame(200, $this->request('PATCH', "/devices/$dev", ['settings' => $longer], [], $token)->getStatusCode());
    }

    public function testAgentConfigCarriesAllowedFunctionsAndBandwidth(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $pc = $this->pairAgent($token, 'PC');
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $pc['token']));
        self::assertSame(['backup' => true, 'metrics' => true, 'ops' => true, 'sync' => true, 'proxyJobs' => true], array_diff_key($cfg['allowed'], ['opsParts' => 1]));
        self::assertSame(array_keys(Permissions::OPS_PARTS), $cfg['allowed']['opsParts']);
        self::assertNull($cfg['limits']['uploadKbps']);
        self::assertSame(0, $cfg['settings']['uploadLimitKBps']);
        // Bandbreite: 0 (unbegrenzt) → Limit des Kontos, sonst der kleinere Wert
        $this->patchAccess($id, ['limits' => ['uploadKbps' => 500]]);
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $pc['token']));
        self::assertSame(500, $cfg['limits']['uploadKbps']);
        self::assertSame(500, $cfg['settings']['uploadLimitKBps']);
        $settings = $this->json($this->request('GET', "/devices/{$pc['device']}", null, [], $token))['settings'];
        $settings['uploadLimitKBps'] = 200;
        $this->request('PATCH', "/devices/{$pc['device']}", ['settings' => $settings], [], $token);
        self::assertSame(200, $this->json($this->request('GET', '/agent/config', null, [], $pc['token']))['settings']['uploadLimitKBps']);
        $settings['uploadLimitKBps'] = 9000;
        $this->request('PATCH', "/devices/{$pc['device']}", ['settings' => $settings], [], $token);
        self::assertSame(500, $this->json($this->request('GET', '/agent/config', null, [], $pc['token']))['settings']['uploadLimitKBps']);
        // Rechte ändern die erlaubten Funktionen
        $this->patchAccess($id, ['permissions' => ['dashboard.metrics' => false, 'dashboard.ops.tls' => false, 'drive.use' => false]]);
        $cfg = $this->json($this->request('GET', '/agent/config', null, [], $pc['token']));
        self::assertFalse($cfg['allowed']['metrics']);
        self::assertFalse($cfg['allowed']['sync']);
        self::assertNotContains('tls', $cfg['allowed']['opsParts']);
    }

    public function testBackupStorageLimitStopsNewDataOnly(): void
    {
        [$id, $token] = $this->user('u@example.org');
        $this->setBackupPassword($token);
        $pc = $this->pairAgent($token, 'PC');
        $repo = $this->createRepo($pc['token']);
        $this->db->exec('UPDATE backup_repos SET size_bytes = 5000 WHERE id = ?', [$repo]);
        $call = fn (string $m, string $path): int => $this->request('GET', '/internal/restic-auth', null, [
            'X-Original-URI' => "/restic/$repo/$path", 'X-Original-Method' => $m,
            'Authorization' => 'Basic ' . base64_encode($pc['device'] . ':' . $pc['token']),
        ])->getStatusCode();
        $data = 'data/' . str_repeat('cd', 32);
        $this->patchAccess($id, ['limits' => ['storageBackupBytes' => 10000]]);
        self::assertSame(204, $call('POST', $data));
        $this->patchAccess($id, ['limits' => ['storageBackupBytes' => 5000]]);
        self::assertSame(403, $call('POST', $data), 'über dem Limit: keine neuen Daten');
        self::assertSame(204, $call('GET', $data), 'Lesen bleibt');
        self::assertSame(204, $call('POST', 'locks/' . str_repeat('ef', 32)), 'Sperren bleiben möglich');
        self::assertSame(5000, $this->me($token)['limits']['storageBackupBytes']['used']);
    }
}
