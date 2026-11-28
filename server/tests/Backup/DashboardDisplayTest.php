<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Metrics\MetricsStore;
use Polder\Storage\StoragePool;
use Psr\Http\Message\ResponseInterface;

/**
 * Dashboard-Displays (Links ohne Anmeldung) und Namen der Storage Boxen: Anlegen/Widerrufen, öffentlicher Abruf
 * nur mit X-Display-Token, Positivliste ohne IDs/Hostdetails/Pfade/Einstellungen, an das Display gebundene
 * Referenzen für Reihen, lastUsedAt höchstens minütlich, Rechte beim Umbenennen, alphabetische Sortierung.
 */
final class DashboardDisplayTest extends BackupTestCase
{
    private const GB = 1_000_000_000;

    private int $now;
    private string $mounts;
    private MetricsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $this->mounts = POLDER_TEST_TMP . '/mounts';
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $this->store = new MetricsStore($this->db, fn (): int => $this->now, $this->mounts);
        $this->c->set(MetricsStore::class, $this->store);
    }

    /** @return array<string, mixed> */
    private static function fs(string $mount, int $total, int $used, string $source = '/dev/sda1', string $type = 'ext4', mixed $box = null): array
    {
        return ['mount' => $mount, 'fsType' => $type, 'source' => $source, 'totalBytes' => $total, 'usedBytes' => $used,
                'inodesTotal' => 1000, 'inodesUsed' => 10, 'storageBox' => $box];
    }

    /** @param list<array<string, mixed>> $filesystems */
    private function beat(string $token, array $filesystems, float $cpu = 12.5): void
    {
        $this->now += 30;
        $res = $this->request('POST', '/agent/heartbeat', [
            'status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.7.3', 'osVersion' => 'Debian GNU/Linux 13 (trixie)',
            'metrics' => [
                'sampledAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now), 'intervalSeconds' => 20,
                'cpu' => ['percent' => $cpu, 'max' => $cpu + 10, 'cores' => 2], 'load' => [0.4, 0.3, 0.2],
                'memory' => ['totalBytes' => 4 * self::GB, 'usedBytes' => 2 * self::GB, 'maxUsedBytes' => 3 * self::GB, 'swapTotalBytes' => 0, 'swapUsedBytes' => 0],
                'network' => ['rxBps' => 1200, 'txBps' => 3400, 'maxRxBps' => 9000, 'maxTxBps' => 12000],
                'disk' => ['readBps' => 1, 'writeBps' => 4096], 'uptimeSeconds' => 123456, 'processCount' => 180,
                'filesystems' => $filesystems,
            ],
        ], [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array{id: string, token: string, url: string} */
    private function createDisplay(string $userToken, string $label = 'Büro-Monitor', bool $desktops = false): array
    {
        $res = $this->request('POST', '/dashboard/displays', ['label' => $label, 'includeDesktops' => $desktops], [], $userToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertIsString($d['id']);
        self::assertIsString($d['token']);
        self::assertIsString($d['url']);
        return ['id' => $d['id'], 'token' => $d['token'], 'url' => $d['url']];
    }

    private function display(string $token, string $path = '/display/dashboard'): ResponseInterface
    {
        return $this->request('GET', $path, null, ['X-Display-Token' => $token]);
    }

    /** @return array<string, mixed> */
    private function displayJson(string $token, string $path = '/display/dashboard'): array
    {
        $res = $this->display($token, $path);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return array<string, mixed> */
    private function dashboard(string $userToken, string $query = ''): array
    {
        $res = $this->request('GET', '/dashboard' . $query, null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function cli(array $argv): array
    {
        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(array_merge(['polder'], $argv), new Output($mem, $mem));
        rewind($mem);
        return [$code, (string) stream_get_contents($mem)];
    }

    public function testCreateListRevoke(): void
    {
        $userId = $this->createUser();
        $user = $this->login($userId);
        $d = $this->createDisplay($user, '  Büro-Monitor ', true);
        self::assertMatchesRegularExpression('/^ldd_[A-Za-z0-9_-]{43}$/', $d['token'], '256 Bit, base64url');
        self::assertSame('https://polder.example.org/#/display/' . $d['token'], $d['url']);
        // in der DB steht nur der Hash
        $row = $this->db->one('SELECT token_hash, label, include_desktops FROM dashboard_displays WHERE id = ?', [$d['id']]);
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $d['token'], true), $row['token_hash']);
        self::assertSame('Büro-Monitor', $row['label']);
        self::assertTrue($row['include_desktops']);

        $list = $this->json($this->request('GET', '/dashboard/displays', null, [], $user))['displays'];
        self::assertCount(1, $list);
        self::assertSame(['id', 'label', 'includeDesktops', 'items', 'perPage', 'rotateSeconds', 'createdAt', 'updatedAt', 'lastUsedAt', 'revokedAt'], array_keys($list[0]));
        self::assertSame([null, null, 30], [$list[0]['items'], $list[0]['perPage'], $list[0]['rotateSeconds']], 'Standard: alles auf einer Seite');
        self::assertSame([$d['id'], 'Büro-Monitor', true, null, null], [$list[0]['id'], $list[0]['label'], $list[0]['includeDesktops'], $list[0]['lastUsedAt'], $list[0]['revokedAt']]);
        self::assertStringNotContainsString($d['token'], json_encode($list, JSON_THROW_ON_ERROR), 'Token nie wieder im Klartext');

        // ungültige Eingaben
        $this->assertError($this->request('POST', '/dashboard/displays', ['label' => ''], [], $user), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/dashboard/displays', ['label' => "a\nb"], [], $user), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/dashboard/displays', ['label' => str_repeat('x', 101)], [], $user), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/dashboard/displays', ['label' => 'x', 'includeDesktops' => 'ja'], [], $user), 422, 'validation_failed');

        // fremde Nutzer sehen und widerrufen fremde Displays nicht
        $other = $this->login($this->createUser('active', 'other@example.org'));
        self::assertSame([], $this->json($this->request('GET', '/dashboard/displays', null, [], $other))['displays']);
        $this->assertError($this->request('DELETE', "/dashboard/displays/{$d['id']}", null, [], $other), 404, 'not_found');
        self::assertSame(200, $this->display($d['token'])->getStatusCode());

        // Agent-Token → 403, ohne Anmeldung → 401
        $srv = $this->pairAgent($user, 'files', 'server');
        $this->assertError($this->request('GET', '/dashboard/displays', null, [], $srv['token']), 403, 'forbidden');
        $this->assertError($this->request('POST', '/dashboard/displays', ['label' => 'x'], [], $srv['token']), 403, 'forbidden');
        $this->assertError($this->request('DELETE', "/dashboard/displays/{$d['id']}", null, [], $srv['token']), 403, 'forbidden');
        $this->assertError($this->request('GET', '/dashboard/displays'), 401, 'unauthorized');

        // Widerruf wirkt sofort und ist wiederholbar
        self::assertSame(204, $this->request('DELETE', "/dashboard/displays/{$d['id']}", null, [], $user)->getStatusCode());
        $this->assertError($this->display($d['token']), 401, 'unauthorized');
        self::assertSame(204, $this->request('DELETE', "/dashboard/displays/{$d['id']}", null, [], $user)->getStatusCode());
        $this->assertError($this->request('DELETE', '/dashboard/displays/kaputt', null, [], $user), 404, 'not_found');
        $list = $this->json($this->request('GET', '/dashboard/displays', null, [], $user))['displays'];
        self::assertNotNull($list[0]['revokedAt']);
    }

    public function testPublicAccessNeedsValidToken(): void
    {
        $userId = $this->createUser();
        $user = $this->login($userId);
        $d = $this->createDisplay($user);

        $this->assertError($this->request('GET', '/display/dashboard'), 401, 'unauthorized');
        $this->assertError($this->display(''), 401, 'unauthorized');
        $this->assertError($this->display('ldd_' . str_repeat('A', 43)), 401, 'unauthorized');
        $this->assertError($this->display(substr($d['token'], 0, -1) . (str_ends_with($d['token'], 'A') ? 'B' : 'A')), 401, 'unauthorized');
        $this->assertError($this->display($d['token'] . 'x'), 401, 'unauthorized');
        // Sitzungs-Token ersetzt das Display-Token nicht, und das Display-Token gilt nicht als Sitzung
        $this->assertError($this->request('GET', '/display/dashboard', null, [], $user), 401, 'unauthorized');
        $this->assertError($this->request('GET', '/dashboard', null, [], $d['token']), 401, 'unauthorized');
        // nie aus der URL
        $this->assertError($this->request('GET', '/display/dashboard?token=' . $d['token']), 401, 'unauthorized');
        // nur lesend
        self::assertSame(405, $this->request('POST', '/display/dashboard', [], ['X-Display-Token' => $d['token']])->getStatusCode());
        self::assertSame(200, $this->display($d['token'])->getStatusCode());

        // gesperrter Nutzer: Display ungültig, nach Freischaltung wieder gültig
        $this->db->exec("UPDATE users SET status = 'blocked' WHERE id = ?", [$userId]);
        $this->assertError($this->display($d['token']), 401, 'unauthorized');
        $this->db->exec("UPDATE users SET status = 'active' WHERE id = ?", [$userId]);
        self::assertSame(200, $this->display($d['token'])->getStatusCode());
    }

    public function testLastUsedAtIsWrittenAtMostOncePerMinute(): void
    {
        $user = $this->login($this->createUser());
        $d = $this->createDisplay($user);
        $lastUsed = fn (): ?string => $this->db->value('SELECT last_used_at::text FROM dashboard_displays WHERE id = ?', [$d['id']]);
        self::assertNull($lastUsed());
        $this->displayJson($d['token']);
        $first = $lastUsed();
        self::assertNotNull($first);
        // innerhalb der Minute: kein erneutes Schreiben
        $this->db->exec("UPDATE dashboard_displays SET last_used_at = now() - interval '30 seconds' WHERE id = ?", [$d['id']]);
        $before = $lastUsed();
        $this->displayJson($d['token']);
        $this->display($d['token'], '/display/series?ref=s_' . str_repeat('A', 22));
        self::assertSame($before, $lastUsed());
        // älter als eine Minute: wird aktualisiert
        $this->db->exec("UPDATE dashboard_displays SET last_used_at = now() - interval '2 minutes' WHERE id = ?", [$d['id']]);
        $old = $lastUsed();
        $this->displayJson($d['token']);
        self::assertNotSame($old, $lastUsed());
        $list = $this->json($this->request('GET', '/dashboard/displays', null, [], $user))['displays'];
        self::assertNotNull($list[0]['lastUsedAt']);
        // ungültiges Token schreibt nichts
        $this->db->exec("UPDATE dashboard_displays SET last_used_at = now() - interval '2 minutes' WHERE id = ?", [$d['id']]);
        $old = $lastUsed();
        $this->display('ldd_' . str_repeat('B', 43));
        self::assertSame($old, $lastUsed());
    }

    /**
     * Positivliste: Felder des Display-Dashboards sind genau die erlaubten; keine IDs, Repo-IDs, Sitzungen,
     * Hostdetails, Pfade außer Mount-Namen, Einstellungen, Kennungen/Hosts der Storage Boxen.
     */
    public function testDisplayDashboardContainsOnlyAllowedFields(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $admin = $this->login($adminId);
        $srv = $this->pairAgent($admin, 'Acme Files', 'server');
        $this->setBackupPassword($admin);
        $repoId = $this->createRepo($srv['token']);
        file_put_contents($this->mounts, '//u555.your-storagebox.de/backup ' . POLDER_TEST_TMP . "/box cifs rw 0 0\n");
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = ?, used_bytes = ?, stats_at = now() WHERE id = 1', [1000 * self::GB, 300 * self::GB]);
        self::assertSame(1, $this->store->recordPool($this->c->get(StoragePool::class)));
        $this->beat($srv['token'], [
            self::fs('/', 100 * self::GB, 41 * self::GB),
            self::fs('/mnt/files', 1000 * self::GB, 350 * self::GB, '//u555-sub1.your-storagebox.de/u555-sub1', 'cifs',
                ['host' => 'u555-sub1.your-storagebox.de', 'account' => 'u555', 'subAccount' => 'u555-sub1']),
            self::fs('/mnt/c', 500 * self::GB, 50 * self::GB, '//u777.your-storagebox.de/backup', 'cifs'),
        ]);
        $full = $this->dashboard($admin);
        self::assertNotNull($full['servers'][0]['backup'], 'Vorbedingung: Server mit Backup-Repo');
        // Standardnamen enthalten die Kennung („Storage Box u777“) – mit eigenem Namen erscheint sie nirgends
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 'Acme Files 001'], [], $admin)->getStatusCode());
        $d = $this->createDisplay($admin, 'Flur');
        $disp = $this->displayJson($d['token']);

        $allowed = [
            '' => ['generatedAt', 'label', 'servers', 'storageBoxes', 'rotation', 'locale'],
            'rotation' => ['perPage', 'seconds'],
            'servers.*' => ['ref', 'device', 'online', 'lastMetricsAt', 'current', 'peaks', 'backup', 'ops'],
            'servers.*.device' => ['name', 'kind', 'platform', 'online', 'lastSeenAt', 'backup'],
            'servers.*.device.backup' => ['lastSuccessAt', 'lastRunStatus', 'overdue'],
            'servers.*.backup' => ['lastSuccessAt', 'lastRunStatus', 'overdue'],
            'servers.*.current' => ['cpuPercent', 'load', 'cores', 'memoryPercent', 'memoryUsedBytes', 'memoryTotalBytes', 'swapPercent', 'rxBps', 'txBps', 'uptimeSeconds', 'filesystems'],
            'servers.*.current.load' => null,
            'servers.*.current.filesystems.*' => ['mount', 'usedPercent', 'usedBytes', 'totalBytes', 'network'],
            'servers.*.peaks' => ['cpuPercent', 'memoryPercent', 'load1', 'rxBps', 'txBps', 'webRps', 'dbConnections', 'dbQps', 'filesystems'],
            'servers.*.peaks.webRps' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.dbConnections' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.dbQps' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.cpuPercent' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.memoryPercent' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.load1' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.rxBps' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.txBps' => ['h24', 'd7', 'd30', 'd365'],
            'servers.*.peaks.filesystems' => '*mount',
            'servers.*.peaks.filesystems.*' => ['h24', 'd7', 'd30', 'd365'],
            'storageBoxes.*' => ['ref', 'name', 'capacityBytes', 'usedBytes', 'usedPercent', 'online', 'measuredAt', 'peaks', 'growthBytesPerDay30d', 'fullInDays'],
            'storageBoxes.*.peaks' => ['usedPercent'],
            'storageBoxes.*.peaks.usedPercent' => ['h24', 'd7', 'd30', 'd365'],
        ];
        $this->assertAllowed($disp, '', $allowed);

        self::assertSame('Flur', $disp['label']);
        self::assertCount(1, $disp['servers']);
        self::assertSame('Acme Files', $disp['servers'][0]['device']['name']);
        self::assertSame(['/', '/mnt/files', '/mnt/c'], array_column($disp['servers'][0]['current']['filesystems'], 'mount'));
        self::assertSame(12.5, $disp['servers'][0]['current']['cpuPercent']);
        self::assertSame(['Acme Files 001', 'Polder Box 1'], array_column($disp['storageBoxes'], 'name'));
        self::assertSame(35.0, $disp['storageBoxes'][1]['usedPercent']);

        $json = json_encode($disp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sessionId = (string) $this->db->value('SELECT session_id FROM devices WHERE id = ?', [$srv['device']]);
        $forbidden = [
            $srv['device'], $repoId, $sessionId, $d['id'], $d['token'], 'DESKTOP-1', 'Debian', 'trixie', '1.7.3', 'admin@example.org',
            'u555', 'u777', 'your-storagebox', 'sub1', '//', 'cifs', 'ext4', '/dev/sda1', 'polder-pool', 'intervalHours', 'settings',
            'processCount', 'diskWriteBps', 'storageBoxId', 'sources', 'host', 'repoId', 'sessionId', '"id"', 'sizeBytes', 'snapshotCount',
        ];
        foreach ($forbidden as $needle) {
            self::assertStringNotContainsString($needle, $json, "Display-Dashboard verrät „{$needle}“");
        }
        // Referenzen sind undurchsichtig, je Display verschieden und stabil
        $ref = $disp['servers'][0]['ref'];
        self::assertMatchesRegularExpression('/^s_[A-Za-z0-9_-]{22}$/', $ref);
        self::assertMatchesRegularExpression('/^b_[A-Za-z0-9_-]{22}$/', $disp['storageBoxes'][0]['ref']);
        self::assertNotSame($disp['storageBoxes'][0]['ref'], $disp['storageBoxes'][1]['ref']);
        self::assertSame($ref, $this->displayJson($d['token'])['servers'][0]['ref']);
        $d2 = $this->createDisplay($admin, 'Küche');
        self::assertNotSame($ref, $this->displayJson($d2['token'])['servers'][0]['ref']);
    }

    /**
     * @param array<mixed> $node
     * @param array<string, list<string>|string|null> $allowed
     */
    private function assertAllowed(array $node, string $path, array $allowed): void
    {
        if (array_key_exists($path, $allowed) && $allowed[$path] === null) {
            return; // Liste von Zahlen (load)
        }
        if (array_is_list($node) && $node !== []) {
            foreach ($node as $child) {
                self::assertIsArray($child, "$path: Objekte erwartet");
                $this->assertAllowed($child, ltrim("$path.*", '.'), $allowed);
            }
            return;
        }
        self::assertArrayHasKey($path, $allowed, "Unerwarteter Knoten $path");
        $rule = $allowed[$path];
        if ($rule !== '*mount') {
            self::assertSame([], array_diff(array_keys($node), $rule), "Nicht erlaubte Felder unter „{$path}“");
        }
        foreach ($node as $k => $v) {
            $childPath = ltrim($path . '.' . ($rule === '*mount' ? '*' : $k), '.');
            if (is_array($v) && $v !== []) {
                $this->assertAllowed($v, $childPath, $allowed);
            } else {
                self::assertTrue($v === null || is_scalar($v) || $v === [], "$childPath: Wert erwartet");
            }
        }
    }

    public function testSeriesOnlyForObjectsOfThisDisplay(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $admin = $this->login($adminId);
        $srv = $this->pairAgent($admin, 'files', 'server');
        $pc = $this->pairAgent($admin, 'Arbeits-PC', 'desktop');
        $this->beat($srv['token'], [self::fs('/', 100, 40), self::fs('/mnt/b', 1000, 100, '//u9.your-storagebox.de/backup', 'cifs')], 20.0);
        $this->beat($pc['token'], [self::fs('C:\\', 100, 70)], 50.0);
        $this->store->rollup();
        $d = $this->createDisplay($admin);
        $disp = $this->displayJson($d['token']);
        self::assertSame(['files'], array_column(array_column($disp['servers'], 'device'), 'name'), 'PCs nur mit includeDesktops');
        $sref = $disp['servers'][0]['ref'];
        $bref = array_column($disp['storageBoxes'], 'ref', 'name')['Storage Box u9'];

        $points = fn (string $q): array => $this->displayJson($d['token'], '/display/series?' . $q)['points'];
        self::assertSame(20.0, $points("ref=$sref&metric=cpuPercent&range=24h")[0]['avg']);
        self::assertSame(20.0, $points("ref=$sref&metric=cpuPercent")[0]['avg'], 'ohne range: 24h');
        self::assertSame(40.0, $points("ref=$sref&metric=" . rawurlencode('fs:/') . '&range=7d')[0]['max']);
        self::assertSame(10.0, $points("ref=$bref&range=24h")[0]['max']);
        // nur 24h/7d
        $this->assertError($this->display($d['token'], "/display/series?ref=$sref&metric=cpuPercent&range=30d"), 400, 'bad_request');
        $this->assertError($this->display($d['token'], "/display/series?ref=$sref&metric=cpuPercent&range=365d"), 400, 'bad_request');
        $this->assertError($this->display($d['token'], "/display/series?ref=$sref&metric=kaputt"), 400, 'bad_request');
        // Referenzen gelten nur für dieses Display; IDs und manipulierte Referenzen → 404
        $other = $this->createDisplay($admin, 'Zweites', true);
        $this->assertError($this->display($other['token'], "/display/series?ref=$sref&metric=cpuPercent"), 404, 'not_found');
        $this->assertError($this->display($d['token'], "/display/series?ref={$srv['device']}&metric=cpuPercent"), 404, 'not_found');
        $this->assertError($this->display($d['token'], '/display/series?metric=cpuPercent'), 404, 'not_found');
        $this->assertError($this->display($d['token'], '/display/series?ref=b_' . substr($sref, 2) . '&metric=cpuPercent'), 404, 'not_found');
        $this->assertError($this->display($d['token'], '/display/series?ref=' . substr($sref, 0, -1) . (str_ends_with($sref, 'A') ? 'B' : 'A')), 404, 'not_found');
        $this->assertError($this->display($d['token'], '/display/series?storageBox=u9&metric=usedPercent'), 404, 'not_found');
        // der PC ist nur im Display mit PCs sichtbar
        $withPc = $this->displayJson($other['token']);
        self::assertSame(['Arbeits-PC', 'files'], array_column(array_column($withPc['servers'], 'device'), 'name'));
        $pcRef = $withPc['servers'][0]['ref'];
        self::assertSame(50.0, $this->displayJson($other['token'], "/display/series?ref=$pcRef&metric=cpuPercent")['points'][0]['avg']);
        // entferntes Gerät: Referenz ungültig
        self::assertSame(204, $this->request('DELETE', "/devices/{$pc['device']}", null, [], $admin)->getStatusCode());
        $this->assertError($this->display($other['token'], "/display/series?ref=$pcRef&metric=cpuPercent"), 404, 'not_found');
        // Sicht des Nutzers zum Zeitpunkt des Abrufs: ohne Admin-Recht keine Pool-Boxen
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = 1000, used_bytes = 10, stats_at = now()');
        self::assertContains('Polder Box 1', array_column($this->displayJson($d['token'])['storageBoxes'], 'name'));
        $this->db->exec('UPDATE users SET is_admin = false WHERE id = ?', [$adminId]);
        self::assertNotContains('Polder Box 1', array_column($this->displayJson($d['token'])['storageBoxes'], 'name'));
    }

    public function testSelectionRotationAndEditing(): void
    {
        $userId = $this->createUser();
        $user = $this->login($userId);
        $a = $this->pairAgent($user, 'alpha', 'server');
        $b = $this->pairAgent($user, 'beta', 'server');
        $pc = $this->pairAgent($user, 'Arbeits-PC', 'desktop');
        $this->beat($a['token'], [self::fs('/', 100, 40), self::fs('/mnt/b', 1000, 100, '//u9.your-storagebox.de/backup', 'cifs')], 20.0);
        $this->beat($b['token'], [self::fs('/', 100, 40)], 30.0);
        $this->beat($pc['token'], [self::fs('C:\\', 100, 70)], 50.0);
        $this->store->rollup();
        $names = fn (array $disp): array => array_merge(array_column(array_column($disp['servers'], 'device'), 'name'), array_column($disp['storageBoxes'], 'name'));

        // Auswahl beim Anlegen: PC und Box, aber nicht alpha/beta; Rotation 4 je Seite, 15 s
        $res = $this->request('POST', '/dashboard/displays', ['label' => 'Flur', 'items' => ["device:{$pc['device']}", 'box:u9', 'box:u9'],
            'perPage' => 4, 'rotateSeconds' => 15], [], $user);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        $disp = $this->displayJson($d['token']);
        self::assertSame(['Arbeits-PC', 'Storage Box u9'], $names($disp), 'nur die Auswahl, PCs auch ohne includeDesktops');
        self::assertSame(['perPage' => 4, 'seconds' => 15], $disp['rotation']);
        $list = $this->json($this->request('GET', '/dashboard/displays', null, [], $user))['displays'];
        self::assertSame(["device:{$pc['device']}", 'box:u9'], $list[0]['items'], 'Doppelte entfernt');

        // Verlauf nur für ausgewählte Objekte
        $pcRef = $disp['servers'][0]['ref'];
        self::assertSame(50.0, $this->displayJson($d['token'], "/display/series?ref=$pcRef&metric=cpuPercent")['points'][0]['avg']);
        $all = $this->createDisplay($user, 'Alle');
        self::assertSame(['alpha', 'beta', 'Storage Box u9'], $names($this->displayJson($all['token'])), 'ohne Auswahl wie bisher');

        // nachträglich bearbeiten: Link bleibt gleich
        $res = $this->request('PATCH', "/dashboard/displays/{$d['id']}", ['label' => 'Flur oben', 'items' => ["device:{$a['device']}", "device:{$b['device']}"], 'perPage' => null], [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $row = $this->json($res);
        self::assertSame(['Flur oben', null, 15], [$row['label'], $row['perPage'], $row['rotateSeconds']]);
        self::assertNotNull($row['updatedAt']);
        $disp = $this->displayJson($d['token']);
        self::assertSame(['alpha', 'beta'], $names($disp), 'Reihenfolge wie im Dashboard');
        self::assertSame(['perPage' => null, 'seconds' => 15], $disp['rotation']);
        self::assertSame('Flur oben', $disp['label']);
        $this->assertError($this->display($d['token'], "/display/series?ref=$pcRef&metric=cpuPercent"), 404, 'not_found');
        // zurück auf „alle“
        self::assertSame(200, $this->request('PATCH', "/dashboard/displays/{$d['id']}", ['items' => null, 'includeDesktops' => true], [], $user)->getStatusCode());
        self::assertSame(['alpha', 'Arbeits-PC', 'beta', 'Storage Box u9'], $names($this->displayJson($d['token'])));

        // Prüfung
        foreach ([['perPage' => 0], ['perPage' => 51], ['rotateSeconds' => 4], ['rotateSeconds' => 3601], ['rotateSeconds' => null], ['items' => ['server:x']],
            ['items' => 'alle'], ['label' => ''], ['includeDesktops' => 'ja']] as $bad) {
            $this->assertError($this->request('PATCH', "/dashboard/displays/{$d['id']}", $bad, [], $user), 422, 'validation_failed');
        }
        $other = $this->login($this->createUser('active', 'other@example.org'));
        $this->assertError($this->request('PATCH', "/dashboard/displays/{$d['id']}", ['label' => 'x'], [], $other), 404, 'not_found');
        $this->assertError($this->request('PATCH', "/dashboard/displays/{$d['id']}", ['label' => 'x'], [], $a['token']), 403, 'forbidden');
        self::assertSame(204, $this->request('DELETE', "/dashboard/displays/{$d['id']}", null, [], $user)->getStatusCode());
        $this->assertError($this->request('PATCH', "/dashboard/displays/{$d['id']}", ['label' => 'x'], [], $user), 409, 'conflict');
    }

    public function testStorageBoxNamesAndSorting(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $admin = $this->login($adminId);
        $admin2 = $this->login($this->createUser('active', 'admin2@example.org', true));
        $userId = $this->createUser('active', 'user@example.org');
        $user = $this->login($userId);
        $files = $this->pairAgent($admin, 'Polder', 'server');
        $nas = $this->pairAgent($user, 'nas', 'server');
        // Pool-Box 1 = u555; der Admin misst außerdem u777, der Nutzer u555 (eigene Messquelle) und u888
        file_put_contents($this->mounts, '//u555.your-storagebox.de/backup ' . POLDER_TEST_TMP . "/box cifs rw 0 0\n");
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = ?, used_bytes = ?, stats_at = now() WHERE id = 1', [1000 * self::GB, 300 * self::GB]);
        $this->store->recordPool($this->c->get(StoragePool::class));
        $this->beat($files['token'], [self::fs('/mnt/c', 500 * self::GB, 50 * self::GB, '//u777.your-storagebox.de/backup', 'cifs')]);
        $this->beat($nas['token'], [
            self::fs('/mnt/x', 1000 * self::GB, 900 * self::GB, '//u555-sub9.your-storagebox.de/u555-sub9', 'cifs'),
            self::fs('/mnt/y', 1000 * self::GB, 100 * self::GB, '//u888.your-storagebox.de/backup', 'cifs'),
        ]);
        $names = fn (string $token): array => array_column($this->dashboard($token)['storageBoxes'], 'name', 'id');

        self::assertSame(['u555' => 'Polder Box 1', 'u777' => 'Storage Box u777'], $names($admin));
        // Pool-Box: globaler Name (alle Admins), Agent-Box: Name nur für den Nutzer
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u555', ['name' => ' Polder 001 '], [], $admin)->getStatusCode());
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 'Acme Files 001'], [], $admin)->getStatusCode());
        self::assertSame(['u777' => 'Acme Files 001', 'u555' => 'Polder 001'], $names($admin), 'alphabetisch nach Namen');
        self::assertSame(['u555' => 'Polder 001'], $names($admin2));
        // der Nutzer sieht u555 nur über sein Gerät: eigener Name, der globale bleibt unberührt
        self::assertSame(['u555' => 'Storage Box u555', 'u888' => 'Storage Box u888'], $names($user));
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u555', ['name' => 'Mein NAS-Ziel'], [], $user)->getStatusCode());
        self::assertSame(['u555' => 'Mein NAS-Ziel', 'u888' => 'Storage Box u888'], $names($user));
        self::assertSame('Polder 001', $names($admin)['u555']);
        // nicht sichtbare Boxen → 404 (Pool-Boxen für Nicht-Admins, Boxen fremder Geräte, Unbekanntes)
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 'x'], [], $user), 404, 'not_found');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u888', ['name' => 'x'], [], $admin), 404, 'not_found');
        $this->db->exec('UPDATE storage_boxes SET account = NULL, host = NULL');
        file_put_contents($this->mounts, '');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/pool-1', ['name' => 'x'], [], $user), 404, 'not_found');
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/pool-1', ['name' => 'Alte Box'], [], $admin)->getStatusCode());
        self::assertSame('Alte Box', $names($admin)['pool-1']);
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/gibt-es-nicht', ['name' => 'x'], [], $admin), 404, 'not_found');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/a%20b', ['name' => 'x'], [], $admin), 404, 'not_found');
        // ungültige Namen, Agent-Token, ohne Anmeldung
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => str_repeat('x', 101)], [], $admin), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => "a\tb"], [], $admin), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 5], [], $admin), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', [], [], $admin), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 'x'], [], $files['token']), 403, 'forbidden');
        $this->assertError($this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => 'x']), 401, 'unauthorized');
        // null bzw. leer: wieder der Standardname
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u777', ['name' => null], [], $admin)->getStatusCode());
        self::assertSame('Storage Box u777', $names($admin)['u777']);
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u555', ['name' => ''], [], $user)->getStatusCode());
        self::assertSame('Storage Box u555', $names($user)['u555']);
        // Namen erscheinen auch auf dem Display – die Kennung im Standardnamen maskiert
        $d = $this->createDisplay($admin);
        self::assertSame(['Alte Box', 'Storage Box u•77'], array_column($this->displayJson($d['token'])['storageBoxes'], 'name'));
    }

    public function testServersAreSortedByName(): void
    {
        $user = $this->login($this->createUser());
        foreach (['Polder', 'Acme Maps', 'acme App', 'Acme Files'] as $name) {
            $this->pairAgent($user, $name, 'server');
        }
        $names = array_column(array_column($this->dashboard($user)['servers'], 'device'), 'name');
        self::assertSame(['acme App', 'Acme Files', 'Acme Maps', 'Polder'], $names);
    }

    public function testCliCommands(): void
    {
        $userId = $this->createUser();
        [$code, $out] = $this->cli(['dashboard:display', 'create', "--user=$userId", '--label=Werkstatt', '--desktops']);
        self::assertSame(0, $code, $out);
        self::assertSame(1, preg_match('~https://polder\.example\.org/#/display/(ldd_[A-Za-z0-9_-]{43})~', $out, $m));
        $disp = $this->displayJson($m[1]);
        self::assertSame('Werkstatt', $disp['label']);
        self::assertTrue((bool) $this->db->value('SELECT include_desktops FROM dashboard_displays'));

        [$code, $out] = $this->cli(['dashboard:display', 'list', "--user=$userId"]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Werkstatt', $out);
        self::assertStringContainsString('aktiv', $out);
        self::assertStringNotContainsString($m[1], $out, 'Liste zeigt das Token nie');

        $id = (string) $this->db->value('SELECT id FROM dashboard_displays');
        [$code] = $this->cli(['dashboard:display', 'revoke', $id]);
        self::assertSame(0, $code);
        $this->assertError($this->display($m[1]), 401, 'unauthorized');
        self::assertStringContainsString('widerrufen', $this->cli(['dashboard:display', 'list'])[1]);

        self::assertSame(2, $this->cli(['dashboard:display'])[0]);
        self::assertSame(2, $this->cli(['dashboard:display', 'create', '--label=x'])[0]);
        self::assertSame(2, $this->cli(['dashboard:display', 'create', "--user=$userId"])[0]);
        self::assertSame(1, $this->cli(['dashboard:display', 'create', '--user=999999', '--label=x'])[0]);
        self::assertSame(2, $this->cli(['dashboard:display', 'revoke', 'kaputt'])[0]);
        self::assertSame(1, $this->cli(['dashboard:display', 'revoke', '00000000-0000-4000-8000-000000000000'])[0]);
    }
}
