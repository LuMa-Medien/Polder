<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Metrics\DisplayPresenter;
use Polder\Metrics\MetricsInput;
use Polder\Metrics\MetricsStore;
use Polder\Metrics\OpsInput;

/**
 * Dashboard: Betriebsdaten der Server (Dienste, Webserver, PHP-FPM, Datenbanken, TLS, Updates, Neustart) –
 * Prüfung im Heartbeat, Speicherung (Stand und Zeitreihen), Höchstwerte, Warnungen, ältere Agents ohne diese
 * Felder und die gekürzte, maskierte Ausgabe auf öffentlichen Displays.
 */
final class DashboardOpsTest extends BackupTestCase
{
    private const GB = 1_000_000_000;

    private int $now;
    private MetricsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $mounts = POLDER_TEST_TMP . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $this->store = new MetricsStore($this->db, fn (): int => $this->now, $mounts);
        $this->c->set(MetricsStore::class, $this->store);
    }

    /**
     * @param array<string, mixed> $extra zusätzliche Felder in metrics
     * @return array<string, mixed>
     */
    private static function metrics(array $extra = [], string $mount = '/'): array
    {
        return [
            'sampledAt' => gmdate('Y-m-d\TH:i:s\Z'), 'intervalSeconds' => 20,
            'cpu' => ['percent' => 10.0, 'max' => 20.0, 'cores' => 2], 'load' => [0.4, 0.3, 0.2],
            'memory' => ['totalBytes' => 4 * self::GB, 'usedBytes' => 2 * self::GB, 'maxUsedBytes' => 3 * self::GB],
            'uptimeSeconds' => 123456,
            'filesystems' => [['mount' => $mount, 'fsType' => 'ext4', 'source' => '/dev/sda1', 'totalBytes' => 100 * self::GB, 'usedBytes' => 41 * self::GB, 'storageBox' => null]],
        ] + $extra;
    }

    /** @return array<string, mixed> */
    private static function fast(float $rps = 12.5, float $rpsMax = 30.0, int $conn = 7, float $qps = 40.0): array
    {
        return [
            'web' => ['source' => 'nginx', 'requestsPerSecond' => $rps, 'maxRequestsPerSecond' => $rpsMax, 'errorPercent5xx' => 1.25, 'activeConnections' => 9],
            'phpFpm' => ['pools' => 3, 'processes' => 14, 'masters' => 1],
            'databases' => [
                ['instance' => 'mysql-default', 'engine' => 'mariadb', 'connections' => $conn - 2, 'queriesPerSecond' => $qps - 10, 'slowQueriesPerMinute' => 0.5],
                ['instance' => 'postgresql-5432', 'engine' => 'postgresql', 'connections' => 2, 'queriesPerSecond' => 10.0],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function ops(int $daysLeft = 40, int $security = 0, bool $reboot = false, string $nginxState = 'active'): array
    {
        return [
            'services' => [
                'units' => [
                    ['name' => 'nginx', 'unit' => 'nginx.service', 'state' => $nginxState],
                    ['name' => 'php-fpm', 'unit' => 'php8.4-fpm.service', 'state' => 'active'],
                    ['name' => 'mariadb', 'unit' => 'mariadb.service', 'state' => 'active'],
                ],
                'failedCount' => 0, 'failedUnits' => [],
            ],
            'tls' => ['certificates' => 4, 'earliestExpiry' => gmdate('Y-m-d\TH:i:s\Z', time() + $daysLeft * 86400 + 3600), 'domain' => 'maps.acme.example'],
            'updates' => ['pending' => 12, 'security' => $security, 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')],
            'rebootRequired' => $reboot,
        ];
    }

    /**
     * @param array<string, mixed>|null $metrics
     * @param array<string, mixed>|null $ops
     */
    private function beat(string $token, ?array $metrics, ?array $ops = null, mixed $rawOps = null): void
    {
        $this->now += 30;
        $body = ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.8.0', 'osVersion' => 'Debian GNU/Linux 13'];
        if ($metrics !== null) {
            $body['metrics'] = $metrics;
        }
        if ($ops !== null || $rawOps !== null) {
            $body['ops'] = $ops ?? $rawOps;
        }
        $res = $this->request('POST', '/agent/heartbeat', $body, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function server(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', '/dashboard', null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        foreach ($this->json($res)['servers'] as $s) {
            if ($s['device']['id'] === $deviceId) {
                return $s;
            }
        }
        self::fail("Server $deviceId fehlt im Dashboard");
    }

    public function testOpsAreStoredAndShown(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Acme Maps', 'server');
        $this->beat($srv['token'], self::metrics(self::fast()), self::ops());

        $s = $this->server($user, $srv['device']);
        $ops = $s['ops'];
        self::assertIsArray($ops);
        self::assertIsString($ops['reportedAt']);
        self::assertSame(['total' => 3, 'down' => 0, 'failedUnits' => 0], array_intersect_key($ops['services'], array_flip(['total', 'down', 'failedUnits'])));
        self::assertSame(['name' => 'nginx', 'unit' => 'nginx.service', 'state' => 'active', 'ok' => true], $ops['services']['units'][0]);
        self::assertSame(['source' => 'nginx', 'requestsPerSecond' => 12.5, 'errorPercent5xx' => 1.3, 'activeConnections' => 9], $ops['web']);
        self::assertSame(['pools' => 3, 'processes' => 14], $ops['phpFpm']);
        self::assertSame(2, $ops['databases']['instances']);
        self::assertSame(7, $ops['databases']['connections']);
        self::assertSame(40.0, $ops['databases']['queriesPerSecond']);
        self::assertSame(0.5, $ops['databases']['slowQueriesPerMinute']);
        self::assertSame('mysql-default', $ops['databases']['items'][0]['instance']);
        self::assertSame('mariadb', $ops['databases']['items'][0]['engine']);
        self::assertNull($ops['databases']['items'][1]['slowQueriesPerMinute']);
        self::assertSame(4, $ops['tls']['certificates']);
        self::assertSame(40, $ops['tls']['daysLeft']);
        self::assertSame('maps.acme.example', $ops['tls']['domain']);
        self::assertSame(['pending' => 12, 'security' => 0], array_intersect_key($ops['updates'], array_flip(['pending', 'security'])));
        self::assertFalse($ops['rebootRequired']);
        self::assertSame([], $ops['alerts']);

        // Zeitreihen: Anfragen/s, DB-Verbindungen und Abfragen/s im 5-Minuten-Eimer, Höchstwerte
        self::assertSame(['h24' => 30.0, 'd7' => 30.0, 'd30' => 30.0, 'd365' => 30.0], $s['peaks']['webRps']);
        self::assertSame(7.0, $s['peaks']['dbConnections']['h24']);
        self::assertSame(40.0, $s['peaks']['dbQps']['h24']);
        $get = fn (string $metric): array => $this->json($this->request('GET', "/dashboard/series?device={$srv['device']}&metric=$metric&range=24h", null, [], $user))['points'];
        self::assertCount(1, $get('webRps'));
        self::assertSame(12.5, $get('webRps')[0]['avg']);
        self::assertSame(30.0, $get('webRps')[0]['max']);
        self::assertSame(7.0, $get('dbConnections')[0]['avg']);
        self::assertSame(40.0, $get('dbQps')[0]['max']);

        // ops fehlt im nächsten Heartbeat (nur bei Änderung gemeldet): Stand bleibt; Messwerte ohne web → web null
        $this->beat($srv['token'], self::metrics());
        $ops = $this->server($user, $srv['device'])['ops'];
        self::assertNull($ops['web']);
        self::assertNull($ops['databases']);
        self::assertSame(4, $ops['tls']['certificates']);

        // Verdichtung zu Stunden schließt die neuen Spalten ein
        $this->store->rollup();
        $row = $this->db->one('SELECT web_w, rps_max, db_w, dbconn_max, qps_max FROM device_metrics WHERE device_id = ? AND res = 2 ORDER BY web_w DESC LIMIT 1', [$srv['device']]);
        self::assertNotNull($row);
        self::assertSame(20, $row['web_w']);
        self::assertEqualsWithDelta(30.0, $row['rps_max'], 0.001);
        self::assertSame(20, $row['db_w']);
        self::assertEqualsWithDelta(7.0, $row['dbconn_max'], 0.001);
        self::assertEqualsWithDelta(40.0, $row['qps_max'], 0.001);
    }

    public function testAlerts(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Acme App', 'server');
        $ops = self::ops(5, 2, true, 'failed');
        $ops['services']['failedCount'] = 2;
        $ops['services']['failedUnits'] = ['nginx.service', 'certbot.service'];
        $this->beat($srv['token'], self::metrics(), $ops);
        $o = $this->server($user, $srv['device'])['ops'];
        self::assertSame(['service_down', 'tls_expiring', 'security_updates', 'reboot_required'], $o['alerts']);
        self::assertSame(1, $o['services']['down']);
        self::assertSame(2, $o['services']['failedUnits']);
        self::assertSame(['nginx.service', 'certbot.service'], $o['services']['failedNames']);
        self::assertFalse($o['services']['units'][0]['ok']);
        self::assertSame(5, $o['tls']['daysLeft']);

        // abgelaufenes Zertifikat: negative Tage; nur fehlgeschlagene Units (ohne erkannte Dienste) → service_down
        $ops = ['services' => ['units' => [], 'failedCount' => 1], 'tls' => ['certificates' => 1, 'earliestExpiry' => gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 86400 - 60)]];
        $this->beat($srv['token'], null, $ops);
        $o = $this->server($user, $srv['device'])['ops'];
        self::assertSame(-3, $o['tls']['daysLeft']);
        self::assertSame(['service_down', 'tls_expiring'], $o['alerts']);
        self::assertNull($o['updates'], 'eine ops-Meldung ersetzt den Stand vollständig');
        self::assertNull($o['rebootRequired']);
    }

    public function testOlderAgentsAndImplausibleValues(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Polder', 'server');
        // älterer Agent: weder ops noch die neuen Messwerte
        $this->beat($srv['token'], self::metrics());
        $s = $this->server($user, $srv['device']);
        self::assertNull($s['ops']);
        self::assertSame(['h24' => null, 'd7' => null, 'd30' => null, 'd365' => null], $s['peaks']['webRps']);
        self::assertSame([], $this->json($this->request('GET', "/dashboard/series?device={$srv['device']}&metric=dbQps", null, [], $user))['points']);

        // Unsinn wird verworfen, nie 422
        $this->beat($srv['token'], self::metrics([
            'web' => ['requestsPerSecond' => -1], 'phpFpm' => ['pools' => 'drei', 'processes' => 2],
            'databases' => [['connections' => 'viele'], 'kaputt', ['connections' => 3, 'engine' => 'oracle', 'instance' => '../etc', 'queriesPerSecond' => -5]],
        ]), null, ['services' => ['units' => [['name' => 'Nginx; rm -rf', 'unit' => 'nginx.service', 'state' => 'active'],
            ['name' => 'nginx', 'unit' => 'nginx', 'state' => 'active'], ['name' => 'redis', 'unit' => 'redis-server.service', 'state' => 'kaputt']],
            'failedUnits' => ["a\nb.service", 'ok.service']], 'tls' => ['certificates' => -1], 'updates' => ['pending' => 3, 'security' => 9], 'rebootRequired' => 'ja']);
        $o = $this->server($user, $srv['device'])['ops'];
        self::assertNull($o['web']);
        self::assertNull($o['phpFpm']);
        self::assertSame([['instance' => null, 'engine' => null, 'connections' => 3, 'queriesPerSecond' => null, 'slowQueriesPerMinute' => null]], $o['databases']['items']);
        self::assertSame([['name' => 'redis', 'unit' => 'redis-server.service', 'state' => 'unknown', 'ok' => false]], $o['services']['units']);
        self::assertSame(['ok.service'], $o['services']['failedNames']);
        self::assertSame(1, $o['services']['failedUnits']);
        self::assertNull($o['tls']);
        self::assertSame(0, $o['updates']['security'], 'mehr Sicherheitsupdates als Updates: verworfen');
        self::assertNull($o['rebootRequired']);
        // ops ohne Objekt (Liste, Zahl) wird ignoriert, der Stand bleibt
        $this->beat($srv['token'], null, null, [1, 2]);
        self::assertSame(1, $this->server($user, $srv['device'])['ops']['services']['failedUnits']);

        // zu alte ops-Meldung (z. B. Agent zurückgestuft) erscheint nicht mehr
        $this->db->exec("UPDATE device_ops_latest SET reported_at = now() - interval '2 days'");
        $this->db->exec("UPDATE device_metrics_latest SET metrics = metrics - 'databases'");
        self::assertNull($this->server($user, $srv['device'])['ops']);
    }

    public function testInputUnits(): void
    {
        self::assertNull(OpsInput::normalize(null));
        self::assertNull(OpsInput::normalize([1]));
        self::assertSame(['services' => null, 'tls' => null, 'updates' => null, 'rebootRequired' => null, 'storage' => null], OpsInput::normalize([]));
        self::assertSame(['raidDegraded' => ['md1'], 'smartFailing' => ['sda', 'nvme0']],
            OpsInput::normalize(['storage' => ['raidDegraded' => ['md1', 'md1', 'sda; rm', 7], 'smartFailing' => ['sda', 'nvme0', '../x/$(id)']]])['storage']);
        $tls = OpsInput::normalize(['tls' => ['certificates' => 0, 'earliestExpiry' => '2026-01-01T00:00:00Z', 'domain' => 'a.example']]);
        self::assertSame(['certificates' => 0, 'earliestExpiry' => null, 'domain' => null], $tls['tls'] ?? null);
        $tls = OpsInput::normalize(['tls' => ['certificates' => 2, 'earliestExpiry' => '2026-01-01T00:00:00Z', 'domain' => 'bad domain']]);
        self::assertSame(['certificates' => 2, 'earliestExpiry' => '2026-01-01T00:00:00Z', 'domain' => null], $tls['tls'] ?? null);
        $m = MetricsInput::normalize(['web' => ['requestsPerSecond' => 3, 'maxRequestsPerSecond' => 1, 'source' => 'iis']]);
        self::assertSame(['source' => null, 'requestsPerSecond' => 3.0, 'maxRequestsPerSecond' => 3.0, 'errorPercent5xx' => null, 'activeConnections' => null], $m['web'] ?? null);
        $many = array_fill(0, 30, ['connections' => 1]);
        self::assertCount(MetricsInput::MAX_DATABASES, MetricsInput::normalize(['databases' => $many])['databases'] ?? []);
    }

    public function testMasking(): void
    {
        self::assertSame('Storage Box u••••56', DisplayPresenter::mask('Storage Box u123456'));
        self::assertSame('Backup u••••56 (u••••56)', DisplayPresenter::mask('Backup u123456-sub1.your-storagebox.de (u123456-sub2)'));
        self::assertSame('Box •••', DisplayPresenter::mask('Box backup.your-storagebox.de'));
        self::assertSame('/mnt/u••••56', DisplayPresenter::mask('/mnt/u123456'));
        self::assertSame('NAS •.•.•.• / •:•', DisplayPresenter::mask('NAS 192.168.1.20 / fe80::1:2'));
        self::assertSame('Acme Files 001', DisplayPresenter::mask('Acme Files 001'));
        self::assertSame('/var/www', DisplayPresenter::mask('/var/www'));
    }

    /**
     * Öffentliches Display: Betriebsdaten nur als Zähler und Ampel – keine Dienst-/Unit-Namen, keine Domains, keine
     * Datenbank-Instanzen, keine IPs; Kennungen und Hosts der Storage Boxen in Namen und Mountpunkten maskiert.
     */
    public function testDisplayShowsOnlyCountersAndMasksNames(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $admin = $this->login($adminId);
        $srv = $this->pairAgent($admin, 'Acme Files', 'server');
        $this->pairAgent($admin, 'Web 10.0.0.9', 'server');
        $ops = self::ops(10, 3, true, 'failed');
        $ops['services']['failedCount'] = 1;
        $ops['services']['failedUnits'] = ['secret-job.service'];
        $metrics = self::metrics(self::fast(), '/mnt/u123456');
        $metrics['filesystems'][] = ['mount' => '/mnt/box', 'fsType' => 'cifs', 'source' => '//u123456-sub1.your-storagebox.de/u123456-sub1',
            'totalBytes' => 1000 * self::GB, 'usedBytes' => 100 * self::GB, 'storageBox' => null];
        $metrics['filesystems'][] = ['mount' => '/mnt/10.0.0.5', 'fsType' => 'nfs4', 'source' => '10.0.0.5:/export', 'totalBytes' => 10 * self::GB, 'usedBytes' => 1 * self::GB];
        $this->beat($srv['token'], $metrics, $ops);
        // eigener Name mit Kennung und Host: auf dem Display maskiert, im angemeldeten Dashboard unverändert
        self::assertSame(204, $this->request('PATCH', '/dashboard/storage-boxes/u123456', ['name' => 'Files u123456 (u123456-sub1.your-storagebox.de)'], [], $admin)->getStatusCode());
        $res = $this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $admin);
        self::assertSame(201, $res->getStatusCode());
        $token = $this->json($res)['token'];
        $res = $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $disp = $this->json($res);

        $o = $disp['servers'][0]['ops'];
        self::assertSame([
            'services' => ['total' => 3, 'down' => 1, 'failedUnits' => 1],
            'web' => ['requestsPerSecond' => 12.5, 'errorPercent5xx' => 1.3],
            'phpFpm' => ['pools' => 3, 'processes' => 14],
            'databases' => ['instances' => 2, 'connections' => 7, 'queriesPerSecond' => 40.0, 'slowQueriesPerMinute' => 0.5],
            'tls' => ['certificates' => 4, 'daysLeft' => 10],
            'updates' => ['pending' => 12, 'security' => 3],
            'rebootRequired' => true,
            'alerts' => ['service_down', 'tls_expiring', 'security_updates', 'reboot_required'],
        ], $o);
        self::assertSame(30.0, $disp['servers'][0]['peaks']['webRps']['h24']);
        self::assertSame(['/mnt/u••••56', '/mnt/box', '/mnt/•.•.•.•'], array_column($disp['servers'][0]['current']['filesystems'], 'mount'));
        // Platten-Anzeige: nur das Kennzeichen „Netzwerk“ (kein Typ, keine Quelle), damit lokale Dateisysteme unterscheidbar bleiben
        self::assertSame([false, true, true], array_column($disp['servers'][0]['current']['filesystems'], 'network'));
        self::assertSame(['Files u••••56 (u••••56)', 'Polder Box 1'], array_column($disp['storageBoxes'], 'name'));
        self::assertSame(['Acme Files', 'Web •.•.•.•'], array_column(array_column($disp['servers'], 'device'), 'name'));
        self::assertNull($disp['servers'][1]['ops'], 'Server ohne Betriebsdaten');

        $json = json_encode($disp, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach (['nginx', 'php8.4-fpm', 'mariadb', 'postgresql', 'mysql-default', '.service', 'secret-job', 'acme.example',
                  'domain', 'units', 'failedNames', 'engine', 'items', 'checkedAt', 'reportedAt', 'earliestExpiry',
                  'source', 'activeConnections', 'u123456', 'your-storagebox', 'sub1', '10.0.0.5', '10.0.0.9', '"id"', 'host'] as $needle) {
            self::assertStringNotContainsString($needle, $json, "Display-Dashboard verrät „{$needle}“");
        }
        // angemeldet: Details vorhanden
        $full = $this->server($admin, $srv['device']);
        self::assertSame('maps.acme.example', $full['ops']['tls']['domain']);
        self::assertSame(['secret-job.service'], $full['ops']['services']['failedNames']);

        // Reihe der Anfragen/s auch über das Display (ref), 24 h
        $ref = $disp['servers'][0]['ref'];
        $res = $this->request('GET', "/display/series?ref=$ref&metric=webRps&range=24h", null, ['X-Display-Token' => $token]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(30.0, $this->json($res)['points'][0]['max']);
    }
}
