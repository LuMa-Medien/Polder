<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Config\Config;
use Polder\Metrics\MetricsRollupHandler;
use Polder\Metrics\MetricsStore;
use Polder\Metrics\OpsDetails;
use Polder\Metrics\OpsDetailsInput;
use Polder\Notify\Mailer;
use Polder\Notify\UserNotifier;
use Polder\Tests\Support\RecordingMailer;
use Polder\Tests\Support\RecordingUserNotifier;
use Psr\Log\NullLogger;

/**
 * Dashboard: Betriebsdetails eines Servers (Drill-down) – Annahme von ops.details im Heartbeat (nachsichtig, Grenzen),
 * Abruf nur für den Eigentümer, Zertifikate „nicht mehr überwachen“ (Wirkung auf Ablauf, Ampel und tls_expiring,
 * Aufräumen nach 30 Tagen) und dass Displays sowie Push/Mail nichts davon enthalten.
 */
final class DashboardOpsDetailsTest extends BackupTestCase
{
    private int $now;
    private RecordingUserNotifier $push;
    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $mounts = POLDER_TEST_TMP . '/mounts';
        file_put_contents($mounts, "/dev/sda1 / ext4 rw 0 0\n");
        $this->c->set(MetricsStore::class, new MetricsStore($this->db, fn (): int => $this->now, $mounts));
        $this->push = new RecordingUserNotifier();
        $this->c->set(UserNotifier::class, $this->push);
        $this->mailer = new RecordingMailer();
        $this->c->set(Mailer::class, new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'cloud@example.org']), new NullLogger(), $this->mailer));
    }

    private static function fp(string $c): string
    {
        return str_repeat($c, 64);
    }

    private function at(int $days): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->now + $days * 86400 + 3600);
    }

    /** @return array<string, mixed> */
    private function cert(string $fp, int $days, string $name, ?string $certbot = null): array
    {
        return [
            'names' => [$name, 'www.' . $name], 'notAfter' => $this->at($days), 'notBefore' => $this->at($days - 90), 'issuer' => 'R11',
            'selfSigned' => false, 'files' => ["/etc/letsencrypt/live/$name/cert.pem"], 'certbotName' => $certbot, 'usedBy' => ['nginx'],
            'usedIn' => [['server' => 'nginx', 'config' => "/etc/nginx/sites-enabled/$name", 'serverNames' => [$name], 'active' => true]],
            'fingerprint' => $fp,
        ];
    }

    /**
     * @param array<string, mixed>|null $details
     * @return array<string, mixed>
     */
    private function ops(int $earliestDays, int $certs, ?array $details): array
    {
        $ops = [
            'services' => ['units' => [['name' => 'nginx', 'unit' => 'nginx.service', 'state' => 'active']], 'failedCount' => 0, 'failedUnits' => []],
            'tls' => ['certificates' => $certs, 'earliestExpiry' => $this->at($earliestDays), 'domain' => 'old.example.org'],
            'updates' => ['pending' => 2, 'security' => 1, 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now)],
            'rebootRequired' => false,
        ];
        if ($details !== null) {
            $ops['details'] = $details;
        }
        return $ops;
    }

    /** @return array<string, mixed> */
    private function details(): array
    {
        return [
            'tls' => [
                $this->cert(self::fp('b'), 60, 'shop.example.org', 'shop.example.org'),
                $this->cert(self::fp('a'), 3, 'old.example.org', 'old.example.org'),
                $this->cert(self::fp('c'), 30, 'files.example.org'),
            ],
            'updates' => [
                ['package' => 'curl', 'installed' => '8.1-1', 'candidate' => '8.2-1', 'security' => false, 'origin' => 'Debian'],
                ['package' => 'openssl', 'installed' => '3.0.15-1', 'candidate' => '3.0.17-1', 'security' => true, 'origin' => 'trixie-security'],
            ],
            'failedUnits' => [['unit' => 'certbot.service', 'description' => 'Certbot', 'result' => 'exit-code', 'since' => $this->at(-1),
                'execMainStatus' => 1, 'packages' => ['certbot'], 'unitFile' => '/lib/systemd/system/certbot.service',
                'log' => ['2026-10-15T12:00:01+0000 web1 certbot[1]: Challenge failed', 42, str_repeat('x', 500), "mit\nUmbruch"]],
                ['unit' => 'backup.mount', 'description' => 'Backup', 'result' => 'exit-code', 'since' => null, 'execMainStatus' => null, 'packages' => [], 'unitFile' => null]],
            'http5xx' => ['source' => 'nginx', 'windowHours' => 24,
                'top' => [['host' => 'shop.example.org', 'method' => 'GET', 'path' => '/api/x', 'status' => 502, 'count' => 37, 'lastAt' => $this->at(0)]],
                'recent' => [['at' => $this->at(0), 'host' => 'shop.example.org', 'method' => 'POST', 'path' => '/api/y', 'status' => 504, 'upstreamSeconds' => 30.0],
                    ['at' => $this->at(-1), 'host' => '', 'method' => 'GET', 'path' => '/', 'status' => 500, 'upstreamSeconds' => null]]],
            'errorLog' => [['at' => $this->at(0), 'source' => 'nginx', 'level' => 'error', 'message' => 'upstream timed out (110) while reading']],
            'dbLoad' => [$this->dbLoad()],
            'processes' => $this->processes(),
            'truncated' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function dbLoad(): array
    {
        return [
            'instance' => 'mysql-default', 'engine' => 'mariadb',
            'statements' => ['source' => 'performance_schema', 'status' => 'ok', 'since' => $this->at(-2), 'checkedAt' => $this->at(0),
                'top' => [['text' => 'SELECT * FROM `wp_postmeta` WHERE `meta_key` = ?', 'db' => 'wordpress', 'user' => '', 'calls' => 120000,
                    'totalSeconds' => 5400.5, 'meanSeconds' => 0.045, 'maxSeconds' => 12.25, 'rows' => 98000000]]],
            'running' => ['intervalSeconds' => 30, 'thresholdSeconds' => 1, 'windowHours' => 24, 'samples' => 2880, 'sampledAt' => $this->at(0),
                'top' => [['text' => 'SELECT SQL_CALC_FOUND_ROWS wp_posts.ID FROM wp_posts WHERE post_type = ?', 'db' => 'wordpress', 'user' => 'wp_shop',
                    'state' => 'Sending data', 'count' => 37, 'totalSeconds' => 412.0, 'maxSeconds' => 48.0, 'lastAt' => $this->at(0), 'runningNow' => true]]],
        ];
    }

    /** @return array<string, mixed> */
    private function processes(): array
    {
        return [
            'sampledAt' => $this->at(0), 'intervalSeconds' => 60, 'cores' => 4, 'windowHours' => 24,
            'top' => [['pid' => 812, 'comm' => 'mariadbd', 'user' => 'mysql', 'kind' => 'unit', 'group' => 'mariadb.service', 'cpuPercent' => 182.4, 'rssBytes' => 1_610_612_736]],
            'groups' => [['kind' => 'pool', 'name' => 'shop.example.org', 'user' => 'shopuser', 'processes' => 9, 'cpuPercent' => 95.5, 'rssBytes' => 734_003_200, 'comms' => ['php-fpm8.3']]],
            'peaks' => [['kind' => 'container', 'name' => 'matomo-app', 'maxCpuPercent' => 310.2, 'maxCpuAt' => $this->at(0), 'avgCpuPercent' => 12.5,
                'maxRssBytes' => 2_147_483_648, 'maxRssAt' => $this->at(0)]],
            'hourly' => [['hour' => gmdate('Y-m-d\TH:00:00\Z', $this->now), 'top' => [['kind' => 'unit', 'name' => 'mariadb.service', 'maxCpuPercent' => 182.4]]]],
        ];
    }

    private function beat(string $token, mixed $ops): void
    {
        $this->now += 30;
        $res = $this->request('POST', '/agent/heartbeat', [
            'status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '1.9.0', 'ops' => $ops,
        ], [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function serverOps(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', '/dashboard', null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        foreach ($this->json($res)['servers'] as $s) {
            if ($s['device']['id'] === $deviceId) {
                return $s['ops'];
            }
        }
        self::fail("Server $deviceId fehlt im Dashboard");
    }

    /** @return array<string, mixed> */
    private function getOps(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', "/devices/$deviceId/ops", null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    public function testDetailsAreStoredAndOnlyForTheOwner(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Acme Files', 'server');

        // ohne Meldung: leere Listen
        $empty = $this->getOps($user, $srv['device']);
        $availability = $empty['availability'];
        unset($empty['availability']);
        self::assertSame(['reportedAt' => null, 'tls' => [], 'updates' => [], 'failedUnits' => [], 'http5xx' => null, 'http' => null, 'errorLog' => [],
            'dbLoad' => [], 'processes' => null, 'truncated' => false, 'certIgnores' => [], 'software' => null, 'runtime' => null, 'system' => null, 'eol' => [],
            'domains' => [], 'changes' => []], $empty);
        // noch kein Heartbeat: nichts bekannt, keine Ausfälle (GET …/ops → availability, siehe DashboardAvailabilityTest)
        self::assertTrue($availability['tracked']);
        self::assertNull($availability['lastSeenAt']);
        self::assertFalse($availability['online']);
        self::assertSame([], $availability['outages']);

        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        $d = $this->getOps($user, $srv['device']);
        self::assertIsString($d['reportedAt']);
        // nach Ablauf sortiert, Sicherheitsupdates zuerst
        self::assertSame([self::fp('a'), self::fp('c'), self::fp('b')], array_column($d['tls'], 'fingerprint'));
        self::assertSame(['old.example.org', 'www.old.example.org'], $d['tls'][0]['names']);
        self::assertSame('old.example.org', $d['tls'][0]['certbotName']);
        self::assertNull($d['tls'][1]['certbotName']);
        self::assertSame([['server' => 'nginx', 'config' => '/etc/nginx/sites-enabled/old.example.org', 'serverNames' => ['old.example.org'], 'active' => true]], $d['tls'][0]['usedIn']);
        self::assertSame(['openssl', 'curl'], array_column($d['updates'], 'package'));
        self::assertSame(['certbot'], $d['failedUnits'][0]['packages']);
        // Journal-Zeilen: nur Text, gekürzt, Steuerzeichen ersetzt
        self::assertSame('2026-10-15T12:00:01+0000 web1 certbot[1]: Challenge failed', $d['failedUnits'][0]['log'][0]);
        self::assertCount(3, $d['failedUnits'][0]['log']);
        self::assertSame(400, mb_strlen($d['failedUnits'][0]['log'][1]));
        self::assertSame('mit Umbruch', $d['failedUnits'][0]['log'][2]);
        // Agent: since/execMainStatus/unitFile ohne Angabe null, packages leer; Host leer → null; origin = Suite
        self::assertSame(['unit' => 'backup.mount', 'description' => 'Backup', 'result' => 'exit-code', 'since' => null, 'execMainStatus' => null, 'packages' => [], 'unitFile' => null, 'log' => []], $d['failedUnits'][1]);
        self::assertNull($d['http5xx']['recent'][1]['host']);
        self::assertSame('trixie-security', $d['updates'][0]['origin']);
        self::assertSame(502, $d['http5xx']['top'][0]['status']);
        self::assertEquals(30.0, $d['http5xx']['recent'][0]['upstreamSeconds']);
        self::assertSame('upstream timed out (110) while reading', $d['errorLog'][0]['message']);
        self::assertFalse($d['truncated']);

        // ops ohne details (nur bei Änderung gemeldet): der Stand bleibt
        $this->beat($srv['token'], $this->ops(3, 3, null));
        self::assertCount(3, $this->getOps($user, $srv['device'])['tls']);
        // details ohne Objekt wird ignoriert; eine neue Meldung ersetzt den Stand vollständig
        $this->beat($srv['token'], $this->ops(3, 3, null) + ['details' => [1, 2]]);
        self::assertCount(3, $this->getOps($user, $srv['device'])['tls']);
        $this->beat($srv['token'], $this->ops(3, 3, ['updates' => [['package' => 'zsh']]]));
        $d = $this->getOps($user, $srv['device']);
        self::assertSame([], $d['tls']);
        self::assertNull($d['http5xx']);
        self::assertSame([['package' => 'zsh', 'installed' => null, 'candidate' => null, 'security' => false, 'origin' => null]], $d['updates']);

        // Rechte: Agent-Token → 403, fremdes/unbekanntes Gerät → 404
        self::assertSame(403, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $srv['token'])->getStatusCode());
        self::assertSame(403, $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => []], [], $srv['token'])->getStatusCode());
        $other = $this->login($this->createUser('active', 'other@example.org'));
        self::assertSame(404, $this->request('GET', "/devices/{$srv['device']}/ops", null, [], $other)->getStatusCode());
        self::assertSame(404, $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => []], [], $other)->getStatusCode());
        self::assertSame(404, $this->request('GET', '/devices/0a1b2c3d-1111-4222-8333-444455556666/ops', null, [], $user)->getStatusCode());
        self::assertSame(401, $this->request('GET', "/devices/{$srv['device']}/ops")->getStatusCode());

        // zu alter Stand gilt als nicht gemeldet
        $this->db->exec("UPDATE device_ops_details SET reported_at = now() - interval '3 days'");
        self::assertNull($this->getOps($user, $srv['device'])['reportedAt']);
    }

    public function testImplausibleValuesAndLimits(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Acme App', 'server');
        $bad = [
            'tls' => [
                ['names' => ['ok.example.org', 'bad name', "x\ny"], 'notAfter' => 'morgen', 'fingerprint' => self::fp('d')],   // ohne Ablauf: verworfen
                ['names' => ['ok.example.org', 'bad name'], 'notAfter' => $this->at(10), 'fingerprint' => 'XYZ', 'certbotName' => 'a; rm -rf /',
                    'files' => ['relative/cert.pem', '/etc/ssl/ok.pem'], 'usedBy' => ['nginx', 'iis'], 'issuer' => "R\u{0007}11",
                    'usedIn' => [['server' => 'iis', 'config' => '/etc/nginx/x.conf', 'serverNames' => ['a.example', '$(id)']], ['config' => 'kein/pfad'], 'kaputt']],
                $this->cert(strtoupper(self::fp('e')), 20, 'e.example.org'),
                $this->cert(self::fp('e'), 21, 'doppelt.example.org'),
            ],
            'updates' => [['package' => 'Bad Package'], ['package' => 'libssl3:amd64', 'installed' => '3.0; rm', 'security' => 'ja'], 'kaputt'],
            'failedUnits' => [['unit' => 'nginx'], ['unit' => 'php8.4-fpm.service', 'packages' => ['php8.4-fpm', '$(id)'], 'unitFile' => 'x', 'execMainStatus' => 'eins']],
            'http5xx' => ['source' => 'iis', 'windowHours' => 0,
                'top' => [['path' => '/login?password=geheim', 'status' => 502, 'count' => 3, 'host' => 'a.example:8443', 'method' => 'get'],
                    ['path' => '/x', 'status' => 404, 'count' => 1], ['path' => 'kein-pfad', 'status' => 500, 'count' => 1]],
                'recent' => [['at' => $this->at(0), 'path' => '/y?token=1', 'status' => 503, 'upstreamSeconds' => -1], ['path' => '/z', 'status' => 500]]],
            'errorLog' => [
                ['at' => $this->at(0), 'source' => 'nginx', 'level' => 'error', 'message' => str_repeat('ä', 400)],
                ['at' => $this->at(0), 'source' => 'syslog', 'level' => 'ERROR!', 'message' => 'client: 203.0.113.9, request: "GET /?a=1 HTTP/1.1", password=hunter2 https://bob:pw@example.org/ Authorization: Basic abc'],
                ['at' => $this->at(0), 'message' => '   '],
            ],
        ];
        $this->beat($srv['token'], $this->ops(10, 2, $bad));
        $d = $this->getOps($user, $srv['device']);
        self::assertCount(2, $d['tls'], 'ohne Ablauf verworfen, gleicher Fingerprint nur einmal');
        $c = $d['tls'][0];
        self::assertSame(['ok.example.org'], $c['names']);
        self::assertNull($c['fingerprint']);
        self::assertNull($c['certbotName']);
        self::assertSame(['/etc/ssl/ok.pem'], $c['files']);
        self::assertSame(['nginx'], $c['usedBy']);
        self::assertSame('R 11', $c['issuer']);
        self::assertSame([['server' => null, 'config' => '/etc/nginx/x.conf', 'serverNames' => ['a.example'], 'active' => true]], $c['usedIn'], 'ohne Angabe gilt eine Seite als aktiv');
        self::assertSame(self::fp('e'), $d['tls'][1]['fingerprint'], 'Fingerprint klein geschrieben');
        $many = array_map(fn (int $i): string => "s$i.example.org", range(1, 30));
        $n = OpsDetailsInput::normalize(['tls' => [['notAfter' => $this->at(5), 'usedIn' => array_fill(0, 60, ['config' => '/etc/nginx/a', 'serverNames' => $many, 'active' => false])]]]);
        self::assertCount(OpsDetailsInput::MAX_USED_IN, $n['tls'][0]['usedIn'] ?? []);
        self::assertCount(OpsDetailsInput::MAX_SERVER_NAMES, $n['tls'][0]['usedIn'][0]['serverNames'] ?? []);
        self::assertFalse($n['tls'][0]['usedIn'][0]['active'] ?? true);
        self::assertSame([['package' => 'libssl3:amd64', 'installed' => null, 'candidate' => null, 'security' => false, 'origin' => null]], $d['updates']);
        self::assertSame([['unit' => 'php8.4-fpm.service', 'description' => null, 'result' => null, 'since' => null, 'execMainStatus' => null, 'packages' => ['php8.4-fpm'], 'unitFile' => null, 'log' => []]], $d['failedUnits']);
        self::assertSame(['source' => null, 'windowHours' => null], array_intersect_key($d['http5xx'], array_flip(['source', 'windowHours'])));
        self::assertSame([['host' => 'a.example:8443', 'method' => null, 'path' => '/login', 'status' => 502, 'count' => 3, 'lastAt' => null]], $d['http5xx']['top'], 'ohne Query-String');
        self::assertSame('/y', $d['http5xx']['recent'][0]['path']);
        self::assertNull($d['http5xx']['recent'][0]['upstreamSeconds']);
        self::assertCount(1, $d['http5xx']['recent']);
        self::assertCount(2, $d['errorLog']);
        self::assertSame(300, mb_strlen($d['errorLog'][0]['message']));
        $msg = $d['errorLog'][1]['message'];
        self::assertNull($d['errorLog'][1]['source']);
        self::assertNull($d['errorLog'][1]['level']);
        foreach (['203.0.113.9', 'hunter2', 'bob:pw', 'Basic abc'] as $secret) {
            self::assertStringNotContainsString($secret, $msg);
        }

        // Anzahlen: höchstens 500 Zertifikate (darüber truncated)
        $many = [];
        for ($i = 0; $i < 510; $i++) {
            $many[] = ['names' => ["h$i.example.org"], 'notAfter' => $this->at(30 + $i % 50), 'fingerprint' => hash('sha256', (string) $i)];
        }
        $n = OpsDetailsInput::normalize(['tls' => $many]);
        self::assertNotNull($n);
        self::assertCount(OpsDetailsInput::MAX_CERTS, $n['tls']);
        self::assertTrue($n['truncated']);

        // Größe: über 256 KB werden die größten Listen gekürzt
        $log = [];
        for ($i = 0; $i < 100; $i++) {
            $log[] = ['at' => $this->at(0), 'source' => 'php-fpm', 'level' => 'error', 'message' => str_repeat('x', 300)];
        }
        $updates = [];
        for ($i = 0; $i < 2000; $i++) {
            $updates[] = ['package' => "paket-mit-langem-namen-$i", 'installed' => '1.0.0-1+deb13u1', 'candidate' => '1.0.0-2+deb13u1', 'security' => $i % 2 === 0, 'origin' => 'Debian-Security'];
        }
        $n = OpsDetailsInput::normalize(['updates' => $updates, 'errorLog' => $log, 'tls' => array_slice($many, 0, 500)]);
        self::assertNotNull($n);
        self::assertTrue($n['truncated']);
        self::assertLessThanOrEqual(OpsDetailsInput::MAX_BYTES, strlen((string) json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        self::assertNotSame([], $n['updates']);
        self::assertTrue($n['updates'][0]['security'], 'Sicherheitsupdates bleiben vorn');
        self::assertNull(OpsDetailsInput::normalize('kaputt'));
        self::assertSame([], OpsDetailsInput::normalize(['errorLog' => [['at' => $this->at(0), 'message' => "ungültig \xff"]]])['errorLog'] ?? null, 'kein gültiges UTF-8');
        self::assertFalse(OpsDetailsInput::normalize([])['truncated'] ?? true);
    }

    public function testDbLoadAndProcessesAreStoredAndChecked(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Acme Shop', 'server');
        $this->beat($srv['token'], $this->ops(30, 3, $this->details()));
        $d = $this->getOps($user, $srv['device']);
        $l = $d['dbLoad'][0];
        self::assertSame(['instance' => 'mysql-default', 'engine' => 'mariadb'], array_intersect_key($l, array_flip(['instance', 'engine'])));
        self::assertSame(['text' => 'SELECT * FROM `wp_postmeta` WHERE `meta_key` = ?', 'db' => 'wordpress', 'user' => null, 'calls' => 120000,
            'totalSeconds' => 5400.5, 'meanSeconds' => 0.045, 'maxSeconds' => 12.25, 'rows' => 98000000], $l['statements']['top'][0], 'leerer Benutzer → null');
        self::assertSame(['performance_schema', 'ok'], [$l['statements']['source'], $l['statements']['status']]);
        self::assertSame(['intervalSeconds' => 30, 'thresholdSeconds' => 1, 'windowHours' => 24, 'samples' => 2880],
            array_intersect_key($l['running'], array_flip(['intervalSeconds', 'thresholdSeconds', 'windowHours', 'samples'])));
        self::assertTrue($l['running']['top'][0]['runningNow']);
        self::assertEquals(48.0, $l['running']['top'][0]['maxSeconds']);
        $p = $d['processes'];
        self::assertSame(4, $p['cores']);
        self::assertSame(['pid' => 812, 'comm' => 'mariadbd', 'user' => 'mysql', 'kind' => 'unit', 'group' => 'mariadb.service', 'cpuPercent' => 182.4, 'rssBytes' => 1_610_612_736], $p['top'][0]);
        self::assertSame('shop.example.org', $p['groups'][0]['name']);
        self::assertSame(['php-fpm8.3'], $p['groups'][0]['comms']);
        self::assertEquals(310.2, $p['peaks'][0]['maxCpuPercent']);
        self::assertSame('mariadb.service', $p['hourly'][0]['top'][0]['name']);

        // Unplausibles fällt weg; verbliebene Werte in SQL-Texten ersetzt der Server zur Sicherheit
        $bad = [
            'dbLoad' => [
                ['instance' => 'Kaputt Name', 'engine' => 'mariadb'],
                ['instance' => 'pg-main', 'engine' => 'oracle', 'statements' => ['source' => 'x', 'status' => 'kaputt', 'top' => [
                    ['text' => "SELECT * FROM kunden WHERE email = 'bob@example.org' AND pin = 1234 AND t2.x = 0x1F AND v = 1.5e3", 'calls' => 1, 'totalSeconds' => 1],
                    ['text' => 'SELECT $q$geheim$q$, $$auch$$, $1', 'calls' => 1, 'totalSeconds' => 0.5],
                    ['text' => "UPDATE t SET a = 'offen", 'calls' => 1, 'totalSeconds' => 0.5],
                    ['text' => 'ohne Zahlen', 'calls' => -1, 'totalSeconds' => 1],
                    ['text' => '', 'calls' => 1, 'totalSeconds' => 1],
                    ['text' => 'SELECT 1', 'calls' => 1, 'totalSeconds' => 'viel'],
                ]], 'running' => ['intervalSeconds' => 0, 'samples' => -5, 'sampledAt' => 'gestern', 'top' => array_fill(0, 25, ['text' => str_repeat('x', 400), 'count' => 1, 'totalSeconds' => 1, 'runningNow' => 'ja'])]],
                ['instance' => 'pg-main', 'engine' => 'postgresql'],
            ],
            'processes' => ['sampledAt' => $this->at(0), 'cores' => 0, 'top' => [['pid' => 0, 'comm' => "bash\nrm", 'kind' => 'virus', 'cpuPercent' => -3, 'rssBytes' => 'viel'], ['pid' => 5]],
                'groups' => [['name' => '', 'kind' => 'unit'], ['name' => 'x.service', 'comms' => ['a', 'a', 'b', 'c', 'd', 7]]], 'peaks' => 'kaputt', 'hourly' => [['hour' => 'jetzt'], ['hour' => $this->at(0), 'top' => [['name' => 'n', 'maxCpuPercent' => 'x']]]]],
        ];
        $this->beat($srv['token'], $this->ops(30, 3, $bad));
        $d = $this->getOps($user, $srv['device']);
        self::assertCount(1, $d['dbLoad'], 'ungültiger Name verworfen, gleiche Instanz nur einmal');
        $l = $d['dbLoad'][0];
        self::assertNull($l['engine']);
        self::assertSame(['source' => null, 'status' => null, 'since' => null, 'checkedAt' => null], array_diff_key($l['statements'], ['top' => 1]));
        self::assertSame(['SELECT * FROM kunden WHERE email = ? AND pin = ? AND t2.x = ? AND v = ?', 'SELECT ?, ?, $1', 'UPDATE t SET a = ?'],
            array_column($l['statements']['top'], 'text'));
        self::assertSame([null, null, null], [$l['running']['intervalSeconds'], $l['running']['samples'], $l['running']['sampledAt']]);
        self::assertCount(OpsDetailsInput::MAX_DB_STATEMENTS, $l['running']['top']);
        self::assertSame(OpsDetailsInput::SQL_CHARS, mb_strlen($l['running']['top'][0]['text']));
        self::assertFalse($l['running']['top'][0]['runningNow']);
        self::assertTrue($d['truncated'], 'mehr als 20 Einträge');
        $p = $d['processes'];
        self::assertNull($p['cores']);
        self::assertSame([['pid' => null, 'comm' => 'bash rm', 'user' => null, 'kind' => 'other', 'group' => null, 'cpuPercent' => 0, 'rssBytes' => 0]], $p['top'], 'JSON: 0.0 kommt als 0 zurück');
        self::assertSame([['kind' => 'other', 'name' => 'x.service', 'user' => null, 'processes' => 0, 'cpuPercent' => 0, 'rssBytes' => 0, 'comms' => ['a', 'b', 'c']]], $p['groups']);
        self::assertSame([], $p['peaks']);
        self::assertSame([['hour' => $bad['processes']['hourly'][1]['hour'], 'top' => [['kind' => 'other', 'name' => 'n', 'maxCpuPercent' => 0]]]], $p['hourly']);
        $n = OpsDetailsInput::normalize(['processes' => ['cores' => 4]]);
        self::assertNotNull($n);
        self::assertNull($n['processes'], 'ohne sampledAt verworfen');

        // Größe: lange Listen der Last werden mitgekürzt
        $many = $this->dbLoad();
        $many['running']['top'] = array_fill(0, 20, ['text' => str_repeat('spalte_', 42), 'count' => 1, 'totalSeconds' => 1.0]);
        $many['statements']['top'] = array_fill(0, 20, ['text' => str_repeat('tabelle_', 37), 'calls' => 1, 'totalSeconds' => 1.0]);
        $load = [];
        for ($i = 0; $i < 20; $i++) {
            $load[] = ['instance' => "mysql-$i"] + $many;
        }
        $n = OpsDetailsInput::normalize(['dbLoad' => $load, 'processes' => $this->processes()]);
        self::assertNotNull($n);
        self::assertTrue($n['truncated']);
        self::assertLessThanOrEqual(OpsDetailsInput::MAX_BYTES, strlen((string) json_encode($n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        self::assertCount(20, $n['dbLoad']);
        self::assertNotSame([], $n['processes']['top']);
    }

    public function testIgnoredCertificatesDoNotCountForExpiryAndAlerts(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $user = $this->login($adminId);
        $srv = $this->pairAgent($user, 'Acme Maps', 'server');
        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        $o = $this->serverOps($user, $srv['device']);
        self::assertSame(3, $o['tls']['daysLeft']);
        self::assertContains('tls_expiring', $o['alerts']);
        self::assertSame(0, $o['tls']['ignored']);

        // Prüfung der Liste
        $put = fn (mixed $body): int => $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", $body, [], $user)->getStatusCode();
        self::assertSame(422, $put(['fingerprints' => 'aaaa']));
        self::assertSame(422, $put(['fingerprints' => ['abc']]));
        self::assertSame(422, $put(['fingerprints' => [self::fp('a') . "\n"]]));
        self::assertSame(422, $put([]));
        self::assertSame(422, $put(['fingerprints' => array_map(fn (int $i): string => hash('sha256', (string) $i), range(1, 501))]));
        self::assertSame(204, $put(['fingerprints' => array_map(fn (int $i): string => hash('sha256', (string) $i), range(1, 500))]));
        self::assertCount(500, $this->getOps($user, $srv['device'])['certIgnores']);

        // das bald ablaufende Zertifikat ignorieren (Groß-/Kleinschreibung egal, doppelt nur einmal)
        self::assertSame(204, $put(['fingerprints' => [strtoupper(self::fp('a')), self::fp('a')]]));
        self::assertSame([self::fp('a')], $this->getOps($user, $srv['device'])['certIgnores']);
        $o = $this->serverOps($user, $srv['device']);
        self::assertSame(['certificates' => 2, 'daysLeft' => 30, 'domain' => 'files.example.org', 'ignored' => 1],
            array_intersect_key($o['tls'], array_flip(['certificates', 'daysLeft', 'domain', 'ignored'])));
        self::assertSame($this->getOps($user, $srv['device'])['tls'][1]['notAfter'], $o['tls']['earliestExpiry'], 'Ablauf des nächsten überwachten Zertifikats');
        self::assertNotContains('tls_expiring', $o['alerts']);
        self::assertContains('security_updates', $o['alerts'], 'übrige Warnungen bleiben');

        // Display: Wirkung ja, Details nein
        $res = $this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $user);
        $token = $this->json($res)['token'];
        $res = $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token]);
        self::assertSame(200, $res->getStatusCode());
        $disp = $this->json($res);
        self::assertSame(['certificates' => 2, 'daysLeft' => 30], $disp['servers'][0]['ops']['tls']);
        self::assertNotContains('tls_expiring', $disp['servers'][0]['ops']['alerts']);

        // abgelaufenes, nicht ignoriertes Zertifikat bleibt rot
        $details = $this->details();
        $details['tls'][2]['notAfter'] = $this->at(-5);
        $this->beat($srv['token'], $this->ops(-5, 3, $details));
        $o = $this->serverOps($user, $srv['device']);
        self::assertSame(-5, $o['tls']['daysLeft']);
        self::assertContains('tls_expiring', $o['alerts']);

        // gemeldetes frühestes Ablaufdatum vor dem ignorierten → bleibt unverändert
        $this->beat($srv['token'], $this->ops(1, 4, $this->details()));
        self::assertSame(1, $this->serverOps($user, $srv['device'])['tls']['daysLeft']);

        // alle ignoriert: kein Ablaufdatum, keine Warnung
        self::assertSame(204, $put(['fingerprints' => [self::fp('a'), self::fp('b'), self::fp('c')]]));
        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        $o = $this->serverOps($user, $srv['device']);
        self::assertSame(['certificates' => 0, 'earliestExpiry' => null, 'daysLeft' => null, 'domain' => null, 'ignored' => 3], $o['tls']);
        self::assertNotContains('tls_expiring', $o['alerts']);

        // leere Liste hebt alles auf
        self::assertSame(204, $put(['fingerprints' => []]));
        self::assertContains('tls_expiring', $this->serverOps($user, $srv['device'])['alerts']);
    }

    public function testIgnoresAreRemovedAfter30DaysWithoutReport(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Polder', 'server');
        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        $gone = self::fp('9');
        self::assertSame(204, $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => [self::fp('a'), $gone]], [], $user)->getStatusCode());
        // 31 Tage später: der noch gemeldete wird beim nächsten Bericht erneuert, der andere entfällt
        $this->db->exec("UPDATE device_cert_ignores SET last_seen_at = now() - interval '31 days'");
        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        self::assertSame([self::fp('a')], $this->getOps($user, $srv['device'])['certIgnores']);
        // erneutes PUT lässt den Stand bestehender Einträge unverändert
        $seen = $this->db->value('SELECT last_seen_at FROM device_cert_ignores WHERE fingerprint = ?', [self::fp('a')]);
        self::assertSame(204, $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => [self::fp('a')]], [], $user)->getStatusCode());
        self::assertSame($seen, $this->db->value('SELECT last_seen_at FROM device_cert_ignores WHERE fingerprint = ?', [self::fp('a')]));

        // Job metrics.rollup räumt auch ohne neue Meldung auf (Gerät meldet nicht mehr)
        $this->db->exec("UPDATE device_cert_ignores SET last_seen_at = now() - interval '31 days'");
        $this->c->get(MetricsRollupHandler::class)->handle([]);
        self::assertSame([], $this->c->get(OpsDetails::class)->ignores($srv['device']));
    }

    /**
     * Positivlisten: Displays und GET /dashboard enthalten keine Detail-Listen (Fingerprints, Pfade, Pakete,
     * Protokolle); Push/Mail werden durch Heartbeat, Abruf und Ignorieren nicht ausgelöst.
     */
    public function testDisplaysAndNotificationsContainNoDetails(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $user = $this->login($adminId);
        $srv = $this->pairAgent($user, 'Acme Files', 'server');
        $this->beat($srv['token'], $this->ops(3, 3, $this->details()));
        $this->getOps($user, $srv['device']);
        self::assertSame(204, $this->request('PUT', "/devices/{$srv['device']}/ops/cert-ignores", ['fingerprints' => [self::fp('c')]], [], $user)->getStatusCode());
        $token = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $user))['token'];
        $display = (string) $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token])->getBody();
        $ref = json_decode($display, true)['servers'][0]['ref'];
        $series = (string) $this->request('GET', "/display/series?ref=$ref&metric=cpuPercent", null, ['X-Display-Token' => $token])->getBody();
        $dashboard = (string) $this->request('GET', '/dashboard', null, [], $user)->getBody();
        $devices = (string) $this->request('GET', '/devices', null, [], $user)->getBody();
        $needles = [self::fp('a'), self::fp('c'), 'letsencrypt', 'sites-enabled', 'certbot', 'openssl', 'Debian-Security', '/api/x', 'upstream timed out',
            'R11', 'usedIn', 'certIgnores', 'errorLog', 'http5xx', 'ignored'];
        foreach ($needles as $needle) {
            self::assertStringNotContainsString($needle, $display, "Display verrät „{$needle}“");
            self::assertStringNotContainsString($needle, $series, "Display-Reihe verrät „{$needle}“");
        }
        foreach (array_slice($needles, 0, 12) as $needle) {
            self::assertStringNotContainsString(str_replace('/', '\/', $needle), $dashboard, "Dashboard verrät „{$needle}“");
            self::assertStringNotContainsString(str_replace('/', '\/', $needle), $devices, "Geräteliste verrät „{$needle}“");
        }
        // Datenbank-Last und Verursacher: weder auf Displays noch im Dashboard/der Geräteliste
        foreach (['dbLoad', 'wp_postmeta', 'SQL_CALC_FOUND_ROWS', 'Sending data', 'matomo-app', 'shopuser', 'mariadbd', 'maxCpuAt', 'pg_stat', 'performance_schema'] as $needle) {
            foreach (['Display' => $display, 'Display-Reihe' => $series, 'Dashboard' => $dashboard, 'Geräteliste' => $devices] as $where => $body) {
                self::assertStringNotContainsString($needle, $body, "$where verrät „{$needle}“");
            }
        }
        self::assertSame([], $this->push->sent);
        self::assertSame([], $this->mailer->mails);
        self::assertSame([], $this->notifier->sent);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM jobs WHERE payload::text LIKE ?', ['%' . self::fp('a') . '%']));
    }
}
