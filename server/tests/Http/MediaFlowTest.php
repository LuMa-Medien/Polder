<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Crypto\Uuid;
use Polder\Storage\StorageBox;

final class MediaFlowTest extends HttpTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    public static function jpeg(int $w = 640, int $h = 480, int $seed = 0): string
    {
        $img = imagecreatetruecolor($w, $h);
        mt_srand($seed);
        for ($i = 0; $i < 40; $i++) {
            imagefilledrectangle($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($img, null, 90);
        return (string) ob_get_clean();
    }

    public static function webp(int $w = 32, int $h = 24, int $color = 0x3366AA): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, $color);
        ob_start();
        imagewebp($img, null, 80);
        return (string) ob_get_clean();
    }

    public function testOriginalDownloadWithRangeFromSpoolAndBox(): void
    {
        $content = random_bytes(2 * 1048576 + 777);
        $id = $this->uploadViaApi($this->token, $content, '20240501_100000.mp4', ['mediaType' => 'video', 'mimeType' => 'video/mp4']);

        // aus dem Spool (noch nicht gespeichert)
        $res = $this->request('GET', "/media/$id/original", null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame((string) strlen($content), $res->getHeaderLine('Content-Length'));
        self::assertSame('bytes', $res->getHeaderLine('Accept-Ranges'));
        self::assertSame('"' . hash('sha256', $content) . '"', $res->getHeaderLine('ETag'));
        self::assertSame('video/mp4', $res->getHeaderLine('Content-Type'));
        self::assertSame("attachment; filename*=UTF-8''20240501_100000.mp4", $res->getHeaderLine('Content-Disposition'));
        self::assertSame($content, (string) $res->getBody());

        $res = $this->request('GET', "/media/$id/original", null, ['Range' => 'bytes=1048570-1048600'], $this->token);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame('bytes 1048570-1048600/' . strlen($content), $res->getHeaderLine('Content-Range'));
        self::assertSame(substr($content, 1048570, 31), (string) $res->getBody());

        // Speichern auf der Box (inkl. Prüfung) → Spool-Datei weg → Auslieferung entschlüsselt
        self::assertContains('storage.store', $this->runJobs(['storage.store']));
        self::assertNull($this->db->value('SELECT spool_path FROM blobs WHERE kind = ?', ['original']));
        $m = $this->json($this->request('GET', "/media/$id", null, [], $this->token));
        self::assertSame('verified', $m['backupState']);

        foreach (['bytes=0-0' => [0, 0], 'bytes=-100' => [strlen($content) - 100, strlen($content) - 1],
                  'bytes=2000000-' => [2000000, strlen($content) - 1], 'bytes=1048575-1048577' => [1048575, 1048577]] as $range => [$a, $b]) {
            $res = $this->request('GET', "/media/$id/original", null, ['Range' => $range], $this->token);
            self::assertSame(206, $res->getStatusCode(), $range);
            self::assertSame("bytes $a-$b/" . strlen($content), $res->getHeaderLine('Content-Range'));
            self::assertSame((string) ($b - $a + 1), $res->getHeaderLine('Content-Length'));
            self::assertSame(substr($content, $a, $b - $a + 1), (string) $res->getBody(), $range);
        }
        // mehrere Bereiche → ganze Datei
        $res = $this->request('GET', "/media/$id/original", null, ['Range' => 'bytes=0-1,5-6'], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($content, (string) $res->getBody());
        // nicht erfüllbar
        $res = $this->request('GET', "/media/$id/original", null, ['Range' => 'bytes=' . strlen($content) . '-'], $this->token);
        self::assertSame(416, $res->getStatusCode());
        self::assertSame('bytes */' . strlen($content), $res->getHeaderLine('Content-Range'));

        // Box weg → 503 mit Retry-After
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        $res = $this->request('GET', "/media/$id/original", null, [], $this->token);
        $this->assertError($res, 503, 'storage_unavailable');
        self::assertSame('30', $res->getHeaderLine('Retry-After'));
    }

    public function testPreviewUploadPackBuildStoreAndBundle(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(1000), 'a.jpg');
        $b = $this->uploadViaApi($this->token, random_bytes(1001), 'b.jpg');
        $thumbA = self::webp(32, 24, 0x112233);
        $thumbB = self::webp(30, 20, 0x445566);

        // Prüfungen beim Hochladen
        $this->assertError($this->request('PUT', "/media/$a/previews/thumb", $thumbA, ['Content-Type' => 'image/png'], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('PUT', "/media/$a/previews/thumb", 'kein bild', ['Content-Type' => 'image/webp'], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('PUT', "/media/$a/previews/thumb", str_repeat('x', 2 * 1048576 + 1), ['Content-Type' => 'image/webp'], $this->token), 413, 'payload_too_large');
        $this->assertError($this->request('PUT', "/media/$a/previews/huge", $thumbA, ['Content-Type' => 'image/webp'], $this->token), 404, 'not_found');
        $this->assertError($this->request('GET', "/media/$a/previews/thumb", null, [], $this->token), 404, 'not_found');

        self::assertSame(204, $this->request('PUT', "/media/$a/previews/thumb", $thumbA, ['Content-Type' => 'image/webp', 'X-Width' => '32', 'X-Height' => '24'], $this->token)->getStatusCode());
        self::assertSame(204, $this->request('PUT', "/media/$b/previews/thumb", $thumbB, ['Content-Type' => 'image/webp'], $this->token)->getStatusCode());
        // gibt es schon → 204 ohne Änderung
        self::assertSame(204, $this->request('PUT', "/media/$a/previews/thumb", $thumbB, ['Content-Type' => 'image/webp'], $this->token)->getStatusCode());

        $row = $this->db->one('SELECT * FROM previews WHERE media_id = ?', [$a]);
        self::assertSame('2024-05', $row['period']); // takenAt 08:00Z + 120 min
        self::assertSame(32, $row['width']);
        self::assertSame(20, (int) $this->db->value('SELECT height FROM previews WHERE media_id = ?', [$b]));
        self::assertSame('device', $row['generated_by']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build' AND state = 'queued' AND run_after > now() + interval '5 minutes'"));

        $res = $this->request('GET', "/media/$a/previews/thumb", null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($thumbA, (string) $res->getBody());
        self::assertSame('image/webp', $res->getHeaderLine('Content-Type'));
        self::assertSame('private, max-age=31536000, immutable', $res->getHeaderLine('Cache-Control'));
        self::assertNotSame('', $res->getHeaderLine('ETag'));
        $m = $this->json($this->request('GET', "/media/$a", null, [], $this->token));
        self::assertSame(['thumb' => true, 'large' => false], $m['previews']);

        // Paket bauen
        self::assertSame(['packs.build'], $this->runJobs(['packs.build']));
        $pack = $this->db->one('SELECT * FROM preview_packs');
        self::assertNotNull($pack);
        self::assertSame(2, $pack['entry_count']);
        self::assertSame(1, $pack['segment']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM previews WHERE pack_id IS NULL'));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM previews WHERE spool_path IS NOT NULL'));

        // Paketliste, LMB1 aus dem Spool (Paket noch nicht auf der Box)
        $packs = $this->json($this->request('GET', '/packs?variant=thumb', null, [], $this->token))['packs'];
        self::assertCount(1, $packs);
        self::assertSame(['id' => $pack['id'], 'period' => '2024-05', 'variant' => 'thumb', 'segment' => 1, 'entryCount' => 2],
            array_intersect_key($packs[0], ['id' => 1, 'period' => 1, 'variant' => 1, 'segment' => 1, 'entryCount' => 1]));
        $this->assertBundle($pack['id'], [$a => $thumbA, $b => $thumbB]);

        // Paket speichern; Spool-Vorschauen erst nach previews.cleanup löschen
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$pack['blob_id']]));
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM previews WHERE spool_path IS NOT NULL'));
        $this->runJobs(); // übrige Jobs (z. B. media.extract)
        $this->c->get(\Polder\Packs\PreviewsCleanupHandler::class)->handle([]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM previews WHERE spool_path IS NOT NULL'));
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/previews/*') ?: []);

        // jetzt aus dem Paket auf der Box
        $res = $this->request('GET', "/media/$b/previews/thumb", null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($thumbB, (string) $res->getBody());
        $res = $this->request('GET', "/packs/{$pack['id']}", null, [], $this->token);
        self::assertSame('2', $res->getHeaderLine('X-Entry-Count'));
        $this->assertBundle($pack['id'], [$a => $thumbA, $b => $thumbB]);

        // Medium endgültig löschen → nicht mehr im Bündel
        $this->request('DELETE', "/media/$a", null, [], $this->token);
        self::assertSame(204, $this->request('DELETE', "/trash/$a", null, [], $this->token)->getStatusCode());
        $this->assertBundle($pack['id'], [$b => $thumbB]);

        // Box weg → 503
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        $this->assertError($this->request('GET', "/media/$b/previews/thumb", null, [], $this->token), 503, 'storage_unavailable');
        $this->assertError($this->request('GET', "/packs/{$pack['id']}", null, [], $this->token), 503, 'storage_unavailable');
    }

    /** @param array<string, string> $expected Medien-ID → Bilddaten */
    private function assertBundle(string $packId, array $expected): void
    {
        $res = $this->request('GET', "/packs/$packId", null, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('application/vnd.luma.bundle', $res->getHeaderLine('Content-Type'));
        self::assertSame((string) count($expected), $res->getHeaderLine('X-Entry-Count'));
        $body = $res->getBody()->getContents();
        self::assertSame((string) strlen($body), $res->getHeaderLine('Content-Length'));
        self::assertSame('LMB1', substr($body, 0, 4));
        $pos = 4;
        $found = [];
        while ($pos < strlen($body)) {
            $mid = Uuid::fromBytes(substr($body, $pos, 16));
            $variant = ord($body[$pos + 16]);
            $len = unpack('N', substr($body, $pos + 17, 4))[1];
            $found[$mid] = substr($body, $pos + 21, $len);
            self::assertSame(0, $variant);
            $pos += 21 + $len;
        }
        ksort($found);
        ksort($expected);
        self::assertSame($expected, $found);
    }

    public function testMetadataExtractionAndServerPreviews(): void
    {
        $jpeg = self::jpeg(640, 480, 1);
        $tmp = POLDER_TEST_TMP . '/exif.jpg';
        file_put_contents($tmp, $jpeg);
        exec('exiftool -q -overwrite_original -DateTimeOriginal="2023:07:14 18:30:00" -OffsetTimeOriginal="+02:00" '
            . '-GPSLatitude=52.5 -GPSLatitudeRef=N -GPSLongitude=13.4 -GPSLongitudeRef=E -GPSAltitude=34 -Orientation#=6 ' . escapeshellarg($tmp));
        $jpeg = (string) file_get_contents($tmp);
        $id = $this->uploadViaApi($this->token, $jpeg, 'IMG_2000.jpg', ['takenAt' => null, 'takenAtOffsetMin' => null], ['dateModified' => 1700000000]);
        $m = $this->json($this->request('GET', "/media/$id", null, [], $this->token));
        self::assertSame('mediastore', $m['takenAtSource']);
        self::assertNull($m['width']);

        $this->runJobs(['media.extract']);
        $m = $this->json($this->request('GET', "/media/$id", null, [], $this->token));
        self::assertSame('2023-07-14T16:30:00Z', $m['takenAt']);
        self::assertSame(120, $m['takenAtOffsetMin']);
        self::assertSame('exif', $m['takenAtSource']);
        self::assertSame(480, $m['width']);   // Orientierung 6 → gedreht
        self::assertSame(640, $m['height']);
        self::assertEqualsWithDelta(52.5, $m['latitude'], 0.0001);
        self::assertEqualsWithDelta(13.4, $m['longitude'], 0.0001);
        self::assertEqualsWithDelta(34.0, $m['altitude'], 0.01);

        // Server erzeugt fehlende Vorschau (thumb, gedreht, WebP)
        $this->runJobs(['preview.ensure']);
        $p = $this->db->one('SELECT * FROM previews WHERE media_id = ?', [$id]);
        self::assertNotNull($p);
        self::assertSame('server', $p['generated_by']);
        self::assertSame('2023-07', $p['period']);
        self::assertSame(240, $p['width']);
        self::assertSame(320, $p['height']);
        $res = $this->request('GET', "/media/$id/previews/thumb", null, [], $this->token);
        self::assertSame('RIFF', substr((string) $res->getBody(), 0, 4));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'packs.build'"));
    }

    public function testVideoMetadataAndPreview(): void
    {
        $file = POLDER_TEST_TMP . '/clip.mp4';
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=3:size=320x240:rate=10 -metadata creation_time=2022-03-04T05:06:07Z -y ' . escapeshellarg($file));
        $data = (string) file_get_contents($file);
        $id = $this->uploadViaApi($this->token, $data, 'clip.mp4', ['mediaType' => 'video', 'mimeType' => 'video/mp4', 'takenAt' => null], []);
        $this->runJobs(['media.extract', 'preview.ensure']);
        $m = $this->json($this->request('GET', "/media/$id", null, [], $this->token));
        self::assertSame(3000, $m['durationMs']);
        self::assertSame(320, $m['width']);
        self::assertSame(240, $m['height']);
        self::assertSame('2022-03-04T05:06:07Z', $m['takenAt']);
        self::assertTrue($m['previews']['thumb']);
        self::assertFalse($m['previews']['large']);
    }

    public function testRawJpegPairing(): void
    {
        $raw = $this->uploadViaApi($this->token, random_bytes(500), 'DSC_0001.NEF', ['mediaType' => 'image', 'mimeType' => 'image/x-nikon-nef'], ['relativePath' => 'DCIM/100NIKON/']);
        $jpg = $this->uploadViaApi($this->token, random_bytes(501), 'DSC_0001.JPG', [], ['relativePath' => 'DCIM/100NIKON/']);
        $other = $this->uploadViaApi($this->token, random_bytes(502), 'DSC_0001.JPG', [], ['relativePath' => 'Pictures/']);
        $this->runJobs(['media.extract']);
        $links = $this->db->all('SELECT media_id, related_media_id, kind FROM media_links');
        self::assertSame([['media_id' => $raw, 'related_media_id' => $jpg, 'kind' => 'raw_pair']], $links);
        $m = $this->json($this->request('GET', "/media/$jpg", null, [], $this->token));
        self::assertSame([['kind' => 'raw_pair', 'mediaId' => $raw, 'direction' => 'in']], $m['links']);
        $m = $this->json($this->request('GET', "/media/$raw", null, [], $this->token));
        self::assertTrue($m['isRaw']);
        self::assertSame([['kind' => 'raw_pair', 'mediaId' => $jpg, 'direction' => 'out']], $m['links']);
        self::assertSame([], $this->json($this->request('GET', "/media/$other", null, [], $this->token))['links']);
        // idempotent
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'media.extract'");
        $this->runJobs(['media.extract']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media_links'));
    }

    public function testBoxPathHasNoReadableNames(): void
    {
        $id = $this->uploadViaApi($this->token, random_bytes(3000), 'Geheimer Urlaub.jpg');
        $this->runJobs(['storage.store']);
        $key = (string) $this->db->value('SELECT b.storage_key FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$id]);
        self::assertMatchesRegularExpression('#^data/[0-9a-f]{2}/[0-9a-f]{32}$#', $key);
        $content = (string) file_get_contents($this->c->get(StorageBox::class)->pathFor($key));
        self::assertStringNotContainsString('Geheimer', $content);
    }
}
