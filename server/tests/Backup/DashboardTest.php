<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Maintenance\MonitorCheckHandler;
use Polder\Metrics\MetricsInput;
use Polder\Metrics\MetricsStore;
use Polder\Metrics\StorageBoxIdent;
use Polder\Storage\StoragePool;

/**
 * Dashboard: Messwerte im Heartbeat (Prüfung, Einrechnen in 5-Minuten-Eimer), Verdichtung und Aufbewahrung,
 * Höchstwerte über 24 h/7 d/30 d/365 d (mit gefälschter Zeit), Storage Boxen (Pool + Agents, Zusammenführen
 * nach account), Zuwachs, Reihen und Zugriff.
 */
final class DashboardTest extends BackupTestCase
{
    private const GB = 1_000_000_000;

    private int $now;
    private int $t0;
    private string $mounts;
    private MetricsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        // Donnerstag 2026-10-01 00:00 UTC (Tagesgrenze, damit Eimer leicht nachzurechnen sind)
        $this->t0 = (new \DateTimeImmutable('2026-10-01T00:00:00Z'))->getTimestamp();
        $this->now = $this->t0;
        $this->mounts = POLDER_TEST_TMP . '/mounts';
        file_put_contents($this->mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $this->store = new MetricsStore($this->db, fn (): int => $this->now, $this->mounts);
        $this->c->set(MetricsStore::class, $this->store);
    }

    /**
     * @param list<array<string, mixed>>|null $filesystems
     * @return array<string, mixed>
     */
    private static function metrics(float $cpu = 10.0, float $cpuMax = 20.0, ?array $filesystems = null, int $interval = 20): array
    {
        return [
            'sampledAt' => '2026-10-01T00:00:00Z', 'intervalSeconds' => $interval,
            'cpu' => ['percent' => $cpu, 'max' => $cpuMax, 'cores' => 2], 'load' => [0.4, 0.3, 0.2],
            'memory' => ['totalBytes' => 4 * self::GB, 'usedBytes' => 2 * self::GB, 'maxUsedBytes' => 3 * self::GB,
                         'swapTotalBytes' => 2 * self::GB, 'swapUsedBytes' => 0],
            'network' => ['rxBps' => 1200, 'txBps' => 3400, 'maxRxBps' => 9000, 'maxTxBps' => 12000],
            'disk' => ['readBps' => 0, 'writeBps' => 4096],
            'uptimeSeconds' => 123456, 'processCount' => 180,
            'filesystems' => $filesystems ?? [self::fs('/', 100 * self::GB, 41 * self::GB)],
        ];
    }

    /** @return array<string, mixed> */
    private static function fs(string $mount, int $total, int $used, string $source = '/dev/sda1', string $type = 'ext4', mixed $box = null): array
    {
        return ['mount' => $mount, 'fsType' => $type, 'source' => $source, 'totalBytes' => $total, 'usedBytes' => $used,
                'inodesTotal' => 1000, 'inodesUsed' => 10, 'storageBox' => $box];
    }

