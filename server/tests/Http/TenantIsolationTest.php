<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

/**
 * Nutzer B darf von Nutzer A nichts sehen oder ändern – Antwort immer 404 (wie „gibt es nicht“).
 */
final class TenantIsolationTest extends HttpTestCase
{
    public function testUserBCannotAccessAnythingOfUserA(): void
    {
        $ua = $this->createUser('active', 'a@example.org');
        $ub = $this->createUser('active', 'b@example.org');
        $ta = $this->login($ua, 'A-Handy');
        $tb = $this->login($ub, 'B-Handy');

        $content = random_bytes(4000);
        $media = $this->uploadViaApi($ta, $content, 'privat.jpg');
        $thumb = MediaFlowTest::webp();
        self::assertSame(204, $this->request('PUT', "/media/$media/previews/thumb", $thumb, ['Content-Type' => 'image/webp'], $ta)->getStatusCode());
        $this->runJobs(['packs.build', 'storage.store']);
        $packId = (string) $this->db->value('SELECT id FROM preview_packs');

        // offener Upload von A
        $open = random_bytes(500);
        $uploadId = $this->json($this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $open), 'size' => 500, 'source' => ['originalFilename' => 'offen.jpg'],
        ], [], $ta))['uploadId'];
        $sessionA = (string) $this->db->value('SELECT id FROM sessions WHERE user_id = ?', [$ua]);
        $album = (string) $this->db->value("INSERT INTO albums (user_id, origin, external_ref, title) VALUES (?, 'google_takeout', 'a', 'A-Album') RETURNING id", [$ua]);
        $this->db->exec('INSERT INTO album_items (album_id, media_id) VALUES (?, ?)', [$album, $media]);
        $person = (string) $this->db->value('INSERT INTO people (user_id, name) VALUES (?, ?) RETURNING id', [$ua, 'Oma']);
        $this->db->exec('INSERT INTO media_people (media_id, person_id) VALUES (?, ?)', [$media, $person]);

        $checks = [
            ['GET', "/media/$media", null, []],
            ['PATCH', "/media/$media", ['isFavorite' => true], []],
            ['DELETE', "/media/$media", null, []],
            ['POST', "/media/$media/restore", null, []],
            ['GET', "/media/$media/original", null, []],
            ['GET', "/media/$media/original", null, ['Range' => 'bytes=0-10']],
            ['GET', "/media/$media/previews/thumb", null, []],
            ['PUT', "/media/$media/previews/large", $thumb, ['Content-Type' => 'image/webp']],
            ['DELETE', "/trash/$media", null, []],
            ['GET', "/uploads/$uploadId", null, []],
            ['PATCH', "/uploads/$uploadId", $open, ['Upload-Offset' => '0']],
            ['POST', "/uploads/$uploadId/complete", null, []],
            ['DELETE', "/uploads/$uploadId", null, []],
            ['DELETE', "/sessions/$sessionA", null, []],
            ['GET', "/packs/$packId", null, []],
            ['GET', "/albums/$album/media", null, []],
            ['GET', "/people/$person/media", null, []],
        ];
        foreach ($checks as [$method, $path, $body, $headers]) {
            $res = $this->request($method, $path, $body, $headers, $tb);
            self::assertSame(404, $res->getStatusCode(), "$method $path");
            self::assertSame('not_found', $this->json($res)['error']['code'], "$method $path");
        }
        self::assertSame(404, $this->request('HEAD', "/uploads/$uploadId", null, [], $tb)->getStatusCode());

        // Listen und Feeds von B enthalten nichts von A
        self::assertSame([], $this->json($this->request('GET', '/media', null, [], $tb))['items']);
        self::assertSame([], $this->json($this->request('GET', '/albums', null, [], $tb))['albums']);
        self::assertSame([], $this->json($this->request('GET', '/people', null, [], $tb))['people']);
        self::assertSame([], $this->json($this->request('GET', '/packs', null, [], $tb))['packs']);
        self::assertMatchesRegularExpression('/^\d+-\d+$/', $this->json($this->request('GET', '/sync/state', null, [], $tb))['cursor']);
        $feed = $this->json($this->request('GET', '/sync/changes?cursor=0', null, [], $tb));
        self::assertSame([], $feed['media']);
        self::assertSame([], $feed['deletedMedia']);
        self::assertSame(1, count($this->json($this->request('GET', '/sessions', null, [], $tb))['sessions']));
        self::assertSame('{"existing":{}}', (string) $this->request('POST', '/media/check', ['sha256' => [hash('sha256', $content)]], [], $tb)->getBody());

        // Batch mit fremden IDs wirkt nicht
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$media], 'action' => 'trash'], [], $tb));
        self::assertSame(['media' => [], 'deleted' => []], $res);
        $this->db->exec('UPDATE media SET trashed_at = now()');
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$media], 'action' => 'purge'], [], $tb));
        self::assertSame([], $res['deleted']);
        self::assertSame(204, $this->request('POST', '/trash/empty', null, [], $tb)->getStatusCode());
        $this->db->exec('UPDATE media SET trashed_at = NULL');

        // Gleiche Datei bei B ist ein eigenes Medium (Duplikate nur je Nutzer)
        $mediaB = $this->uploadViaApi($tb, $content, 'auch.jpg');
        self::assertNotSame($media, $mediaB);

        // A ist unverändert
        $m = $this->json($this->request('GET', "/media/$media", null, [], $ta));
        self::assertFalse($m['isFavorite']);
        self::assertNull($m['trashedAt']);
        self::assertSame(200, $this->request('GET', "/uploads/$uploadId", null, [], $ta)->getStatusCode());
        self::assertCount(1, $this->json($this->request('GET', '/sessions', null, [], $ta))['sessions']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM sessions WHERE user_id = ? AND revoked_at IS NULL', [$ua]));
        self::assertSame($thumb, (string) $this->request('GET', "/media/$media/previews/thumb", null, [], $ta)->getBody());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM previews WHERE media_id = ?', [$media]));
    }
}
