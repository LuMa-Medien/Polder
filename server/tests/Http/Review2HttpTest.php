<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Maintenance\TrashEmptyHandler;
use Polder\Media\SyncService;
use Polder\Upload\UploadService;

/**
 * Review Runde 2 – API: Änderungs-Feed (Reihenfolge, cursor_invalid, Bereinigung), Uploads
 * (nachsichtige Metadaten, Hash-Zwischenstand, Reservierung), Papierkorb, Fehlercodes.
 */
final class Review2HttpTest extends HttpTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    /** @return array<string, mixed> */
    private function feed(string $cursor, int $limit = 500): array
    {
        return $this->json($this->request('GET', '/sync/changes?limit=' . $limit . '&cursor=' . rawurlencode($cursor), null, [], $this->token));
    }

    // H1: Sortierung nach xid8, nicht nach der Textform („10001“ < „9998“)
    public function testFeedOrderAcrossDigitBoundary(): void
    {
        $a = '11111111-1111-4111-8111-111111111111';
        $b = '22222222-2222-4222-8222-222222222222';
        // Stellengrenze unterhalb der ältesten laufenden Transaktion wählen (frische Cluster haben kleine xids)
        $xmin = (int) $this->db->value('SELECT pg_snapshot_xmin(pg_current_snapshot())::text');
        $p = 10 ** (strlen((string) $xmin) - 1);
        if ($p + 1 >= $xmin) {
            $p = intdiv($p, 10);
        }
        self::assertGreaterThanOrEqual(10, $p);
        $this->db->exec("INSERT INTO changes (user_id, entity, entity_id, op, txid) VALUES (?, 'album', ?, 'upsert', ?::xid8)", [$this->uid, $a, (string) ($p - 2)]);
        $this->db->exec("INSERT INTO changes (user_id, entity, entity_id, op, txid) VALUES (?, 'album', ?, 'upsert', ?::xid8)", [$this->uid, $b, (string) ($p + 1)]);
        $seen = [];
        $cursor = '';
        for ($i = 0; $i < 5; $i++) {
            $r = $this->c->get(SyncService::class)->changes($this->uid, $cursor, 1);
            array_push($seen, ...$r['deletedAlbums']);
            $cursor = (string) $r['cursor'];
            if (!$r['hasMore']) {
                break;
            }
        }
        self::assertSame([$a, $b], $seen);
    }

    // Vertrag N3: Cursor aus der Zukunft → 409 cursor_invalid
    public function testCursorFromTheFutureIsRejected(): void
    {
        $state = $this->json($this->request('GET', '/sync/state', null, [], $this->token));
        [$x] = explode('-', (string) $state['cursor']);
        $future = ((int) $x + 1000000) . '-0';
        $this->assertError($this->request('GET', '/sync/changes?cursor=' . $future, null, [], $this->token), 409, 'cursor_invalid');
        $this->assertError($this->request('GET', '/sync/changes?cursor=999999999', null, [], $this->token), 409, 'cursor_invalid');
        self::assertSame(200, $this->request('GET', '/sync/changes?cursor=' . $state['cursor'], null, [], $this->token)->getStatusCode());
    }

    // N10/N3: Bereinigung des Änderungsprotokolls; ältere Cursor → cursor_invalid, aktuelle laufen weiter
    public function testPrunedHistoryInvalidatesOldCursors(): void
    {
        $old = $this->feed('')['cursor'];
        $this->uploadViaApi($this->token, random_bytes(1500), 'a.jpg');
        $this->db->exec("UPDATE changes SET created_at = now() - interval '400 days'");
        $mid = $this->feed((string) $old)['cursor'];
        $this->uploadViaApi($this->token, random_bytes(1600), 'b.jpg');
        $deleted = $this->c->get(SyncService::class)->prune(365);
        self::assertGreaterThan(0, $deleted);
        $this->assertError($this->request('GET', '/sync/changes?cursor=' . rawurlencode((string) $old), null, [], $this->token), 409, 'cursor_invalid');
        $this->assertError($this->request('GET', '/sync/changes?cursor=', null, [], $this->token), 409, 'cursor_invalid');
        $r = $this->feed((string) $mid);
        self::assertCount(1, $r['media']);
    }

    // M1: Löschen einer Sitzung erzeugt keine Feed-Einträge
    public function testSessionDeleteDoesNotFloodFeed(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->uploadViaApi($this->token, random_bytes(1000 + $i), "IMG_$i.jpg");
        }
        $before = (int) $this->db->value('SELECT count(*) FROM changes WHERE user_id = ?', [$this->uid]);
        $this->db->exec('DELETE FROM sessions WHERE user_id = ?', [$this->uid]);
        self::assertSame($before, (int) $this->db->value('SELECT count(*) FROM changes WHERE user_id = ?', [$this->uid]));
        // sichtbare Änderungen an der Herkunft erscheinen weiterhin
        $this->db->exec("UPDATE media_sources SET bucket_display_name = 'Neu' WHERE user_id = ?", [$this->uid]);
        self::assertSame($before + 3, (int) $this->db->value('SELECT count(*) FROM changes WHERE user_id = ?', [$this->uid]));
    }

    // Vertrag M1: unplausible optionale Metadaten → verwerfen, Upload annehmen; Dateiname → Basisname
    public function testImplausibleOptionalMetaIsDroppedNotRejected(): void
    {
        $content = random_bytes(2500);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'source' => ['originalFilename' => 'DCIM\\Camera/IMG_7.jpg'],
            'meta' => [
                'mediaType' => 'image', 'takenAt' => '2024-05-01T08:00:00Z',
                'latitude' => 123.0, 'longitude' => 11.5, 'altitude' => 999999.0,
                'takenAtOffsetMin' => 2000, 'durationMs' => -5, 'width' => 0, 'height' => 3000,
            ],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        $meta = json_decode((string) $this->db->value('SELECT metadata FROM uploads WHERE id = ?', [$id]), true);
        self::assertSame('IMG_7.jpg', $meta['source']['originalFilename']);
        foreach (['latitude', 'longitude', 'altitude', 'takenAtOffsetMin', 'durationMs', 'width', 'height'] as $k) {
            self::assertArrayNotHasKey($k, $meta['meta'], $k);
        }
        self::assertSame('2024-05-01T08:00:00.000000+00:00', $meta['meta']['takenAt']);

        // Pflichtfelder bleiben streng
        $this->assertError($this->request('POST', '/uploads', ['sha256' => 'x', 'size' => 0, 'source' => ['originalFilename' => '/']], [], $this->token), 422, 'validation_failed');
    }

    // N11: SHA-256 laufend mitgerechnet; nach Absturz (Datei kürzer) wird beim Abschluss neu gerechnet
    public function testUploadHashIsComputedIncrementally(): void
    {
        $content = random_bytes(3000);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'x.jpg'], 'meta' => ['takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $id = (string) $this->json($res)['uploadId'];
        $patch = fn (string $chunk, int $offset, ?string $uid = null) => $this->request('PATCH', '/uploads/' . ($uid ?? $id), $chunk, ['Upload-Offset' => (string) $offset, 'Content-Type' => 'application/offset+octet-stream'], $this->token);
        self::assertSame(204, $patch(substr($content, 0, 1000), 0)->getStatusCode());
        self::assertNotNull($this->db->value('SELECT hash_state FROM uploads WHERE id = ?', [$id]));

        // „Absturz“: Datei kürzer als bestätigt → Zwischenstand verworfen, Offset zurück
        $path = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);
        $fh = fopen($path, 'r+b');
        self::assertNotFalse($fh);
        ftruncate($fh, 500);
        fclose($fh);
        $this->assertError($patch(substr($content, 1000), 1000), 409, 'offset_mismatch');
        self::assertNull($this->db->value('SELECT hash_state FROM uploads WHERE id = ?', [$id]));
        self::assertSame(204, $patch(substr($content, 500), 500)->getStatusCode());
        $res = $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());

        // normaler Fall: Abschluss mit Zwischenstand
        $c2 = random_bytes(2000);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $c2), 'size' => strlen($c2),
            'source' => ['originalFilename' => 'z.jpg'], 'meta' => ['takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $id = (string) $this->json($res)['uploadId'];
        self::assertSame(204, $patch($c2, 0, $id)->getStatusCode());
        self::assertNotNull($this->db->value('SELECT hash_state FROM uploads WHERE id = ?', [$id]));
        self::assertSame(201, $this->request('POST', "/uploads/$id/complete", null, [], $this->token)->getStatusCode());
    }

    // N11: ruhende offene Uploads reservieren keinen Spool-Platz
    public function testIdleUploadsDoNotReserveSpool(): void
    {
        $this->db->exec(
            "INSERT INTO uploads (user_id, sha256, size, spool_path, metadata, expires_at, updated_at)
             VALUES (?, '\\x00', ?, '/tmp/x', '{}', now() + interval '6 days', now() - interval '2 days')",
            [$this->uid, 100 * 1024 ** 4],
        );
        $content = random_bytes(1000);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'y.jpg'], 'meta' => ['takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(UploadService::CHUNK_SIZE, $this->json($res)['chunkSize']);
    }

    // M9: großer Papierkorb wird im Hintergrund geleert
    public function testLargeTrashIsEmptiedInBackground(): void
    {
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = $this->uploadViaApi($this->token, random_bytes(900 + $i), "t$i.jpg");
        }
        $this->db->exec('UPDATE media SET trashed_at = now() - interval \'1 minute\' WHERE user_id = ?', [$this->uid]);
        // Grenze im Test: alles über 50 → hier künstlich per Job, Handler selbst prüfen
        $res = $this->request('POST', '/trash/empty', null, [], $this->token);
        self::assertSame(204, $res->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$this->uid]));

        $more = [];
        for ($i = 0; $i < 3; $i++) {
            $more[] = $this->uploadViaApi($this->token, random_bytes(800 + $i), "u$i.jpg");
        }
        $this->db->exec('UPDATE media SET trashed_at = now() - interval \'1 minute\' WHERE user_id = ?', [$this->uid]);
        $this->c->get(TrashEmptyHandler::class)->handle(['user_id' => $this->uid, 'before' => gmdate('c')]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$this->uid]));
        self::assertCount(3, $more);
    }

    public function testTrashEmptyQueuesJobAboveInlineLimit(): void
    {
        $this->db->exec(
            "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state)
             SELECT ('00000000-0000-4000-8000-' || lpad(g::text, 12, '0'))::uuid, ?, 1, 'data/00/' || lpad(g::text, 32, '0'), 'original', 1, 'verified'
             FROM generate_series(1, 60) g",
            [$this->uid],
        );
        $this->db->exec(
            "INSERT INTO media (user_id, original_blob_id, sha256, media_type, mime, size, taken_at, trashed_at)
             SELECT ?, ('00000000-0000-4000-8000-' || lpad(g::text, 12, '0'))::uuid, sha256(g::text::bytea), 'image', 'image/jpeg', 1, now(), now() - interval '1 minute'
             FROM generate_series(1, 60) g",
            [$this->uid],
        );
        self::assertSame(204, $this->request('POST', '/trash/empty', null, [], $this->token)->getStatusCode());
        self::assertSame(10, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$this->uid]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'trash.empty' AND state = 'queued'"));
        $this->runJobs(['trash.empty']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$this->uid]));
    }

    // Vertrag N5: 405 → method_not_allowed; „large“ wird für alle Medien angenommen
    public function testMethodNotAllowedCodeAndLargePreviewForAnyMedia(): void
    {
        $this->assertError($this->request('PUT', '/sync/state', null, [], $this->token), 405, 'method_not_allowed');
        $m = $this->uploadViaApi($this->token, random_bytes(1200), 'plain.jpg');
        $webp = 'RIFF' . pack('V', 20) . 'WEBPVP8 ' . str_repeat('x', 30);
        $res = $this->request('PUT', "/media/$m/previews/large", $webp, ['Content-Type' => 'image/webp'], $this->token);
        self::assertSame(204, $res->getStatusCode());
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM previews WHERE media_id = ? AND variant = 'large'", [$m]));
    }

    // N6: eigene Verbindungen begrenzen vergessene offene Transaktionen
    public function testIdleInTransactionTimeoutIsSet(): void
    {
        self::assertSame('15min', $this->db->value('SHOW idle_in_transaction_session_timeout'));
    }
}
