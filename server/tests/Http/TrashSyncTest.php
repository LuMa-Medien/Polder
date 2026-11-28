<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Maintenance\TrashPurgeHandler;
use Polder\Storage\StorageBox;

final class TrashSyncTest extends HttpTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    public function testTrashRestorePurgeAndRetention(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(1000), 'a.jpg');
        $b = $this->uploadViaApi($this->token, random_bytes(1001), 'b.jpg');
        $this->runJobs(['storage.store']);

        $m = $this->json($this->request('DELETE', "/media/$a", null, [], $this->token));
        self::assertNotNull($m['trashedAt']);
        $expected = (new \DateTimeImmutable($m['trashedAt']))->modify('+30 days')->format('Y-m-d\TH:i:s\Z');
        self::assertSame($expected, $m['purgeAt']);
        // im Papierkorb weiterhin in /media
        self::assertCount(2, $this->json($this->request('GET', '/media', null, [], $this->token))['items']);

        $m = $this->json($this->request('POST', "/media/$a/restore", null, [], $this->token));
        self::assertNull($m['trashedAt']);
        self::assertNull($m['purgeAt']);

        // endgültig nur aus dem Papierkorb
        $this->assertError($this->request('DELETE', "/trash/$a", null, [], $this->token), 409, 'conflict');
        $this->request('DELETE', "/media/$a", null, [], $this->token);
        self::assertSame(204, $this->request('DELETE', "/trash/$a", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', "/media/$a", null, [], $this->token), 404, 'not_found');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media_sources WHERE media_id = ?', [$a]));
        $blob = $this->db->one("SELECT * FROM blobs WHERE kind = 'original' AND state = 'deleting'");
        self::assertNotNull($blob);
        $boxFile = $this->c->get(StorageBox::class)->pathFor($blob['storage_key']);
        self::assertFileExists($boxFile);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'media_purged'"));

        // storage.delete: Box nicht erreichbar → später erneut
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        self::assertSame(['storage.delete:retry'], $this->runJobs(['storage.delete']));
        unlink(POLDER_TEST_TMP . '/storage.state');
        self::assertSame(['storage.delete'], $this->runJobs(['storage.delete']));
        self::assertFileDoesNotExist($boxFile);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob['id']]));

        // Frist: trash.purge löscht nur Abgelaufenes
        $this->request('DELETE', "/media/$b", null, [], $this->token);
        $this->c->get(TrashPurgeHandler::class)->handle([]);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media'));
        $this->db->exec("UPDATE media SET trashed_at = now() - interval '31 days'");
        $this->c->get(TrashPurgeHandler::class)->handle([]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
    }

    public function testBatchAndEmptyTrash(): void
    {
        $ids = [];
        for ($i = 0; $i < 4; $i++) {
            $ids[] = $this->uploadViaApi($this->token, random_bytes(100 + $i), "x$i.jpg");
        }
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$ids[0], $ids[1]], 'action' => 'favorite'], [], $this->token));
        self::assertCount(2, $res['media']);
        self::assertTrue($res['media'][0]['isFavorite']);
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$ids[0]], 'action' => 'archive'], [], $this->token));
        self::assertNotNull($res['media'][0]['archivedAt']);
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$ids[0]], 'action' => 'unarchive'], [], $this->token));
        self::assertNull($res['media'][0]['archivedAt']);

        $this->json($this->request('POST', '/media/batch', ['ids' => [$ids[0], $ids[1], $ids[2]], 'action' => 'trash'], [], $this->token));
        // purge: nur Medien im Papierkorb
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$ids[0], $ids[3]], 'action' => 'purge'], [], $this->token));
        self::assertSame([$ids[0]], $res['deleted']);
        self::assertSame([$ids[3]], array_column($res['media'], 'id'));

        $this->assertError($this->request('POST', '/media/batch', ['ids' => ['nope'], 'action' => 'trash'], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/media/batch', ['ids' => [$ids[1]], 'action' => 'explode'], [], $this->token), 422, 'validation_failed');

        self::assertSame(204, $this->request('POST', '/trash/empty', null, [], $this->token)->getStatusCode());
        self::assertSame([$ids[3]], array_column($this->db->all('SELECT id FROM media'), 'id'));
    }

    public function testPatchAndPagination(): void
    {
        $ids = [];
        foreach (['2024-01-01T10:00:00Z', '2024-03-01T10:00:00Z', '2024-02-01T10:00:00Z', '2024-02-01T10:00:00Z'] as $i => $t) {
            $ids[] = $this->uploadViaApi($this->token, random_bytes(200 + $i), "p$i.jpg", ['takenAt' => $t]);
        }
        $m = $this->json($this->request('PATCH', "/media/{$ids[0]}", ['isFavorite' => true, 'archived' => true, 'description' => 'Am See'], [], $this->token));
        self::assertTrue($m['isFavorite']);
        self::assertNotNull($m['archivedAt']);
        self::assertSame('Am See', $m['description']);
        $m = $this->json($this->request('PATCH', "/media/{$ids[0]}", ['description' => null, 'archived' => false], [], $this->token));
        self::assertNull($m['description']);
        self::assertNull($m['archivedAt']);
        $this->assertError($this->request('PATCH', "/media/{$ids[0]}", ['isFavorite' => 'ja'], [], $this->token), 422, 'validation_failed');

        $seen = [];
        $cursor = null;
        do {
            $page = $this->json($this->request('GET', '/media?limit=1' . ($cursor !== null ? '&cursor=' . urlencode($cursor) : ''), null, [], $this->token));
            self::assertLessThanOrEqual(1, count($page['items']));
            foreach ($page['items'] as $it) {
                $seen[] = $it['takenAt'];
            }
            $cursor = $page['nextCursor'];
        } while ($cursor !== null);
        self::assertSame(['2024-03-01T10:00:00Z', '2024-02-01T10:00:00Z', '2024-02-01T10:00:00Z', '2024-01-01T10:00:00Z'], $seen);
        $this->assertError($this->request('GET', '/media?cursor=kaputt', null, [], $this->token), 400, 'bad_request');
    }

    public function testSyncFeedDedupesAndReportsDeletions(): void
    {
        $state = $this->json($this->request('GET', '/sync/state', null, [], $this->token));
        self::assertMatchesRegularExpression('/^\d+-0$/', $state['cursor']); // Cursor ist für die App undurchsichtig
        self::assertSame(32, strlen($state['sourceRulesVersion']));

        $a = $this->uploadViaApi($this->token, random_bytes(300), 'a.jpg');
        $b = $this->uploadViaApi($this->token, random_bytes(301), 'b.jpg');
        $this->request('PATCH', "/media/$a", ['isFavorite' => true], [], $this->token);
        $album = (string) $this->db->value("INSERT INTO albums (user_id, origin, external_ref, title) VALUES (?, 'google_takeout', 'x', 'Urlaub') RETURNING id", [$this->uid]);
        $this->db->exec('INSERT INTO album_items (album_id, media_id) VALUES (?, ?)', [$album, $a]);
        $person = (string) $this->db->value('INSERT INTO people (user_id, name) VALUES (?, ?) RETURNING id', [$this->uid, 'Lisa']);
        $this->db->exec('INSERT INTO media_people (media_id, person_id) VALUES (?, ?)', [$b, $person]);

        $feed = $this->json($this->request('GET', '/sync/changes?cursor=0', null, [], $this->token));
        self::assertFalse($feed['hasMore']);
        self::assertCount(2, $feed['media']); // viele Einträge je Medium → dedupliziert
        $byId = array_column($feed['media'], null, 'id');
        self::assertTrue($byId[$a]['isFavorite']);
        self::assertSame([$album], $byId[$a]['albumIds']);
        self::assertSame([$person], $byId[$b]['personIds']);
        self::assertSame('Urlaub', $feed['albums'][0]['title']);
        self::assertSame(1, $feed['albums'][0]['mediaCount']);
        self::assertSame($a, $feed['albums'][0]['coverMediaId']);
        self::assertSame(['id' => $person, 'name' => 'Lisa', 'mediaCount' => 1, 'coverMediaId' => $b], $feed['people'][0]);
        self::assertSame($state['sourceRulesVersion'], $feed['sourceRulesVersion']);
        $cursor = $feed['cursor'];
        self::assertSame($cursor, $this->json($this->request('GET', '/sync/state', null, [], $this->token))['cursor']);

        // Seitenweise
        $page = $this->json($this->request('GET', '/sync/changes?cursor=0&limit=1', null, [], $this->token));
        self::assertTrue($page['hasMore']);
        self::assertCount(1, $page['media']);

        // Löschen erscheint als deleted*
        $this->request('DELETE', "/media/$b", null, [], $this->token);
        $this->request('DELETE', "/trash/$b", null, [], $this->token);
        $this->db->exec('DELETE FROM albums WHERE id = ?', [$album]);
        $feed = $this->json($this->request('GET', "/sync/changes?cursor=$cursor", null, [], $this->token));
        self::assertSame([$b], $feed['deletedMedia']);
        self::assertSame([$album], $feed['deletedAlbums']);
        self::assertSame([$a], array_column($feed['media'], 'id')); // Album-Zuordnung entfernt → a geändert
        self::assertSame([], $feed['media'][0]['albumIds']);

        // Albums/People-Endpunkte
        self::assertSame([], $this->json($this->request('GET', '/albums', null, [], $this->token))['albums']);
        self::assertSame('Lisa', $this->json($this->request('GET', '/people', null, [], $this->token))['people'][0]['name']);
        self::assertSame([], $this->json($this->request('GET', "/people/$person/media", null, [], $this->token))['items']);

        $rules = $this->json($this->request('GET', '/source-rules', null, [], $this->token));
        self::assertSame($state['sourceRulesVersion'], $rules['version']);
        self::assertSame('google_import', $rules['rules'][0]['categoryKey']);
        self::assertSame('origin', $rules['rules'][0]['field']);
        self::assertContains('ownerPackageName', array_column($rules['rules'], 'field'));
        $this->db->exec("UPDATE source_rules SET pattern = '^com\\.whatsapp$' WHERE category_key = 'whatsapp' AND priority = 100");
        self::assertNotSame($rules['version'], $this->json($this->request('GET', '/source-rules', null, [], $this->token))['version']);
        $this->db->exec("UPDATE source_rules SET pattern = '^com\\.whatsapp(\\.w4b)?$' WHERE category_key = 'whatsapp' AND priority = 100");
    }

    public function testAlbumMediaList(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(300), 'a.jpg');
        $this->uploadViaApi($this->token, random_bytes(301), 'b.jpg');
        $album = (string) $this->db->value("INSERT INTO albums (user_id, origin, external_ref, title, description) VALUES (?, 'google_takeout', 'y', 'Hochzeit', 'Schön') RETURNING id", [$this->uid]);
        $this->db->exec('INSERT INTO album_items (album_id, media_id) VALUES (?, ?)', [$album, $a]);
        $list = $this->json($this->request('GET', "/albums/$album/media", null, [], $this->token));
        self::assertSame([$a], array_column($list['items'], 'id'));
        self::assertNull($list['nextCursor']);
        $albums = $this->json($this->request('GET', '/albums', null, [], $this->token))['albums'];
        self::assertSame('Schön', $albums[0]['description']);
        self::assertSame('google_takeout', $albums[0]['origin']);
    }
}
