<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Jobs\JobQueue;
use Polder\Media\MediaExtractHandler;

/**
 * 360°-Aufnahmen, Nacharbeiten aus dem Review (docs/KONZEPT-360.md 4.2/4.3): Proxy-Video folgt dem Original auch
 * beim späten Verknüpfen und beim endgültigen Löschen, Wiederherstellen eines Proxys, Sync-Feed des Originals,
 * bearbeitete Version im Papierkorb, Vorschau nach Projektionsänderung, Neuerkennung ohne Datenverlust.
 */
final class Media360FollowupTest extends HttpTestCase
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

    private function video(int $w, int $h, int $seed): string
    {
        $out = $this->dir . '/v' . bin2hex(random_bytes(4)) . '.mp4';
        $cmd = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', sprintf('testsrc=duration=2:size=%dx%d:rate=5', $w, $h),
            '-metadata', 'comment=' . $seed, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-y', $out];
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $o, $rc);
        self::assertSame(0, $rc, implode("\n", $o));
        return (string) file_get_contents($out);
    }

    private function gpanoJpeg(int $w, int $h, int $seed): string
    {
        $file = $this->dir . '/p' . bin2hex(random_bytes(4)) . '.jpg';
        file_put_contents($file, MediaFlowTest::jpeg($w, $h, $seed));
        exec('exiftool -q -overwrite_original -XMP-GPano:ProjectionType=equirectangular ' . escapeshellarg($file), $o, $rc);
        self::assertSame(0, $rc);
        return (string) file_get_contents($file);
    }

    private function upload(string $content, string $name, string $type): string
    {
        return $this->uploadViaApi($this->token, $content, $name, ['mediaType' => $type, 'mimeType' => 'application/octet-stream'], ['relativePath' => 'DCIM/Camera01/']);
    }

    /** @return array<string, mixed> */
    private function media(string $id): array
    {
        return $this->json($this->request('GET', "/media/$id", null, [], $this->token));
    }

    private function cursor(): string
    {
        return (string) $this->json($this->request('GET', '/sync/state', null, [], $this->token))['cursor'];
    }

    /** @return array<string, array<string, mixed>> Medien des Feeds ab $cursor, nach ID */
    private function feed(string $cursor): array
    {
        $feed = $this->json($this->request('GET', '/sync/changes?cursor=' . urlencode($cursor), null, [], $this->token));
        $out = [];
        foreach ($feed['media'] as $m) {
            $out[(string) $m['id']] = $m;
        }
        return $out;
    }

    /** @return array{0: string, 1: string} INSV und LRV derselben Aufnahme, verknüpft */
    private function insvWithLrv(): array
    {
        $insv = $this->upload($this->video(256, 128, 1), 'VID_20250301_101500_00_008.insv', 'video');
        $lrv = $this->upload($this->video(128, 64, 2), 'LRV_20250301_101500_01_008.lrv', 'video');
        $this->runJobs(['media.extract']);
        self::assertContains(['kind' => 'proxy_of', 'mediaId' => $insv, 'direction' => 'out'], $this->media($lrv)['links']);
        return [$insv, $lrv];
    }

    public function testLrvLinkedAfterOriginalTrashedFollowsItAndIsPurgedWithIt(): void
    {
        $insv = $this->upload($this->video(256, 128, 1), 'VID_20250301_101500_00_008.insv', 'video');
        $this->runJobs(['media.extract']);
        $this->db->exec("UPDATE media SET archived_at = now() - interval '1 day' WHERE id = ?", [$insv]);
        self::assertSame(200, $this->request('DELETE', "/media/$insv", null, [], $this->token)->getStatusCode());

        $lrv = $this->upload($this->video(128, 64, 2), 'LRV_20250301_101500_01_008.lrv', 'video');
        $this->runJobs(['media.extract']);
        $o = $this->media($insv);
        $l = $this->media($lrv);
        self::assertContains(['kind' => 'proxy_of', 'mediaId' => $insv, 'direction' => 'out'], $l['links']);
        // Papierkorb und Archiv des Originals übernommen
        self::assertSame($o['trashedAt'], $l['trashedAt']);
        self::assertSame($o['archivedAt'], $l['archivedAt']);

        self::assertSame(204, $this->request('DELETE', "/trash/$insv", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', "/media/$lrv", null, [], $this->token), 404, 'not_found');
    }

    public function testRestoringProxyRestoresOriginalAndPurgeAlwaysTakesProxy(): void
    {
        [$insv, $lrv] = $this->insvWithLrv();
        $this->request('DELETE', "/media/$insv", null, [], $this->token);
        self::assertNotNull($this->media($lrv)['trashedAt']);

        // alter Client: Proxy als eigene Kachel im Papierkorb wiederhergestellt → Original kommt mit
        $r = $this->request('POST', "/media/$lrv/restore", null, [], $this->token);
        self::assertSame(200, $r->getStatusCode());
        self::assertNull($this->json($r)['trashedAt']);
        self::assertNull($this->media($insv)['trashedAt']);
        self::assertCount(1, $this->media($insv)['playback']);

        // Batch: die Antwort enthält auch das mit wiederhergestellte Original
        $this->request('DELETE', "/media/$insv", null, [], $this->token);
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$lrv], 'action' => 'restore'], [], $this->token));
        $byId = [];
        foreach ($res['media'] as $m) {
            $byId[(string) $m['id']] = $m;
        }
        self::assertArrayHasKey($insv, $byId);
        self::assertNull($byId[$insv]['trashedAt']);

        // abweichender Altbestand (Proxy nicht im Papierkorb): endgültiges Löschen des Originals nimmt ihn trotzdem mit
        $this->request('DELETE', "/media/$insv", null, [], $this->token);
        $this->db->exec('UPDATE media SET trashed_at = NULL WHERE id = ?', [$lrv]);
        self::assertSame(204, $this->request('DELETE', "/trash/$insv", null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', "/media/$lrv", null, [], $this->token), 404, 'not_found');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media WHERE user_id = ?', [$this->uid]));
    }

    public function testSyncFeedReportsOriginalWhenProxyChanges(): void
    {
        [$insv, $lrv] = $this->insvWithLrv();

        // Proxy allein in den Papierkorb → playback des Originals ändert sich
        $c = $this->cursor();
        $this->request('DELETE', "/media/$lrv", null, [], $this->token);
        $feed = $this->feed($c);
        self::assertArrayHasKey($insv, $feed);
        self::assertSame([], $feed[$insv]['playback']);

        $c = $this->cursor();
        $this->request('POST', "/media/$lrv/restore", null, [], $this->token);
        $feed = $this->feed($c);
        self::assertCount(1, $feed[$insv]['playback']);

        // erneute Erkennung am Proxy (z. B. geänderte Vorgaben) → Original kommt mit
        $c = $this->cursor();
        $this->db->exec("UPDATE media SET projection_params = jsonb_set(projection_params, '{rollDeg}', '180') WHERE id = ?", [$lrv]);
        $feed = $this->feed($c);
        self::assertSame(180.0, (float) $feed[$insv]['playback'][0]['projectionParams']['rollDeg']);

        // Änderungen ohne Bedeutung für das Original (Favorit am Proxy) melden es nicht
        $c = $this->cursor();
        $this->request('PATCH', "/media/$lrv", ['isFavorite' => true], [], $this->token);
        $feed = $this->feed($c);
        self::assertArrayHasKey($lrv, $feed);
        self::assertArrayNotHasKey($insv, $feed);

        // Proxy endgültig gelöscht → Original ohne playback im Feed
        $c = $this->cursor();
        $this->request('DELETE', "/media/$lrv", null, [], $this->token);
        self::assertSame(204, $this->request('DELETE', "/trash/$lrv", null, [], $this->token)->getStatusCode());
        $feed = $this->json($this->request('GET', '/sync/changes?cursor=' . urlencode($c), null, [], $this->token));
        self::assertContains($lrv, $feed['deletedMedia']);
        $byId = array_column($feed['media'], null, 'id');
        self::assertSame([], $byId[$insv]['playback']);
        self::assertSame([], $byId[$insv]['links']);
    }

    public function testTrashedEditRevealsOriginal(): void
    {
        $insp = $this->upload(MediaFlowTest::jpeg(400, 200, 5), 'IMG_20250301_101600_00_009.insp', 'image');
        $export = $this->uploadViaApi($this->token, $this->gpanoJpeg(400, 200, 6), 'IMG_20250301_101600_00_009.jpg');
        $this->runJobs(['media.extract']);
        $in = ['kind' => 'edited_from', 'mediaId' => $export, 'direction' => 'in'];
        self::assertContains($in, $this->media($insp)['links']);

        // bearbeitete Version im Papierkorb → Original nicht mehr ausgeblendet, und das kommt über den Feed an
        $c = $this->cursor();
        $this->request('DELETE', "/media/$export", null, [], $this->token);
        $feed = $this->feed($c);
        self::assertArrayHasKey($insp, $feed);
        self::assertNotContains($in, $feed[$insp]['links']);
        self::assertNotContains($in, $this->media($insp)['links']);
        // die bearbeitete Version zeigt weiter auf ihr Original („Original anzeigen“)
        self::assertContains(['kind' => 'edited_from', 'mediaId' => $insp, 'direction' => 'out'], $this->media($export)['links']);

        $c = $this->cursor();
        $this->request('POST', "/media/$export/restore", null, [], $this->token);
        $feed = $this->feed($c);
        self::assertContains($in, $feed[$insp]['links']);

        // Batch (Web/App): das Original kommt mit geänderten Verknüpfungen gleich in der Antwort
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$export], 'action' => 'trash'], [], $this->token));
        $byId = [];
        foreach ($res['media'] as $m) {
            $byId[(string) $m['id']] = $m;
        }
        self::assertArrayHasKey($insp, $byId);
        self::assertNotContains($in, $byId[$insp]['links']);
        $this->request('POST', '/media/batch', ['ids' => [$export], 'action' => 'restore'], [], $this->token);

        // archiviert vertritt die bearbeitete Version das Original weiter (im Archiv)
        $this->request('PATCH', "/media/$export", ['archived' => true], [], $this->token);
        self::assertContains($in, $this->media($insp)['links']);
    }

    public function testProjectionChangeReplacesServerPreview(): void
    {
        $insv = $this->upload($this->video(256, 128, 3), 'VID_20250302_090000_00_001.insv', 'video');
        $this->runJobs(['media.extract', 'preview.ensure']);
        $before = $this->db->one("SELECT spool_path, size, generated_by FROM previews WHERE media_id = ? AND variant = 'thumb'", [$insv]);
        self::assertNotNull($before);
        self::assertSame('server', $before['generated_by']);
        $oldData = (string) file_get_contents((string) $before['spool_path']);

        $m = $this->json($this->request('PATCH', "/media/$insv", ['projectionParams' => ['rollDeg' => 180]], [], $this->token));
        self::assertFalse($m['previews']['thumb']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE unique_key = ? AND state = 'queued'", ['ensure-projection:' . $insv]));
        $this->runJobs(['preview.ensure']);
        self::assertTrue($this->media($insv)['previews']['thumb']);
        $after = $this->db->one("SELECT spool_path FROM previews WHERE media_id = ? AND variant = 'thumb'", [$insv]);
        self::assertNotNull($after);
        self::assertNotSame($oldData, (string) file_get_contents((string) $after['spool_path']));

        // gleiche Werte noch einmal / nur Beschreibung: Vorschau bleibt
        $this->request('PATCH', "/media/$insv", ['projectionParams' => ['rollDeg' => 180], 'description' => 'x'], [], $this->token);
        self::assertTrue($this->media($insv)['previews']['thumb']);

        // equirektangular ↔ normal ändert die Vorschau nicht
        $pano = $this->uploadViaApi($this->token, MediaFlowTest::jpeg(800, 400, 11), 'pano.jpg');
        $this->runJobs(['media.extract', 'preview.ensure']);
        self::assertTrue($this->media($pano)['previews']['thumb']);
        $this->request('PATCH', "/media/$pano", ['projection' => 'equirectangular'], [], $this->token);
        self::assertTrue($this->media($pano)['previews']['thumb']);
        // normal → Dual-Fisheye: auch eine Vorschau vom Gerät zeigt dann die falsche Darstellung
        $this->db->exec("UPDATE previews SET generated_by = 'device' WHERE media_id = ?", [$pano]);
        $this->request('PATCH', "/media/$pano", ['projection' => 'dual_fisheye'], [], $this->token);
        self::assertFalse($this->media($pano)['previews']['thumb']);
    }

    public function testPreviewOfInsta360WaitsForExtract(): void
    {
        $insv = $this->upload($this->video(256, 128, 4), 'VID_20250303_090000_00_002.insv', 'video');
        self::assertSame(['preview.ensure:retry'], $this->runJobs(['preview.ensure']));
        self::assertFalse($this->media($insv)['previews']['thumb']);
        $this->runJobs(['media.extract', 'preview.ensure']);
        $m = $this->media($insv);
        self::assertSame('dual_fisheye', $m['projection']);
        self::assertTrue($m['previews']['thumb']);
        // 2:1 equirektangular umgerechnet
        self::assertSame(['width' => 320, 'height' => 160], $this->db->one('SELECT width, height FROM previews WHERE media_id = ?', [$insv]));

        // kein Extract-Job mehr offen (z. B. endgültig gescheitert): nicht endlos warten
        $other = $this->upload($this->video(256, 128, 5), 'VID_20250303_090001_00_003.insv', 'video');
        $this->db->exec("UPDATE jobs SET state = 'failed' WHERE unique_key = ?", ['extract:' . $other]);
        self::assertSame(['preview.ensure'], $this->runJobs(['preview.ensure']));
    }

    public function testRedetectKeepsProjectionOfUnreadableFileAndAlwaysReportsChange(): void
    {
        $insv = $this->upload($this->video(256, 128, 6), 'VID_20250304_090000_00_004.insv', 'video');
        $this->runJobs(['media.extract']);
        self::assertSame('dual_fisheye', $this->media($insv)['projection']);
        $queue = $this->c->get(JobQueue::class);

        // unverändert: trotzdem ein Eintrag im Sync-Feed (App-Spiegel aus der Zeit vor den 360°-Feldern)
        $c = $this->cursor();
        $queue->enqueue('media', 'media.extract', ['media_id' => $insv, 'redetect' => true], 'redetect:' . $insv);
        $this->runJobs(['media.extract']);
        self::assertArrayHasKey($insv, $this->feed($c));

        // Datei unlesbar (Werkzeug liefert nichts): Projektion bleibt
        $spool = (string) $this->db->value('SELECT b.spool_path FROM media m JOIN blobs b ON b.id = m.original_blob_id WHERE m.id = ?', [$insv]);
        self::assertFileExists($spool);
        file_put_contents($spool, random_bytes(4096));
        $queue->enqueue('media', 'media.extract', ['media_id' => $insv, 'redetect' => true], 'redetect:' . $insv);
        $this->runJobs(['media.extract']);
        $m = $this->media($insv);
        self::assertSame('dual_fisheye', $m['projection']);
        self::assertSame('camera', $m['projectionSource']);
        self::assertSame('side_by_side', $m['projectionParams']['layout']);

        // auch der Fall „Werkzeug ohne Ergebnis, aber ohne Fehler“
        $row = $this->db->one('SELECT * FROM media WHERE id = ?', [$insv]);
        self::assertNotNull($row);
        $this->c->get(MediaExtractHandler::class)->applyProjection($row, []);
        self::assertSame('dual_fisheye', $this->media($insv)['projection']);
    }

    public function testBackgroundJobDoesNotOverrideManualProjection(): void
    {
        $insv = $this->upload($this->video(256, 128, 8), 'VID_20250305_090000_00_005.insv', 'video');
        // Job hat die Zeile gelesen (noch keine Projektion) …
        $stale = $this->db->one('SELECT * FROM media WHERE id = ?', [$insv]);
        self::assertNotNull($stale);
        // … währenddessen setzt der Nutzer die Darstellung manuell …
        $this->request('PATCH', "/media/$insv", ['projection' => null], [], $this->token);
        self::assertSame('manual', $this->db->value('SELECT projection_source FROM media WHERE id = ?', [$insv]));
        // … und der Job schreibt seine Erkennung: die manuelle Angabe bleibt
        $found = ['width' => 256, 'height' => 128, 'video_codec' => 'h264'];
        $handler = $this->c->get(MediaExtractHandler::class);
        $handler->apply($stale, $found);
        $row = $this->db->one('SELECT projection, projection_source, metadata_extracted, video_codec FROM media WHERE id = ?', [$insv]);
        self::assertSame(['projection' => null, 'projection_source' => 'manual', 'metadata_extracted' => true, 'video_codec' => 'h264'], $row);
        $handler->applyProjection($stale, $found);
        self::assertNull($this->db->value('SELECT projection FROM media WHERE id = ?', [$insv]));
    }

    public function testTrashFeedAndOtherUserIsolation(): void
    {
        [$insv, $lrv] = $this->insvWithLrv();
        $other = $this->login($this->createUser('active', 'other@example.org'));
        $this->assertError($this->request('POST', "/media/$lrv/restore", null, [], $other), 404, 'not_found');
        $res = $this->json($this->request('POST', '/media/batch', ['ids' => [$lrv], 'action' => 'restore'], [], $other));
        self::assertSame([], $res['media']);
        // gleicher Kameraname bei einem anderen Nutzer: keine Verknüpfung, kein Zustand übernommen
        $foreign = $this->uploadViaApi($other, $this->video(128, 64, 9), 'LRV_20250301_101500_01_008.lrv', ['mediaType' => 'video', 'mimeType' => 'application/octet-stream']);
        $this->request('DELETE', "/media/$insv", null, [], $this->token);
        $this->runJobs(['media.extract']);
        $f = $this->json($this->request('GET', "/media/$foreign", null, [], $other));
        self::assertSame([], $f['links']);
        self::assertNull($f['trashedAt']);
    }
}
