<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Crypto\KeyRing;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Polder\Storage\StoreBlobHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Direktmodus gegen einen echten rclone-SFTP-FUSE-Mount (Optionen wie deploy/rclone/data.env bzw. verify.env und
 * deploy/systemd/polder-storagebox@.service). Läuft nur, wenn die Umgebung vorbereitet ist:
 *   POLDER_TEST_RCLONE_DATA    Daten-Mount (vfs-cache-mode minimal)
 *   POLDER_TEST_RCLONE_VERIFY  Prüf-Mount (nur lesend, vfs-cache-mode off, direct-io)
 *   POLDER_TEST_RCLONE_REMOTE  Verzeichnis, das der SFTP-Server ausliefert (für Beschädigung und Kontrolle)
 *   POLDER_TEST_RCLONE_CACHE   --cache-dir des Daten-Mounts (muss leer bleiben: kein Umweg über die SSD)
 */
final class RcloneDirectTest extends HttpTestCase
{
    private const MIB = 1048576;
    private string $data;
    private string $verify;
    private string $remote;
    private string $cache;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $data = getenv('POLDER_TEST_RCLONE_DATA');
        $verify = getenv('POLDER_TEST_RCLONE_VERIFY');
        $remote = getenv('POLDER_TEST_RCLONE_REMOTE');
        $cache = getenv('POLDER_TEST_RCLONE_CACHE');
        if (!is_string($data) || !is_string($verify) || !is_string($remote) || !is_string($cache) || !is_dir($data . '/data')) {
            self::markTestSkipped('kein rclone-Mount vorbereitet (POLDER_TEST_RCLONE_*)');
        }
        [$this->data, $this->verify, $this->remote, $this->cache] = [$data, $verify, $remote, $cache];
        $this->c->set(StorageBox::class, new StorageBox($data, $data . '/.polder-mount-marker', POLDER_TEST_TMP . '/storage.state', $verify, 1000));
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'ok ' . time() . "\n");
        // Standard-Segmentgröße (64 MiB), Schwelle 1 MiB
        $this->c->set(DirectStore::class, new DirectStore(
            $this->db, $this->c->get(StoragePool::class), $this->c->get(KeyRing::class), $this->c->get(Spool::class),
            $this->c->get(JobQueue::class), $this->c->get(LoggerInterface::class), self::MIB, 6,
        ));
        $this->token = $this->login($this->createUser());
    }

    private function patch(string $id, string $data, int $offset): ResponseInterface
    {
        return $this->request('PATCH', "/uploads/$id", $data, ['Upload-Offset' => (string) $offset, 'Content-Type' => 'application/offset+octet-stream'], $this->token);
    }

    private function cacheBytes(): int
    {
        $n = 0;
        if (!is_dir($this->cache)) {
            return 0;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cache, \FilesystemIterator::SKIP_DOTS)) as $f) {
            /** @var \SplFileInfo $f */
            $n += $f->isFile() ? $f->getSize() : 0;
        }
        return $n;
    }

    /** @return list<string> Dateien des Blobs auf dem SFTP-Server (ohne Mount) */
    private function remoteFiles(string $blobId): array
    {
        $hex = str_replace('-', '', $blobId);
        $files = glob($this->remote . '/data/' . substr($hex, 0, 2) . '/' . $hex . '*') ?: [];
        sort($files);
        return array_map('basename', $files);
    }

    private function store(string $blobId): void
    {
        $h = $this->c->get(StoreBlobHandler::class);
        for ($i = 0; $i < 100; $i++) {
            try {
                $h->handle(['blob_id' => $blobId]);
                return;
            } catch (RetryLater $e) {
                if (!str_starts_with($e->getMessage(), 'Prüfung läuft')) {
                    throw $e;
                }
            }
        }
        self::fail('storage.store wurde nicht fertig');
    }

    public function testDirectUploadResumeReadBackAndDeleteOverSftp(): void
    {
        $size = 150 * self::MIB + 12345;
        $chunks = [];
        $hash = hash_init('sha256');
        for ($off = 0; $off < $size; $off += 8 * self::MIB) {
            $chunks[$off] = random_bytes(min(8 * self::MIB, $size - $off));
            hash_update($hash, $chunks[$off]);
        }
        $content = implode('', $chunks);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash_final($hash), 'size' => $size,
            'source' => ['originalFilename' => 'GROSS.mp4'], 'meta' => ['mediaType' => 'video', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        $blobId = (string) $this->db->value('SELECT blob_id FROM direct_uploads WHERE upload_id = ?', [$id]);

        $maxCache = 0;
        $off = 0;
        foreach ($chunks as $off => $data) {
            if ($off === 72 * self::MIB) {
                // Absturz-Reste: Segment 1 schon mit Datenmüll vorhanden, verwaiste Arbeitsdatei – wird ersetzt bzw. ignoriert
                $hex = str_replace('-', '', $blobId);
                file_put_contents($this->data . '/data/' . substr($hex, 0, 2) . '/' . $hex . '.s1', random_bytes(1000));
                file_put_contents($this->data . '/data/' . substr($hex, 0, 2) . '/' . $hex . '.s1.0123456789ab.part', random_bytes(1000));
            }
            $res = $this->patch($id, $data, $off);
            self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
            $maxCache = max($maxCache, $this->cacheBytes());
        }
        self::assertSame(0, $maxCache, 'Segmente gehen direkt zur Box, nichts im rclone-Cache');
        self::assertSame(['.s0', '.s1', '.s1.0123456789ab.part', '.s2'], array_map(fn (string $f): string => substr($f, 32), $this->remoteFiles($blobId)));
        self::assertSame(64 * self::MIB + 64 * 16, filesize($this->remote . '/data/' . substr(str_replace('-', '', $blobId), 0, 2) . '/' . str_replace('-', '', $blobId) . '.s1'));

        // dieselben Segmente über den Prüf-Mount (eigener rclone-Prozess ohne Cache) sichtbar
        $hex = str_replace('-', '', $blobId);
        clearstatcache();
        self::assertSame(64 * self::MIB + 64 * 16, filesize($this->verify . '/data/' . substr($hex, 0, 2) . '/' . $hex . '.s0'));

        $res = $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mediaId = (string) $this->json($res)['media']['id'];
        $this->store($blobId);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        self::assertSame(0, $this->cacheBytes());

        // Bereich über die Grenze Segment 0/1 und das Ende, gelesen über den Daten-Mount
        foreach ([[64 * self::MIB - 7, 64 * self::MIB + 7], [$size - 100, $size - 1]] as [$a, $b]) {
            $res = $this->request('GET', "/media/$mediaId/original", null, ['Range' => "bytes=$a-$b"], $this->token);
            self::assertSame(206, $res->getStatusCode());
            self::assertSame(substr($content, $a, $b - $a + 1), (string) $res->getBody());
        }

        // Beschädigung auf der Box (am Mount vorbei) erkennt die Prüfung über den Prüf-Mount
        $seg = $this->remote . '/data/' . substr($hex, 0, 2) . '/' . $hex . '.s2';
        $fh = fopen($seg, 'r+b');
        self::assertNotFalse($fh);
        fseek($fh, 1000);
        fwrite($fh, 'X');
        fclose($fh);
        $verifier = $this->c->get(\Polder\Storage\BlobVerifier::class);
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$blobId]);
        self::assertNotNull($blob);
        try {
            $verifier->verify($blob);
            self::fail('Beschädigung nicht erkannt');
        } catch (\Polder\Crypto\CryptoException) {
            $this->addToAssertionCount(1);
        }

        // Löschen entfernt Kopf und alle Segmente auf der Box
        self::assertContains($this->request('DELETE', "/media/$mediaId", null, [], $this->token)->getStatusCode(), [200, 204]);
        self::assertContains($this->request('DELETE', "/trash/$mediaId", null, [], $this->token)->getStatusCode(), [200, 204]);
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        clearstatcache();
        self::assertSame([], $this->remoteFiles($blobId));
    }
}
