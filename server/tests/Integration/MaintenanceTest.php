<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Config\Config;
use Polder\Jobs\RetryLater;
use Polder\Maintenance\MaintenanceCleanupHandler;
use Polder\Maintenance\MonitorCheckHandler;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StorageScrubHandler;
use Polder\Tests\Http\HttpTestCase;

final class MaintenanceTest extends HttpTestCase
{
    public function testCleanupRemovesExpiredUploadsOrphansAndOldSessions(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $spool = $this->c->get(Spool::class);

        $content = random_bytes(500);
        $uploadId = $this->json($this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => 500, 'source' => ['originalFilename' => 'a.jpg'],
        ], [], $token))['uploadId'];
        $part = $spool->path('uploads', "$uploadId.part");
        $this->db->exec("UPDATE uploads SET expires_at = now() - interval '1 minute'");

        $media = $this->uploadViaApi($token, random_bytes(600), 'keep.jpg');
        $keepObject = (string) $this->db->value('SELECT b.spool_path FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$media]);
        $orphan = $spool->path('objects', '11111111-2222-4333-8444-555555555555');
        file_put_contents($orphan, 'x');
        $orphanPreview = $spool->path('previews', '11111111-2222-4333-8444-555555555555.thumb');
        file_put_contents($orphanPreview, 'x');
        $tmp = $spool->path('tmp', 'alt');
        file_put_contents($tmp, 'x');

        $old = $this->login($uid, 'Alt');
        $this->db->exec("UPDATE sessions SET revoked_at = now() - interval '31 days' WHERE device_name = 'Alt'");
        $this->db->exec("INSERT INTO jobs (queue, type, state, finished_at) VALUES ('media', 'x', 'done', now() - interval '20 days')");

        // mit Altersgrenze 0: alles Verwaiste ist „alt genug“
        $this->c->get(MaintenanceCleanupHandler::class)->handle(['orphan_age' => 0]);

        self::assertFileDoesNotExist($part);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM uploads WHERE id = ?', [$uploadId]));
        self::assertFileExists($keepObject);
        self::assertFileDoesNotExist($orphan);
        self::assertFileDoesNotExist($orphanPreview);
        self::assertFileDoesNotExist($tmp);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM sessions'));
        self::assertSame(401, $this->request('GET', '/me', null, [], $old)->getStatusCode());
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'x'"));
        self::assertGreaterThan(0, (int) $this->db->value('SELECT count(*) FROM changes'));

        // Standard-Altersgrenze (1 Tag): frische Waisen bleiben
        file_put_contents($orphan, 'x');
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertFileExists($orphan);
    }

    public function testMonitorRaisesDedupedAlerts(): void
    {
        $uid = $this->createUser();
        // Spool unter Schwellen: Spool mit 101 % Mindestplatz, Config ebenso
        $env = POLDER_TEST_ENV;
        $env['SPOOL_MIN_FREE_PERCENT'] = '101';
        $env['SPOOL_WARN_FREE_PERCENT'] = '101';
        $this->c->set(Config::class, Config::fromArray($env));
        $this->c->set(Spool::class, new Spool(POLDER_TEST_TMP . '/spool', 101, 101));

        // Box seit 10 Minuten weg (Watchdog-Datei)
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down ' . (time() - 600) . " 5\n");
        // fehlerhafter Blob, fehlgeschlagener Job, alter Spool-Rückstau
        $this->db->exec("INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, created_at)
            VALUES ('aaaaaaaa-0000-4000-8000-000000000001', ?, 'data/aa/aaaaaaaa000040008000000000000001', 'original', 10, 'failed', now()),
                   ('aaaaaaaa-0000-4000-8000-000000000002', ?, 'data/aa/aaaaaaaa000040008000000000000002', 'original', 10, 'spooled', now() - interval '3 hours')",
            [$uid, $uid]);
        $this->db->exec("INSERT INTO jobs (queue, type, state, finished_at, last_error) VALUES ('media', 'media.extract', 'failed', now(), 'kaputt')");

        $this->c->get(MonitorCheckHandler::class)->handle([]);
        $titles = $this->notifier->titles();
        sort($titles);
        self::assertSame(['Backup backlog', 'Defective files', 'Jobs failed', 'Spool almost full', 'Storage box unreachable'], $titles);
        $byTitle = array_column($this->notifier->sent, null, 'title');
        self::assertSame('storage-down', $byTitle['Storage box unreachable']['dedupe']);
        self::assertSame('critical', $byTitle['Spool almost full']['level']);

        // nächster Lauf: fehlgeschlagener Job ist nicht „neu“
        $this->notifier->sent = [];
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        self::assertNotContains('Jobs failed', $this->notifier->titles());
    }

    public function testMonitorStorageDownOnlyAfterFiveMinutes(): void
    {
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down ' . (time() - 60) . " 1\n");
        $this->c->get(MonitorCheckHandler::class)->handle([]);
        self::assertNotContains('Storage box unreachable', $this->notifier->titles());
    }

    public function testScrubDetectsCorruptionAndAlerts(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $a = $this->uploadViaApi($token, random_bytes(5000), 'a.jpg');
        $this->uploadViaApi($token, random_bytes(5001), 'b.jpg');
        $this->runJobs(['storage.store']);
        $box = $this->c->get(StorageBox::class);
        $blobA = $this->db->one('SELECT b.* FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$a]);
        $path = $box->pathFor($blobA['storage_key']);
        $data = (string) file_get_contents($path);
        $data[strlen($data) - 20] = chr(ord($data[strlen($data) - 20]) ^ 0xFF);
        file_put_contents($path, $data);
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');

        $this->c->get(StorageScrubHandler::class)->handle([]);
        self::assertSame('failed', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobA['id']]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'verified' AND last_scrubbed_at IS NOT NULL"));
        self::assertSame(['Integrity check failed'], $this->notifier->titles());
        self::assertStringContainsString('snapshot', $this->notifier->sent[0]['body']);
        $m = $this->json($this->request('GET', "/media/$a", null, [], $token));
        self::assertSame('failed', $m['backupState']);

        // Box weg → später erneut
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        $this->expectException(RetryLater::class);
        $this->c->get(StorageScrubHandler::class)->handle([]);
    }
}
