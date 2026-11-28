<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaExtractHandler;
use Polder\Media\PlainFileProvider;
use Polder\Media\PreviewEnsureHandler;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;
use Polder\Tests\Support\Mp4Fixture;
use Psr\Log\LoggerInterface;

/**
 * Vorschauen sehr großer Videos (Direktmodus, nur auf der Box, Teil-Entschlüsselung erzwungen durch kleine
 * Grenzwerte): moov hinter einer Füllbox bzw. vor einem großen Insta360-Anhang, erste Bilder nicht im Anfangsbereich
 * – Datei-Vorschau und Medien-Pipeline gelingen trotzdem; ohne gezielte Teil-Entschlüsselung (Budget zu klein)
 * scheitert die Vorschau wie bisher in Produktion („Kein Standbild aus dem Video“).
 */
final class LargeVideoPreviewTest extends FilesTestCase
{
    private const MIB = 1048576;
    private string $dir;
    private string $token;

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
            1,
        ));
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'ok ' . time() . "\n");
        $this->useConfig([]);
        $this->token = $this->login($this->createUser());
        $this->dir = POLDER_TEST_TMP . '/bigvid-' . bin2hex(random_bytes(4));
        @mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @param array<string, string> $extra */
    private function useConfig(array $extra): void
    {
        $this->c->set(Config::class, Config::fromArray($extra + [
            'MEDIA_FULL_DECRYPT_MAX_GB' => '0.000001', 'MEDIA_PARTIAL_HEAD_MB' => '1', 'MEDIA_PARTIAL_TAIL_MB' => '1',
        ] + POLDER_TEST_ENV));
    }

    /** Einspurig, moov zwischen Füllboxen: vorn 2,5 MiB, hinten 2,5 MiB. */
    private function plainVideo(): string
    {
        $mp4 = Mp4Fixture::withFiller(Mp4Fixture::video($this->dir, 320, 240), (int) (2.5 * self::MIB));
        return $mp4 . pack('N', (int) (2.5 * self::MIB)) . 'free' . random_bytes((int) (2.5 * self::MIB) - 8);
    }

    /** Insta360 X5 ab 5,7K: zwei quadratische Linsenspuren, Anhang mit 2,5 MiB Bewegungsdaten. */
    private function insv(): string
    {
        return Mp4Fixture::withInsta360Trailer(Mp4Fixture::withFiller(Mp4Fixture::video($this->dir, 256, 256, 2), (int) (2.5 * self::MIB)), (int) (2.5 * self::MIB));
    }

    /** @return array<string, mixed> Zeile aus file_previews */
    private function filePreview(string $nodeId): array
    {
        $row = $this->db->one('SELECT fp.* FROM file_previews fp JOIN file_versions v ON v.blob_id = fp.blob_id WHERE v.node_id = ?', [$nodeId]);
        self::assertNotNull($row);
        return $row;
    }

    public function testFilePreviewsOfLargeVideosOnlyOnTheBox(): void
    {
        $plain = $this->uploadFile($this->token, $this->plainVideo(), 'urlaub.mp4');
        $insv = $this->uploadFile($this->token, $this->insv(), 'VID_20250301_101500_00_007.insv');
        $this->runJobs(['storage.store']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE spool_path IS NOT NULL AND id IN (SELECT blob_id FROM file_versions)"), 'nur noch auf der Box');
        $this->runJobs(['files.preview']);

        $p = $this->filePreview((string) $plain['id']);
        self::assertSame(['done', 320, 240, 4000, 'h264', null], [$p['state'], (int) $p['width'], (int) $p['height'], (int) $p['duration_ms'], $p['video_codec'], $p['projection']], (string) $p['last_error']);
        $p = $this->filePreview((string) $insv['id']);
        self::assertSame(['done', 512, 256, 'dual_fisheye'], [$p['state'], (int) $p['width'], (int) $p['height'], $p['projection']], (string) $p['last_error']);
        $params = json_decode((string) $p['projection_params'], true);
        self::assertSame(['two_tracks', 'Insta360 X5'], [$params['layout'] ?? null, $params['camera'] ?? null]);
        // große Vorschau equirektangular (2:1) aus beiden Linsenspuren
        $res = $this->request('GET', '/files/nodes/' . $insv['id'] . '/preview/large', null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        $info = getimagesizefromstring((string) $res->getBody());
        self::assertIsArray($info);
        self::assertSame([2048, 1024], [$info[0], $info[1]]);
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/tmp/plain-*') ?: [], 'Arbeitsdateien wieder weg');
    }

    public function testWorkCopyStaysSparseAndWithinBudget(): void
    {
        $this->useConfig(['MEDIA_PARTIAL_MAX_MB' => '4']);
        $content = $this->insv();
        $file = $this->uploadFile($this->token, $content, 'VID_20250301_101500_00_007.insv');
        $this->runJobs(['storage.store']);
        $blobId = (string) $this->db->value('SELECT blob_id FROM file_versions WHERE node_id = ?', [$file['id']]);
        $seen = $this->c->get(PlainFileProvider::class)->with(['original_blob_id' => $blobId, 'file_ext' => 'insv'], static function (string $path): array {
            clearstatcache(true, $path);
            $stat = stat($path);
            return [$stat === false ? 0 : $stat['size'], $stat === false ? 0 : $stat['blocks'] * 512, (string) file_get_contents($path)];
        });
        self::assertSame(strlen($content), $seen[0], 'volle Größe');
        self::assertLessThanOrEqual(4 * self::MIB, $seen[1], 'höchstens MEDIA_PARTIAL_MAX_MB belegt');
        self::assertSame(substr($content, -200), substr($seen[2], -200), 'Anhang-Fußzeile');
        self::assertSame(str_repeat("\0", 4096), substr($seen[2], 2 * self::MIB - 8192, 4096), 'Füllbox bleibt Lücke');
    }

    public function testWithoutBudgetForTheMoovThePreviewFailsAsBefore(): void
    {
        // 1 MiB reicht nicht einmal für die Boxköpfe → bisheriges Verfahren (Anfang/Ende): moov fehlt
        $this->useConfig(['MEDIA_PARTIAL_MAX_MB' => '1']);
        $plain = $this->uploadFile($this->token, $this->plainVideo(), 'urlaub.mp4');
        $insv = $this->uploadFile($this->token, $this->insv(), 'VID_20250301_101500_00_007.insv');
        $this->runJobs(['storage.store']);
        $this->runJobs(['files.preview']);
        foreach ([$plain, $insv] as $file) {
            // ohne moov keine Spurdaten → keine 360°-Erkennung → normales Standbild, das ohne Index scheitert
            $p = $this->filePreview((string) $file['id']);
            self::assertSame(['failed', 'Kein Standbild aus dem Video', null, null], [$p['state'], $p['last_error'], $p['width'], $p['projection']]);
        }
    }

    /** @param list<string> $argv */
    private function cli(array $argv): string
    {
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $code = $this->c->get(\Polder\Cli\Application::class)->run(['polder', ...$argv], new \Polder\Cli\Output($out, $out));
        rewind($out);
        $text = (string) stream_get_contents($out);
        self::assertSame(0, $code, $text);
        return $text;
    }

    public function testMediaPipelineReadsMetadataAndMakesThePreview(): void
    {
        $mediaId = $this->uploadMedia($this->insv());
        $this->runJobs(['storage.store']);
        $this->runJobs(['media.extract', 'preview.ensure']);
        $this->assertMediaComplete($mediaId);
    }

    public function testFailedMediaAreCaughtUpByTheProjectionScan(): void
    {
        // früherer Stand: ohne lesbares moov keine Maße, keine Projektion, keine Vorschau
        $this->useConfig(['MEDIA_PARTIAL_MAX_MB' => '1']);
        $insv = $this->uploadMedia($this->insv());
        $plain = $this->uploadMedia($this->plainVideo(), 'VID_20250302_120000.mp4');
        $this->runJobs(['storage.store']);
        $this->runJobs(['media.extract', 'preview.ensure']);
        foreach ([$insv, $plain] as $id) {
            self::assertSame([true, null, null], array_values((array) $this->db->one('SELECT metadata_extracted, width, projection FROM media WHERE id = ?', [$id])));
            self::assertNull($this->db->value('SELECT 1 FROM previews WHERE media_id = ?', [$id]));
        }

        // neue Fassung: Dienste mit der Standard-Konfiguration neu aufbauen
        $this->useConfig([]);
        foreach ([PlainFileProvider::class, MediaExtractHandler::class, PreviewEnsureHandler::class] as $class) {
            $this->c->set($class, $this->c->make($class));
        }
        self::assertStringContainsString('2 media files scheduled for 360° detection', $this->cli(['media:projection-scan']));
        $this->runJobs(['media.extract', 'preview.ensure']);
        $this->assertMediaComplete($insv);
        $m = $this->db->one('SELECT width, height, duration_ms, projection FROM media WHERE id = ?', [$plain]);
        self::assertSame([320, 240, 4000, null], [(int) $m['width'], (int) $m['height'], (int) $m['duration_ms'], $m['projection']]);
        self::assertSame('server', $this->db->value("SELECT generated_by FROM previews WHERE media_id = ? AND variant = 'thumb'", [$plain]));
    }

    private function uploadMedia(string $content, string $name = 'VID_20250301_101500_00_007.insv'): string
    {
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => $name, 'relativePath' => 'DCIM/Camera01/'],
            'meta' => ['mediaType' => 'video', 'mimeType' => 'video/mp4', 'takenAt' => '2025-03-01T10:15:00Z'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        self::assertNotNull($this->db->value('SELECT 1 FROM direct_uploads WHERE upload_id = ?', [$id]), 'Direktmodus');
        $res = $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        $res = $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return (string) $this->json($res)['media']['id'];
    }

    private function assertMediaComplete(string $mediaId): void
    {
        $m = $this->db->one('SELECT * FROM media WHERE id = ?', [$mediaId]);
        self::assertNotNull($m);
        self::assertSame([512, 256, 4000, 'h264', 'dual_fisheye'], [(int) $m['width'], (int) $m['height'], (int) $m['duration_ms'], $m['video_codec'], $m['projection']]);
        $thumb = $this->db->one("SELECT * FROM previews WHERE media_id = ? AND variant = 'thumb'", [$mediaId]);
        self::assertNotNull($thumb, 'Vorschau vom Server');
        self::assertSame(['server', 320, 160], [$thumb['generated_by'], (int) $thumb['width'], (int) $thumb['height']]);
    }
}
