<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Crypto\KeyRing;
use Polder\Import\ImportInterrupted;
use Polder\Jobs\JobQueue;
use Polder\Media\OriginalReader;
use Polder\Storage\DirectDiscardHandler;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Psr\Log\LoggerInterface;

/**
 * Takeout-/Drive-Import sehr großer Einträge im Direktmodus (Schwelle 1 MiB, Segmente 1 MiB): Der Eintrag wird beim
 * Lesen aus dem ZIP verschlüsselt direkt auf die Box geschrieben, nie als Ganzes in den Spool.
 */
final class DirectImportTest extends ImportTestCase
{
    private const MIB = 1048576;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c->set(DirectStore::class, new DirectStore(
            $this->db,
            $this->c->get(StoragePool::class),
            $this->c->get(KeyRing::class),
            $this->c->get(Spool::class),
            $this->c->get(JobQueue::class),
            $this->c->get(LoggerInterface::class),
            self::MIB,
            0,
        ));
        // Direktmodus schreibt nur, wenn der Watchdog die Box als gesund meldet
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'ok ' . time() . "\n");
    }

    private function discardAll(): void
    {
        $jobs = $this->c->get(JobQueue::class);
        $h = $this->c->get(DirectDiscardHandler::class);
        $this->db->exec("UPDATE jobs SET queue = 'maintenance' WHERE type = 'storage.direct_discard' AND state = 'queued'");
        while (($job = $jobs->reserve('maintenance', 't')) !== null) {
            if ($job['type'] === 'storage.direct_discard') {
                $h->handle($job['payload']);
            }
            $jobs->complete($job['id']);
        }
    }

    public function testLargeTakeoutAndDriveEntriesGoDirectToTheBox(): void
    {
        $user = $this->createUser();
        $video = random_bytes(3 * self::MIB + 4321);
        $doc = random_bytes(2 * self::MIB + 5);
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', [
            'Takeout/Google Fotos/Fotos von 2020/VID_1.mp4' => $video,
            'Takeout/Google Fotos/Fotos von 2020/VID_1.mp4.json' => TakeoutFixture::json('VID_1.mp4', 1_580_000_000),
            // gleicher Inhalt in einem Album: Duplikat, die zweite Übertragung wird wieder gelöscht
            'Takeout/Google Fotos/Urlaub/VID_1.mp4' => $video,
            'Takeout/Google Fotos/Urlaub/metadata.json' => TakeoutFixture::albumMeta('Urlaub'),
            'Takeout/Google Fotos/Fotos von 2020/klein.jpg' => TakeoutFixture::jpeg(1),
            'Takeout/Drive/Belege/gross.bin' => $doc,
        ]);
        $this->importAll($user);

        $media = $this->mediaByName($user, 'VID_1.mp4');
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$media['original_blob_id']]);
        self::assertNotNull($blob);
        self::assertSame([0, null, 'stored'], [(int) $blob['segment_exp'], $blob['spool_path'], $blob['state']]);
        self::assertSame('2020-01-26 00:53:20+00', (string) $media['taken_at']);
        $small = $this->db->one('SELECT b.* FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$this->mediaByName($user, 'klein.jpg')['id']]);
        self::assertNotNull($small);
        self::assertNull($small['segment_exp'], 'kleine Einträge wie bisher über den Spool');
        $file = $this->db->one("SELECT b.* FROM blobs b JOIN file_versions v ON v.blob_id = b.id JOIN file_nodes n ON n.id = v.node_id WHERE n.name = 'gross.bin'");
        self::assertNotNull($file);
        self::assertSame(['file', 0], [$file['kind'], (int) $file['segment_exp']]);
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/tmp/*') ?: [], 'nichts im Spool liegen geblieben');

        // Duplikat: dessen Segmente werden wieder entfernt; übrig bleiben nur die beiden übernommenen Blobs
        $this->discardAll();
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM direct_uploads'));
        $box = $this->c->get(StorageBox::class);
        $segments = glob($box->root() . '/data/*/*.s*') ?: [];
        self::assertCount(4 + 3, $segments, '4 Segmente Video + 3 Segmente Datei');

        $this->storeAll();
        foreach ([$blob['id'], $file['id']] as $id) {
            self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$id]));
        }
        $read = $this->c->get(OriginalReader::class)->open(['original_blob_id' => $blob['id']]);
        self::assertSame($video, implode('', iterator_to_array($read(0, strlen($video) - 1), false)));
        $read = $this->c->get(OriginalReader::class)->open(['original_blob_id' => $file['id']]);
        self::assertSame($doc, implode('', iterator_to_array($read(0, strlen($doc) - 1), false)));
    }

    public function testImportPausesWhileTheBoxIsGone(): void
    {
        $user = $this->createUser();
        TakeoutFixture::zip($this->dir . '/takeout-001.zip', [
            'Takeout/Google Fotos/Fotos von 2020/VID_1.mp4' => random_bytes(2 * self::MIB),
            'Takeout/Google Fotos/Fotos von 2020/VID_1.mp4.json' => TakeoutFixture::json('VID_1.mp4', 1_580_000_000),
        ]);
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down\n");
        try {
            $this->importAll($user);
            self::fail('Import muss anhalten');
        } catch (ImportInterrupted $e) {
            self::assertStringContainsString('Storage Box', $e->getMessage());
        } finally {
            @unlink(POLDER_TEST_TMP . '/storage.state');
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM import_entries WHERE state = 'error'"));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM direct_uploads WHERE state = 'open'"));
    }
}
