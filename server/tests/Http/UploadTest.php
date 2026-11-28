<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Storage\Spool;

final class UploadTest extends HttpTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid, 'Galaxy S24');
    }

    /** @return array<string, mixed> */
    private function createBody(string $content, string $filename = 'IMG_1.jpg'): array
    {
        return [
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'source' => [
                'originalFilename' => $filename, 'relativePath' => 'DCIM/Camera/', 'bucketDisplayName' => 'Camera',
                'ownerPackageName' => 'com.sec.android.app.camera', 'mediastoreId' => 1234, 'dateAdded' => 1714550400, 'dateModified' => 1714550400,
            ],
            'meta' => [
                'mediaType' => 'image', 'mimeType' => 'image/jpeg', 'width' => 4000, 'height' => 3000, 'durationMs' => null,
                'takenAt' => '2024-05-01T08:00:00Z', 'takenAtOffsetMin' => 120, 'takenAtSource' => 'exif',
                'latitude' => 48.1, 'longitude' => 11.5, 'altitude' => 520.0, 'isFavorite' => true,
            ],
        ];
    }

    public function testFullUploadWithResumeAndMetadataMapping(): void
    {
        $content = random_bytes(3 * 1024 * 1024 + 123);
        $res = $this->request('POST', '/uploads', $this->createBody($content), [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $u = $this->json($res);
        self::assertSame('upload', $u['status']);
        self::assertSame(0, $u['offset']);
        self::assertSame(8388608, $u['chunkSize']);
        $id = $u['uploadId'];
        self::assertFileExists($this->c->get(Spool::class)->path('uploads', "$id.part"));

        // erstes Stück
        $first = substr($content, 0, 1048576);
        $res = $this->request('PATCH', "/uploads/$id", $first, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('1048576', $res->getHeaderLine('Upload-Offset'));

        // Abbruch → erneutes POST setzt fort
        $res = $this->request('POST', '/uploads', $this->createBody($content), [], $this->token);
        self::assertSame(201, $res->getStatusCode());
        self::assertSame($id, $this->json($res)['uploadId']);
        self::assertSame(1048576, $this->json($res)['offset']);

        // HEAD/GET liefern Stand
        $head = $this->request('HEAD', "/uploads/$id", null, [], $this->token);
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('1048576', $head->getHeaderLine('Upload-Offset'));
        self::assertSame((string) strlen($content), $head->getHeaderLine('Upload-Length'));
        $get = $this->json($this->request('GET', "/uploads/$id", null, [], $this->token));
        self::assertSame(['uploadId' => $id, 'offset' => 1048576, 'size' => strlen($content)], array_intersect_key($get, ['uploadId' => 1, 'offset' => 1, 'size' => 1]));

        // falscher Offset
        $res = $this->request('PATCH', "/uploads/$id", 'xyz', ['Upload-Offset' => '5'], $this->token);
        $this->assertError($res, 409, 'offset_mismatch');
        self::assertSame(1048576, $this->json($res)['error']['offset']);

        // complete vor Ende
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 409, 'upload_incomplete');

        $res = $this->request('PATCH', "/uploads/$id", substr($content, 1048576), ['Upload-Offset' => '1048576'], $this->token);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame((string) strlen($content), $res->getHeaderLine('Upload-Offset'));

        $res = $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $m = $this->json($res)['media'];
        self::assertSame(hash('sha256', $content), $m['sha256']);
        self::assertSame('pending', $m['backupState']);
        self::assertSame('2024-05-01T08:00:00Z', $m['takenAt']);
        self::assertSame(120, $m['takenAtOffsetMin']);
        self::assertSame('exif', $m['takenAtSource']);
        self::assertSame(4000, $m['width']);
        self::assertSame(48.1, $m['latitude']);
        self::assertSame(520.0, $m['altitude']);
        self::assertTrue($m['isFavorite']);
        self::assertSame('jpg', $m['fileExt']);
        self::assertSame('image/jpeg', $m['mimeType']);
        self::assertCount(1, $m['sources']);
        self::assertSame('Galaxy S24', $m['sources'][0]['deviceName']);
        self::assertSame('DCIM/Camera/', $m['sources'][0]['relativePath']);
        self::assertSame('com.sec.android.app.camera', $m['sources'][0]['ownerPackageName']);
        self::assertTrue($m['sources'][0]['isPrimary']);
        self::assertSame(['thumb' => false, 'large' => false], $m['previews']);
        self::assertSame(1714550400, (int) $this->db->value('SELECT mediastore_date_added FROM media_sources'));

        // Upload ist weg, Datei im Spool unter objects/
        self::assertSame(404, $this->request('HEAD', "/uploads/$id", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', "/uploads/$id", null, [], $this->token), 404, 'not_found');
        self::assertFileDoesNotExist($this->c->get(Spool::class)->path('uploads', "$id.part"));
        $jobs = array_column($this->db->all('SELECT type FROM jobs ORDER BY id'), 'type');
        self::assertSame(['storage.store', 'media.extract', 'preview.ensure'], $jobs);

        // gleiche Datei aus WhatsApp → exists, Herkunft ergänzt
        $body = $this->createBody($content, 'IMG-20240501-WA0001.jpg');
        $body['source']['relativePath'] = 'Android/media/com.whatsapp/WhatsApp/Media/WhatsApp Images/';
        $res = $this->request('POST', '/uploads', $body, [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        $d = $this->json($res);
        self::assertSame('exists', $d['status']);
        self::assertSame($m['id'], $d['media']['id']);
        self::assertCount(2, $d['media']['sources']);
        self::assertTrue($d['media']['sources'][0]['isPrimary']);
        self::assertSame('IMG_1.jpg', $d['media']['sources'][0]['originalFilename']);

        // /media/check
        $check = $this->json($this->request('POST', '/media/check', ['sha256' => [hash('sha256', $content), str_repeat('a', 64)]], [], $this->token));
        self::assertSame([hash('sha256', $content) => $m['id']], $check['existing']);
        $empty = $this->request('POST', '/media/check', ['sha256' => [str_repeat('b', 64)]], [], $this->token);
        self::assertSame('{"existing":{}}', (string) $empty->getBody());
    }

    public function testHashMismatchDiscardsUpload(): void
    {
        $content = random_bytes(5000);
        $body = $this->createBody($content);
        $body['sha256'] = hash('sha256', 'etwas anderes');
        $id = $this->json($this->request('POST', '/uploads', $body, [], $this->token))['uploadId'];
        self::assertSame(204, $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0'], $this->token)->getStatusCode());
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 422, 'hash_mismatch');
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertFileDoesNotExist($this->c->get(Spool::class)->path('uploads', "$id.part"));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
        // neu beginnen ist möglich
        $res = $this->request('POST', '/uploads', $body, [], $this->token);
        self::assertSame(201, $res->getStatusCode());
        self::assertNotSame($id, $this->json($res)['uploadId']);
    }

    public function testOversizeAndValidation(): void
    {
        $content = random_bytes(1000);
        $id = $this->json($this->request('POST', '/uploads', $this->createBody($content), [], $this->token))['uploadId'];
        $this->assertError($this->request('PATCH', "/uploads/$id", $content . 'x', ['Upload-Offset' => '0'], $this->token), 413, 'payload_too_large');
        self::assertSame(0, (int) $this->db->value('SELECT received FROM uploads'));
        self::assertSame(0, filesize($this->c->get(Spool::class)->path('uploads', "$id.part")));
        $this->assertError($this->request('PATCH', "/uploads/$id", 'x', [], $this->token), 400, 'bad_request');

        $bad = $this->createBody($content, 'dokument.pdf');
        unset($bad['meta']['mediaType']);
        $res = $this->request('POST', '/uploads', $bad, [], $this->token);
        $this->assertError($res, 422, 'validation_failed');
        self::assertArrayHasKey('source.originalFilename', $this->json($res)['error']['fields']);

        $bad = $this->createBody($content);
        $bad['sha256'] = 'xyz';
        $bad['meta']['latitude'] = 123.0;
        $bad['meta']['takenAt'] = 'gestern';
        $fields = $this->json($this->request('POST', '/uploads', $bad, [], $this->token))['error']['fields'];
        self::assertArrayHasKey('sha256', $fields);
        // unplausible optionale Metadaten führen nicht zu 422 (werden verworfen, Review 2 / Vertrag M1)
        self::assertArrayNotHasKey('meta.latitude', $fields);
        self::assertArrayNotHasKey('meta.takenAt', $fields);
    }

    public function testDeleteUploadAndMissingTakenAtFallback(): void
    {
        $content = random_bytes(2000);
        $body = $this->createBody($content);
        unset($body['meta']['takenAt'], $body['meta']['takenAtSource']);
        $id = $this->json($this->request('POST', '/uploads', $body, [], $this->token))['uploadId'];
        self::assertSame(204, $this->request('DELETE', "/uploads/$id", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0'], $this->token), 404, 'not_found');

        $id = $this->json($this->request('POST', '/uploads', $body, [], $this->token))['uploadId'];
        $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0'], $this->token);
        $m = $this->json($this->request('POST', "/uploads/$id/complete", null, [], $this->token))['media'];
        self::assertSame('2024-05-01T08:00:00Z', $m['takenAt']); // dateModified 1714550400
        self::assertSame('mediastore', $m['takenAtSource']);
    }

    public function testCompleteAfterParallelDuplicateReturns200(): void
    {
        $content = random_bytes(2000);
        $other = $this->login($this->uid, 'Tablet');
        $id = $this->json($this->request('POST', '/uploads', $this->createBody($content), [], $this->token))['uploadId'];
        $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0'], $this->token);
        // Gleiches Medium kommt inzwischen auf anderem Weg (z. B. Import) an
        [$path, $sha] = $this->spoolFile(10);
        file_put_contents($path, $content);
        $this->c->get(\Polder\Media\IngestService::class)->ingest($this->uid, $path, hash('sha256', $content, true),
            ['taken_at' => '2024-01-01T00:00:00Z'], ['origin' => 'device', 'original_filename' => 'x.jpg']);
        $res = $this->request('POST', "/uploads/$id/complete", null, [], $other);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media'));
    }

    public function testInsufficientStorage(): void
    {
        $this->c->set(Spool::class, new Spool(POLDER_TEST_TMP . '/spool', 101, 101));
        $this->assertError($this->request('POST', '/uploads', $this->createBody('abc'), [], $this->token), 507, 'insufficient_storage');
    }
}
