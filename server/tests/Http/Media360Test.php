<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Media\Insta360Trailer;
use Polder\Tests\Unit\Insta360TrailerTest;

/**
 * 360°-Aufnahmen (docs/KONZEPT-360.md): Erkennung mit kleinen synthetischen Dateien (keine Binärdateien im Repo),
 * Verknüpfung LRV → INSV und Export → Original, Vorschau, PATCH, Papierkorb.
 */
final class Media360Test extends HttpTestCase
{
    private int $uid;
    private string $token;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
        $this->dir = POLDER_TEST_TMP . '/fixtures-' . bin2hex(random_bytes(4));
        @mkdir($this->dir, 0777, true);
    }

    /** Kleines Video über ffmpeg (Testbild), optional mit zweiter Videospur (Insta360 X4/X5: eine je Linse). */
    private function video(int $w, int $h, bool $twoTracks = false, int $seed = 0): string
    {
        $out = $this->dir . '/v' . bin2hex(random_bytes(4)) . '.mp4';
        $src = sprintf('testsrc=duration=2:size=%dx%d:rate=5', $w, $h);
        $cmd = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', $src];
        if ($twoTracks) {
            array_push($cmd, '-f', 'lavfi', '-i', sprintf('testsrc2=duration=2:size=%dx%d:rate=5', $w, $h), '-map', '0:v', '-map', '1:v');
        }
        // unterschiedlicher Inhalt je Aufruf (sonst gleicher Hash = Duplikat)
        array_push($cmd, '-metadata', 'comment=' . $seed, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-y', $out);
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $o, $rc);
        self::assertSame(0, $rc, implode("\n", $o));
        return (string) file_get_contents($out);
    }

    private function gpanoJpeg(int $w, int $h, int $seed): string
    {
        $file = $this->dir . '/p' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($file, MediaFlowTest::jpeg($w, $h, $seed));
        exec('exiftool -q -overwrite_original -XMP-GPano:ProjectionType=equirectangular -XMP-GPano:UsePanoramaViewer=True ' . escapeshellarg($file), $o, $rc);
        self::assertSame(0, $rc);
        return (string) file_get_contents($file);
    }

    /** @return array<string, mixed> */
    private function media(string $id): array
    {
        return $this->json($this->request('GET', "/media/$id", null, [], $this->token));
    }

    private function upload(string $content, string $name, string $type): string
    {
        // wie die App bei unbekannten Formaten: MIME application/octet-stream
        return $this->uploadViaApi($this->token, $content, $name, ['mediaType' => $type, 'mimeType' => 'application/octet-stream'], ['relativePath' => 'DCIM/Camera01/']);
    }

    public function testInspDetectedAsDualFisheyeWithPreview(): void
    {
        $insp = MediaFlowTest::jpeg(800, 400, 3) . Insta360Trailer::build([0x101 => Insta360TrailerTest::meta(), 0x300 => random_bytes(56)]);
        $id = $this->upload($insp, 'IMG_20250301_101500_00_007.insp', 'image');
        $m = $this->media($id);
        self::assertSame('image/jpeg', $m['mimeType']);
        self::assertSame('insp', $m['fileExt']);
        self::assertNull($m['projection']);

        $this->runJobs(['media.extract', 'preview.ensure']);
        $m = $this->media($id);
        self::assertSame('dual_fisheye', $m['projection']);
        self::assertSame('camera', $m['projectionSource']);
        self::assertSame('side_by_side', $m['projectionParams']['layout']);
        self::assertSame('Insta360 X5', $m['projectionParams']['camera']);
        // Rohkalibrierung bleibt auf dem Server
        self::assertArrayNotHasKey('calibration', $m['projectionParams']);
        self::assertNotNull($this->db->value("SELECT projection_params->'calibration' FROM media WHERE id = ?", [$id]));
        self::assertSame([], $m['playback']);
        // Vorschau: equirektangular umgerechnet (2:1)
        self::assertTrue($m['previews']['thumb']);
        $p = $this->db->one('SELECT width, height, generated_by FROM previews WHERE media_id = ?', [$id]);
        self::assertSame(['width' => 320, 'height' => 160, 'generated_by' => 'server'], $p);
    }

    public function testEquirectOnlyWithMetadataAndManualSwitch(): void
    {
        $pano = $this->uploadViaApi($this->token, MediaFlowTest::jpeg(800, 400, 11), 'pano.jpg');
        $sphere = $this->uploadViaApi($this->token, $this->gpanoJpeg(800, 400, 12), 'PANO_0001.jpg');
        $this->runJobs(['media.extract']);
        self::assertNull($this->media($pano)['projection']);
        $s = $this->media($sphere);
        self::assertSame('equirectangular', $s['projection']);
        self::assertSame('metadata', $s['projectionSource']);

        // manuell umschalten; danach überschreibt die Erkennung nichts mehr
        $res = $this->request('PATCH', "/media/$pano", ['projection' => 'equirectangular'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $m = $this->json($res);
        self::assertSame('equirectangular', $m['projection']);
        self::assertSame('manual', $m['projectionSource']);
        $m = $this->json($this->request('PATCH', "/media/$pano", ['projectionParams' => ['rollDeg' => 180, 'yawDeg' => 220]], [], $this->token));
        self::assertSame(180.0, (float) $m['projectionParams']['rollDeg']);
        self::assertSame(-140.0, (float) $m['projectionParams']['yawDeg']);
        $this->runJobs(['media.extract']);
        $this->c->get(\Polder\Jobs\JobQueue::class)->enqueue('media', 'media.extract', ['media_id' => $pano, 'redetect' => true], 'redetect:' . $pano);
        $this->runJobs(['media.extract']);
        self::assertSame('equirectangular', $this->media($pano)['projection']);
        // zurück auf normal
        $m = $this->json($this->request('PATCH', "/media/$sphere", ['projection' => null], [], $this->token));
        self::assertNull($m['projection']);
        self::assertNull($m['projectionParams']);
        // Prüfungen
        $this->assertError($this->request('PATCH', "/media/$sphere", ['projection' => 'cubemap'], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', "/media/$sphere", ['projectionParams' => ['rollDeg' => 10]], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('PATCH', "/media/$pano", ['projectionParams' => ['fovDeg' => 400]], [], $this->token), 422, 'validation_failed');
        // fremdes Medium → 404
        $other = $this->login($this->createUser('active', 'b@example.org'));
        $this->assertError($this->request('PATCH', "/media/$pano", ['projection' => null], [], $other), 404, 'not_found');
    }

    public function testInsvTwoTracksLrvProxyAndExportLinks(): void
    {
        $insv = $this->upload($this->video(128, 128, true, 1), 'VID_20250301_101500_00_008.insv', 'video');
        $lrv = $this->upload($this->video(128, 64, false, 2), 'LRV_20250301_101500_01_008.lrv', 'video');
        // anderer Zeitpunkt: gehört nicht dazu
        $foreign = $this->upload($this->video(128, 64, false, 3), 'LRV_20250301_101501_01_008.lrv', 'video');
        // Export aus Insta360 Studio: equirektangular (Metadaten) unter gleichem Namen
        $insp = $this->upload(MediaFlowTest::jpeg(400, 200, 5), 'IMG_20250301_101600_00_009.insp', 'image');
        $export = $this->uploadViaApi($this->token, $this->gpanoJpeg(400, 200, 6), 'IMG_20250301_101600_00_009.jpg');
        $this->runJobs(['media.extract', 'preview.ensure']);

        $o = $this->media($insv);
        self::assertSame('video/mp4', $o['mimeType']);
        self::assertSame('dual_fisheye', $o['projection']);
        self::assertSame('two_tracks', $o['projectionParams']['layout']);
        self::assertSame('h264', $o['videoCodec']);
        self::assertSame([256, 128], [$o['width'], $o['height']]);
        self::assertContains(['kind' => 'proxy_of', 'mediaId' => $lrv, 'direction' => 'in'], $o['links']);
        self::assertCount(1, $o['playback']);
        self::assertSame('proxy', $o['playback'][0]['source']);
        self::assertSame($lrv, $o['playback'][0]['mediaId']);
        self::assertSame('side_by_side', $o['playback'][0]['projectionParams']['layout']);
        self::assertSame('h264', $o['playback'][0]['videoCodec']);
        self::assertSame(128, $o['playback'][0]['width']);
        self::assertTrue($o['previews']['thumb']);
        self::assertSame(['width' => 320, 'height' => 160], $this->db->one('SELECT width, height FROM previews WHERE media_id = ?', [$insv]));

        $p = $this->media($lrv);
        self::assertContains(['kind' => 'proxy_of', 'mediaId' => $insv, 'direction' => 'out'], $p['links']);
        self::assertSame([], $this->media($foreign)['links']);

        $e = $this->media($export);
        self::assertSame('equirectangular', $e['projection']);
        self::assertContains(['kind' => 'edited_from', 'mediaId' => $insp, 'direction' => 'out'], $e['links']);
        self::assertSame('dual_fisheye', $this->media($insp)['projection']);

        // Papierkorb und Archiv: das Proxy-Video folgt dem Original
        self::assertSame(200, $this->request('DELETE', "/media/$insv", null, [], $this->token)->getStatusCode());
        self::assertNotNull($this->media($lrv)['trashedAt']);
        self::assertSame([], $this->media($insv)['playback']);
        self::assertSame(200, $this->request('POST', "/media/$insv/restore", null, [], $this->token)->getStatusCode());
        self::assertNull($this->media($lrv)['trashedAt']);
        // endgültig löschen nimmt das Proxy-Video mit
        $this->request('DELETE', "/media/$insv", null, [], $this->token);
        self::assertSame(204, $this->request('DELETE', "/trash/$insv", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', "/media/$lrv", null, [], $this->token), 404, 'not_found');
        self::assertSame(200, $this->request('GET', "/media/$foreign", null, [], $this->token)->getStatusCode());
    }

    public function testSideBySideInsvAndSyncFeed(): void
    {
        $cursor = $this->json($this->request('GET', '/sync/state', null, [], $this->token))['cursor'];
        $id = $this->upload($this->video(256, 128, false, 9), 'VID_20250302_090000_00_001.insv', 'video');
        $this->runJobs(['media.extract']);
        $feed = $this->json($this->request('GET', '/sync/changes?cursor=' . urlencode((string) $cursor), null, [], $this->token));
        $item = null;
        foreach ($feed['media'] as $m) {
            if ($m['id'] === $id) {
                $item = $m;
            }
        }
        self::assertNotNull($item);
        self::assertSame('dual_fisheye', $item['projection']);
        self::assertSame('side_by_side', $item['projectionParams']['layout']);
        self::assertSame(190.0, (float) $item['projectionParams']['fovDeg']);
        self::assertArrayHasKey('playback', $item);
    }
}
