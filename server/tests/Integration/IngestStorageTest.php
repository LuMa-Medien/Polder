<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Media\IngestService;
use Polder\Storage\StorageBox;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\TestCase;

final class IngestStorageTest extends TestCase
{
    public function testIngestStoreVerifyAndDedupe(): void
    {
        $user = $this->createUser();
        [$path, $sha] = $this->spoolFile();
        $ingest = $this->c->get(IngestService::class);
        $r = $ingest->ingest($user, $path, $sha, ['taken_at' => '2024-05-01T10:00:00+02:00', 'taken_at_offset_min' => 120],
            ['origin' => 'device', 'original_filename' => 'IMG_1.jpg', 'relative_path' => 'DCIM/Camera/']);
        self::assertTrue($r['created']);
        self::assertFileDoesNotExist($path);

        // gleiche Datei aus WhatsApp-Ordner → kein neues Medium, zweite Herkunft
        [$path2] = $this->spoolFile(10, 'dup');
        file_put_contents($path2, ''); // Inhalt egal, Hash zählt
        $r2 = $ingest->ingest($user, $path2, $sha, ['taken_at' => '2024-05-01T10:00:00Z'],
            ['origin' => 'device', 'original_filename' => 'IMG-WA0001.jpg', 'relative_path' => 'Android/media/com.whatsapp/WhatsApp/Media/WhatsApp Images/']);
        self::assertFalse($r2['created']);
        self::assertSame($r['media_id'], $r2['media_id']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM media_sources WHERE media_id = ?', [$r['media_id']]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media_sources WHERE media_id = ? AND is_primary', [$r['media_id']]));

        $job = $this->c->get(JobQueue::class)->reserve('storage', 'test');
        self::assertSame('storage.store', $job['type']);
        $this->c->get(StoreBlobHandler::class)->handle($job['payload']);

        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$job['payload']['blob_id']]);
        self::assertSame('verified', $blob['state']);
        self::assertNull($blob['spool_path']);
        $boxPath = $this->c->get(StorageBox::class)->pathFor($blob['storage_key']);
        $reader = new LmcReader($boxPath, $this->c->get(KeyRing::class));
        self::assertSame($sha, $reader->verifyAll());
        self::assertSame($r['media_id'], $reader->meta()['media_id']);
        self::assertSame('IMG_1.jpg', $reader->meta()['sources'][0]['original_filename']);
        // Klartext darf nirgends auf der Box stehen
        self::assertStringNotContainsString('IMG_1.jpg', (string) file_get_contents($boxPath));
    }

    public function testStorageUnavailableKeepsSpool(): void
    {
        $user = $this->createUser();
        [$path, $sha] = $this->spoolFile(1000);
        $this->c->get(IngestService::class)->ingest($user, $path, $sha, [], ['original_filename' => 'a.jpg']);
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 0 3');
        $job = $this->c->get(JobQueue::class)->reserve('storage', 'test');
        try {
            $this->c->get(StoreBlobHandler::class)->handle($job['payload']);
            self::fail('RetryLater erwartet');
        } catch (RetryLater) {
        }
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$job['payload']['blob_id']]);
        self::assertSame('spooled', $blob['state']);
        self::assertFileExists($blob['spool_path']);
    }
}
