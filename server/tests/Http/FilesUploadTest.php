<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Storage\StorageBox;

final class FilesUploadTest extends FilesTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid, 'Galaxy S24');
    }

    public function testUploadStoreAndDownloadWithRange(): void
    {
        $dir = $this->mkdir($this->token, 'Belege');
        $content = random_bytes(2_500_000);
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'parentId' => $dir['id'],
            'name' => 'Rechnung.pdf', 'modifiedAt' => '2024-05-01T08:00:00Z', 'origin' => 'android_backup',
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $up = $this->json($res);
        self::assertSame('upload', $up['status']);
        self::assertSame(0, $up['offset']);
        self::assertSame(8388608, $up['chunkSize']);

        // erneuter Aufruf für dasselbe Ziel setzt den Upload fort
        $half = 1_000_000;
        $this->request('PATCH', '/uploads/' . $up['uploadId'], substr($content, 0, $half), ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        $again = $this->json($this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'parentId' => $dir['id'], 'name' => 'rechnung.PDF',
            'modifiedAt' => '2024-05-01T10:00:00+02:00', 'origin' => 'android_backup',
        ], [], $this->token));
        self::assertSame($up['uploadId'], $again['uploadId']);
        self::assertSame($half, $again['offset']);
        $head = $this->request('HEAD', '/uploads/' . $up['uploadId'], null, [], $this->token);
        self::assertSame((string) $half, $head->getHeaderLine('Upload-Offset'));
        $this->request('PATCH', '/uploads/' . $up['uploadId'], substr($content, $half), ['Upload-Offset' => (string) $half, 'Content-Type' => 'application/offset+octet-stream'], $this->token);

        // derselbe Inhalt parallel in einen anderen Ordner: eigener Upload (anderes Ziel)
        $other = $this->json($this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'name' => 'Kopie.pdf',
        ], [], $this->token));
        self::assertNotSame($up['uploadId'], $other['uploadId']);
        // … und ein Medien-Upload desselben Inhalts stört nicht
        $media = $this->json($this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'source' => ['originalFilename' => 'x.jpg'],
        ], [], $this->token));
        self::assertNotSame($up['uploadId'], $media['uploadId']);

        $res = $this->request('POST', '/uploads/' . $up['uploadId'] . '/complete', null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $file = $this->json($res)['file'];
        // der letzte Aufruf für das Ziel bestimmt die Schreibweise des Namens
        self::assertSame('rechnung.PDF', $file['name']);
        self::assertSame($dir['id'], $file['parentId']);
        self::assertSame('file', $file['kind']);
        self::assertSame(strlen($content), $file['size']);
        self::assertSame('application/pdf', $file['mimeType']);
        self::assertSame(hash('sha256', $content), $file['sha256']);
        self::assertSame('2024-05-01T08:00:00Z', $file['modifiedAt']);
        self::assertSame('android_backup', $file['origin']);
        self::assertSame('pending', $file['backupState']);
        self::assertNotNull($file['versionId']);
        self::assertSame('complete', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$up['uploadId']]));
        self::assertFileDoesNotExist(POLDER_TEST_TMP . '/spool/uploads/' . $up['uploadId'] . '.part');
        $v = $this->db->one('SELECT * FROM file_versions WHERE id = ?', [$file['versionId']]);
        self::assertSame('Galaxy S24', $v['device_name']);
        self::assertSame($this->uid, (int) $v['created_by']);

        // aus dem Spool lesen (noch nicht gesichert)
        $res = $this->download($file['id'], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($content, (string) $res->getBody());
        self::assertSame("attachment; filename*=UTF-8''rechnung.PDF", $res->getHeaderLine('Content-Disposition'));
        self::assertSame('"' . hash('sha256', $content) . '"', $res->getHeaderLine('ETag'));

        // Speicher-Job: LMC1 auf der Box, geprüft, Spool frei
        $this->runJobs(['storage.store']);
        $blob = $this->db->one("SELECT * FROM blobs WHERE kind = 'file'");
        self::assertSame('verified', $blob['state']);
        self::assertNull($blob['spool_path']);
        $reader = new LmcReader($this->c->get(StorageBox::class)->pathFor((string) $blob['storage_key']), $this->c->get(KeyRing::class));
        $meta = $reader->meta();
        self::assertSame('file', $meta['kind']);
        self::assertSame('rechnung.PDF', $meta['name']);
        self::assertSame('Belege', $meta['folder']);
        self::assertSame(hash('sha256', $content), $meta['sha256']);
        self::assertSame('application/pdf', $meta['mime']);
        self::assertSame('android_backup', $meta['origin']);
        self::assertSame('verified', $this->getJson('/files/nodes/' . $file['id'], $this->token)['backupState']);
        // Feed meldet den Wechsel des Sicherungsstatus
        self::assertGreaterThanOrEqual(1, (int) $this->db->value("SELECT count(*) FROM changes WHERE entity = 'file' AND entity_id = ?", [$file['id']]));

        // von der Box: ganz, Bereich, Ende, 304, 416
        $res = $this->download($file['id'], $this->token);
        self::assertSame($content, (string) $res->getBody());
        $res = $this->download($file['id'], $this->token, ['Range' => 'bytes=1048570-1048590']);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame('bytes 1048570-1048590/' . strlen($content), $res->getHeaderLine('Content-Range'));
        self::assertSame(substr($content, 1048570, 21), (string) $res->getBody());
        $res = $this->download($file['id'], $this->token, ['Range' => 'bytes=-10']);
        self::assertSame(substr($content, -10), (string) $res->getBody());
        self::assertSame(304, $this->download($file['id'], $this->token, ['If-None-Match' => '"' . hash('sha256', $content) . '"'])->getStatusCode());
        self::assertSame(416, $this->download($file['id'], $this->token, ['Range' => 'bytes=99999999-'])->getStatusCode());
        // Ordner lassen sich nicht als Datei laden
        $this->assertError($this->download($dir['id'], $this->token), 409, 'conflict');

        // Box weg → 503
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        $this->assertError($this->download($file['id'], $this->token), 503, 'storage_unavailable');
        unlink(POLDER_TEST_TMP . '/storage.state');
    }

    public function testDedupeVersionsAndConflictRules(): void
    {
        $one = random_bytes(5000);
        $two = random_bytes(6000);
        $a = $this->uploadFile($this->token, $one, 'a.bin');
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_contents'));

        // gleicher Inhalt, anderer Name: „exists“, kein neuer Blob
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $one), 'size' => 5000, 'name' => 'b.bin'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('exists', $this->json($res)['status']);
        $b = $this->json($res)['file'];
        self::assertNotSame($a['id'], $b['id']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file'"));

        // gleicher Name + gleicher Inhalt → keine neue Version
        $same = $this->json($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $one), 'size' => 5000, 'name' => 'A.BIN'], [], $this->token));
        self::assertSame('exists', $same['status']);
        self::assertSame($a['versionId'], $same['file']['versionId']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE node_id = ?', [$a['id']]));

        // gleicher Name + neuer Inhalt → neue Version (onConflict version ist Standard)
        $res = $this->uploadFileRaw($this->token, $two, 'a.bin');
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $a2 = $this->json($res)['file'];
        self::assertSame($a['id'], $a2['id']);
        self::assertNotSame($a['versionId'], $a2['versionId']);
        self::assertSame(6000, $a2['size']);
        $versions = $this->getJson('/files/nodes/' . $a['id'] . '/versions', $this->token)['versions'];
        self::assertCount(2, $versions);
        self::assertTrue($versions[0]['current']);
        self::assertSame(hash('sha256', $two), $versions[0]['sha256']);
        self::assertSame(['id' => $this->uid, 'displayName' => 'Test'], $versions[0]['createdBy']);
        self::assertSame('Galaxy S24', $versions[1]['deviceName']);

        // alte Version laden
        $res = $this->request('GET', '/files/nodes/' . $a['id'] . '/content?version=' . $versions[1]['id'], null, [], $this->token);
        self::assertSame($one, (string) $res->getBody());
        $this->assertError($this->request('GET', '/files/nodes/' . $a['id'] . '/content?version=' . $b['versionId'], null, [], $this->token), 404, 'not_found');

        // rename → „a (2).bin“; fail → 409 name_exists vor der Übertragung
        $r = $this->uploadFile($this->token, random_bytes(10), 'a.bin', null, ['onConflict' => 'rename']);
        self::assertSame('a (2).bin', $r['name']);
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'neu'), 'size' => 3, 'name' => 'a.bin', 'onConflict' => 'fail'], [], $this->token);
        $this->assertError($res, 409, 'name_exists');
        self::assertSame($a['id'], $this->json($res)['error']['existingId']);
        // Ordner gleichen Namens lässt sich nicht versionieren
        $this->mkdir($this->token, 'Ordner');
        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'x'), 'size' => 1, 'name' => 'ordner'], [], $this->token), 409, 'name_exists');

        // baseVersionId: passt → neue Version; passt nicht → 409 version_conflict mit currentVersionId
        $three = random_bytes(700);
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $three), 'size' => 700, 'name' => 'a.bin', 'baseVersionId' => $a['versionId']], [], $this->token);
        $this->assertError($res, 409, 'version_conflict');
        self::assertSame($a2['versionId'], $this->json($res)['error']['currentVersionId']);
        $a3 = $this->uploadFile($this->token, $three, 'a.bin', null, ['baseVersionId' => $a2['versionId']]);
        self::assertSame($a['id'], $a3['id']);
        self::assertCount(3, $this->getJson('/files/nodes/' . $a['id'] . '/versions', $this->token)['versions']);

        // Version wiederherstellen = neue Version mit altem Inhalt
        $r = $this->json($this->request('POST', '/files/nodes/' . $a['id'] . '/versions/' . $versions[1]['id'] . '/restore', null, [], $this->token));
        self::assertSame(hash('sha256', $one), $r['sha256']);
        self::assertCount(4, $this->getJson('/files/nodes/' . $a['id'] . '/versions', $this->token)['versions']);
        self::assertSame($one, (string) $this->download($a['id'], $this->token)->getBody());
        self::assertSame(['bytes' => 6000 + 700 + 5000], $this->getJson('/files/usage', $this->token)['versions']);
    }

    public function testConflictAtCompleteKeepsTheContent(): void
    {
        $base = $this->uploadFile($this->token, 'v1', 'sync.txt');
        $local = random_bytes(3000);
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $local), 'size' => 3000, 'name' => 'sync.txt', 'baseVersionId' => $base['versionId'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $uploadId = $this->json($res)['uploadId'];
        $this->request('PATCH', "/uploads/$uploadId", $local, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        // inzwischen ändert ein anderes Gerät die Datei
        $remote = $this->uploadFile($this->token, 'v2 vom anderen Gerät', 'sync.txt');
        $res = $this->request('POST', "/uploads/$uploadId/complete", null, [], $this->token);
        $this->assertError($res, 409, 'version_conflict');
        self::assertSame($remote['versionId'], $this->json($res)['error']['currentVersionId']);
        self::assertSame('complete', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$uploadId]));
        // Konfliktkopie ohne erneute Übertragung
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $local), 'size' => 3000, 'name' => 'sync (Konflikt Pixel 2024-05-01).txt'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('exists', $this->json($res)['status']);
        self::assertSame($local, (string) $this->download($this->json($res)['file']['id'], $this->token)->getBody());
    }

    public function testEmptyFilesHashMismatchAndValidation(): void
    {
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', ''), 'size' => 0, 'name' => 'leer.txt'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $empty = $this->json($res);
        self::assertSame('exists', $empty['status']);
        self::assertSame(0, $empty['file']['size']);
        self::assertSame('text/plain', $empty['file']['mimeType']);
        $res = $this->download($empty['file']['id'], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody());
        self::assertSame('0', $res->getHeaderLine('Content-Length'));
        // zweite leere Datei teilt den Inhalt
        $this->json($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', ''), 'size' => 0, 'name' => 'leer2.txt'], [], $this->token));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file'"));
        // leere Datei wird ebenfalls gesichert
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->db->value("SELECT state FROM blobs WHERE kind = 'file'"));
        self::assertSame('', (string) $this->download($empty['file']['id'], $this->token)->getBody());

        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'x'), 'size' => 0, 'name' => 'l.txt'], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => 'abc', 'size' => 1, 'name' => 'l.txt'], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'x'), 'size' => 1, 'name' => 'a/b'], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'x'), 'size' => 1, 'name' => 'x', 'onConflict' => 'egal'], [], $this->token), 422, 'validation_failed');

        // falscher Inhalt → 422 hash_mismatch, Upload verworfen
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'richtig'), 'size' => 7, 'name' => 'x.txt'], [], $this->token);
        $id = $this->json($res)['uploadId'];
        $this->request('PATCH', "/uploads/$id", 'falsch!', ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 422, 'hash_mismatch');
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 404, 'not_found');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE name = 'x.txt'"));
    }

    public function testSpoolProtection(): void
    {
        $this->c->set(\Polder\Storage\Spool::class, new \Polder\Storage\Spool(POLDER_TEST_TMP . '/spool', 100, 100));
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'abc'), 'size' => 3, 'name' => 'x.txt'], [], $this->token);
        $this->assertError($res, 507, 'insufficient_storage');
        self::assertSame('3600', $res->getHeaderLine('Retry-After'));
    }

    public function testUploadIntoTrashedOrMissingFolder(): void
    {
        $dir = $this->mkdir($this->token, 'Weg');
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'abc'), 'size' => 3, 'parentId' => $dir['id'], 'name' => 'x.txt'], [], $this->token);
        $id = $this->json($res)['uploadId'];
        $this->request('PATCH', "/uploads/$id", 'abc', ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        $this->request('DELETE', '/files/nodes/' . $dir['id'], null, [], $this->token);
        // Ordner inzwischen im Papierkorb: nichts anlegen, Upload bleibt offen
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 409, 'conflict');
        self::assertSame('open', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file'"));
        $this->assertError($this->request('POST', '/files/uploads', ['sha256' => hash('sha256', 'x'), 'size' => 1, 'parentId' => $dir['id'], 'name' => 'y'], [], $this->token), 409, 'conflict');
    }
}