    /**
     * Heartbeat zum Zeitpunkt $at.
     *
     * @param array<string, mixed>|null $metrics
     */
    private function beat(string $token, ?array $metrics, int $at, mixed $raw = null): void
    {
        $this->now = $at;
        $body = ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.1.0', 'osVersion' => 'Debian 13'];
        if ($metrics !== null || $raw !== null) {
            $body['metrics'] = $metrics ?? $raw;
        }
        $res = $this->request('POST', '/agent/heartbeat', $body, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function dashboard(string $token, string $query = ''): array
    {
        $res = $this->request('GET', '/dashboard' . $query, null, [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /**
     * @param array<string, mixed> $dash
     * @return array<string, mixed>
     */
    private function server(array $dash, string $deviceId): array
    {
        foreach ($dash['servers'] as $s) {
            if ($s['device']['id'] === $deviceId) {
                return $s;
            }
        }
        self::fail("Server $deviceId fehlt im Dashboard");
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        return $this->db->all($sql, $params);
    }

    public function testHeartbeatIsAddedToFiveMinuteBucket(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $t = $this->t0 + 60; // Eimer 00:00–00:05
        $this->beat($srv['token'], self::metrics(10, 20), $t);
        $this->beat($srv['token'], self::metrics(30, 50, null, 40), $t + 40);
        // kürzer als 5 s nach der letzten Meldung: verworfen
        $this->beat($srv['token'], self::metrics(100, 100), $t + 42);
        // alter Agent ohne metrics: ok, nichts gespeichert
        $this->beat($srv['token'], null, $t + 50);
        // nächster Eimer
        $this->beat($srv['token'], self::metrics(5, 5), $this->t0 + 300);

        $rows = $this->rows('SELECT extract(epoch FROM t)::bigint AS ts, cpu_w, cpu_sum, cpu_max, mem_w, mem_max, net_w, rx_max FROM device_metrics WHERE device_id = ? AND res = 1 ORDER BY t', [$srv['device']]);
        self::assertCount(2, $rows, 'eine Zeile je 5-Minuten-Eimer, nicht je Meldung');
        self::assertSame($this->t0, $rows[0]['ts']);
        self::assertSame(60, $rows[0]['cpu_w']);
        self::assertEqualsWithDelta(10 * 20 + 30 * 40, $rows[0]['cpu_sum'], 0.01);
        self::assertEqualsWithDelta(50.0, $rows[0]['cpu_max'], 0.001);
        self::assertEqualsWithDelta(75.0, $rows[0]['mem_max'], 0.001);
        self::assertEqualsWithDelta(9000.0, $rows[0]['rx_max'], 0.1);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM filesystem_metrics WHERE device_id = ? AND res = 1 AND t = to_timestamp(?)', [$srv['device'], $this->t0]));

        $dash = $this->dashboard($user);
        $s = $this->server($dash, $srv['device']);
        self::assertTrue($s['online']);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->t0 + 300), $s['lastMetricsAt']);
        self::assertSame(5.0, $s['current']['cpuPercent']);
        self::assertSame([0.4, 0.3, 0.2], $s['current']['load']);
        self::assertSame(2, $s['current']['cores']);
        self::assertSame(50.0, $s['current']['memoryPercent']);
        self::assertSame(0.0, $s['current']['swapPercent']);
        self::assertSame(1200, $s['current']['rxBps']);
        self::assertSame(123456, $s['current']['uptimeSeconds']);
        self::assertSame([['mount' => '/', 'usedPercent' => 41.0, 'usedBytes' => 41 * self::GB, 'totalBytes' => 100 * self::GB, 'fsType' => 'ext4', 'storageBoxId' => null, 'network' => false]], $s['current']['filesystems']);
        self::assertSame(['h24' => 50.0, 'd7' => 50.0, 'd30' => 50.0, 'd365' => 50.0], $s['peaks']['cpuPercent']);
        self::assertSame(['h24' => 0.4, 'd7' => 0.4, 'd30' => 0.4, 'd365' => 0.4], $s['peaks']['load1']);
        self::assertSame(12000, $s['peaks']['txBps']['d7']);
        self::assertSame(['h24' => 41.0, 'd7' => 41.0, 'd30' => 41.0, 'd365' => 41.0], $s['peaks']['filesystems']['/']);
        self::assertNull($s['backup']);
        self::assertSame('server', $s['device']['kind']);
    }

    public function testImplausibleValuesAreDroppedNot422(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'web', 'server');
        $m = self::metrics();
        $m['cpu'] = ['percent' => 150, 'max' => 20, 'cores' => 2];
        $m['memory']['usedBytes'] = 5 * self::GB; // mehr als totalBytes
        $m['load'] = [0.1, 'viel', 0.2];
        $m['network'] = ['rxBps' => 10, 'txBps' => 20, 'maxRxBps' => 5, 'maxTxBps' => -1];
        $m['uptimeSeconds'] = -5;
        $m['unbekannt'] = ['x' => 1];
        $m['filesystems'] = [
            self::fs('/', 100, 40),
            self::fs('/', 100, 50),                       // doppelt
            self::fs("/mnt/\x01kaputt", 100, 1),          // Steuerzeichen
            self::fs('/voll', 100, 200),                   // belegt > Kapazität
            self::fs('/leer', 0, 0),                       // ohne Kapazität
            // Kennung fehlt bzw. ist ungültig: der Server erkennt sie an der Quelle
            self::fs('/mnt/box', 1000, 10, '//u123456-sub2.your-storagebox.de/u123456-sub2', 'cifs', ['account' => 'x; DROP']),
        ];
        $this->beat($srv['token'], $m, $this->t0);
        $latest = json_decode((string) $this->db->value('SELECT metrics FROM device_metrics_latest WHERE device_id = ?', [$srv['device']]), true);
        self::assertNull($latest['cpu']);
        self::assertNull($latest['memory']);
        self::assertNull($latest['load']);
        self::assertNull($latest['uptimeSeconds']);
        self::assertArrayNotHasKey('unbekannt', $latest);
        self::assertSame(['rxBps' => 10, 'txBps' => 20, 'maxRxBps' => 10, 'maxTxBps' => 20], $latest['network']);
        self::assertSame(['/', '/mnt/box'], array_column($latest['filesystems'], 'mount'));
        self::assertSame(40, $latest['filesystems'][0]['usedBytes']);
        self::assertSame(['host' => 'u123456-sub2.your-storagebox.de', 'account' => 'u123456', 'subAccount' => 'u123456-sub2'], $latest['filesystems'][1]['storageBox']);
        $row = $this->db->one('SELECT cpu_w, cpu_max::float8 AS cpu_max, mem_w, net_w FROM device_metrics WHERE device_id = ?', [$srv['device']]);
        self::assertSame(['cpu_w' => 0, 'cpu_max' => null, 'mem_w' => 0, 'net_w' => 20], $row, 'nur gültige Werte eingerechnet');

        // metrics kein Objekt bzw. ohne Verwertbares: Heartbeat ok, nichts gespeichert
        $other = $this->pairAgent($user, 'db', 'server');
        $this->beat($other['token'], null, $this->t0, 'kaputt');
        $this->beat($other['token'], null, $this->t0 + 60, ['cpu' => ['percent' => 'x'], 'filesystems' => 'nein']);
        $this->beat($other['token'], null, $this->t0 + 120, [1, 2, 3]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics_latest WHERE device_id = ?', [$other['device']]));
        $s = $this->server($this->dashboard($user), $other['device']);
        self::assertNull($s['current']);
        self::assertNull($s['lastMetricsAt']);
        self::assertSame(['h24' => null, 'd7' => null, 'd30' => null, 'd365' => null], $s['peaks']['cpuPercent']);
        self::assertSame([], (array) $s['peaks']['filesystems']);
    }

    public function testMetricsInputUnit(): void
    {
        self::assertNull(MetricsInput::normalize(null));
        self::assertNull(MetricsInput::normalize([]));
        $n = MetricsInput::normalize(['cpu' => ['percent' => 12.5, 'max' => 3], 'intervalSeconds' => 99999, 'filesystems' => array_fill(0, 60, self::fs('/', 10, 1))]);
        self::assertNotNull($n);
        self::assertSame(['percent' => 12.5, 'max' => 12.5, 'cores' => null], $n['cpu'], 'max nie kleiner als das Mittel');
        self::assertNull($n['intervalSeconds']);
        self::assertCount(1, $n['filesystems']);
        $many = [];
        for ($i = 0; $i < 60; $i++) {
            $many[] = self::fs("/m$i", 10, 1);
        }
        self::assertCount(MetricsInput::MAX_FILESYSTEMS, MetricsInput::normalize(['filesystems' => $many])['filesystems'] ?? []);
    }

    public function testStorageBoxIdent(): void
    {
        $sub = ['host' => 'u123456-sub1.your-storagebox.de', 'account' => 'u123456', 'subAccount' => 'u123456-sub1'];
        self::assertSame($sub, StorageBoxIdent::fromSource('//u123456-sub1.your-storagebox.de/u123456-sub1', 'cifs'));
        self::assertSame($sub, StorageBoxIdent::fromSource('//U123456-SUB1.Your-StorageBox.de/backup', 'smb3'));
        self::assertSame($sub, StorageBoxIdent::fromSource('u123456-sub1@u123456-sub1.your-storagebox.de:/home', 'fuse.sshfs'));
        self::assertSame($sub, StorageBoxIdent::fromSource('u123456-sub1@backupbox:/', 'fuse.sshfs'), 'SSHFS über Alias-Host');
        self::assertNull(StorageBoxIdent::fromSource('u123456-sub1@backupbox:/', 'cifs'));
        self::assertSame(
            ['host' => 'u42.your-storagebox.de', 'account' => 'u42', 'subAccount' => null],
            StorageBoxIdent::fromSource('https://u42.your-storagebox.de/', 'davfs'),
        );
        self::assertNull(StorageBoxIdent::fromSource('//nas.local/share', 'cifs'));
        self::assertNull(StorageBoxIdent::fromSource('//xu1.your-storagebox.de.evil/x', 'cifs'));
        self::assertNull(StorageBoxIdent::fromSource('/dev/sda1', 'ext4'));
        self::assertNull(StorageBoxIdent::validate(['account' => 'u1', 'subAccount' => 'u2-sub1']));
        self::assertNull(StorageBoxIdent::validate(['account' => 'u1', 'host' => 'u1.example.org']));
        self::assertSame(['host' => 'u1-sub3.your-storagebox.de', 'account' => 'u1', 'subAccount' => 'u1-sub3'],
            StorageBoxIdent::validate(['account' => 'U1', 'subAccount' => 'u1-sub3', 'host' => 'u1-sub3.your-storagebox.de']));
        file_put_contents($this->mounts, "systemd-1 /mnt/storagebox autofs rw 0 0\n//u7-sub1.your-storagebox.de/u7-sub1 /mnt/storagebox cifs rw 0 0\n/dev/sda1 / ext4 rw 0 0\n");
        self::assertSame('u7', StorageBoxIdent::forPath('/mnt/storagebox/polder', $this->mounts)['account'] ?? null);
        self::assertNull(StorageBoxIdent::forPath('/srv/data', $this->mounts));
    }

    public function testRollupAndRetention(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $dev = $srv['device'];
        // 00:00–01:00: zwölf 5-Minuten-Eimer mit je einer Meldung (CPU 10 … 120 % gekappt: 10, 20 …)
        for ($i = 0; $i < 12; $i++) {
            $this->beat($srv['token'], self::metrics($i * 5.0, $i * 8.0, [self::fs('/', 100, 10 + $i)]), $this->t0 + $i * 300 + 10);
        }
        $this->now = $this->t0 + 3700;
        $this->store->rollup();
        $hour = $this->db->one('SELECT cpu_w, cpu_sum, cpu_max FROM device_metrics WHERE device_id = ? AND res = 2 AND t = to_timestamp(?)', [$dev, $this->t0]);
        self::assertNotNull($hour);
        self::assertSame(12 * 20, $hour['cpu_w']);
        self::assertEqualsWithDelta(array_sum(array_map(fn (int $i): float => $i * 5.0 * 20, range(0, 11))), $hour['cpu_sum'], 0.1);
        self::assertEqualsWithDelta(88.0, $hour['cpu_max'], 0.001);
        $day = $this->db->one('SELECT cpu_w, cpu_max::float8 AS cpu_max FROM device_metrics WHERE device_id = ? AND res = 3 AND t = to_timestamp(?)', [$dev, $this->t0]);
        self::assertNotNull($day);
        self::assertSame(240, $day['cpu_w']);
        self::assertEqualsWithDelta(88.0, (float) $day['cpu_max'], 0.001);
        $fsHour = $this->db->one('SELECT weight, used_pct_max::float8 AS used_pct_max, used_bytes_max, capacity_bytes FROM filesystem_metrics WHERE device_id = ? AND res = 2', [$dev]);
        self::assertNotNull($fsHour);
        $fsHour['used_pct_max'] = (float) $fsHour['used_pct_max'];
        self::assertSame(['weight' => 240, 'used_pct_max' => 21.0, 'used_bytes_max' => 21, 'capacity_bytes' => 100], $fsHour);

        // Wiederholung ändert nichts; eine spätere Meldung in derselben Stunde wird nachgerechnet
        $this->store->rollup();
        $this->beat($srv['token'], self::metrics(99, 99), $this->t0 + 3500);
        $this->now = $this->t0 + 3900;
        $this->store->rollup();
        self::assertEqualsWithDelta(99.0, $this->db->value('SELECT cpu_max FROM device_metrics WHERE device_id = ? AND res = 2 AND t = to_timestamp(?)', [$dev, $this->t0]), 0.001);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE device_id = ? AND res = 2', [$dev]));

        // nach 8 Tagen: 5-Minuten-Eimer weg, Stunden/Tage bleiben
        $this->now = $this->t0 + 8 * 86400 + 3600;
        $this->store->rollup();
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE device_id = ? AND res = 1', [$dev]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM filesystem_metrics WHERE device_id = ? AND res = 1', [$dev]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE device_id = ? AND res = 2', [$dev]));
        self::assertEqualsWithDelta(99.0, $this->db->value('SELECT cpu_max FROM device_metrics WHERE device_id = ? AND res = 3', [$dev]), 0.001, 'Tag nicht aus Resten überschrieben');
        // nach 400 Tagen: Stunden weg, Tag bleibt; nach 5 Jahren alles weg
        $this->now = $this->t0 + 401 * 86400;
        $this->store->rollup();
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE device_id = ? AND res = 2', [$dev]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE device_id = ? AND res = 3', [$dev]));
        $this->now = $this->t0 + 1828 * 86400;
        $this->store->rollup();
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM filesystem_metrics'));
    }

    public function testCompactStorage(): void
    {
        // Ein Tag mit Heartbeats alle 20 s (4320 Meldungen) ergibt höchstens 288 + 24 + 1 Zeilen je Reihe
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $m = MetricsInput::normalize(self::metrics());
        self::assertNotNull($m);
        for ($ts = $this->t0; $ts < $this->t0 + 86400; $ts += 20) {
            $this->now = $ts;
            $this->store->recordHeartbeat($srv['device'], 1, $m);
            if ($ts % 3600 === 0) {
                $this->store->rollup();
            }
        }
        $this->store->rollup();
        self::assertSame(288 + 24 + 1, (int) $this->db->value('SELECT count(*) FROM device_metrics'));
        self::assertSame(288 + 24 + 1, (int) $this->db->value('SELECT count(*) FROM filesystem_metrics'));
        self::assertSame(86400, (int) $this->db->value('SELECT cpu_w FROM device_metrics WHERE res = 3'));
        self::assertEqualsWithDelta(10.0, (float) $this->db->value('SELECT cpu_sum / cpu_w FROM device_metrics WHERE res = 3'), 0.01);
    }

    public function testPeaksOverRanges(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $end = $this->t0 + 400 * 86400;
        // Höchstwerte: vor 200 Tagen 99 %, vor 20 Tagen 80 %, vor 3 Tagen 60 %, vor 1 h 40 %
        foreach ([[200 * 86400, 99.0], [20 * 86400, 80.0], [3 * 86400, 60.0], [3600, 40.0]] as [$ago, $cpu]) {
            $this->beat($srv['token'], self::metrics($cpu / 2, $cpu, [self::fs('/', 100, (int) $cpu)]), $end - $ago);
            $this->now = $end - $ago + 600;
            $this->store->rollup();
        }
        $this->now = $end;
        $s = $this->server($this->dashboard($user), $srv['device']);
        self::assertSame(['h24' => 40.0, 'd7' => 60.0, 'd30' => 80.0, 'd365' => 99.0], $s['peaks']['cpuPercent']);
        self::assertSame(['h24' => 40.0, 'd7' => 60.0, 'd30' => 80.0, 'd365' => 99.0], $s['peaks']['filesystems']['/']);
        // nur noch Tageswerte für die 200 Tage alte Spitze; Stundeneimer der Gegenwart sind noch nicht verdichtet,
        // die 5-Minuten-Werte der letzten 24 h zählen trotzdem für alle Zeiträume
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM device_metrics WHERE res = 1 AND t < to_timestamp(?)', [$end - 8 * 86400]));
        $this->db->exec('DELETE FROM device_metrics WHERE res IN (2, 3) AND t > to_timestamp(?)', [$end - 86400]);
        $s = $this->server($this->dashboard($user), $srv['device']);
        self::assertSame(['h24' => 40.0, 'd7' => 60.0, 'd30' => 80.0, 'd365' => 99.0], $s['peaks']['cpuPercent']);
        // ein Jahr später: nichts mehr im Zeitraum → null
        $this->now = $end + 366 * 86400;
        $s = $this->server($this->dashboard($user), $srv['device']);
        self::assertSame(['h24' => null, 'd7' => null, 'd30' => null, 'd365' => null], $s['peaks']['cpuPercent']);
    }

    public function testStorageBoxesAreMergedByAccount(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $admin = $this->login($adminId);
        $files = $this->pairAgent($admin, 'files', 'server');
        $web = $this->pairAgent($admin, 'web', 'server');
        // Box 1 des Speicherpools ist u555 (Mount-Quelle), gemessen vom Server
        file_put_contents($this->mounts, "//u555.your-storagebox.de/backup " . POLDER_TEST_TMP . "/box cifs rw 0 0\n");
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = ?, used_bytes = ?, stats_at = now() WHERE id = 1', [1000 * self::GB, 300 * self::GB]);
        $this->now = $this->t0;
        self::assertSame(1, $this->store->recordPool($this->c->get(StoragePool::class)));
        self::assertSame(['account' => 'u555', 'host' => 'u555.your-storagebox.de'], $this->db->one('SELECT account, host FROM storage_boxes WHERE id = 1'));
        // derselbe Box über zwei Sub-Accounts auf zwei Servern (CIFS und SSHFS) sowie eine zweite Box
        $this->beat($files['token'], self::metrics(10, 10, [
            self::fs('/', 100 * self::GB, 10 * self::GB),
            self::fs('/mnt/files', 1000 * self::GB, 350 * self::GB, '//u555-sub1.your-storagebox.de/u555-sub1', 'cifs',
                ['host' => 'u555-sub1.your-storagebox.de', 'account' => 'u555', 'subAccount' => 'u555-sub1']),
        ]), $this->t0 + 30);
        $this->beat($web['token'], self::metrics(10, 10, [
            self::fs('/mnt/b', 1000 * self::GB, 320 * self::GB, 'u555-sub2@u555-sub2.your-storagebox.de:/', 'fuse.sshfs'),
            self::fs('/mnt/c', 500 * self::GB, 50 * self::GB, '//u777.your-storagebox.de/backup', 'cifs'),
        ]), $this->t0 + 60);

        $dash = $this->dashboard($admin);
        self::assertSame(['u555', 'u777'], array_column($dash['storageBoxes'], 'id'));
        $box = $dash['storageBoxes'][0];
        self::assertSame('Polder Box 1', $box['name']);
        self::assertSame('u555.your-storagebox.de', $box['host']);
        self::assertSame([
            ['type' => 'polder-pool', 'boxId' => 1],
            ['type' => 'agent', 'deviceId' => $files['device'], 'deviceName' => 'files', 'mount' => '/mnt/files'],
            ['type' => 'agent', 'deviceId' => $web['device'], 'deviceName' => 'web', 'mount' => '/mnt/b'],
        ], $box['sources']);
        self::assertTrue($box['online']);
        self::assertSame(1000 * self::GB, $box['capacityBytes']);
        self::assertSame(['h24' => 35.0, 'd7' => 35.0, 'd30' => 35.0, 'd365' => 35.0], $box['peaks']['usedPercent']);
        self::assertNull($box['growthBytesPerDay30d']);
        self::assertNull($box['fullInDays']);
        self::assertSame('Storage Box u777', $dash['storageBoxes'][1]['name']);
        self::assertSame(10.0, $dash['storageBoxes'][1]['usedPercent']);
        // auch der Mount selbst erscheint unter den Dateisystemen des Servers
        self::assertSame(['/', '/mnt/files'], array_keys($this->server($dash, $files['device'])['peaks']['filesystems']));
        self::assertSame('u555', $this->server($dash, $files['device'])['current']['filesystems'][1]['storageBoxId']);

        // Ein anderer Nutzer mit derselben Kennung sieht nur seine eigene Messquelle, keine Pool-Box und keine
        // fremden Werte; seine Meldungen fließen nicht in die Reihe des Admins
        $otherId = $this->createUser('active', 'other@example.org');
        $other = $this->login($otherId);
        $nas = $this->pairAgent($other, 'nas', 'server');
        $this->beat($nas['token'], self::metrics(10, 10, [
            self::fs('/mnt/x', 1000 * self::GB, 900 * self::GB, '//u555-sub9.your-storagebox.de/u555-sub9', 'cifs'),
        ]), $this->t0 + 90);
        $theirs = $this->dashboard($other)['storageBoxes'];
        self::assertSame(['u555'], array_column($theirs, 'id'));
        self::assertSame('Storage Box u555', $theirs[0]['name']);
        self::assertSame([['type' => 'agent', 'deviceId' => $nas['device'], 'deviceName' => 'nas', 'mount' => '/mnt/x']], $theirs[0]['sources']);
        self::assertSame(90.0, $theirs[0]['peaks']['usedPercent']['h24']);
        self::assertSame(35.0, $this->dashboard($admin)['storageBoxes'][0]['peaks']['usedPercent']['h24']);
        $this->assertError($this->request('GET', '/dashboard/series?storageBox=u777&range=24h', null, [], $other), 404, 'not_found');
        $res = $this->request('GET', '/dashboard/series?storageBox=u555&metric=usedPercent&range=24h', null, [], $other);
        self::assertSame([['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0), 'avg' => 90.0, 'max' => 90.0]], $this->json($res)['points']);
        $res = $this->request('GET', '/dashboard/series?storageBox=u555&range=24h', null, [], $admin);
        $points = $this->json($res)['points'];
        self::assertCount(1, $points);
        self::assertSame(35.0, $points[0]['max']);

        // nur Pool-Box ohne erkennbare Kennung: pool-<Nummer>, nur für Admins
        $this->db->exec('UPDATE storage_boxes SET account = NULL, host = NULL');
        file_put_contents($this->mounts, '');
        $ids = array_column($this->dashboard($admin)['storageBoxes'], 'id');
        self::assertSame(['pool-1', 'u555', 'u777'], $ids);
        self::assertNotContains('pool-1', array_column($this->dashboard($other)['storageBoxes'], 'id'));
    }

    public function testMonitorCheckRecordsPoolBoxes(): void
    {
        file_put_contents($this->mounts, "//u555-sub1.your-storagebox.de/u555-sub1 " . POLDER_TEST_TMP . "/box cifs rw 0 0\n");
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        $row = $this->db->one('SELECT box, owner, capacity_bytes FROM storage_box_metrics');
        self::assertNotNull($row, 'monitor.check misst die Pool-Boxen (statvfs) und schreibt sie ins Dashboard');
        self::assertSame('u555', $row['box']);
        self::assertSame(MetricsStore::POOL_OWNER, $row['owner']);
        self::assertGreaterThan(0, $row['capacity_bytes']);
    }

    public function testGrowthAndFullInDays(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $box = fn (int $usedGb): array => [self::fs('/mnt/box', 1000 * self::GB, $usedGb * self::GB, '//u9.your-storagebox.de/backup', 'cifs')];
        $start = $this->t0 - 10 * 86400;
        $this->beat($srv['token'], self::metrics(10, 10, $box(100)), $start);
        $this->now = $start + 600;
        $this->store->rollup();
        $this->beat($srv['token'], self::metrics(10, 10, $box(200)), $this->t0);
        $b = $this->dashboard($user)['storageBoxes'][0];
        self::assertSame('u9', $b['id']);
        self::assertSame(20.0, $b['usedPercent']);
        self::assertSame(10 * self::GB, $b['growthBytesPerDay30d']);
        self::assertSame(80, $b['fullInDays']);
        self::assertSame(['h24' => 20.0, 'd7' => 20.0, 'd30' => 20.0, 'd365' => 20.0], $b['peaks']['usedPercent']);
        // schrumpfend: kein Volllaufen
        $this->beat($srv['token'], self::metrics(10, 10, $box(50)), $this->t0 + 60);
        $b = $this->dashboard($user)['storageBoxes'][0];
        self::assertLessThan(0, $b['growthBytesPerDay30d']);
        self::assertNull($b['fullInDays']);
    }

    public function testSeries(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $dev = $srv['device'];
        $this->beat($srv['token'], self::metrics(10, 20), $this->t0 + 10);
        $this->beat($srv['token'], self::metrics(40, 60, null, 60), $this->t0 + 70);
        $this->beat($srv['token'], self::metrics(5, 5, [self::fs('/', 100, 50)]), $this->t0 + 3700);
        $this->now = $this->t0 + 3800;
        $this->store->rollup();

        $get = fn (string $q): array => $this->json($this->request('GET', "/dashboard/series?device=$dev&$q", null, [], $user))['points'];
        self::assertSame([
            ['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0), 'avg' => 32.5, 'max' => 60.0],
            ['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + 3600), 'avg' => 5.0, 'max' => 5.0],
        ], $get('metric=cpuPercent&range=24h'));
        self::assertSame([
            ['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0), 'avg' => 32.5, 'max' => 60.0],
            ['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0 + 3600), 'avg' => 5.0, 'max' => 5.0],
        ], $get('metric=cpuPercent&range=7d'));
        self::assertSame([['t' => gmdate('Y-m-d\TH:i:s\Z', $this->t0), 'avg' => 27.0, 'max' => 60.0]], $get('metric=cpuPercent&range=365d'));
        self::assertSame(9000, $get('metric=rxBps&range=30d')[0]['max']);
        self::assertSame(0.4, $get('metric=load1')[0]['max'], 'ohne range: 24h');
        $fs = $get('metric=' . rawurlencode('fs:/') . '&range=24h');
        self::assertSame([41.0, 50.0], array_column($fs, 'max'));
        self::assertSame([], $get('metric=' . rawurlencode('fs:/gibt/es/nicht') . '&range=24h'));
        // ungültige Angaben
        $this->assertError($this->request('GET', "/dashboard/series?device=$dev&metric=cpu&range=24h", null, [], $user), 400, 'bad_request');
        $this->assertError($this->request('GET', "/dashboard/series?device=$dev&metric=cpuPercent&range=2d", null, [], $user), 400, 'bad_request');
        $this->assertError($this->request('GET', '/dashboard/series?metric=cpuPercent', null, [], $user), 400, 'bad_request');
        $this->assertError($this->request('GET', "/dashboard/series?device=$dev&storageBox=u1&metric=cpuPercent", null, [], $user), 400, 'bad_request');
        $this->assertError($this->request('GET', '/dashboard/series?storageBox=u1&metric=cpuPercent', null, [], $user), 400, 'bad_request');
    }

    public function testAccess(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'files', 'server');
        $pc = $this->pairAgent($user, 'Arbeits-PC', 'desktop');
        $this->beat($srv['token'], self::metrics(), $this->t0);
        $this->beat($pc['token'], self::metrics(), $this->t0 + 10);

        // Server standardmäßig, PCs zuschaltbar; entfernte Geräte nicht
        self::assertSame([$srv['device']], array_column(array_column($this->dashboard($user)['servers'], 'device'), 'id'));
        // alphabetisch nach Namen: „Arbeits-PC“ vor „files“
        self::assertSame([$pc['device'], $srv['device']], array_column(array_column($this->dashboard($user, '?includeDesktops=true')['servers'], 'device'), 'id'));
        $this->assertError($this->request('GET', '/dashboard?includeDesktops=vielleicht', null, [], $user), 400, 'bad_request');
        self::assertSame(204, $this->request('DELETE', "/devices/{$pc['device']}", null, [], $user)->getStatusCode());
        self::assertCount(1, $this->dashboard($user, '?includeDesktops=1')['servers']);
        // keine Pool-Boxen für Nicht-Admins
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = 1000, used_bytes = 10, stats_at = now()');
        self::assertSame([], $this->dashboard($user)['storageBoxes']);

        // Agent-Token → 403, ohne Anmeldung → 401
        $this->assertError($this->request('GET', '/dashboard', null, [], $srv['token']), 403, 'forbidden');
        $this->assertError($this->request('GET', "/dashboard/series?device={$srv['device']}&metric=cpuPercent", null, [], $srv['token']), 403, 'forbidden');
        $this->assertError($this->request('GET', '/dashboard'), 401, 'unauthorized');

        // fremde Geräte → 404 (auch ungültige IDs)
        $other = $this->login($this->createUser('active', 'other@example.org'));
        self::assertSame([], $this->dashboard($other)['servers']);
        $this->assertError($this->request('GET', "/dashboard/series?device={$srv['device']}&metric=cpuPercent", null, [], $other), 404, 'not_found');
        $this->assertError($this->request('GET', '/dashboard/series?device=kaputt&metric=cpuPercent', null, [], $other), 404, 'not_found');
        $this->assertError($this->request('GET', '/dashboard/series?storageBox=pool-1', null, [], $user), 404, 'not_found');
    }
}
