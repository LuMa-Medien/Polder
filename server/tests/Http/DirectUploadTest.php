<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Media\PlainFileProvider;
use Polder\Storage\DirectStore;
use Polder\Storage\KeyRotator;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Polder\Storage\StoreBlobHandler;
use Polder\Tests\Support\RecordingNotifier;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Direktmodus für sehr große Dateien (docs/KONZEPT.md Abschnitt 15) mit kleiner Schwelle (1 MiB) und kleinen
 * Segmenten (2 MiB): Upload ohne vollständige Spool-Kopie, Fortsetzen, falscher Hash, Box weg, Zurücklese-Prüfung,
 * Range über Segmentgrenzen, ZIP, Dateien, Workspace-Links, Medienwerkzeuge, alte Dateien.
 */
final class DirectUploadTest extends FilesTestCase
{
    private const MIB = 1048576;
    private const SEG = 2 * self::MIB;
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDirect(self::MIB, 1);
        $this->watchdog('ok ' . time());
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    private function useDirect(int $threshold, int $segmentExp): void
    {
        $this->c->set(DirectStore::class, new DirectStore(
            $this->db,
            $this->c->get(StoragePool::class),
            $this->c->get(KeyRing::class),
            $this->c->get(Spool::class),
            $this->c->get(JobQueue::class),
            $this->c->get(LoggerInterface::class),
            $threshold,
            $segmentExp,
        ));
    }

    /** Zustandsdatei des Watchdogs für Box 1 (Direktmodus schreibt nur bei „ok <zeit>“, nicht älter als 60 s). */
    private function watchdog(string $state): void
    {
        file_put_contents(POLDER_TEST_TMP . '/storage.state', $state . "\n");
    }

    /** @param array<string, string> $extra */
    private function useConfig(array $extra): void
    {
        $this->c->set(Config::class, Config::fromArray($extra + POLDER_TEST_ENV));
    }

    private function open(string $content, string $name = 'VID_1.mp4'): string
    {
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => $name, 'relativePath' => 'DCIM/Camera/'],
            'meta' => ['mediaType' => 'video', 'mimeType' => 'video/mp4', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return (string) $this->json($res)['uploadId'];
    }

    private function patch(string $id, string $data, int $offset): ResponseInterface
    {
        return $this->request('PATCH', "/uploads/$id", $data, ['Upload-Offset' => (string) $offset, 'Content-Type' => 'application/offset+octet-stream'], $this->token);
    }

    /** In Stücken zu $piece Bytes hochladen; prüft nach jedem Stück, dass der Spool klein bleibt. */
    private function sendAll(string $id, string $content, int $from = 0, int $piece = 3 * self::MIB): void
    {
        for ($off = $from; $off < strlen($content); $off += $piece) {
            $res = $this->patch($id, substr($content, $off, $piece), $off);
            self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
            self::assertSame((string) min(strlen($content), $off + $piece), $res->getHeaderLine('Upload-Offset'));
            self::assertLessThan(self::SEG, $this->spoolBytes(), 'Spool hält höchstens ein Segment');
        }
    }

    private function spoolBytes(): int
    {
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(POLDER_TEST_TMP . '/spool', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $n += $f->isFile() ? $f->getSize() : 0;
        }
        return $n;
    }

    private function complete(string $id): ResponseInterface
    {
        return $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
    }

    private function box(): StorageBox
    {
        return $this->c->get(StorageBox::class);
    }

    private function blobPath(string $blobId): string
    {
        return $this->box()->pathFor(StorageBox::keyFor($blobId));
    }

