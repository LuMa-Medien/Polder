<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Config\Config;
use Polder\Metrics\OpsPartsInput;
use Polder\Notify\Mailer;
use Polder\Notify\UserNotifier;
use Polder\Tests\Support\RecordingMailer;
use Polder\Tests\Support\RecordingUserNotifier;
use Psr\Log\NullLogger;

/**
 * Dashboard: Software, Dienste und HTTP-Statistik – Annahme von ops.software, ops.runtime und ops.details.http im
 * Heartbeat (nachsichtig, Grenzen), Abruf nur für den Eigentümer (…/ops, …/ops/packages); Displays, Dashboard,
 * Geräteliste und Push/Mail enthalten nichts davon.
 */
final class DashboardSoftwareTest extends BackupTestCase
{
    private RecordingUserNotifier $push;
    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new RecordingUserNotifier();
        $this->c->set(UserNotifier::class, $this->push);
        $this->mailer = new RecordingMailer();
        $this->c->set(Mailer::class, new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'cloud@example.org']), new NullLogger(), $this->mailer));
    }

    private static function at(int $offset = 0): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
    }

    /** @return array<string, mixed> */
    private function software(): array
    {
        return [
            'collectedAt' => self::at(),
            'os' => ['name' => 'Debian GNU/Linux 12 (bookworm)', 'id' => 'debian', 'versionId' => '12', 'codename' => 'bookworm'],
            'kernel' => '6.1.0-27-amd64', 'rebootRequired' => true, 'rebootPackages' => ['linux-image-6.1.0-28-amd64', '$(id)'],
            'plesk' => '18.0.65 Debian 12.0 1800241031.10',
            'webServers' => [
                ['name' => 'apache2', 'version' => '2.4.62-1~deb12u2', 'package' => 'apache2-bin', 'running' => true,
                    'modules' => [['name' => 'rewrite', 'source' => 'enabled'], ['name' => 'proxy_fcgi', 'source' => 'enabled'], ['name' => 'bad name', 'source' => 'enabled']]],
                ['name' => 'nginx', 'version' => '1.22.1', 'package' => 'sw-nginx', 'running' => false, 'modules' => [['name' => 'http_ssl_module', 'source' => 'builtin']]],
                ['name' => 'iis', 'version' => '10'],
            ],
            'php' => [
                ['version' => '8.2', 'flavor' => 'debian', 'path' => '/etc/php/8.2', 'package' => 'php8.2-common', 'packageVersion' => '8.2.26-1~deb12u1',
                    'sapis' => [['name' => 'cli', 'extensions' => ['mysqli', 'opcache']], ['name' => 'fpm', 'extensions' => ['mysqli', 'opcache', 'redis', 'x;y']]]],
                ['version' => '8.3', 'flavor' => 'plesk', 'path' => '/opt/plesk/php/8.3', 'package' => 'plesk-php83', 'packageVersion' => '8.3.14-debian12.0.build1801241121.19',
                    'sapis' => [['name' => 'cli/fpm', 'extensions' => ['imagick']]]],
                ['version' => 'acht', 'flavor' => 'debian'],
            ],
            'databases' => [
                ['instance' => 'mysql-default', 'engine' => 'mariadb', 'version' => '10.11.9', 'plugins' => [['name' => 'InnoDB', 'version' => '10.11', 'type' => 'STORAGE ENGINE']],
                    'extensions' => [], 'error' => ''],
                ['instance' => 'postgresql-16-main', 'engine' => 'postgresql', 'version' => '16.4', 'plugins' => [],
                    'extensions' => [['database' => 'shop', 'name' => 'postgis', 'version' => '3.5.0'], ['database' => 'shop', 'name' => 'plpgsql', 'version' => '1.0']]],
            ],
            'containers' => ['docker' => '5:27.3.1-1~debian.12~bookworm', 'containerd' => '1.7.22-1', 'podman' => ''],
            'runtimes' => [['name' => 'node', 'version' => '20.18.0-1nodesource1', 'source' => 'nodejs'], ['name' => 'go', 'version' => '1.23.4', 'source' => '/usr/local/go'],
                ['name' => 'cobol', 'version' => '1']],
            'keyPackages' => [['name' => 'apache2-bin', 'version' => '2.4.62-1~deb12u2'], ['name' => 'openssl', 'version' => '3.0.15-1~deb12u1']],
            'packages' => [['name' => 'apache2-bin', 'version' => '2.4.62-1~deb12u2'], ['name' => 'openssl', 'version' => '3.0.15-1~deb12u1'],
                ['name' => 'zsh', 'version' => '5.9-4+b5'], ['name' => 'Bad Name', 'version' => '1']],
            'apps' => [
                ['category' => 'mail', 'name' => 'Postfix', 'version' => '3.7.11-0+deb12u1', 'source' => 'postfix', 'extensions' => [], 'extensionsLabel' => null, 'extensionsTotal' => 0],
                ['category' => 'runtime', 'name' => 'Node.js', 'version' => '20.18.0-1nodesource1', 'source' => 'nodejs', 'extensions' => ['npm@10.8.2', '@vue/cli@5.0.8', 'evil;rm'],
                    'extensionsLabel' => 'globale Module', 'extensionsTotal' => 2],
                ['category' => 'panel', 'name' => 'Plesk', 'source' => '/usr/local/psa', 'extensions' => ['wp-toolkit 6.5.1-9038'], 'extensionsLabel' => 'Erweiterungen', 'extensionsTotal' => 1],
                ['category' => 'games', 'name' => 'Doom'],
            ],
            'packagesTotal' => 3,
            'truncated' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function runtime(): array
    {
        return [
            'collectedAt' => self::at(),
            'services' => [
                ['unit' => 'nginx.service', 'description' => 'A high performance web server', 'sub' => 'running', 'since' => self::at(-86400),
                    'mainPid' => 700, 'memoryBytes' => 52428800, 'restarts' => 2, 'enabled' => 'enabled'],
                ['unit' => 'nginx', 'description' => 'kein Unit-Name'],
            ],
            'timers' => [['unit' => 'certbot.timer', 'description' => 'Run certbot twice daily', 'activates' => 'certbot.service', 'active' => true,
                'next' => self::at(3600), 'last' => self::at(-3600)], ['unit' => 'certbot.service']],
            'ports' => [
                ['proto' => 'tcp', 'address' => '0.0.0.0', 'port' => 443, 'pid' => 700, 'process' => 'nginx', 'user' => 'root', 'kind' => 'unit', 'group' => 'nginx.service'],
                ['proto' => 'tcp', 'address' => '::1', 'port' => 5432, 'pid' => 900, 'process' => 'postgres', 'user' => 'postgres', 'kind' => 'unit', 'group' => 'postgresql@16-main.service'],
                ['proto' => 'sctp', 'address' => '0.0.0.0', 'port' => 1],
                ['proto' => 'tcp', 'address' => 'localhost', 'port' => 80],
                ['proto' => 'udp', 'address' => '0.0.0.0', 'port' => 70000],
            ],
            'containers' => [
                ['name' => 'shop-app', 'image' => 'ghcr.io/example/shop:2.4.1', 'state' => 'running', 'health' => 'healthy', 'startedAt' => self::at(-7200),
                    'finishedAt' => null, 'exitCode' => null, 'restartCount' => 3, 'engine' => 'docker', 'composeProject' => 'shop', 'composeService' => 'web',
                    'ports' => [['containerPort' => 80, 'hostPort' => 8080, 'proto' => 'tcp'], ['containerPort' => 0, 'hostPort' => 1], ['containerPort' => 53, 'hostPort' => 5353, 'proto' => 'quic']]],
                ['name' => 'grafana', 'engine' => 'podman', 'state' => 'running', 'image' => 'docker.io/grafana/grafana:11.3.0', 'composeProject' => 'a b'],
                ['name' => 'build01', 'engine' => 'lxc', 'state' => 'stopped', 'image' => 'debian'],
                ['name' => 'x1', 'engine' => 'kvm', 'state' => 'weird'],
                ['name' => '../evil', 'image' => 'x'],
            ],
            'truncated' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function http(): array
    {
        $counts = ['2xx' => 9000, '3xx' => 500, '404' => 300, '401_403' => 20, '429' => 5, '499' => 7, '4xx' => 3, '500' => 2, '502' => 4, '503' => 1, '504' => 6, '5xx' => 0, 'evil' => 99];
        return [
            'source' => 'nginx', 'windowHours' => 24, 'total' => 1, 'counts' => $counts,
            'hosts' => [['host' => 'shop.example.org', 'total' => 1, 'counts' => $counts], ['host' => 'bad host', 'counts' => ['404' => 1]]],
            'hourly' => [['hour' => gmdate('Y-m-d\TH:00:00\Z'), 'total' => 9848, 'err4xx' => 335, 'err5xx' => 13]],
            'top' => [['host' => 'shop.example.org', 'method' => 'GET', 'path' => '/wp-login.php?x=1', 'status' => 404, 'count' => 300, 'lastAt' => self::at()],
                ['path' => '/x', 'status' => 502, 'count' => 1]],
            'recent' => [['at' => self::at(), 'host' => 'shop.example.org', 'method' => 'POST', 'path' => '/api/login', 'status' => 401]],
        ];
    }

    private function beat(string $token, array $ops): void
    {
        $res = $this->request('POST', '/agent/heartbeat', [
            'status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '2.0.0',
            'ops' => ['rebootRequired' => true] + $ops,
        ], [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function getOps(string $userToken, string $deviceId): array
    {
        $res = $this->request('GET', "/devices/$deviceId/ops", null, [], $userToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    public function testSoftwareRuntimeAndHttpAreStoredAndChecked(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Plesk', 'server');
        $this->beat($srv['token'], ['software' => $this->software(), 'runtime' => $this->runtime(), 'details' => ['http' => $this->http()]]);
        $d = $this->getOps($user, $srv['device']);

        $s = $d['software'];
        self::assertIsString($s['reportedAt']);
        self::assertArrayNotHasKey('packages', $s, 'vollständige Liste nur über …/ops/packages');
        self::assertSame(3, $s['packagesTotal']);
        self::assertSame('Debian GNU/Linux 12 (bookworm)', $s['os']['name']);
        self::assertSame(['linux-image-6.1.0-28-amd64'], $s['rebootPackages']);
        self::assertSame(['apache2', 'nginx'], array_column($s['webServers'], 'name'));
        self::assertSame(['rewrite', 'proxy_fcgi'], array_column($s['webServers'][0]['modules'], 'name'));
        self::assertSame(['8.2', '8.3'], array_column($s['php'], 'version'));
        self::assertSame(['mysqli', 'opcache', 'redis'], $s['php'][0]['sapis'][1]['extensions']);
        self::assertSame('postgis', $s['databases'][1]['extensions'][0]['name']);
        self::assertSame(['node', 'go'], array_column($s['runtimes'], 'name'));
        self::assertSame('/usr/local/go', $s['runtimes'][1]['source']);
        self::assertNull($s['containers']['podman']);
        self::assertSame(['Postfix', 'Node.js', 'Plesk'], array_column($s['apps'], 'name'));
        self::assertSame(['npm@10.8.2', '@vue/cli@5.0.8'], $s['apps'][1]['extensions']);
        self::assertSame(['wp-toolkit 6.5.1-9038'], $s['apps'][2]['extensions']);
        self::assertSame('/usr/local/psa', $s['apps'][2]['source']);

        $p = $this->json($this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $user));
        self::assertSame(['apache2-bin', 'openssl', 'zsh'], array_column($p['packages'], 'name'));
        self::assertSame(3, $p['total']);
        self::assertFalse($p['truncated']);

        $r = $d['runtime'];
        self::assertSame(['nginx.service'], array_column($r['services'], 'unit'));
        self::assertSame(52428800, $r['services'][0]['memoryBytes']);
        self::assertSame(['certbot.timer'], array_column($r['timers'], 'unit'));
        self::assertSame([['0.0.0.0', 443], ['::1', 5432]], array_map(fn (array $x): array => [$x['address'], $x['port']], $r['ports']));
        self::assertSame(['shop-app', 'grafana', 'build01', 'x1'], array_column($r['containers'], 'name'));
        self::assertSame(['docker', 'podman', 'lxc', 'docker'], array_column($r['containers'], 'engine'));
        self::assertSame([['containerPort' => 80, 'hostPort' => 8080, 'proto' => 'tcp'], ['containerPort' => 53, 'hostPort' => 5353, 'proto' => 'tcp']], $r['containers'][0]['ports']);
        self::assertSame(['shop', 'web'], [$r['containers'][0]['composeProject'], $r['containers'][0]['composeService']]);
        self::assertNull($r['containers'][1]['composeProject']);
        self::assertNull($r['containers'][3]['state']);
        self::assertSame(3, $r['containers'][0]['restartCount']);

        $h = $d['http'];
        self::assertSame(9848, $h['total'], 'Summe aus den Statusgruppen');
        self::assertArrayNotHasKey('evil', $h['counts']);
        self::assertSame(['shop.example.org', null], array_column($h['hosts'], 'host'));
        self::assertSame('/wp-login.php', $h['top'][0]['path'], 'Query-String abgeschnitten');
        self::assertCount(1, $h['top'], '5xx gehören nicht in http.top');
        self::assertSame(401, $h['recent'][0]['status']);

        // ein Teil ohne Meldung bleibt; eine neue Meldung ersetzt ihn
        $this->beat($srv['token'], ['runtime' => ['services' => []]]);
        $d = $this->getOps($user, $srv['device']);
        self::assertSame('6.1.0-27-amd64', $d['software']['kernel']);
        self::assertSame([], $d['runtime']['services']);
        self::assertNotNull($d['http'], 'details ohne Meldung: Stand bleibt');

        // Rechte und Alter
        self::assertSame(403, $this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $srv['token'])->getStatusCode());
        $other = $this->login($this->createUser('active', 'other@example.org'));
        self::assertSame(404, $this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $other)->getStatusCode());
        $this->db->exec("UPDATE device_ops_parts SET reported_at = now() - interval '4 days'");
        $d = $this->getOps($user, $srv['device']);
        self::assertNull($d['software']);
        self::assertNull($d['runtime']);
        self::assertSame([], $this->json($this->request('GET', "/devices/{$srv['device']}/ops/packages", null, [], $user))['packages']);
    }

    public function testLimits(): void
    {
        $pkgs = [];
        for ($i = 0; $i < 7000; $i++) {
            $pkgs[] = ['name' => "paket-mit-einem-recht-langen-namen-$i", 'version' => '1.2.3-4+deb12u5~bpo12+1'];
        }
        $s = OpsPartsInput::software(['packages' => $pkgs, 'packagesTotal' => 7000]);
        self::assertNotNull($s);
        self::assertTrue($s['truncated']);
        self::assertLessThanOrEqual(OpsPartsInput::MAX_PACKAGES, count($s['packages']));
        self::assertLessThanOrEqual(OpsPartsInput::MAX_SOFTWARE_BYTES, strlen((string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        self::assertSame(7000, $s['packagesTotal']);
        self::assertNull(OpsPartsInput::software([1, 2]));
        self::assertNull(OpsPartsInput::runtime('kaputt'));
        $services = [];
        for ($i = 0; $i < 400; $i++) {
            $services[] = ['unit' => "dienst-$i.service", 'description' => str_repeat('ä', 500)];
        }
        $r = OpsPartsInput::runtime(['services' => $services]);
        self::assertTrue($r['truncated']);
        self::assertLessThanOrEqual(OpsPartsInput::MAX_SERVICES, count($r['services']));
        self::assertSame(200, mb_strlen($r['services'][0]['description']));
    }

    public function testDisplaysAndNotificationsContainNothing(): void
    {
        $adminId = $this->createUser('active', 'admin@example.org', true);
        $user = $this->login($adminId);
        $srv = $this->pairAgent($user, 'Plesk', 'server');
        $this->beat($srv['token'], ['software' => $this->software(), 'runtime' => $this->runtime(), 'details' => ['http' => $this->http()]]);
        $token = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $user))['token'];
        $display = (string) $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token])->getBody();
        $dashboard = (string) $this->request('GET', '/dashboard', null, [], $user)->getBody();
        $devices = (string) $this->request('GET', '/devices', null, [], $user)->getBody();
        foreach (['bookworm', 'proxy_fcgi', 'opcache', 'postgis', 'shop-app', 'ghcr.io', 'certbot.timer', '5432', 'wp-login', '/api/login', 'nodesource',
            'software', 'runtime', 'packages', '401_403', 'Postfix', 'wp-toolkit', 'grafana', 'build01', 'composeProject', '8080'] as $needle) {
            foreach (['Display' => $display, 'Dashboard' => $dashboard, 'Geräteliste' => $devices] as $where => $body) {
                self::assertNotLeaked($needle, $body, $where);
            }
        }
        self::assertSame([], $this->push->sent);
        self::assertSame([], $this->mailer->mails);
    }

    /** Zahlen nur als eigener Wert (Port, „:8080“, „8080/tcp“) – nicht als Teil zufälliger UUIDs oder Tokens. */
    private static function assertNotLeaked(string $needle, string $body, string $where): void
    {
        if (ctype_digit($needle)) {
            self::assertDoesNotMatchRegularExpression('/(?<![0-9A-Za-z_-])' . $needle . '(?![0-9A-Za-z_-])/', $body, "$where verrät „{$needle}“");
        } else {
            self::assertStringNotContainsString($needle, $body, "$where verrät „{$needle}“");
        }
    }

    /** Gesamtprüfung (niedrig): Zahlen in zufälligen UUIDs/Tokens sind kein Fund (vorher zufällig rot), als eigener Wert schon. */
    public function testNumericNeedleIgnoresRandomIds(): void
    {
        self::assertNotLeaked('8080', '{"id":"0f8fad5b-8080-469f-a165-708677289508","token":"Ab8080Cd"}', 'Test');
        foreach (['{"port":8080}', '"listen":"0.0.0.0:8080"', '"8080/tcp"'] as $leak) {
            try {
                self::assertNotLeaked('8080', $leak, 'Test');
                self::fail('nicht erkannt: ' . $leak);
            } catch (\PHPUnit\Framework\ExpectationFailedException $e) {
                self::assertStringContainsString('verrät', $e->getMessage());
            }
        }
    }
}
