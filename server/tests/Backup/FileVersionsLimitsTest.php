<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\FileVersions;
use Polder\Backup\ResticRunner;
use Polder\Maintenance\MaintenanceCleanupHandler;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Versionen einer Datei: höchstens eine Suche je Nutzer gleichzeitig (429), Fehlschläge kurz gemerkt (503 ohne neuen
 * restic-Aufruf), restic unter einem äußeren Zeitlimit, Aufräumen des Caches in maintenance.cleanup.
 */
final class FileVersionsLimitsTest extends BackupTestCase
{
    private const FILE = '/home/max/Plan.txt';

    /** @return array{userId: int, user: string, device: string, repo: string, unlock: array<string, string>, url: string} */
    private function setUpDevice(): array
    {
        $userId = $this->createUser();
        $user = $this->login($userId);
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $sid = str_repeat('a', 64);
        $repo = $this->createRepo($pc['token'], [
            'snapshots' => [self::snapshotJson($sid, '2026-10-01T10:00:00Z')],
            'find' => [['snapshot' => $sid, 'matches' => [['path' => self::FILE, 'type' => 'file', 'mtime' => '2026-09-30T08:00:00Z', 'size' => 5]]]],
        ]);
        $this->runJobs(['backup.refresh']);
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user))['unlockToken']];
        return ['userId' => $userId, 'user' => $user, 'device' => $pc['device'], 'repo' => $repo, 'unlock' => $unlock,
                'url' => '/devices/' . $pc['device'] . '/versions?path=' . rawurlencode(self::FILE)];
    }

    private function finds(string $repo): int
    {
        return count(array_filter($this->fakeCalls($repo), fn (array $c): bool => $c['args'][0] === 'find'));
    }

    public function testOneSearchPerUserAtATime(): void
    {
        $t = $this->setUpDevice();
        // eine laufende Suche desselben Nutzers (andere Verbindung) hält die Sperre
        $other = new \PDO((string) (getenv('POLDER_TEST_DB_DSN') ?: 'pgsql:host=127.0.0.1;dbname=polder_test'), getenv('POLDER_TEST_DB_USER') ?: 'polder', getenv('POLDER_TEST_DB_PASSWORD') ?: 'polder');
        $other->query('SELECT pg_advisory_lock(' . FileVersions::LOCK_CLASS . ', ' . $t['userId'] . ')');
        $res = $this->request('GET', $t['url'], null, $t['unlock'], $t['user']);
        $this->assertError($res, 429, 'rate_limited');
        self::assertSame((string) FileVersions::BUSY_RETRY_AFTER, $res->getHeaderLine('Retry-After'));
        self::assertSame(0, $this->finds($t['repo']));
        // Sperre frei → Suche läuft
        $other->query('SELECT pg_advisory_unlock(' . FileVersions::LOCK_CLASS . ', ' . $t['userId'] . ')');
        $res = $this->request('GET', $t['url'], null, $t['unlock'], $t['user']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        // Sperre nach der Suche wieder frei
        self::assertTrue((bool) $other->query('SELECT pg_try_advisory_lock(' . FileVersions::LOCK_CLASS . ', ' . $t['userId'] . ')')->fetchColumn());
        // aus dem Cache auch während einer laufenden Suche
        self::assertSame(200, $this->request('GET', $t['url'], null, $t['unlock'], $t['user'])->getStatusCode());
        self::assertSame(1, $this->finds($t['repo']));
    }

    public function testFailureIsRememberedBriefly(): void
    {
        $t = $this->setUpDevice();
        $state = $this->fakeState($t['repo']);
        $state['fail'] = ['find' => [1, 'Fatal: index kaputt']];
        $this->writeFakeState($t['repo'], $state);
        $res = $this->request('GET', $t['url'], null, $t['unlock'], $t['user']);
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame((string) FileVersions::FAIL_TTL, $res->getHeaderLine('Retry-After'));
        self::assertSame(1, $this->finds($t['repo']));
        // repariert, aber noch gemerkt: kein neuer restic-Aufruf (auch nicht für einen anderen Pfad desselben Stands)
        unset($state['fail']);
        $this->writeFakeState($t['repo'], $state);
        $this->assertError($this->request('GET', $t['url'], null, $t['unlock'], $t['user']), 503, 'storage_unavailable');
        $this->assertError($this->request('GET', '/devices/' . $t['device'] . '/versions?path=' . rawurlencode('/home/max/anders.txt'), null, $t['unlock'], $t['user']), 503, 'storage_unavailable');
        self::assertSame(1, $this->finds($t['repo']));
        // nach Ablauf (hier: Cache geleert) wieder
        $this->c->get(CacheItemPoolInterface::class)->clear();
        self::assertSame(200, $this->request('GET', $t['url'], null, $t['unlock'], $t['user'])->getStatusCode());
        self::assertSame(2, $this->finds($t['repo']));
    }

    public function testResticRunsUnderOuterTimeout(): void
    {
        if (!is_executable('/usr/bin/timeout') && !is_executable('/bin/timeout')) {
            self::markTestSkipped('coreutils timeout fehlt');
        }
        $cmd = (new ResticRunner('/usr/bin/restic'))->command(['find', '--no-lock', '/x'], FileVersions::FIND_TIMEOUT);
        self::assertStringEndsWith('/timeout', $cmd[0]);
        self::assertSame(['--kill-after=10s', (FileVersions::FIND_TIMEOUT + 15) . 's', '/usr/bin/restic', 'find', '--no-lock', '/x'], array_slice($cmd, 1));
        // das äußere Limit beendet restic auch ohne PHP (hier: ein „restic“, das nie endet, mit 1 s)
        $script = POLDER_TEST_TMP . '/sleepy-restic';
        file_put_contents($script, "#!/bin/sh\nsleep 30\n");
        chmod($script, 0755);
        $cmd = (new ResticRunner($script))->command([], 1);
        $cmd[2] = '1s'; // ohne Spielraum, damit der Test schnell ist
        $start = microtime(true);
        exec(implode(' ', array_map('escapeshellarg', $cmd)), $out, $exit);
        self::assertLessThan(10, microtime(true) - $start);
        self::assertSame(124, $exit, 'timeout hat restic beendet');
    }

    public function testMaintenancePrunesExpiredCacheEntries(): void
    {
        $cache = $this->c->get(CacheItemPoolInterface::class);
        $item = $cache->getItem('backup_versions_alt');
        $item->set('x');
        $item->expiresAfter(1);
        $cache->save($item);
        $count = fn (): int => count(array_filter(
            iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(POLDER_TEST_TMP . '/cache', \FilesystemIterator::SKIP_DOTS))),
            fn (\SplFileInfo $f): bool => $f->isFile(),
        ));
        $before = $count();
        self::assertGreaterThan(0, $before);
        sleep(2);
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertLessThan($before, $count(), 'abgelaufener Eintrag gelöscht');
    }
}