    /** @return array<string, mixed> */
    private function blobOfMedia(string $mediaId): array
    {
        $b = $this->db->one('SELECT b.* FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$mediaId]);
        self::assertNotNull($b);
        return $b;
    }

    /** storage.store für einen Blob ausführen, bis er fertig ist (Durchgänge der stückweisen Prüfung zählen). */
    private function store(string $blobId, int $max = 50): int
    {
        $h = $this->c->get(StoreBlobHandler::class);
        for ($slices = 1; $slices <= $max; $slices++) {
            try {
                $h->handle(['blob_id' => $blobId]);
                return $slices;
            } catch (RetryLater $e) {
                if (!str_starts_with($e->getMessage(), 'Prüfung läuft')) {
                    throw $e;
                }
            }
        }
        self::fail('storage.store wurde nicht fertig');
    }

    private function original(string $mediaId, ?string $range = null): ResponseInterface
    {
        return $this->request('GET', "/media/$mediaId/original", null, $range === null ? [] : ['Range' => "bytes=$range"], $this->token);
    }

    // ---------------------------------------------------------------------------------------------

    public function testLargeUploadGoesDirectToTheBoxAndIsVerifiedAfterReadBack(): void
    {
        $content = random_bytes(5 * self::MIB + 123_457);
        $id = $this->open($content);
        $direct = $this->db->one('SELECT * FROM direct_uploads WHERE upload_id = ?', [$id]);
        self::assertNotNull($direct, 'Upload über der Schwelle läuft im Direktmodus');
        $this->sendAll($id, $content);

        // Alle Segmente liegen schon auf der Box, die Kopfdatei noch nicht
        $blobId = (string) $direct['blob_id'];
        $path = $this->blobPath($blobId);
        foreach ([0, 1, 2] as $k) {
            self::assertFileExists($path . '.s' . $k);
        }
        self::assertFileDoesNotExist($path . '.s3');
        self::assertFileDoesNotExist($path);

        $res = $this->complete($id);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mediaId = (string) $this->json($res)['media']['id'];
        self::assertNotSame('verified', $this->json($res)['media']['backupState'] ?? null, 'erst nach dem Zurücklesen gesichert');
        $blob = $this->blobOfMedia($mediaId);
        self::assertSame($blobId, $blob['id']);
        self::assertSame(['stored', null, 1], [$blob['state'], $blob['spool_path'], (int) $blob['segment_exp']]);
        self::assertNull($this->db->value('SELECT 1 FROM direct_uploads WHERE blob_id = ?', [$blobId]));
        self::assertSame(0, $this->spoolBytes(), 'nach dem Abschluss liegt nichts mehr im Spool');
        // Vor der Kopfdatei: 503 statt Fehler
        $this->assertError($this->original($mediaId), 503, 'storage_unavailable');

        $this->store($blobId);
        $blob = $this->blobOfMedia($mediaId);
        self::assertSame('verified', $blob['state']);
        self::assertNull($blob['lmc_head']);
        self::assertFileExists($path);
        $reader = new LmcReader($path, $this->c->get(KeyRing::class));
        self::assertSame([2, 1, strlen($content)], [$reader->version(), $reader->segmentExp(), $reader->plainSize()]);
        self::assertSame($mediaId, $reader->meta()['media_id'] ?? null, 'Kopf trägt die endgültigen Metadaten');
        self::assertSame(hash('sha256', $content), $reader->meta()['sha256'] ?? null);

        // Ganze Datei und Bereiche über Segmentgrenzen (Segment = 2 MiB, Chunk = 1 MiB)
        $res = $this->original($mediaId);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($content, (string) $res->getBody());
        foreach ([[self::SEG - 10, self::SEG + 10], [self::MIB - 1, 4 * self::MIB + 1], [5 * self::MIB, strlen($content) - 1], [0, 0]] as [$a, $b]) {
            $res = $this->original($mediaId, "$a-$b");
            self::assertSame(206, $res->getStatusCode());
            self::assertSame(substr($content, $a, $b - $a + 1), (string) $res->getBody(), "Bereich $a-$b");
        }
    }

    public function testSmallUploadsStayInTheSpoolWithFormatVersion1(): void
    {
        $content = random_bytes(300_000);
        $mediaId = $this->uploadViaApi($this->token, $content, 'IMG_1.jpg');
        $blob = $this->blobOfMedia($mediaId);
        self::assertNull($blob['segment_exp']);
        self::assertNotNull($blob['spool_path']);
        $this->runJobs(['storage.store']);
        $blob = $this->blobOfMedia($mediaId);
        self::assertSame('verified', $blob['state']);
        $raw = (string) file_get_contents($this->blobPath((string) $blob['id']), false, null, 0, 6);
        self::assertSame("LMC1\x01\x00", $raw, 'bisheriges Format, unverändert');
        self::assertSame($content, (string) $this->original($mediaId)->getBody());
    }

    public function testResumeAfterBrokenConnectionAndCrashLeftovers(): void
    {
        $content = random_bytes(7 * self::MIB + 999);
        $id = $this->open($content);
        $blobId = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
        $path = $this->blobPath($blobId);

        // 1. Stück (1,5 MiB): bleibt im Puffer, noch kein Segment
        self::assertSame(204, $this->patch($id, substr($content, 0, 1_572_864), 0)->getStatusCode());
        self::assertFileDoesNotExist($path . '.s0');
        // Verbindung bricht mitten im 2. Stück ab: der Server sieht nur einen Teil des Körpers – das ist bestätigt
        self::assertSame(204, $this->patch($id, substr($content, 1_572_864, 700_000), 1_572_864)->getStatusCode());
        self::assertFileExists($path . '.s0');

        // Absturz zwischen Schreiben und Datenbank: Puffer länger als bestätigt, verwaistes Segment mit Datenmüll
        $tail = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);
        file_put_contents($tail, random_bytes(5000), FILE_APPEND);
        file_put_contents($path . '.s1', random_bytes(1000));
        file_put_contents($path . '.s1.abcdef123456.part', random_bytes(1000));

        // Falscher Offset → 409 mit dem Stand des Servers, dann ab dort fortsetzen
        $res = $this->patch($id, 'x', 0);
        $this->assertError($res, 409, 'offset_mismatch');
        $offset = (int) $this->json($res)['error']['offset'];
        self::assertSame(1_572_864 + 700_000, $offset);
        self::assertSame((string) $offset, $this->request('HEAD', "/uploads/$id", null, [], $this->token)->getHeaderLine('Upload-Offset'));

        // Neuer Anlauf (z. B. nach Neustart der App): POST /uploads setzt denselben Upload fort
        self::assertSame($id, $this->open($content));
        $this->sendAll($id, $content, $offset, 4 * self::MIB);
        $res = $this->complete($id);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mediaId = (string) $this->json($res)['media']['id'];
        $this->store($blobId);
        self::assertSame('verified', $this->blobOfMedia($mediaId)['state']);
        self::assertSame($content, (string) $this->original($mediaId)->getBody());
    }

