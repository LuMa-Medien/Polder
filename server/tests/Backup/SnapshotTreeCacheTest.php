<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupTreeCacheHandler;
use Polder\Backup\SnapshotTreeCache;
use Polder\Backup\SnapshotTreeKey;
use Polder\Backup\SnapshotTreeReader;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;

/**
 * Ordnerbaum-Zwischenspeicher (docs/API.md „Schnelles Durchsuchen“): Treffer ohne restic, verschlüsselt und gebunden,
 * Freischaltung weiter nötig, Ungültigmachen, Aufräumen, depth/children, Rückfall auf direktes ls, Grenzen.
 */
final class SnapshotTreeCacheTest extends BackupTestCase
{
    private const S1 = '1111111111111111111111111111111111111111111111111111111111111111';
    private const S2 = '2222222222222222222222222222222222222222222222222222222222222222';

    private function cacheDir(): string
    {
        return POLDER_TEST_TMP . '/cache/backup-trees';
    }

    private function useCache(int $maxBytes = 512 * 1048576, int $maxEntries = SnapshotTreeCache::MAX_ENTRIES, float $wait = 0.2): void
    {
        $this->c->set(SnapshotTreeCache::class, new SnapshotTreeCache(
            $this->c->get(Database::class),
            $this->c->get(KeyRing::class),
            $this->c->get(JobQueue::class),
            $this->cacheDir(),
            $maxBytes,
            $wait,
            $maxEntries,
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();
        exec('rm -rf ' . escapeshellarg($this->cacheDir()));
    }

    /** @return array<string, array<string, mixed>> */
    private static function files(): array
    {
        $files = [
            '/C' => ['type' => 'dir'],
            '/C/Users' => ['type' => 'dir'],
            '/C/Users/notiz.txt' => ['type' => 'file', 'size' => 5, 'content' => 'Hallo'],
            '/C/Users/Bilder' => ['type' => 'dir'],
            '/C/Users/Bilder/a.jpg' => ['type' => 'file', 'size' => 3, 'content' => 'jpg'],
            '/C/Users/Bilder/Urlaub' => ['type' => 'dir'],
            '/C/Users/Bilder/Urlaub/strand.jpg' => ['type' => 'file', 'size' => 7, 'mtime' => '2026-09-01T12:00:00Z'],
            '/C/Users/link' => ['type' => 'symlink'],
            '/C/Users/fifo' => ['type' => 'fifo'],
            '/C/Users/Leer' => ['type' => 'dir'],
            '/C/Groß' => ['type' => 'dir'],
        ];
        for ($i = 0; $i < 501; $i++) {
            $files[sprintf('/C/Groß/f%03d.txt', $i)] = ['type' => 'file', 'size' => $i];
        }
        return $files;
    }

    /** @return array{user: string, uid: int, agent: array{device: string, token: string}, repo: string, unlock: array<string, string>} */
    private function setupRepo(string $email = 'test@example.org'): array
    {
        $uid = $this->createUser('active', $email);
        $user = $this->login($uid);
        $this->setBackupPassword($user);
        $agent = $this->pairAgent($user);
        $repo = $this->createRepo($agent['token'], [
            'snapshots' => [self::snapshotJson(self::S1, '2026-10-01T10:00:00Z'), self::snapshotJson(self::S2, '2026-10-02T10:00:00Z')],
            'files' => self::files(),
        ]);
        $this->runJobs(['backup.refresh']);
        return ['user' => $user, 'uid' => $uid, 'agent' => $agent, 'repo' => $repo, 'unlock' => $this->unlockHeaders($user)];
    }

    /**
     * @param array<string, string> $unlock
     * @return array<string, mixed>
     */
    private function ls(string $user, string $device, array $unlock, string $snap, string $path, ?int $depth = null): array
    {
        $q = '?path=' . rawurlencode($path) . ($depth !== null ? '&depth=' . $depth : '');
        $res = $this->request('GET', "/devices/$device/snapshots/$snap/ls$q", null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    private function lsCalls(string $repo, bool $recursive): int
    {
        return count(array_filter($this->fakeCalls($repo), fn (array $c): bool => $c['args'][0] === 'ls' && in_array('--recursive', $c['args'], true) === $recursive));
    }

    /** @return list<string> Dateien im Cache-Ordner (ohne Arbeitsdateien) */
    private function cacheFiles(): array
    {
        return array_values(array_filter(scandir($this->cacheDir()) ?: [], fn (string $n): bool => $n[0] !== '.'));
    }

    public function testCacheHitWithoutRestic(): void
    {
        $this->useCache();
        ['user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];

        // erstes ls: direkt (kein Worker), Aufbau eingeplant
        $direct = $this->ls($user, $dev, $unlock, self::S2, '/C/Users');
        self::assertFalse($direct['cached']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.tree_cache' AND state = 'queued'"));
        self::assertSame(['backup.tree_cache'], $this->runJobs(['backup.tree_cache']));
        self::assertContains(['ls', '--recursive', '--json', '--no-lock', self::S2], array_column($this->fakeCalls($repo), 'args'));
        self::assertSame('ready', $this->db->value('SELECT state FROM backup_tree_cache'));

        $before = count($this->fakeCalls($repo));
        $cached = $this->ls($user, $dev, $unlock, self::S2, '/C//Users/');
        self::assertTrue($cached['cached']);
        self::assertSame('/C/Users', $cached['path']);
        // gleiche Antwort wie direkt (Reihenfolge, Typen, Größen, Zeiten; FIFO fehlt)
        self::assertSame($direct['entries'], $cached['entries']);
        self::assertSame(['Bilder', 'Leer', 'link', 'notiz.txt'], array_column($cached['entries'], 'name'));
        self::assertSame('2026-10-01T08:00:00Z', $cached['entries'][3]['mtime']);
        self::assertSame(5, $cached['entries'][3]['size']);
        self::assertNull($cached['entries'][0]['size']);
        self::assertSame(['C'], array_column($this->ls($user, $dev, $unlock, self::S2, '/')['entries'], 'name'));
        self::assertSame([], $this->ls($user, $dev, $unlock, self::S2, '/C/Users/Leer')['entries']);
        self::assertSame('2026-09-01T12:00:00Z', $this->ls($user, $dev, $unlock, self::S2, '/C/Users/Bilder/Urlaub')['entries'][0]['mtime']);
        // Kurzform: über backup_snapshots zur vollen ID aufgelöst → ebenfalls aus dem Zwischenspeicher
        self::assertTrue($this->ls($user, $dev, $unlock, '22222222', '/C/Users')['cached']);
        // unbekannte Pfade und Dateien statt Ordner → 404 wie bisher, ebenfalls ohne restic
        $this->assertError($this->request('GET', "/devices/$dev/snapshots/22222222/ls?path=/gibtsnicht", null, $unlock, $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$dev/snapshots/22222222/ls?path=/C/Users/notiz.txt", null, $unlock, $user), 404, 'not_found');
        self::assertCount($before, $this->fakeCalls($repo), 'kein restic-Aufruf bei Treffern');
        self::assertSame(1, $this->lsCalls($repo, true));

        // anderer Snapshot: eigener Eintrag
        self::assertFalse($this->ls($user, $dev, $unlock, self::S1, '/C')['cached']);
        $this->runJobs(['backup.tree_cache']);
        self::assertTrue($this->ls($user, $dev, $unlock, self::S1, '/C')['cached']);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM backup_tree_cache WHERE state = 'ready'"));
    }

    public function testEncryptedOnDiskAndBound(): void
    {
        $this->useCache();
        ['uid' => $uid, 'user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $this->ls($user, $agent['device'], $unlock, self::S2, '/');
        $this->runJobs(['backup.tree_cache']);
        $files = $this->cacheFiles();
        self::assertCount(1, $files);
        $name = $files[0];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $name);
        self::assertStringNotContainsString(self::S2, $name);
        self::assertSame(0640, fileperms($this->cacheDir() . '/' . $name) & 0777);
        $raw = (string) file_get_contents($this->cacheDir() . '/' . $name);
        self::assertStringStartsWith('LBT1', $raw);
        foreach (['notiz', 'Bilder', 'Urlaub', 'strand', 'Users', 'f000', 'Groß'] as $plain) {
            self::assertStringNotContainsString($plain, $raw, "Klartext „{$plain}“ auf der Platte");
            self::assertStringNotContainsString(gzdeflate($plain) ?: '', $raw);
        }
        self::assertSame($name, $this->db->value('SELECT file_name FROM backup_tree_cache'));

        // Schlüssel und Dateiname hängen an Nutzer, Repository, Snapshot und Passwortversion
        $keys = $this->c->get(KeyRing::class);
        self::assertSame($name, SnapshotTreeKey::derive($keys, $uid, $repo, self::S2, 0)->fileName);
        self::assertNotNull(SnapshotTreeReader::open($this->cacheDir() . '/' . $name, SnapshotTreeKey::derive($keys, $uid, $repo, self::S2, 0)));
        foreach ([[$uid + 1, $repo, self::S2, 0], [$uid, '00000000-0000-4000-8000-000000000000', self::S2, 0], [$uid, $repo, self::S1, 0], [$uid, $repo, self::S2, 1]] as [$u, $r, $s, $pv]) {
            $other = SnapshotTreeKey::derive($keys, $u, $r, $s, $pv);
            self::assertNotSame($name, $other->fileName);
            self::assertNull(SnapshotTreeReader::open($this->cacheDir() . '/' . $name, $other), 'fremde Bindung öffnet den Eintrag nicht');
        }

        // fremder Nutzer: weder über die API (Gerät 404) noch direkt über den Zwischenspeicher
        $b = $this->setupRepo('b@example.org');
        $this->assertError($this->request('GET', '/devices/' . $agent['device'] . '/snapshots/' . self::S2 . '/ls?path=/', null, $b['unlock'], $b['user']), 404, 'not_found');
        $trees = $this->c->get(SnapshotTreeCache::class);
        $repoA = $this->c->get(\Polder\Backup\BackupRepos::class)->find($repo);
        self::assertNotNull($repoA);
        $bUid = (int) $this->db->value("SELECT id FROM users WHERE email = 'b@example.org'");
        self::assertNull($trees->reader($bUid, $repoA, self::S2), 'Repository eines anderen Nutzers');

        // „Kollision“: Zeile von B zeigt auf A's Datei (gleicher Dateiname erzwungen) → Entschlüsseln scheitert, kein Treffer
        $this->ls($b['user'], $b['agent']['device'], $b['unlock'], self::S2, '/');
        $this->runJobs(['backup.tree_cache']);
        $bName = (string) $this->db->value('SELECT file_name FROM backup_tree_cache WHERE repo_id = ?', [$b['repo']]);
        copy($this->cacheDir() . '/' . $name, $this->cacheDir() . '/' . $bName);
        $before = count($this->fakeCalls($b['repo']));
        $res = $this->ls($b['user'], $b['agent']['device'], $b['unlock'], self::S2, '/C/Users');
        self::assertFalse($res['cached']);
        self::assertGreaterThan($before, count($this->fakeCalls($b['repo'])), 'direktes ls statt fremdem Eintrag');
        self::assertSame('queued', $this->db->value('SELECT state FROM backup_tree_cache WHERE repo_id = ?', [$b['repo']]), 'beschädigter Eintrag verworfen und neu eingeplant');
        self::assertFileDoesNotExist($this->cacheDir() . '/' . $bName);
        self::assertFileExists($this->cacheDir() . '/' . $name);
    }

    public function testUnlockAndDeviceChecksStillApply(): void
    {
        $this->useCache();
        ['user' => $user, 'agent' => $agent, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        $this->ls($user, $dev, $unlock, self::S2, '/');
        $this->runJobs(['backup.tree_cache']);
        self::assertTrue($this->ls($user, $dev, $unlock, self::S2, '/')['cached']);
        $this->assertError($this->request('GET', "/devices/$dev/snapshots/" . self::S2 . '/ls?path=/', null, [], $user), 403, 'backup_locked');
        $this->assertError($this->request('GET', "/devices/$dev/snapshots/" . self::S2 . '/ls?path=/', null, ['X-Backup-Unlock' => 'lbu_' . str_repeat('A', 43)], $user), 403, 'backup_locked');
        // Freischaltung einer anderen Sitzung desselben Nutzers gilt nicht
        $other = $this->login((int) $this->db->value('SELECT id FROM users'), 'Zweitgerät');
        $this->assertError($this->request('GET', "/devices/$dev/snapshots/" . self::S2 . '/ls?path=/', null, $unlock, $other), 403, 'backup_locked');
        $this->assertError($this->request('GET', '/devices/00000000-0000-4000-8000-000000000000/snapshots/' . self::S2 . '/ls?path=/', null, $unlock, $user), 404, 'not_found');
        // Agent-Token: kein Durchsuchen
        self::assertSame(403, $this->request('GET', "/devices/$dev/snapshots/" . self::S2 . '/ls?path=/', null, $unlock, $agent['token'])->getStatusCode());
    }

    public function testInvalidation(): void
    {
        $this->useCache();
        ['user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        $build = function () use ($user, $dev, &$unlock): void {
            foreach ([self::S1, self::S2] as $s) {
                $this->ls($user, $dev, $unlock, $s, '/');
            }
            $this->runJobs(['backup.tree_cache']);
            self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM backup_tree_cache WHERE state = 'ready'"));
            self::assertCount(2, $this->cacheFiles());
        };
        $build();

        // forget/prune: S1 verschwindet → backup.refresh entfernt Eintrag und Datei
        $state = $this->fakeState($repo);
        array_shift($state['snapshots']);
        $this->writeFakeState($repo, $state);
        $this->c->get(\Polder\Backup\BackupRepos::class)->enqueueRefresh($repo);
        $this->runJobs(['backup.refresh']);
        self::assertSame([self::S2], array_column($this->db->all('SELECT snapshot_id FROM backup_tree_cache'), 'snapshot_id'));
        self::assertCount(1, $this->cacheFiles());

        // Passwortwechsel: sofort alles weg (auch Freischaltungen)
        $res = $this->request('POST', '/backup/password/change', ['oldPassword' => 'geheim-geheim-123', 'newPassword' => 'neues-geheimnis-456'], [], $user);
        self::assertSame(202, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_tree_cache'));
        self::assertSame([], $this->cacheFiles());
        $this->runJobs(['backup.password_change']);
        $pv = (int) $this->db->value('SELECT password_version FROM backup_repos');
        self::assertGreaterThan(0, $pv);

        // neuer Eintrag mit der neuen Passwortversion; ein Eintrag mit alter Version wird nicht ausgeliefert
        $unlock = $this->unlockHeaders($user, 'neues-geheimnis-456');
        $this->ls($user, $dev, $unlock, self::S2, '/');
        $this->runJobs(['backup.tree_cache']);
        self::assertSame($pv, (int) $this->db->value("SELECT password_version FROM backup_tree_cache WHERE state = 'ready'"));
        self::assertTrue($this->ls($user, $dev, $unlock, self::S2, '/')['cached']);
        $this->db->exec('UPDATE backup_repos SET password_version = ?', [$pv + 1]);
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/')['cached'], 'andere Passwortversion → kein Treffer');
        self::assertSame([], $this->cacheFiles());
        $this->db->exec('UPDATE backup_repos SET password_version = ?', [$pv]);
        // eingeplanter Aufbau gehört zur anderen Version: wird verworfen, die nächste Anfrage plant neu
        self::assertSame(['backup.tree_cache'], $this->runJobs(['backup.tree_cache']));
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/')['cached']);
        $this->runJobs(['backup.tree_cache']);
        self::assertTrue($this->ls($user, $dev, $unlock, self::S2, '/')['cached']);

        // Gerät mit Backups entfernen → Eintrag und Datei sofort weg
        $res = $this->request('DELETE', "/devices/$dev?deleteBackups=true", null, $unlock, $user);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_tree_cache'));
        self::assertSame([], $this->cacheFiles());

        // Konto weg (Datenbank): Zeilen per CASCADE, Dateien räumt sweep() weg
        $this->db->exec('DELETE FROM backup_tree_cache');
        file_put_contents($this->cacheDir() . '/' . str_repeat('ab', 32), 'x');
        touch($this->cacheDir() . '/' . str_repeat('ab', 32), time() - 3600);
        file_put_contents($this->cacheDir() . '/' . str_repeat('cd', 32), 'x'); // jung: könnte gerade eingetragen werden
        $this->c->get(SnapshotTreeCache::class)->sweep();
        self::assertSame([str_repeat('cd', 32)], $this->cacheFiles());
    }

    public function testRepoDeleteJobAndAgeAndSizeLimits(): void
    {
        $this->useCache();
        ['user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        foreach ([self::S1, self::S2] as $s) {
            $this->ls($user, $dev, $unlock, $s, '/');
        }
        $this->runJobs(['backup.tree_cache']);
        $trees = $this->c->get(SnapshotTreeCache::class);

        // 7 Tage ohne Nutzung → weg (Wartung)
        $this->db->exec("UPDATE backup_tree_cache SET last_used_at = now() - interval '8 days' WHERE snapshot_id = ?", [self::S1]);
        self::assertContains('maintenance.cleanup', $this->runJobsOf('maintenance.cleanup'));
        self::assertSame([self::S2], array_column($this->db->all('SELECT snapshot_id FROM backup_tree_cache'), 'snapshot_id'));
        self::assertCount(1, $this->cacheFiles());
        // Treffer frischt last_used_at auf
        $this->db->exec("UPDATE backup_tree_cache SET last_used_at = now() - interval '6 days'");
        self::assertTrue($this->ls($user, $dev, $unlock, self::S2, '/')['cached']);
        self::assertTrue((bool) $this->db->value("SELECT last_used_at > now() - interval '1 minute' FROM backup_tree_cache"));

        // Größengrenze: älteste zuerst
        $this->ls($user, $dev, $unlock, self::S1, '/');
        $this->runJobs(['backup.tree_cache']);
        $size = (int) $this->db->value('SELECT max(size_bytes) FROM backup_tree_cache');
        $this->db->exec("UPDATE backup_tree_cache SET last_used_at = now() - interval '1 hour' WHERE snapshot_id = ?", [self::S2]);
        $this->useCache((int) ($size * 1.5));
        $this->c->get(SnapshotTreeCache::class)->prune();
        self::assertSame([self::S1], array_column($this->db->all('SELECT snapshot_id FROM backup_tree_cache'), 'snapshot_id'));
        self::assertCount(1, $this->cacheFiles());

        // Repository-Löschjob (nach der Frist) räumt ebenfalls ab
        $this->useCache();
        $this->db->exec("UPDATE backup_repos SET state = 'deleting', delete_after = now() - interval '1 minute'");
        $this->c->get(\Polder\Backup\BackupDeleteRepoHandler::class)->handle(['repoId' => $repo]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_tree_cache'));
        self::assertSame([], $this->cacheFiles());
        self::assertSame(0, $trees->dropRepo('kein-repo'));
    }

    /** @return list<string> */
    private function runJobsOf(string $type): array
    {
        $this->c->get(JobQueue::class)->enqueue('maintenance', $type, []);
        return $this->runJobs([$type]);
    }

    public function testDepthAndChildren(): void
    {
        $this->useCache();
        ['user' => $user, 'agent' => $agent, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        // ohne Zwischenspeicher: keine children, Ordner als childrenTruncated
        $d = $this->ls($user, $dev, $unlock, self::S2, '/C', 2);
        self::assertFalse($d['cached']);
        self::assertSame([true, true], array_column($d['entries'], 'childrenTruncated'));
        self::assertArrayNotHasKey('children', $d['entries'][0]);
        $this->runJobs(['backup.tree_cache']);

        $d = $this->ls($user, $dev, $unlock, self::S2, '/C', 3);
        self::assertTrue($d['cached']);
        [$gross, $users] = $d['entries'];
        self::assertSame(['Groß', 'Users'], [$gross['name'], $users['name']]);
        // mehr als 500 Einträge → keine children, Client fragt einzeln
        self::assertTrue($gross['childrenTruncated']);
        self::assertArrayNotHasKey('children', $gross);
        self::assertFalse($users['childrenTruncated']);
        self::assertSame(['Bilder', 'Leer', 'link', 'notiz.txt'], array_column($users['children'], 'name'));
        $bilder = $users['children'][0];
        self::assertSame('/C/Users/Bilder', $bilder['path']);
        self::assertSame(['Urlaub', 'a.jpg'], array_column($bilder['children'], 'name'));
        // dritte Ebene ist die letzte: Urlaub hat weder children noch childrenTruncated
        self::assertArrayNotHasKey('children', $bilder['children'][0]);
        self::assertArrayNotHasKey('childrenTruncated', $bilder['children'][0]);
        self::assertSame([], $users['children'][1]['children']);
        self::assertArrayNotHasKey('childrenTruncated', $users['children'][3], 'nur Ordner');
        // depth=2: Bilder ohne eigene children
        $d = $this->ls($user, $dev, $unlock, self::S2, '/C/Users', 2);
        self::assertSame(['Urlaub', 'a.jpg'], array_column($d['entries'][0]['children'], 'name'));
        self::assertArrayNotHasKey('children', $d['entries'][0]['children'][0]);
        // depth=1 (Standard): wie bisher ohne children
        self::assertArrayNotHasKey('children', $this->ls($user, $dev, $unlock, self::S2, '/C')['entries'][0]);
        self::assertArrayNotHasKey('childrenTruncated', $this->ls($user, $dev, $unlock, self::S2, '/C', 1)['entries'][0]);
        // großer Ordner selbst: vollständig
        self::assertCount(501, $this->ls($user, $dev, $unlock, self::S2, '/C/Groß')['entries']);
        foreach (['0', '4', 'x', '1.5', '-1'] as $bad) {
            $this->assertError($this->request('GET', "/devices/$dev/snapshots/" . self::S2 . "/ls?path=/C&depth=$bad", null, $unlock, $user), 400, 'bad_request');
        }
    }

    public function testTimeoutFallbackAndBackgroundBuild(): void
    {
        $this->useCache(wait: 0.5);
        ['user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        // Aufbau läuft gerade (Worker): Anfrage wartet höchstens die Wartezeit, dann direktes ls
        $this->db->exec(
            "INSERT INTO backup_tree_cache (repo_id, snapshot_id, user_id, state) SELECT ?, ?, user_id, 'building' FROM backup_repos WHERE id = ?",
            [$repo, self::S2, $repo],
        );
        $t = microtime(true);
        $d = $this->ls($user, $dev, $unlock, self::S2, '/C/Users');
        $elapsed = microtime(true) - $t;
        self::assertFalse($d['cached']);
        self::assertGreaterThanOrEqual(0.4, $elapsed);
        self::assertLessThan(3.0, $elapsed);
        self::assertSame(['Bilder', 'Leer', 'link', 'notiz.txt'], array_column($d['entries'], 'name'));
        // Aufbau läuft schon länger als die Wartezeit: gar nicht mehr warten
        $t = microtime(true);
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);
        self::assertLessThan(0.4, microtime(true) - $t);

        // Job wartet in der Queue (Worker beschäftigt): höchstens bis QUEUE_GRACE / Wartezeit, Aufbau läuft danach im Hintergrund
        $this->db->exec('DELETE FROM backup_tree_cache');
        $t = microtime(true);
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);
        self::assertLessThan(3.0, microtime(true) - $t);
        self::assertSame('queued', $this->db->value('SELECT state FROM backup_tree_cache'));
        // gleichzeitiger Aufbau für dasselbe Repository: Sperre → später erneut
        $other = new Database(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD']);
        $other->value('SELECT pg_advisory_lock(?::int, hashtext(?))', [SnapshotTreeCache::LOCK_CLASS, $repo]);
        try {
            $this->c->get(BackupTreeCacheHandler::class)->handle(['repoId' => $repo, 'snapshotId' => self::S2]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        $other->value('SELECT pg_advisory_unlock(?::int, hashtext(?))', [SnapshotTreeCache::LOCK_CLASS, $repo]);
        self::assertSame(0, $this->lsCalls($repo, true));
        $this->runJobs(['backup.tree_cache']);
        self::assertTrue($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);

        // Aufbau fehlgeschlagen (restic-Fehler): eine Stunde lang direkt, ohne neuen Aufbau
        $this->db->exec('DELETE FROM backup_tree_cache');
        $state = $this->fakeState($repo);
        $state['fail'] = ['ls' => [1, 'Fatal: Pfad /C/Users/geheim nicht lesbar']];
        $this->writeFakeState($repo, $state);
        $this->ls2xFails($user, $dev, $unlock);
        self::assertSame('failed', $this->db->value('SELECT state FROM backup_tree_cache'));
        unset($state['fail']);
        $this->writeFakeState($repo, $state);
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.tree_cache' AND state = 'queued'"));
    }

    /** @param array<string, string> $unlock */
    private function ls2xFails(string $user, string $dev, array $unlock): void
    {
        // direktes ls scheitert mit (restic-)Fehler → 500; der Aufbau ist trotzdem eingeplant
        $res = $this->request('GET', "/devices/$dev/snapshots/" . self::S2 . '/ls?path=/C', null, $unlock, $user);
        self::assertSame(500, $res->getStatusCode());
        self::assertStringNotContainsString('geheim', (string) $res->getBody());
        self::assertSame(['backup.tree_cache'], $this->runJobs(['backup.tree_cache']));
    }

    public function testEntryLimitAndShortIdWithoutDb(): void
    {
        $this->useCache(maxEntries: 10);
        ['user' => $user, 'agent' => $agent, 'repo' => $repo, 'unlock' => $unlock] = $this->setupRepo();
        $dev = $agent['device'];
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);
        $this->runJobs(['backup.tree_cache']);
        self::assertSame('too_large', $this->db->value('SELECT state FROM backup_tree_cache'));
        self::assertSame([], $this->cacheFiles());
        // weiter direkt, ohne neuen Aufbau
        self::assertFalse($this->ls($user, $dev, $unlock, self::S2, '/C')['cached']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.tree_cache' AND state = 'queued'"));

        // Snapshot (noch) nicht in backup_snapshots: Kurzform/volle ID gehen direkt an restic, kein Eintrag
        $this->db->exec('DELETE FROM backup_tree_cache');
        $this->db->exec('DELETE FROM backup_snapshots WHERE snapshot_id = ?', [self::S1]);
        self::assertFalse($this->ls($user, $dev, $unlock, '11111111', '/C')['cached']);
        self::assertFalse($this->ls($user, $dev, $unlock, self::S1, '/C')['cached']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_tree_cache'));
        self::assertContains(['ls', '--no-lock', '11111111', '/C', '--json'], array_column($this->fakeCalls($repo), 'args'));
        // mehrdeutige Kurzform (Präfix zweier Snapshots) → kein Zwischenspeicher
        self::assertNull($this->c->get(SnapshotTreeCache::class)->reader(1, ['id' => $repo, 'password_version' => 0], '2222'));
    }

    public function testDisabledWithZeroLimit(): void
    {
        $this->useCache(0);
        ['user' => $user, 'agent' => $agent, 'unlock' => $unlock] = $this->setupRepo();
        self::assertFalse($this->ls($user, $agent['device'], $unlock, self::S2, '/C')['cached']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM backup_tree_cache'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.tree_cache'"));
    }
}
