<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupPruneHandler;
use Polder\Backup\BackupScheduleHandler;
use Polder\Backup\ResticException;
use Polder\Backup\ResticRunner;
use Polder\Jobs\StopSignal;
use Polder\Notify\Notifier;

/** backup.*-Jobs und Wiederherstellung im Web mit Fake-restic. */
final class BackupJobsTest extends BackupTestCase
{
    private const S1 = '1111111111111111111111111111111111111111111111111111111111111111';
    private const S2 = '2222222222222222222222222222222222222222222222222222222222222222';

    /** @return array{user: string, agent: array{device: string, token: string}, repo: string} */
    private function setupRepo(): array
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $agent = $this->pairAgent($user);
        $repo = $this->createRepo($agent['token'], [
            'snapshots' => [self::snapshotJson(self::S1, '2026-10-01T10:00:00.5Z'), self::snapshotJson(self::S2, '2026-10-02T10:00:00Z')],
            'total_size' => 123456789,
            'files' => [
                '/C' => ['type' => 'dir'],
                '/C/Users' => ['type' => 'dir'],
                '/C/Users/notiz.txt' => ['type' => 'file', 'size' => 5, 'content' => 'Hallo'],
                '/C/Users/Bilder' => ['type' => 'dir'],
                '/C/Users/Bilder/a.jpg' => ['type' => 'file', 'size' => 3, 'content' => 'jpg'],
                '/C/Users/link' => ['type' => 'symlink'],
            ],
        ]);
        return ['user' => $user, 'agent' => $agent, 'repo' => $repo];
    }

    public function testRefreshAndSnapshots(): void
    {
        ['user' => $user, 'agent' => $agent, 'repo' => $repo] = $this->setupRepo();
        self::assertContains('backup.refresh', $this->runJobs(['backup.refresh']));
        self::assertSame(['snapshot_count' => 2, 'size_bytes' => 123456789], $this->db->one('SELECT snapshot_count, size_bytes FROM backup_repos'));
        $d = $this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $user));
        self::assertSame(2, $d['backup']['snapshotCount']);
        self::assertSame('2026-10-02T10:00:00Z', $d['backup']['lastSuccessAt']);
        self::assertSame('2026-10-03T10:00:00Z', $d['backup']['nextDueAt']);

        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user))['unlockToken']];
        $snaps = $this->json($this->request('GET', '/devices/' . $agent['device'] . '/snapshots', null, $unlock, $user))['snapshots'];
        self::assertSame([self::S2, self::S1], array_column($snaps, 'id'));
        self::assertSame('22222222', $snaps[0]['shortId']);
        self::assertSame(['C:\\Users'], $snaps[0]['paths']);
        self::assertSame(['polder'], $snaps[0]['tags']);
        self::assertSame(['filesNew' => 3, 'filesChanged' => 1, 'dataAdded' => 1234, 'totalFilesProcessed' => 10, 'totalBytesProcessed' => 99999], $snaps[0]['summary']);

        // Snapshot fällt weg (prune) → Spiegel folgt
        $state = $this->fakeState($repo);
        array_shift($state['snapshots']);
        $this->writeFakeState($repo, $state);
        $this->repos()->enqueueRefresh($repo);
        $this->runJobs(['backup.refresh']);
        self::assertSame([self::S2], array_column($this->db->all('SELECT snapshot_id FROM backup_snapshots'), 'snapshot_id'));

        // falsches Passwort → Fehler am Repository, kein Wiederholen
        $state['keys'] = [['id' => str_repeat('9', 64), 'password' => 'anderes-passwort']];
        $this->writeFakeState($repo, $state);
        $this->repos()->enqueueRefresh($repo);
        self::assertSame(['backup.refresh'], $this->runJobs(['backup.refresh']));
        self::assertStringContainsString('wrong password', (string) $this->db->value('SELECT last_error FROM backup_repos'));
        foreach ($this->fakeCalls($repo) as $call) {
            self::assertFalse($call['passwordInArgs']);
        }
    }

    public function testLsAndDownload(): void
    {
        ['user' => $user, 'agent' => $agent, 'repo' => $repo] = $this->setupRepo();
        $this->runJobs(['backup.refresh']);
        $id = $agent['device'];
        $unlock = ['X-Backup-Unlock' => $this->json($this->request('POST', '/backup/unlock', ['password' => 'geheim-geheim-123'], [], $user))['unlockToken']];

        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/C/Users", null, [], $user), 403, 'backup_locked');
        $res = $this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/C//Users/", null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $ls = $this->json($res);
        self::assertSame('/C/Users', $ls['path']);
        self::assertSame(['Bilder', 'link', 'notiz.txt'], array_column($ls['entries'], 'name'));
        self::assertSame(['dir', 'symlink', 'file'], array_column($ls['entries'], 'type'));
        self::assertSame(5, $ls['entries'][2]['size']);
        self::assertNull($ls['entries'][0]['size']);
        self::assertSame('/C/Users/notiz.txt', $ls['entries'][2]['path']);
        self::assertSame('2026-10-01T08:00:00Z', $ls['entries'][2]['mtime']);
        self::assertSame(['C'], array_column($this->json($this->request('GET', "/devices/$id/snapshots/" . self::S2 . '/ls', null, $unlock, $user))['entries'], 'name'));
        self::assertContains(['ls', '--no-lock', self::S2, '/C/Users', '--json'], array_column($this->fakeCalls($repo), 'args'), 'Kurzform zur vollen ID ergänzt');

        // Pfadprüfung, unbekannte Snapshots und Pfade
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/C/../etc", null, $unlock, $user), 400, 'bad_request');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=relativ", null, $unlock, $user), 400, 'bad_request');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/zzzz/ls?path=/", null, $unlock, $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/deadbeef/ls?path=/", null, $unlock, $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/C/Users/notiz.txt", null, $unlock, $user), 404, 'not_found');
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/gibtsnicht", null, $unlock, $user), 404, 'not_found');

        // Datei
        $res = $this->request('GET', "/devices/$id/snapshots/22222222/download?path=/C/Users/notiz.txt", null, $unlock, $user);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Hallo', (string) $res->getBody());
        self::assertSame('5', $res->getHeaderLine('Content-Length'));
        self::assertSame("attachment; filename*=UTF-8''notiz.txt", $res->getHeaderLine('Content-Disposition'));
        // Ordner als ZIP
        $res = $this->request('GET', "/devices/$id/snapshots/22222222/download?path=/C/Users/Bilder", null, $unlock, $user);
        self::assertSame('application/zip', $res->getHeaderLine('Content-Type'));
        self::assertSame("attachment; filename*=UTF-8''Bilder.zip", $res->getHeaderLine('Content-Disposition'));
        self::assertSame('PK-ZIP:/C/Users/Bilder', (string) $res->getBody());
        self::assertContains(['dump', '--no-lock', '--archive', 'zip', self::S2, '/C/Users/Bilder'], array_column($this->fakeCalls($repo), 'args'));
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/download?path=/nix", null, $unlock, $user), 404, 'not_found');

        // Box weg → 503
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down 1 3\n");
        $this->assertError($this->request('GET', "/devices/$id/snapshots/22222222/ls?path=/", null, $unlock, $user), 503, 'storage_unavailable');
    }

    public function testPruneUsesRetentionAndWaitsForLocks(): void
    {
        ['user' => $user, 'agent' => $agent, 'repo' => $repo] = $this->setupRepo();
        $s = $this->json($this->request('GET', '/devices/' . $agent['device'], null, [], $user))['settings'];
        $s['retention'] = ['keepWithinDays' => 10, 'dailyDays' => 60, 'weeklyDays' => 0, 'monthlyDays' => 1000];
        // kürzere Aufbewahrung: nur mit Freischaltung (Backup-Passwort)
        self::assertSame(200, $this->request('PATCH', '/devices/' . $agent['device'], ['settings' => $s], $this->unlockHeaders($user), $user)->getStatusCode());
        self::assertSame(
            ['forget', '--group-by', 'paths', '--keep-within', '10d', '--keep-within-daily', '60d', '--keep-within-monthly', '1000d', '--prune', '--max-unused', '5%'],
            BackupPruneHandler::forgetArgs($s['retention']),
        );

        // gesperrt (Backup läuft) → später erneut
        $state = $this->fakeState($repo);
        $state['locks'] = ['a' . str_repeat('0', 63) => gmdate('Y-m-d\TH:i:s\Z')];
        $this->writeFakeState($repo, $state);
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo], 'backup.prune:' . $repo);
        self::assertSame(['backup.prune:retry'], $this->runJobs(['backup.prune']));
        self::assertNull($this->db->value('SELECT last_prune_at FROM backup_repos'));

        $state['locks'] = [];
        $this->writeFakeState($repo, $state);
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'backup.prune'");
        self::assertSame(['backup.prune'], $this->runJobs(['backup.prune']));
        self::assertNotNull($this->db->value('SELECT last_prune_at FROM backup_repos'));
        self::assertSame(BackupPruneHandler::forgetArgs($s['retention']), $this->fakeState($repo)['ran'][0]);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'backup.refresh' AND state = 'queued'"), 'refresh nach prune eingeplant');

        // Fehler → kritische Meldung
        $state['fail'] = ['forget' => [1, 'Fatal: repository contains errors']];
        $this->writeFakeState($repo, $state);
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo], 'backup.prune:' . $repo);
        $this->runJobs(['backup.prune']);
        self::assertSame(Notifier::CRITICAL, $this->notifier->sent[0]['level']);
        self::assertSame('Backup-Aufräumen fehlgeschlagen', $this->notifier->sent[0]['title']);
    }

    public function testCheckReportsErrors(): void
    {
        ['repo' => $repo] = $this->setupRepo();
        $q = $this->c->get(\Polder\Jobs\JobQueue::class);
        $q->enqueue('backup', 'backup.check', ['repoId' => $repo], 'backup.check:' . $repo);
        $this->runJobs(['backup.check']);
        self::assertSame([['check', '--read-data-subset=2%']], $this->fakeState($repo)['ran']);
        self::assertNotNull($this->db->value('SELECT last_check_at FROM backup_repos'));
        self::assertSame([], $this->notifier->sent);

        $state = $this->fakeState($repo);
        $state['fail'] = ['check' => [1, 'Fatal: repository contains errors']];
        $this->writeFakeState($repo, $state);
        $q->enqueue('backup', 'backup.check', ['repoId' => $repo], 'backup.check:' . $repo);
        $this->runJobs(['backup.check']);
        self::assertSame(['Backup check failed'], $this->notifier->titles());
        self::assertSame(Notifier::CRITICAL, $this->notifier->sent[0]['level']);
        self::assertStringContainsString('repository contains errors', (string) $this->db->value('SELECT last_error FROM backup_repos'));
    }

    public function testSchedulePlansStaggeredNightlyJobs(): void
    {
        ['repo' => $repo] = $this->setupRepo();
        $this->db->exec("DELETE FROM jobs");
        $handler = $this->c->get(BackupScheduleHandler::class);
        $slot = BackupScheduleHandler::slotHour($repo);
        $day = time() - time() % 86400;
        $outside = $day + (($slot + 6) % 24) * 3600;
        $inSlot = $day + $slot * 3600;
        $this->db->exec("UPDATE backup_repos SET initialized_at = now() - interval '30 days'");

        // außerhalb des Zeitfensters (vor 25 h geprunt, vor 8 Tagen geprüft): nur refresh
        $this->db->exec('UPDATE backup_repos SET last_prune_at = to_timestamp(?), last_check_at = to_timestamp(?)', [$outside - 25 * 3600, $outside - 8 * 86400]);
        $handler->handle(['now' => $outside]);
        self::assertSame(['backup.refresh'], array_column($this->db->all('SELECT type FROM jobs ORDER BY id'), 'type'));
        // im Zeitfenster: prune und check (gestaffelt verzögert)
        $this->db->exec('UPDATE backup_repos SET last_prune_at = to_timestamp(?), last_check_at = to_timestamp(?)', [$inSlot - 25 * 3600, $inSlot - 8 * 86400]);
        $handler->handle(['now' => $inSlot]);
        $types = array_column($this->db->all("SELECT type FROM jobs WHERE state = 'queued' ORDER BY id"), 'type');
        self::assertSame(['backup.refresh', 'backup.prune', 'backup.check'], $types);
        self::assertSame('backup', $this->db->value("SELECT DISTINCT queue FROM jobs"));
        // verpasster Termin (seit über 48 h nicht geprunt) wird auch außerhalb des Fensters nachgeholt
        $this->db->exec('DELETE FROM jobs');
        $this->db->exec('UPDATE backup_repos SET last_prune_at = to_timestamp(?)', [$outside - 50 * 3600]);
        $handler->handle(['now' => $outside]);
        self::assertSame(['backup.refresh', 'backup.prune'], array_column($this->db->all('SELECT type FROM jobs ORDER BY id'), 'type'));
        // gerade geprunt/geprüft → nichts Neues
        $this->db->exec("DELETE FROM jobs");
        $this->db->exec('UPDATE backup_repos SET last_prune_at = to_timestamp(?), last_check_at = to_timestamp(?)', [$inSlot - 3600, $inSlot - 3600]);
        $handler->handle(['now' => $inSlot]);
        self::assertSame(['backup.refresh'], array_column($this->db->all('SELECT type FROM jobs'), 'type'));
    }

    public function testRunnerTimeoutAndStop(): void
    {
        $script = POLDER_TEST_TMP . '/slow-restic';
        file_put_contents($script, "#!/bin/sh\necho start\nsleep 30\n");
        chmod($script, 0755);
        $runner = new ResticRunner($script, POLDER_TEST_TMP . '/restic-cache');
        $t = microtime(true);
        try {
            $runner->run('/tmp/repo', 'pw', ['snapshots'], 1);
            self::fail('Zeitlimit erwartet');
        } catch (ResticException $e) {
            self::assertSame(-1, $e->exitCode);
            self::assertStringContainsString('Zeitlimit', $e->getMessage());
        }
        self::assertLessThan(10, microtime(true) - $t);

        $stop = new StopSignal();
        $stop->request();
        try {
            (new ResticRunner($script, POLDER_TEST_TMP . '/restic-cache', null, $stop))->run('/tmp/repo', 'pw', ['check'], 60);
            self::fail('Abbruch erwartet');
        } catch (ResticException $e) {
            self::assertSame(130, $e->exitCode);
        }
        // Stream: Abbruch durch den Leser beendet den Prozess
        $gen = $runner->stream('/tmp/repo', 'pw', ['dump'], 60);
        self::assertSame("start\n", $gen->current());
        $t = microtime(true);
        unset($gen);
        self::assertLessThan(10, microtime(true) - $t);
    }

    private function repos(): \Polder\Backup\BackupRepos
    {
        return $this->c->get(\Polder\Backup\BackupRepos::class);
    }
}