    public function testLostBufferFallsBackToTheLastSegment(): void
    {
        $content = random_bytes(5 * self::MIB);
        $id = $this->open($content);
        self::assertSame(204, $this->patch($id, substr($content, 0, 3 * self::MIB), 0)->getStatusCode());
        // Puffer ging verloren (Absturz ohne fsync): zurück auf das Ende des letzten Segments (2 MiB)
        $tail = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);
        file_put_contents($tail, '');
        $res = $this->patch($id, substr($content, 3 * self::MIB), 3 * self::MIB);
        $this->assertError($res, 409, 'offset_mismatch');
        self::assertSame(self::SEG, $this->json($res)['error']['offset']);
        $this->sendAll($id, $content, self::SEG);
        $res = $this->complete($id);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $this->runJobs(['storage.store']);
        self::assertSame($content, (string) $this->original((string) $this->json($res)['media']['id'])->getBody());
    }

    public function testWrongHashIsRejectedAndSegmentsAreRemoved(): void
    {
        $content = random_bytes(3 * self::MIB);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', 'etwas anderes'), 'size' => strlen($content),
            'source' => ['originalFilename' => 'VID.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $id = (string) $this->json($res)['uploadId'];
        $blobId = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
        $this->sendAll($id, $content);
        self::assertFileExists($this->blobPath($blobId) . '.s1');
        $this->assertError($this->complete($id), 422, 'hash_mismatch');
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertSame('discard', $this->db->value('SELECT state FROM direct_uploads WHERE blob_id = ?', [$blobId]));
        $this->runJobs(['storage.direct_discard']);
        self::assertSame([], glob($this->blobPath($blobId) . '*') ?: []);
        self::assertNull($this->db->value('SELECT 1 FROM direct_uploads WHERE blob_id = ?', [$blobId]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM blobs'));
    }

    public function testBoxGoneMidUploadAnswers503AndTheClientResumes(): void
    {
        $content = random_bytes(6 * self::MIB + 5);
        $id = $this->open($content);
        self::assertSame(204, $this->patch($id, substr($content, 0, 3 * self::MIB), 0)->getStatusCode());

        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down\n");
        // Stück passt noch in den Puffer (kein Segment fällig): angenommen
        self::assertSame(204, $this->patch($id, substr($content, 3 * self::MIB, 500_000), 3 * self::MIB)->getStatusCode());
        // Segment fällig, Box weg: 503 mit Retry-After und dem bestätigten Stand; der Puffer bleibt beim bestätigten Stand
        $from = 3 * self::MIB + 500_000;
        $res = $this->patch($id, substr($content, $from, 2 * self::MIB), $from);
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame('60', $res->getHeaderLine('Retry-After'));
        self::assertSame($from, $this->json($res)['error']['offset']);
        self::assertSame((string) $from, $this->request('HEAD', "/uploads/$id", null, [], $this->token)->getHeaderLine('Upload-Offset'));
        // Neuer Direkt-Upload ohne Box: ebenfalls 503 (statt etwas anzunehmen, das nicht gespeichert werden kann)
        $other = random_bytes(2 * self::MIB);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $other), 'size' => strlen($other),
            'source' => ['originalFilename' => 'B.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $this->assertError($res, 503, 'storage_unavailable');

        $this->watchdog('ok ' . time());
        $this->sendAll($id, $content, $from);
        $res = $this->complete($id);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mediaId = (string) $this->json($res)['media']['id'];
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->blobOfMedia($mediaId)['state']);
        self::assertSame($content, (string) $this->original($mediaId)->getBody());
    }

    public function testDirectWritesOnlyWhenTheWatchdogReportsTheBoxHealthy(): void
    {
        $content = random_bytes(3 * self::MIB);
        $post = fn (): ResponseInterface => $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'A.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        // veralteter Zustand (Watchdog hängt bzw. steht) und fehlende Zustandsdatei: sofort 503, kein Zugriff auf den Mount
        $this->watchdog('ok ' . (time() - 600));
        $res = $post();
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame('60', $res->getHeaderLine('Retry-After'));
        @unlink(POLDER_TEST_TMP . '/storage.state');
        $this->assertError($post(), 503, 'storage_unavailable');
        $this->watchdog('down 1700000000 3');
        $this->assertError($post(), 503, 'storage_unavailable');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM direct_uploads"));

        $this->watchdog('ok ' . time());
        $res = $post();
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        self::assertSame(204, $this->patch($id, substr($content, 0, self::MIB), 0)->getStatusCode());
        // Zustand veraltet, Segment fällig: 503 mit bestätigtem Stand, nichts geschrieben
        $this->watchdog('ok ' . (time() - 120));
        $res = $this->patch($id, substr($content, self::MIB, 2 * self::MIB), self::MIB);
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame(self::MIB, $this->json($res)['error']['offset']);
        $blobId = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
        self::assertSame([], glob($this->blobPath($blobId) . '*') ?: []);
        $this->watchdog('ok ' . time());
        $this->sendAll($id, $content, self::MIB);
        self::assertSame(201, $this->complete($id)->getStatusCode());
    }

    public function testConcurrentSegmentWritersAreLimitedAndNeverWait(): void
    {
        $content = random_bytes(3 * self::MIB);
        $id = $this->open($content);
        // Zwei andere FPM-Prozesse schreiben gerade (bzw. hängen): beide Schreib-Plätze belegt
        $other = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach ([0, 1] as $slot) {
            self::assertTrue((bool) $other->query("SELECT pg_try_advisory_lock(1279547218, $slot)")->fetchColumn());
        }
        $t = microtime(true);
        $res = $this->patch($id, substr($content, 0, 2 * self::MIB + 5), 0);
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame('15', $res->getHeaderLine('Retry-After'), 'kurz warten: nur belegt, nicht kaputt');
        self::assertSame(0, $this->json($res)['error']['offset']);
        self::assertLessThan(2.0, microtime(true) - $t, 'nie auf einen Platz warten');
        // Neuer Direkt-Upload braucht ebenfalls einen Platz (Box wählen)
        $more = random_bytes(2 * self::MIB);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $more), 'size' => strlen($more),
            'source' => ['originalFilename' => 'B.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $this->assertError($res, 503, 'storage_unavailable');
        // Kleine Uploads (Spool) sind nicht betroffen
        $this->uploadViaApi($this->token, random_bytes(1000), 'klein.jpg');

        $other->query('SELECT pg_advisory_unlock(1279547218, 1)');
        $this->sendAll($id, $content);
        self::assertSame(201, $this->complete($id)->getStatusCode());
        // eigener Platz wieder frei: der andere Prozess bekommt ihn
        self::assertTrue((bool) $other->query('SELECT pg_try_advisory_lock(1279547218, 1)')->fetchColumn());
        $other = null;
    }

    public function testReadBackDetectsDamageAndNeverMarksVerified(): void
    {
        foreach (['bitflip', 'truncated', 'missing', 'appended', 'swapped'] as $case) {
            $content = random_bytes(5 * self::MIB);
            $id = $this->open($content, "VID_$case.mp4");
            $this->sendAll($id, $content);
            $res = $this->complete($id);
            self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
            $mediaId = (string) $this->json($res)['media']['id'];
            $blobId = (string) $this->blobOfMedia($mediaId)['id'];
            $p = $this->blobPath($blobId);
            match ($case) {
                'bitflip' => (function () use ($p): void {
                    $fh = fopen($p . '.s1', 'r+b');
                    self::assertNotFalse($fh);
                    fseek($fh, 100_000);
                    $b = (string) fread($fh, 1);
                    fseek($fh, 100_000);
                    fwrite($fh, chr(ord($b) ^ 0x01));
                    fclose($fh);
                })(),
                'truncated' => (function () use ($p): void {
                    $fh = fopen($p . '.s2', 'r+b');
                    self::assertNotFalse($fh);
                    ftruncate($fh, 1000);
                    fclose($fh);
                })(),
                'missing' => unlink($p . '.s1'),
                'appended' => file_put_contents($p . '.s3', random_bytes(5000)),
                'swapped' => (function () use ($p): void {
                    rename($p . '.s0', $p . '.tmp');
                    rename($p . '.s1', $p . '.s0');
                    rename($p . '.tmp', $p . '.s1');
                })(),
            };
            $this->notifier = new RecordingNotifier();
            $this->c->set(\Polder\Notify\Notifier::class, $this->notifier);
            $h = $this->c->get(StoreBlobHandler::class);
            for ($i = 0; $i < 10; $i++) {
                try {
                    $h->handle(['blob_id' => $blobId]);
                    break;
                } catch (RetryLater) {
                    // fehlende Datei: als Lesefehler einige Male wiederholt, dann Befund
                }
            }
            $blob = $this->blobOfMedia($mediaId);
            self::assertSame('failed', $blob['state'], "Fall $case");
            self::assertNotNull($blob['lmc_head'], "Fall $case: Kopf bleibt für eine spätere Prüfung erhalten");
            self::assertNotSame([], glob($p . '.s*') ?: [], "Fall $case: Box-Dateien werden nie gelöscht");
            // Medium gilt nicht als gesichert: /media/check verlangt erneutes Hochladen
            self::assertSame([], $this->json($this->request('POST', '/media/check', ['sha256' => [hash('sha256', $content)]], [], $this->token))['existing']);
        }
    }

    public function testFailedDirectBlobIsRepairedByUploadingAgain(): void
    {
        $content = random_bytes(3 * self::MIB);
        $id = $this->open($content);
        $this->sendAll($id, $content);
        $mediaId = (string) $this->json($this->complete($id))['media']['id'];
        $old = (string) $this->blobOfMedia($mediaId)['id'];
        file_put_contents($this->blobPath($old) . '.s0', random_bytes(self::SEG + 2 * LmcFormat::TAG));
        $this->store($old);
        self::assertSame('failed', $this->blobOfMedia($mediaId)['state']);

        $id = $this->open($content);
        $this->sendAll($id, $content);
        $res = $this->complete($id);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $new = $this->blobOfMedia($mediaId);
        self::assertNotSame($old, $new['id']);
        $this->runJobs(['storage.store', 'storage.delete']);
        self::assertSame('verified', $this->blobOfMedia($mediaId)['state']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$old]));
        self::assertSame([], glob($this->blobPath($old) . '*') ?: [], 'defekte Segmente gelöscht');
        self::assertSame($content, (string) $this->original($mediaId)->getBody());
    }

    public function testVerificationRunsInResumableSlices(): void
    {
        // 1 MB/s und 1 s je Durchgang: eine 3,1-MiB-Datei braucht mehrere Durchgänge mit gespeichertem Zwischenstand
        $this->useConfig(['STORAGE_VERIFY_MBPS' => '1', 'STORAGE_VERIFY_SLICE_SECONDS' => '1']);
        $content = random_bytes(3 * self::MIB + 100_000);
        $id = $this->open($content);
        $this->sendAll($id, $content);
        $mediaId = (string) $this->json($this->complete($id))['media']['id'];
        $blobId = (string) $this->blobOfMedia($mediaId)['id'];
        $slices = $this->store($blobId);
        self::assertGreaterThan(1, $slices);
        $blob = $this->blobOfMedia($mediaId);
        self::assertSame('verified', $blob['state']);
        self::assertNull($blob['verify_next_chunk']);
    }

    public function testDeleteRemovesAllSegments(): void
    {
        $content = random_bytes(5 * self::MIB);
        $id = $this->open($content);
        $this->sendAll($id, $content);
        $mediaId = (string) $this->json($this->complete($id))['media']['id'];
        $blobId = (string) $this->blobOfMedia($mediaId)['id'];
        $this->runJobs(['storage.store']);
        self::assertCount(4, glob($this->blobPath($blobId) . '*') ?: []);
        self::assertContains($this->request('DELETE', "/media/$mediaId", null, [], $this->token)->getStatusCode(), [200, 204]);
        self::assertContains($this->request('DELETE', "/trash/$mediaId", null, [], $this->token)->getStatusCode(), [200, 204]);
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        self::assertSame([], glob($this->blobPath($blobId) . '*') ?: []);
    }

    public function testAbortAndExpiryRemoveSegments(): void
    {
        $a = random_bytes(3 * self::MIB);
        $id = $this->open($a, 'A.mp4');
        $this->sendAll($id, $a);
        $blobA = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
        self::assertSame(204, $this->request('DELETE', "/uploads/$id", null, [], $this->token)->getStatusCode());

        $b = random_bytes(3 * self::MIB);
        $id = $this->open($b, 'B.mp4');
        self::assertSame(204, $this->patch($id, substr($b, 0, self::SEG), 0)->getStatusCode());
        $blobB = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
        $this->db->exec("UPDATE uploads SET expires_at = now() - interval '1 minute' WHERE id = ?", [$id]);
        $this->runJobs(['maintenance.cleanup']);
        $this->db->exec("INSERT INTO jobs (queue, type, payload) VALUES ('maintenance', 'maintenance.cleanup', '{}')");
        $this->runJobs(['maintenance.cleanup', 'storage.direct_discard']);
        foreach ([$blobA, $blobB] as $blob) {
            self::assertSame([], glob($this->blobPath($blob) . '*') ?: []);
            self::assertNull($this->db->value('SELECT 1 FROM direct_uploads WHERE blob_id = ?', [$blob]));
        }
    }

    public function testFileUploadContentRangeZipAndDuplicate(): void
    {
        $content = random_bytes(4 * self::MIB + 77);
        $folder = $this->mkdir($this->token, 'Videos');
        $file = $this->uploadFile($this->token, $content, 'urlaub.mov', (string) $folder['id']);
        $blobId = (string) $this->db->value('SELECT v.blob_id FROM file_versions v WHERE v.node_id = ?', [$file['id']]);
        self::assertSame(1, (int) $this->db->value('SELECT segment_exp FROM blobs WHERE id = ?', [$blobId]));
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        $meta = (new LmcReader($this->blobPath($blobId), $this->c->get(KeyRing::class)))->meta();
        self::assertSame(['file', 'urlaub.mov', 'Videos'], [$meta['kind'] ?? null, $meta['name'] ?? null, $meta['folder'] ?? null]);

        $res = $this->request('GET', '/files/nodes/' . $file['id'] . '/content', null, ['Range' => 'bytes=2097000-2098000'], $this->token);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 2097000, 1001), (string) $res->getBody());

        $res = $this->request('GET', '/files/nodes/' . $folder['id'] . '/zip', null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        $zipPath = POLDER_TEST_TMP . '/direct.zip';
        file_put_contents($zipPath, (string) $res->getBody());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CHECKCONS) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) ($zip->statIndex($i)['name'] ?? '');
        }
        self::assertSame(['Videos/', 'Videos/urlaub.mov'], $names);
        self::assertTrue($content === $zip->getFromName('Videos/urlaub.mov'), 'Inhalt im ZIP');
        $zip->close();

        // Gleicher Inhalt unter anderem Namen: eigener Upload (eigene Segmente), beim Abschluss Duplikat → Segmente weg
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'parentId' => $folder['id'], 'name' => 'kopie.mov',
        ], [], $this->token);
        self::assertSame('exists', $this->json($res)['status'] ?? null, 'gleicher Inhalt wird gar nicht erst übertragen');
    }

    public function testParallelUploadsOfSameContentKeepOneBlob(): void
    {
        $content = random_bytes(3 * self::MIB);
        $folder = $this->mkdir($this->token, 'Ordner');
        $ids = [];
        foreach (['a.bin', 'b.bin'] as $name) {
            $res = $this->request('POST', '/files/uploads', [
                'sha256' => hash('sha256', $content), 'size' => strlen($content), 'parentId' => $folder['id'], 'name' => $name,
            ], [], $this->token);
            self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
            $ids[] = (string) $this->json($res)['uploadId'];
        }
        $blobs = [];
        foreach ($ids as $id) {
            $blobs[] = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);
            $this->sendAll($id, $content);
        }
        foreach ($ids as $id) {
            self::assertContains($this->complete($id)->getStatusCode(), [200, 201]);
        }
        $this->runJobs(['storage.store', 'storage.direct_discard']);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobs[0]]));
        self::assertNull($this->db->value('SELECT 1 FROM blobs WHERE id = ?', [$blobs[1]]));
        self::assertSame([], glob($this->blobPath($blobs[1]) . '*') ?: [], 'Segmente des Duplikats gelöscht');
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM file_versions WHERE blob_id = ?", [$blobs[0]]));
    }

    public function testWorkspaceLinkUploadGoesDirect(): void
    {
        $ws = $this->json($this->request('POST', '/workspaces', ['name' => 'Gäste', 'folderId' => null], [], $this->token));
        $link = $this->json($this->request('POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'Alle', 'canUpload' => true, 'canView' => false], [], $this->token));
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m));
        $h = ['X-Workspace-Token' => $m[1]];
        $content = random_bytes(3 * self::MIB + 11);
        $res = $this->request('POST', '/public/workspace/uploads', ['name' => 'film.mp4', 'size' => strlen($content), 'sha256' => hash('sha256', $content)], $h);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        self::assertNotNull($this->db->value('SELECT 1 FROM direct_uploads WHERE upload_id = ?', [$id]));
        foreach ([0, 2 * self::MIB] as $off) {
            $res = $this->request('PATCH', "/public/workspace/uploads/$id", substr($content, $off, 2 * self::MIB), $h + ['Upload-Offset' => (string) $off]);
            self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        }
        $res = $this->request('POST', "/public/workspace/uploads/$id/complete", null, $h);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $this->runJobs(['storage.store']);
        $blob = $this->db->one("SELECT b.* FROM blobs b JOIN file_versions v ON v.blob_id = b.id JOIN file_nodes n ON n.id = v.node_id WHERE n.name = 'film.mp4'");
        self::assertNotNull($blob);
        self::assertSame(['verified', 1, $this->uid], [$blob['state'], (int) $blob['segment_exp'], (int) $blob['user_id']]);
    }

    public function testMediaToolsGetAPartialSparseCopyOfVeryLargeFiles(): void
    {
        $this->useConfig(['MEDIA_FULL_DECRYPT_MAX_GB' => '0.000001', 'MEDIA_PARTIAL_HEAD_MB' => '1', 'MEDIA_PARTIAL_TAIL_MB' => '1']);
        $content = random_bytes(6 * self::MIB + 3);
        $id = $this->open($content);
        $this->sendAll($id, $content);
        $mediaId = (string) $this->json($this->complete($id))['media']['id'];
        $this->store((string) $this->blobOfMedia($mediaId)['id']);
        $media = $this->db->one('SELECT * FROM media WHERE id = ?', [$mediaId]);
        self::assertNotNull($media);
        $seen = $this->c->get(PlainFileProvider::class)->with($media, function (string $path) use ($content): array {
            clearstatcache(true, $path);
            $data = (string) file_get_contents($path);
            $stat = stat($path);
            return [strlen($data), substr($data, 0, self::MIB) === substr($content, 0, self::MIB),
                substr($data, -self::MIB) === substr($content, -self::MIB), trim(substr($data, self::MIB, 4 * self::MIB), "\0") === '',
                $stat === false ? 0 : $stat['blocks'] * 512];
        });
        self::assertSame(strlen($content), $seen[0], 'volle Größe');
        self::assertTrue($seen[1], 'Anfang entschlüsselt');
        self::assertTrue($seen[2], 'Ende entschlüsselt');
        self::assertTrue($seen[3], 'Mitte bleibt eine Lücke');
        self::assertLessThan(3 * self::MIB, $seen[4], 'belegt nur Anfang und Ende');
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/tmp/plain-*') ?: [], 'Arbeitsdatei wieder weg');
    }

    public function testRecoveryWithoutDatabaseTakesOnlyCompleteSegmentedFiles(): void
    {
        $content = random_bytes(5 * self::MIB + 1);
        $id = $this->open($content);
        $this->sendAll($id, $content);
        $mediaId = (string) $this->json($this->complete($id))['media']['id'];
        $blobId = (string) $this->blobOfMedia($mediaId)['id'];
        $this->store($blobId);
        // zweite, unvollständige Datei (Segment fehlt)
        $other = random_bytes(3 * self::MIB);
        $id = $this->open($other, 'B.mp4');
        $this->sendAll($id, $other);
        $otherMedia = (string) $this->json($this->complete($id))['media']['id'];
        $otherBlob = (string) $this->blobOfMedia($otherMedia)['id'];
        $this->store($otherBlob);
        unlink($this->blobPath($otherBlob) . '.s1');

        $this->db->exec('DELETE FROM media_sources');
        $this->db->exec('DELETE FROM media');
        $this->db->exec('DELETE FROM blobs');
        $r = $this->c->get(\Polder\Storage\RecoveryScanner::class)->scan(false);
        self::assertSame(2, $r['files'], 'Segmentdateien zählen nicht als eigene Dateien');
        self::assertSame(1, $r['originals']);
        self::assertCount(1, $r['errors']);
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$blobId]);
        self::assertNotNull($blob);
        self::assertSame(['verified', 1], [$blob['state'], (int) $blob['segment_exp']]);
        self::assertSame($content, (string) $this->original($mediaId)->getBody());
    }

    public function testKeyRotationRewrapsHeadsOfRunningDirectUploads(): void
    {
        KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        try {
            $content = random_bytes(3 * self::MIB);
            $id = $this->open($content);
            self::assertSame(204, $this->patch($id, substr($content, 0, self::SEG), 0)->getStatusCode());
            $r = $this->c->get(KeyRotator::class)->rotate(2);
            self::assertSame(1, $r['directHeads']);
            $head = (string) $this->db->value('SELECT head FROM direct_uploads WHERE upload_id = ?', [$id]);
            self::assertSame(2, unpack('n', substr($head, 6, 2))[1]);
            $this->sendAll($id, $content, self::SEG);
            $res = $this->complete($id);
            self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
            $mediaId = (string) $this->json($res)['media']['id'];
            $this->runJobs(['storage.store']);
            $blob = $this->blobOfMedia($mediaId);
            self::assertSame(['verified', 2], [$blob['state'], (int) $blob['kek_version']]);
            self::assertSame($content, (string) $this->original($mediaId)->getBody());
        } finally {
            @unlink(POLDER_TEST_TMP . '/keys/kek-2');
        }
    }

    public function testPoolPlacementReservesSpaceForRunningDirectUploads(): void
    {
        // Box 1 hat (laut Messung) noch 20 MB frei, Box 2 15 MB
        $box2 = POLDER_TEST_TMP . '/box2';
        @mkdir($box2 . '/data', 0777, true);
        file_put_contents($box2 . '/.marker', 'x');
        $pool = $this->c->get(StoragePool::class);
        $pool->register('box2', $box2, null, $box2 . '/.marker', POLDER_TEST_TMP . '/storage-2.state');
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = 100000000, used_bytes = 80000000, stats_at = now() WHERE id = 1');
        $this->db->exec('UPDATE storage_boxes SET capacity_bytes = 100000000, used_bytes = 85000000, stats_at = now() WHERE id = 2');
        $direct = $this->c->get(DirectStore::class);
        $a = $direct->begin($this->uid, 12_000_000);
        self::assertSame(1, (int) $a['box_id']);
        // 12 MB auf Box 1 zugesagt → dort reicht der Platz nicht mehr. Box 2 hätte Platz, meldet der Watchdog aber nicht
        // als gesund: nicht gewählt (kein Zugriff auf ihren Mount), kein Direkt-Upload
        try {
            $direct->begin($this->uid, 12_000_000);
            self::fail('ohne gesunde Box mit Platz kein Direkt-Upload');
        } catch (\Polder\Storage\StorageUnavailableException) {
            $this->addToAssertionCount(1);
        }
        file_put_contents(POLDER_TEST_TMP . '/storage-2.state', 'ok ' . time() . "\n");
        $b = $direct->begin($this->uid, 12_000_000);
        self::assertSame(2, (int) $b['box_id']);
    }

    public function testSpoolStaysSmallForAHundredMegabyteUpload(): void
    {
        $this->useDirect(self::MIB, 2); // 4-MiB-Segmente
        $size = 100 * self::MIB + 5;
        $hash = hash_init('sha256');
        $id = null;
        $chunks = [];
        for ($off = 0; $off < $size; $off += 8 * self::MIB) {
            $chunks[$off] = random_bytes(min(8 * self::MIB, $size - $off));
            hash_update($hash, $chunks[$off]);
        }
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash_final($hash), 'size' => $size,
            'source' => ['originalFilename' => 'GROSS.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $id = (string) $this->json($res)['uploadId'];
        $max = 0;
        foreach ($chunks as $off => $data) {
            self::assertSame(204, $this->patch($id, $data, $off)->getStatusCode());
            $max = max($max, $this->spoolBytes());
        }
        self::assertLessThan(4 * self::MIB, $max, 'Spool-Belegung bleibt unter einem Segment');
        $res = $this->complete($id);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mediaId = (string) $this->json($res)['media']['id'];
        $this->store((string) $this->blobOfMedia($mediaId)['id']);
        self::assertSame('verified', $this->blobOfMedia($mediaId)['state']);
        $res = $this->original($mediaId, (50 * self::MIB - 3) . '-' . (50 * self::MIB + 2));
        self::assertSame(substr($chunks[48 * self::MIB], 2 * self::MIB - 3, 6), (string) $res->getBody());
    }
}
