<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Jobs\WorkerRunner;
use Polder\Media\IngestService;
use Polder\Media\MediaExtractHandler;
use Polder\Storage\KeyRotator;
use Polder\Storage\StorageBox;
use Polder\Tests\Http\HttpTestCase;
use Psr\Log\NullLogger;

/**
 * Review-Befunde „niedrig“: Worker-Freigabe, Alarmtexte ohne Inhalte, KEK-Version aus dem Kopf,
 * storage:status, Metadaten-Job bei fehlender Quelle.
 */
final class LowFindingsTest extends HttpTestCase
{
    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function cli(array $argv): array
    {
        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(array_merge(['polder'], $argv), new Output($mem, $mem));
        rewind($mem);
        return [$code, (string) stream_get_contents($mem)];
    }

    public function testWorkerStartReleasesOnlyJobsOfDeadProcesses(): void
    {
        $queue = $this->c->get(JobQueue::class);
        $alive = $queue->enqueue('storage', 'storage.store', ['blob_id' => 'a'], null);
        $dead = $queue->enqueue('storage', 'storage.store', ['blob_id' => 'b'], null);
        $otherHost = $queue->enqueue('storage', 'storage.store', ['blob_id' => 'c'], null);
        $livePid = posix_getppid(); // läuft sicher
        $deadPid = 4194999;          // über pid_max → existiert nicht
        $this->db->exec("UPDATE jobs SET state = 'running', locked_by = ? WHERE id = ?", ["storage@host1:$livePid", $alive]);
        $this->db->exec("UPDATE jobs SET state = 'running', locked_by = ? WHERE id = ?", ["storage@host1:$deadPid", $dead]);
        $this->db->exec("UPDATE jobs SET state = 'running', locked_by = ? WHERE id = ?", ["storage@host2:$deadPid", $otherHost]);

        self::assertSame(1, $queue->releaseOwn('storage@host1:'));
        self::assertSame('running', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$alive]));
        self::assertSame('queued', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$dead]));
        self::assertSame('running', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$otherHost]));
    }

    public function testFinalJobFailureAlertContainsNoFileNames(): void
    {
        $handler = new class implements JobHandler {
            public function handle(array $payload): void
            {
                throw new \RuntimeException('exiftool: /var/spool/polder/tmp/Urlaub_Lisa_nackt.jpg kaputt');
            }
        };
        $this->c->set(get_class($handler), $handler);
        $id = $this->c->get(JobQueue::class)->enqueue('media', 'test.fail', [], null, 0, 100, 1);
        $runner = new WorkerRunner($this->db, $this->c->get(JobQueue::class), $this->c, new NullLogger(), $this->notifier, ['test.fail' => get_class($handler)]);
        $runner->run('media', 1, WorkerRunner::MAX_MEMORY_MB, 0);

        self::assertSame('failed', $this->db->value('SELECT state FROM jobs WHERE id = ?', [$id]));
        self::assertStringContainsString('Urlaub_Lisa', (string) $this->db->value('SELECT last_error FROM jobs WHERE id = ?', [$id]));
        self::assertCount(1, $this->notifier->sent);
        $body = $this->notifier->sent[0]['body'];
        self::assertStringNotContainsString('Urlaub_Lisa', $body);
        self::assertStringNotContainsString('/var/spool', $body);
        self::assertStringContainsString('test.fail', $body);
        self::assertStringContainsString("#$id", $body);
        self::assertStringContainsString('RuntimeException', $body);
    }

    public function testKeyRotationRecordsHeaderVersionAndStatusShowsOldVersionsAndFailedBlobs(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $this->uploadViaApi($token, random_bytes(3000), 'a.jpg');
        $this->uploadViaApi($token, random_bytes(3001), 'b.jpg');
        $this->runJobs(['storage.store']);

        [, $out] = $this->cli(['storage:status']);
        self::assertStringContainsString('no files with an older version', $out);

        if (!is_file(POLDER_TEST_TMP . '/keys/kek-2')) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        $this->c->get(KeyRotator::class)->rotate(2);
        $box = $this->c->get(StorageBox::class);
        foreach ($this->db->all('SELECT storage_key, kek_version FROM blobs') as $b) {
            self::assertSame(LmcFormat::kekVersion($box->pathFor($b['storage_key'])), $b['kek_version']);
        }
        // aktuelle Version ist weiterhin 1 → zwei Dateien mit „anderer“ Version; eine Datei defekt
        $this->db->exec("UPDATE blobs SET kek_version = 1 WHERE id = (SELECT min(id::text)::uuid FROM blobs)");
        $failedId = (string) $this->db->value("UPDATE blobs SET state = 'failed', last_error = 'Chunk 0 beschädigt oder manipuliert'
            WHERE id = (SELECT max(id::text)::uuid FROM blobs) RETURNING id");

        [$code, $out] = $this->cli(['storage:status']);
        self::assertSame(1, $code);
        self::assertStringContainsString('current v1', $out);
        self::assertStringContainsString('v2: 1', $out);
        self::assertStringContainsString('1 file(s) still with an older version', $out);
        self::assertStringContainsString($failedId, $out);
        self::assertStringContainsString('Chunk 0 beschädigt', $out);
    }

    public function testMetadataJobRetriesWhenSourceIsMissingInsteadOfGivingUp(): void
    {
        $uid = $this->createUser();
        [$path, $sha] = $this->spoolFile(2000);
        $r = $this->c->get(IngestService::class)->ingest($uid, $path, $sha, ['taken_at' => '2024-05-01T08:00:00Z'], ['original_filename' => 'a.jpg']);
        // Spool-Datei weg, auf der Box (noch) nichts – z. B. Box hängt bzw. Datei erst nach Wiederherstellung da
        unlink((string) $this->db->value('SELECT b.spool_path FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$r['media_id']]));
        try {
            $this->c->get(MediaExtractHandler::class)->handle(['media_id' => $r['media_id']]);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        self::assertFalse($this->db->one('SELECT metadata_extracted FROM media WHERE id = ?', [$r['media_id']])['metadata_extracted'] ?? null);

        // Inhaltlicher Fehler (Datei ist kein Bild): einmal versuchen, dann als erledigt markieren
        [$path2, $sha2] = $this->spoolFile(2000, 'kaputt');
        $r2 = $this->c->get(IngestService::class)->ingest($uid, $path2, $sha2, ['taken_at' => '2024-05-01T08:00:00Z'], ['original_filename' => 'b.jpg']);
        $this->c->get(MediaExtractHandler::class)->handle(['media_id' => $r2['media_id']]);
        self::assertTrue($this->db->one('SELECT metadata_extracted FROM media WHERE id = ?', [$r2['media_id']])['metadata_extracted'] ?? null);
    }
}
