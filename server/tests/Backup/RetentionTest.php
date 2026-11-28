<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Backup\BackupPruneHandler;
use Polder\Jobs\JobQueue;

/**
 * Aufbewahrung („Versionen & Historie“) je Gerät: backup.prune nimmt für jedes Repository die aktuelle Einstellung
 * seines Geräts – auch nach dem Ersetzen des Geräts; eine Änderung gilt ab dem nächsten Lauf (Fake-restic).
 * Das Verhalten von restic selbst beim Verkürzen prüft RealResticTest.
 */
final class RetentionTest extends BackupTestCase
{
    /** @param array<string, int> $retention */
    private function setRetention(string $user, string $device, array $retention): void
    {
        $s = $this->json($this->request('GET', "/devices/$device", null, [], $user))['settings'];
        $s['retention'] = $retention;
        // Verkürzen verlangt die Freischaltung mit dem Backup-Passwort (DeviceApiTest::testShorterRetentionNeedsUnlock)
        $res = $this->request('PATCH', "/devices/$device", ['settings' => $s], $this->unlockHeaders($user), $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return list<list<string>> forget-Aufrufe des Repositories */
    private function forgets(string $repo): array
    {
        return array_values(array_filter($this->fakeState($repo)['ran'] ?? [], fn (array $a): bool => $a[0] === 'forget'));
    }

    private function prune(string ...$repos): void
    {
        foreach ($repos as $repo) {
            $this->c->get(JobQueue::class)->enqueue('backup', 'backup.prune', ['repoId' => $repo], 'backup.prune:' . $repo . microtime(true));
        }
        $this->runJobs(['backup.prune']);
    }

    public function testEachRepoUsesItsDevicesCurrentRetention(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $server = $this->pairAgent($user, 'Server', 'server');
        $pc = $this->pairAgent($user, 'PC');
        $repoServer = $this->createRepo($server['token']);
        $repoPc = $this->createRepo($pc['token']);
        $long = ['keepWithinDays' => 30, 'dailyDays' => 365, 'weeklyDays' => 730, 'monthlyDays' => 3650];
        $short = ['keepWithinDays' => 7, 'dailyDays' => 30, 'weeklyDays' => 0, 'monthlyDays' => 0];
        $this->setRetention($user, $server['device'], $long);
        $this->setRetention($user, $pc['device'], $short);

        $this->prune($repoServer, $repoPc);
        self::assertSame([BackupPruneHandler::forgetArgs($long)], $this->forgets($repoServer));
        self::assertSame([BackupPruneHandler::forgetArgs($short)], $this->forgets($repoPc));
        self::assertSame(['forget', '--group-by', 'paths', '--keep-within', '7d', '--keep-within-daily', '30d', '--prune', '--max-unused', '5%'], $this->forgets($repoPc)[0]);

        // verkürzt bzw. verlängert: gilt beim nächsten Lauf, ohne weiteren Schritt
        $this->setRetention($user, $server['device'], $short);
        $this->setRetention($user, $pc['device'], $long);
        $this->prune($repoServer, $repoPc);
        self::assertSame(BackupPruneHandler::forgetArgs($short), $this->forgets($repoServer)[1]);
        self::assertSame(BackupPruneHandler::forgetArgs($long), $this->forgets($repoPc)[1]);

        // neues Gerät übernimmt das Repository des PCs: Aufbewahrung wird übernommen und danach dort geändert
        $replacement = $this->pairAgent($user, 'Neuer PC', 'desktop', null, $pc['device']);
        self::assertSame($repoPc, $this->db->value('SELECT id FROM backup_repos WHERE device_id = ?', [$replacement['device']]));
        $this->prune($repoPc);
        self::assertSame(BackupPruneHandler::forgetArgs($long), $this->forgets($repoPc)[2]);
        $custom = ['keepWithinDays' => 1, 'dailyDays' => 0, 'weeklyDays' => 52 * 7, 'monthlyDays' => 0];
        $this->setRetention($user, $replacement['device'], $custom);
        $this->prune($repoPc);
        self::assertSame(['forget', '--group-by', 'paths', '--keep-within', '1d', '--keep-within-weekly', '364d', '--prune', '--max-unused', '5%'], $this->forgets($repoPc)[3]);
        self::assertCount(2, $this->forgets($repoServer), 'anderes Repository unberührt');
    }

    public function testDeviceAndOldestSnapshot(): void
    {
        $user = $this->login($this->createUser());
        $this->setBackupPassword($user);
        $pc = $this->pairAgent($user);
        $db = self::snapshotJson(str_repeat('d', 64), '2025-01-01T00:00:00Z');
        $db['tags'] = ['luma-db'];
        $this->createRepo($pc['token'], ['snapshots' => [
            $db,
            self::snapshotJson(str_repeat('b', 64), '2026-10-02T10:00:00Z'),
            self::snapshotJson(str_repeat('a', 64), '2026-09-01T10:00:00Z'),
        ]]);
        $this->runJobs(['backup.refresh']);
        $backup = $this->json($this->request('GET', '/devices/' . $pc['device'], null, [], $user))['backup'];
        // ältester Datei-Snapshot (Datenbank-Dumps zählen nicht)
        self::assertSame('2026-09-01T10:00:00Z', $backup['oldestSnapshotAt']);
        $listed = $this->json($this->request('GET', '/devices', null, [], $user))['devices'];
        self::assertSame('2026-09-01T10:00:00Z', array_column($listed, null, 'id')[$pc['device']]['backup']['oldestSnapshotAt']);
    }
}
