<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Metrics\DomainExpiry;
use Polder\Metrics\EolTable;
use Polder\Metrics\MetricsRollupHandler;
use Polder\Metrics\OpsChanges;
use Polder\Metrics\RdapFetcher;
use Polder\Notify\Notifier;
use Psr\Log\NullLogger;

/**
 * Dashboard: Systemzustand – RAID/SMART (Kachel-Warnung und Alarm ohne Details), Kernel/Zeit/Cron/Mail/SSH/fail2ban
 * (nachsichtig geprüft, nur Zahlen/Namen), Ende der Unterstützung, Änderungsverlauf, Domain-Ablauf per RDAP; Displays
 * zeigen nichts davon.
 */
final class DashboardSystemTest extends BackupTestCase
{
    private static function at(int $offset = 0): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
    }

    /** @param array<string, mixed> $ops */
    private function beat(string $token, array $ops): void
    {
        $res = $this->request('POST', '/agent/heartbeat', ['status' => ['state' => 'idle', 'progress' => null, 'message' => null], 'agentVersion' => '2.0.0',
            'ops' => ['rebootRequired' => false] + $ops], [], $token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, mixed> */
    private function getOps(string $user, string $id): array
    {
        $res = $this->request('GET', "/devices/$id/ops", null, [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @return array<string, mixed> */
    private function server(string $user, string $id): array
    {
        foreach ($this->json($this->request('GET', '/dashboard', null, [], $user))['servers'] as $s) {
            if ($s['device']['id'] === $id) {
                return $s;
            }
        }
        self::fail('Server fehlt');
    }

    /** @return array<string, mixed> */
    private function system(): array
    {
        return [
            'checkedAt' => self::at(),
            'raid' => [['name' => 'md1', 'level' => 'raid1', 'state' => 'active', 'devices' => ['nvme1n1p2', 'nvme0n1p2 (ausgefallen)'], 'status' => '_U', 'degraded' => true,
                'syncAction' => null, 'syncPercent' => null, 'sizeBytes' => 1_071_644_672], ['name' => 'md0', 'level' => 'raid5', 'state' => 'active', 'devices' => ['sda1'], 'status' => 'UUU',
                'degraded' => false, 'syncAction' => 'check', 'syncPercent' => 27.3], ['name' => '../etc']],
            'disks' => [['device' => '/dev/sda', 'type' => 'sat', 'model' => 'WDC WD40EFRX', 'passed' => false, 'temperatureC' => 34, 'pending' => 8, 'serial' => 'GEHEIM', 'sizeBytes' => 4_000_787_030_016],
                ['device' => 'sdb; rm']],
            'blocks' => [['name' => 'nvme0n1', 'kind' => 'nvme', 'model' => 'Samsung SSD 980', 'sizeBytes' => 1_000_204_886_016, 'rotational' => false],
                ['name' => 'md1', 'kind' => 'raid', 'model' => null, 'sizeBytes' => 1_071_644_672, 'rotational' => null],
                ['name' => 'loop0', 'kind' => 'nvme', 'sizeBytes' => 5], ['name' => 'sda', 'kind' => 'floppy', 'sizeBytes' => 5],
                ['name' => 'sdb', 'kind' => 'scsi', 'sizeBytes' => 0], ['name' => 'sdc', 'kind' => 'scsi', 'sizeBytes' => 'viel']],
            'filesystems' => [['mount' => '/', 'fsType' => 'ext4', 'device' => 'vg0-root', 'totalBytes' => 100_000_000_000, 'usedBytes' => 41_000_000_000],
                ['mount' => '/mnt/nas', 'fsType' => 'network', 'device' => '10.0.0.5:/export', 'totalBytes' => 5_000_000_000_000, 'usedBytes' => 1],
                ['mount' => '/mnt/x', 'fsType' => 'ext4; rm', 'device' => '//host/share', 'totalBytes' => 10, 'usedBytes' => 5],
                ['mount' => 'relativ', 'fsType' => 'ext4', 'totalBytes' => 10, 'usedBytes' => 5], ['mount' => '/voll', 'fsType' => 'xfs', 'totalBytes' => 10, 'usedBytes' => 11]],
            'kernel' => ['windowHours' => 24, 'counts' => ['oom' => 2, 'io' => 1, 'evil' => 9], 'recent' => [
                ['at' => self::at(-60), 'kind' => 'oom', 'subject' => 'php-fpm8.2'], ['at' => self::at(-90), 'kind' => 'io', 'subject' => 'sdb'],
                ['at' => self::at(), 'kind' => 'other', 'subject' => 'x'], ['at' => self::at(), 'kind' => 'oom', 'subject' => 'x; rm -rf /'],
            ]],
            'timeSync' => ['source' => 'timesyncd', 'synchronized' => true, 'ntpEnabled' => true, 'offsetSeconds' => 0.0035],
            'cron' => [['file' => '/etc/cron.d/certbot', 'user' => 'root', 'schedule' => '0 */12 * * *'], ['file' => '/etc/crontab', 'user' => 'root', 'schedule' => '@reboot'],
                ['file' => '/etc/crontab', 'user' => 'root', 'schedule' => '* * * * * curl http://x', 'command' => 'GEHEIM']],
            'mailQueue' => ['mta' => 'postfix', 'total' => 12, 'active' => 2, 'deferred' => 10, 'hold' => 0, 'addresses' => ['a@example.org']],
            'ssh' => ['windowHours' => 24, 'failed' => 312, 'invalidUsers' => 120, 'accepted' => 4],
            'fail2ban' => [['jail' => 'sshd', 'currentlyBanned' => 3, 'totalBanned' => 41, 'currentlyFailed' => 1, 'totalFailed' => 900, 'ips' => ['203.0.113.9']],
                ['jail' => 'bad jail']],
        ];
    }

    public function testSystemDetailsStorageAlarmAndVisibility(): void
    {
        $user = $this->login($this->createUser('active', 'admin@example.org', true));
        $srv = $this->pairAgent($user, 'Plesk', 'server');
        $this->beat($srv['token'], ['storage' => ['raidDegraded' => ['md1'], 'smartFailing' => ['sda']], 'details' => ['system' => $this->system()]]);
        $s = $this->getOps($user, $srv['device'])['system'];
        self::assertSame(['md1', 'md0'], array_column($s['raid'], 'name'));
        self::assertTrue($s['raid'][0]['degraded']);
        self::assertEquals(27.3, $s['raid'][1]['syncPercent']);
        self::assertSame(['/dev/sda'], array_column($s['disks'], 'device'));
        self::assertArrayNotHasKey('serial', $s['disks'][0]);
        self::assertSame([1_071_644_672, null], array_column($s['raid'], 'sizeBytes'));
        self::assertSame(4_000_787_030_016, $s['disks'][0]['sizeBytes']);
        self::assertSame(['nvme0n1', 'md1'], array_column($s['blocks'], 'name'));
        self::assertSame(1_000_204_886_016, $s['blocks'][0]['sizeBytes']);
        self::assertSame(['/', '/mnt/nas', '/mnt/x'], array_column($s['filesystems'], 'mount'));
        self::assertSame(['vg0-root', null, null], array_column($s['filesystems'], 'device'));
        self::assertSame(['ext4', 'network', null], array_column($s['filesystems'], 'fsType'));
        self::assertSame(['oom' => 2, 'segfault' => 0, 'io' => 1, 'fs' => 0, 'ata' => 0], $s['kernel']['counts']);
        self::assertSame(['php-fpm8.2', 'sdb', null], array_column($s['kernel']['recent'], 'subject'));
        self::assertSame(['0 */12 * * *', '@reboot'], array_column($s['cron'], 'schedule'));
        self::assertSame(['mta' => 'postfix', 'total' => 12, 'active' => 2, 'deferred' => 10, 'hold' => 0], $s['mailQueue']);
        self::assertSame(312, $s['ssh']['failed']);
        self::assertSame([['jail' => 'sshd', 'currentlyBanned' => 3, 'totalBanned' => 41, 'currentlyFailed' => 1, 'totalFailed' => 900]], $s['fail2ban']);
        $body = json_encode($s);
        foreach (['GEHEIM', '203.0.113.9', 'example.org', 'rm -rf', 'curl', '10.0.0.5', '//host'] as $bad) {
            self::assertStringNotContainsString($bad, (string) $body);
        }

        // Kachel: Warnung; Alarm über den bestehenden Weg, ohne Details
        $ops = $this->server($user, $srv['device'])['ops'];
        self::assertContains('raid_degraded', $ops['alerts']);
        self::assertContains('smart_failing', $ops['alerts']);
        self::assertSame(['raidDegraded' => ['md1'], 'smartFailing' => ['sda']], $ops['storage']);
        $alarms = array_values(array_filter($this->notifier->sent, fn (array $a): bool => str_starts_with((string) $a['dedupe'], 'raid-') || str_starts_with((string) $a['dedupe'], 'smart-')));
        self::assertSame(['RAID md1 degraded', 'Drive sda: SMART failure'], array_column($alarms, 'title'));
        self::assertSame(Notifier::CRITICAL, $alarms[0]['level']);
        self::assertSame('Server “Plesk”: RAID md1 is degraded.', $alarms[0]['body']);

        // Displays: Ausgabe ohne diese Angaben (Warnungen nur aus der bisherigen Liste)
        $token = $this->json($this->request('POST', '/dashboard/displays', ['label' => 'Flur'], [], $user))['token'];
        $display = (string) $this->request('GET', '/display/dashboard', null, ['X-Display-Token' => $token])->getBody();
        foreach (['raid', 'smart', 'md1', '"storage":', '"eol"', 'domain', 'fail2ban', 'kernel'] as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $display, "Display verrät „{$needle}“");
        }
    }

    public function testEolTable(): void
    {
        $now = (int) strtotime('2026-11-08T12:00:00Z');
        $eol = EolTable::check([
            'os' => ['id' => 'debian', 'versionId' => '11'],
            'php' => [['version' => '8.1', 'path' => '/etc/php/8.1'], ['version' => '8.2', 'path' => '/opt/plesk/php/8.2'], ['version' => '8.4'], ['version' => '9.9']],
            'databases' => [['engine' => 'postgresql', 'version' => '14.13', 'instance' => 'postgresql-14-main'], ['engine' => 'mariadb', 'version' => '10.11.9', 'instance' => 'mysql-default']],
            'keyPackages' => [['name' => 'mariadb-server', 'version' => '1:10.11.9-0+deb12u1'], ['name' => 'postgresql-16', 'version' => '16.4-1']],
            'apps' => [['name' => 'Node.js', 'version' => '20.18.0-1nodesource1'], ['name' => 'Python 3', 'version' => '3.11.2-1+b1']],
        ], $now);
        $by = array_column($eol, null, 'label');
        self::assertSame('expired', $by['Debian 11']['level']);
        self::assertSame('expired', $by['PHP 8.1']['level']);
        self::assertSame('soon', $by['PostgreSQL 14']['level'], '2026-11-12: 4 Tage');
        self::assertSame(4, $by['PostgreSQL 14']['daysLeft']);
        self::assertSame('soon', $by['PHP 8.2']['level']);
        self::assertSame('expired', $by['Node.js 20']['level']);
        self::assertSame('ok', $by['MariaDB 10.11']['level']);
        self::assertSame('ok', $by['PostgreSQL 16']['level']);
        self::assertSame('ok', $by['Python 3.11']['level']);
        self::assertArrayNotHasKey('PHP 9.9', $by);
        self::assertSame('expired', $eol[0]['level'], 'abgelaufene zuerst');
        self::assertSame('10.11', EolTable::major('1:10.11.9-0+deb12u1', 2));
        self::assertSame('20', EolTable::major('20.18.0-1nodesource1', 1));
        self::assertNull(EolTable::major('abc', 1));
        self::assertNull($by['Node.js 20']['via'], 'NodeSource zählt nach dem Hersteller');
    }

    public function testEolDebianPackagesFollowTheRelease(): void
    {
        $now = (int) strtotime('2026-11-16T12:00:00Z');
        $eol = EolTable::check([
            'os' => ['id' => 'debian', 'versionId' => '13'],
            'php' => [['version' => '8.4', 'flavor' => 'debian', 'packageVersion' => '8.4.27-1~deb13u1'], ['version' => '8.2', 'flavor' => 'debian', 'packageVersion' => '8.2.29-1+0~20250707.70+debian13~1.gbp'],
                ['version' => '8.0', 'flavor' => 'plesk', 'packageVersion' => '']],
            'databases' => [['engine' => 'postgresql', 'version' => '17.6', 'instance' => 'postgresql-17-main']],
            'keyPackages' => [['name' => 'postgresql-17', 'version' => '17.6-1.pgdg13+1']],
            'apps' => [['name' => 'Node.js', 'version' => '20.19.2+dfsg-1+deb13u3'], ['name' => 'Python 3', 'version' => '3.13.5-1']],
        ], $now);
        $by = array_column($eol, null, 'label');
        self::assertSame('ok', $by['Node.js 20']['level'], 'nodejs 20 aus Debian 13: Debian liefert Sicherheitsupdates');
        self::assertSame('2030-06-30', $by['Node.js 20']['eol']);
        self::assertSame('Debian 13', $by['Node.js 20']['via']);
        self::assertSame('2026-04-30', $by['Node.js 20']['upstreamEol']);
        self::assertSame('Debian 13', $by['PHP 8.4']['via'], 'php8.4 aus Debian 13: über das Hersteller-Ende 2028 hinaus');
        self::assertSame('2030-06-30', $by['PHP 8.4']['eol']);
        self::assertSame('soon', $by['PHP 8.2']['level'], 'Sury-Paket: Hersteller-Ende');
        self::assertSame('expired', $by['PHP 8.0']['level'], 'Plesk-PHP: Hersteller-Ende');
        self::assertNull($by['PostgreSQL 17']['via'], 'PGDG-Paket gefunden → Hersteller');
        self::assertSame('Debian 13', $by['Python 3.13']['via']);
    }

    public function testChangeHistory(): void
    {
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Docker', 'server');
        $pk = fn (array $p): array => array_map(fn (string $n, string $v): array => ['name' => $n, 'version' => $v], array_keys($p), $p);
        $sw = fn (array $p): array => ['software' => ['packages' => $pk($p), 'packagesTotal' => count($p)]];
        $rt = fn (array $c, array $s): array => ['runtime' => ['containers' => $c, 'services' => $s]];
        $svc = fn (string $u, string $en = 'enabled'): array => ['unit' => $u, 'enabled' => $en];
        // Ausgangsstand: keine Einträge
        $this->beat($srv['token'], $sw(['nginx' => '1.22.1-9', 'openssl' => '3.0.15-1', 'zsh' => '5.9']) + $rt(
            [['name' => 'web', 'image' => 'nginx:1.25', 'engine' => 'docker'], ['name' => 'old', 'image' => 'busybox:1.36']],
            [$svc('nginx.service'), $svc('cron.service'), $svc('apt-daily.service', 'static')],
        ));
        self::assertSame([], $this->getOps($user, $srv['device'])['changes']);
        $this->beat($srv['token'], $sw(['nginx' => '1.22.1-9+deb12u1', 'openssl' => '3.0.15-1', 'curl' => '7.88.1']) + $rt(
            [['name' => 'web', 'image' => 'nginx:1.27', 'engine' => 'docker'], ['name' => 'grafana', 'image' => 'grafana:11', 'engine' => 'podman']],
            [$svc('nginx.service'), $svc('redis-server.service')],
        ));
        $c = $this->getOps($user, $srv['device'])['changes'];
        $got = array_map(fn (array $x): string => $x['kind'] . ':' . $x['name'] . ':' . ($x['old'] ?? '-') . ':' . ($x['new'] ?? '-'), $c);
        sort($got);
        self::assertSame([
            'container_added:podman:grafana:-:grafana:11', 'container_image:web:nginx:1.25:nginx:1.27', 'container_removed:old:busybox:1.36:-',
            'package_added:curl:-:7.88.1', 'package_changed:nginx:1.22.1-9:1.22.1-9+deb12u1', 'package_removed:zsh:5.9:-',
            'service_added:redis-server.service:-:-', 'service_removed:cron.service:-:-',
        ], $got);
        // gekürzte Paketliste: kein Vergleich der Pakete
        self::assertSame([], OpsChanges::diffSoftware(['packages' => [['name' => 'a', 'version' => '1']]], ['packages' => [], 'truncated' => true]));
        // Aufbewahrung
        $this->db->exec("UPDATE device_ops_changes SET at = now() - interval '91 days' WHERE name = 'zsh'");
        $this->c->get(MetricsRollupHandler::class)->handle([]);
        self::assertCount(7, $this->getOps($user, $srv['device'])['changes']);
    }

    public function testDomainExpiryViaRdap(): void
    {
        self::assertSame('example.org', DomainExpiry::registrable('*.shop.example.org'));
        self::assertSame('example.co.uk', DomainExpiry::registrable('www.example.co.uk'));
        self::assertNull(DomainExpiry::registrable('co.uk'));
        self::assertNull(DomainExpiry::registrable('203.0.113.7'));
        self::assertNull(DomainExpiry::registrable('server.local'));
        self::assertNull(DomainExpiry::registrable('localhost'));
        self::assertNull(DomainExpiry::registrable('u123456.your-storagebox.de'));

        $soon = gmdate('Y-m-d\TH:i:s\Z', time() + 10 * 86400);
        $fetcher = new class ($soon) extends RdapFetcher {
            /** @var list<string> */
            public array $urls = [];

            public function __construct(private readonly string $soon)
            {
            }

            public function fetch(string $url): ?array
            {
                $this->urls[] = $url;
                return match (true) {
                    str_contains($url, 'dns.json') => ['services' => [[['org', 'com'], ['https://rdap.example.net/']], [['de'], ['http://insecure.example/']]]],
                    str_ends_with($url, '/domain/example.org') => ['events' => [['eventAction' => 'registration', 'eventDate' => '2001-01-01T00:00:00Z'],
                        ['eventAction' => 'expiration', 'eventDate' => $this->soon]]],
                    str_ends_with($url, '/domain/shop.com') => ['events' => [['eventAction' => 'expiration', 'eventDate' => '2030-05-01T00:00:00Z']]],
                    default => null,
                };
            }
        };
        $this->c->set(RdapFetcher::class, $fetcher);
        $this->c->set(DomainExpiry::class, new DomainExpiry($this->db, $fetcher, new NullLogger()));
        $user = $this->login($this->createUser());
        $srv = $this->pairAgent($user, 'Plesk', 'server');
        $cert = fn (array $names): array => ['names' => $names, 'notAfter' => gmdate('Y-m-d\TH:i:s\Z', time() + 60 * 86400)];
        $this->beat($srv['token'], ['details' => ['tls' => [$cert(['example.org', 'www.example.org']), $cert(['shop.com'])],
            'http' => ['source' => 'nginx', 'windowHours' => 24, 'counts' => [], 'hosts' => [['host' => 'blog.beispiel.de', 'counts' => []], ['host' => '10.0.0.1', 'counts' => []]]]]]);
        self::assertSame(2, $this->c->get(DomainExpiry::class)->run(), 'org und com abgefragt; de: kein https-RDAP → nicht abgefragt');
        $d = $this->getOps($user, $srv['device'])['domains'];
        self::assertSame(['example.org', 'shop.com', 'beispiel.de'], array_column($d, 'domain'));
        self::assertSame('soon', $d[0]['level']);
        self::assertContains($d[0]['daysLeft'], [9, 10]);
        self::assertSame('ok', $d[1]['level']);
        self::assertSame('unknown', $d[2]['level']);
        self::assertNotNull($d[2]['error']);
        self::assertFalse(in_array(true, array_map(fn (string $u): bool => str_starts_with($u, 'http://'), $fetcher->urls), true), 'nur https');
        // zweiter Lauf am selben Tag: nichts erneut
        $fetcher->urls = [];
        self::assertSame(0, $this->c->get(DomainExpiry::class)->run());
        // Kachel: Warnung
        $ops = $this->server($user, $srv['device'])['ops'];
        self::assertContains('domain_expiring', $ops['alerts']);
        self::assertSame(['example.org'], array_column($ops['domains'], 'domain'));
        self::assertSame('soon', $ops['domains'][0]['level']);
    }
}
