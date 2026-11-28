<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Files\FilePreviewBackfill;
use Polder\Files\FilePreviewCache;
use Polder\Files\FilePresenter;
use Polder\Files\FilePreviewHandler;
use Polder\Files\FilePreviews;
use Polder\Files\FileRepository;
use Polder\Files\FileService;
use Polder\Http\ApiException;
use Polder\Jobs\JobQueue;
use Polder\Media\ExternalTool;
use Polder\Media\Insta360Trailer;
use Polder\Storage\StorageBox;
use Polder\Tests\Unit\Insta360TrailerTest;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

/**
 * Vorschauen für Dateien (docs/API.md „Vorschauen für Dateien“): Erzeugung mit der Medien-Pipeline, Endpunkte,
 * Rechte, Workspaces, Änderungs-Feed, Löschen und gedrosseltes Nachziehen des Bestands. Testdateien entstehen klein
 * und synthetisch (keine Binärdateien im Repo), Reste räumt TestCase je Test weg.
 */
final class FilePreviewsTest extends FilesTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = POLDER_TEST_TMP . '/fpv-' . bin2hex(random_bytes(4));
        @mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @return array<string, mixed> FileNode */
    private function node(string $id, string $token): array
    {
        return $this->getJson("/files/nodes/$id", $token);
    }

    /** @param array<string, string> $headers */
    private function preview(string $id, string $variant, string $token, string $query = '', array $headers = []): ResponseInterface
    {
        return $this->request('GET', "/files/nodes/$id/preview/$variant" . $query, null, $headers, $token);
    }

    /** @return array{0: int, 1: int} Maße eines WebP aus der Antwort */
    private function dims(ResponseInterface $res): array
    {
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('image/webp', $res->getHeaderLine('Content-Type'));
        $info = getimagesizefromstring((string) $res->getBody());
        self::assertIsArray($info);
        return [(int) $info[0], (int) $info[1]];
    }

    private function video(int $w, int $h, int $seed): string
    {
        $out = $this->dir . '/v' . $seed . '.mp4';
        $cmd = ['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', sprintf('testsrc=duration=2:size=%dx%d:rate=5', $w, $h),
            '-metadata', 'comment=' . $seed, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-y', $out];
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $o, $rc);
        self::assertSame(0, $rc, implode("\n", $o));
        return (string) file_get_contents($out);
    }

    public function testImageVideoAndTextPreviewsWithChangeFeed(): void
    {
        $uid = $this->createUser();
        $t = $this->login($uid);
        $img = $this->uploadFile($t, MediaFlowTest::jpeg(3000, 2000, 1), 'Foto.JPG');
        $txt = $this->uploadFile($t, 'nur Text', 'notiz.txt');
        $vid = $this->uploadFile($t, $this->video(640, 360, 1), 'clip.mp4', null, ['mimeType' => 'application/octet-stream']);

        // vor der Erzeugung: Vorschau vorgesehen, aber noch nicht da
        self::assertSame(['thumb' => false, 'large' => false, 'width' => null, 'height' => null, 'durationMs' => null,
            'projection' => null, 'projectionParams' => null, 'videoCodec' => null, 'playback' => []], $img['preview']);
        self::assertNull($txt['preview']);
        $this->assertError($this->preview($img['id'], 'thumb', $t), 404, 'not_found');
        // Uploads werden sofort eingeplant – in der Queue media, nach allen Medien-Jobs
        $jobs = $this->db->all("SELECT queue, priority FROM jobs WHERE type = 'files.preview' ORDER BY id");
        self::assertSame([['queue' => 'media', 'priority' => 300], ['queue' => 'media', 'priority' => 300]], $jobs);

        $seq = (int) $this->db->value('SELECT coalesce(max(seq), 0) FROM changes');
        $this->runJobs(['files.preview']);
        $p = $this->node($img['id'], $t)['preview'];
        self::assertSame(['thumb' => true, 'large' => true, 'width' => 3000, 'height' => 2000], array_slice($p, 0, 4));
        self::assertSame([320, 213], $this->dims($this->preview($img['id'], 'thumb', $t)));
        $res = $this->preview($img['id'], 'large', $t);
        self::assertSame([2048, 1365], $this->dims($res));
        self::assertSame('private, max-age=31536000, immutable', $res->getHeaderLine('Cache-Control'));
        self::assertSame(304, $this->preview($img['id'], 'large', $t, '', ['If-None-Match' => $res->getHeaderLine('ETag')])->getStatusCode());

        $v = $this->node($vid['id'], $t)['preview'];
        self::assertTrue($v['thumb']);
        self::assertSame([640, 360, 'h264'], [$v['width'], $v['height'], $v['videoCodec']]);
        self::assertGreaterThan(1500, $v['durationMs']);
        self::assertSame([320, 180], $this->dims($this->preview($vid['id'], 'thumb', $t)));

        // Änderung der Vorschau erzeugt Einträge im Änderungsprotokoll (nur die beiden Dateien mit Vorschau); der Feed
        // liefert dazu den aktuellen Zustand (FileChanges: findMany + FilePresenter). Über die API selbst hängt die
        // Sichtbarkeit am xmin der ganzen Datenbank (parallele Transaktionen anderer Sitzungen) – daher direkt geprüft.
        $changed = array_column($this->db->all("SELECT DISTINCT entity_id FROM changes WHERE seq > ? AND entity = 'file' AND user_id = ?", [$seq, $uid]), 'entity_id');
        self::assertEqualsCanonicalizing([$img['id'], $vid['id']], $changed);
        $fed = $this->c->get(FilePresenter::class)->presentMany($this->c->get(FileRepository::class)->findMany($uid, $changed));
        self::assertSame([true, true], array_map(fn (array $n): bool => $n['preview']['thumb'], $fed));
        // auch Listen liefern das Feld
        $items = $this->getJson('/files/folders/root/children', $t)['items'];
        self::assertSame(['clip.mp4' => true, 'Foto.JPG' => true, 'notiz.txt' => null], array_combine(array_column($items, 'name'), array_map(fn (array $n): ?bool => $n['preview']['thumb'] ?? null, $items)));

        // Vorschau-Blobs laufen durch den normalen Speicherweg; danach von der Box gelesen
        $this->runJobs(['storage.store']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file_preview' AND (state <> 'verified' OR spool_path IS NOT NULL)"));
        self::assertSame(4, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file_preview'"));
        self::assertSame([320, 213], $this->dims($this->preview($img['id'], 'thumb', $t)));
        // Box-Datei ist verschlüsselt (kein RIFF/WEBP im Klartext)
        $key = (string) $this->db->value('SELECT b.storage_key FROM file_previews fp JOIN blobs b ON b.id = fp.thumb_blob_id LIMIT 1');
        $boxFile = (string) file_get_contents($this->c->get(StorageBox::class)->pathFor($key));
        self::assertStringNotContainsString('WEBP', $boxFile);
        // Ordner und unbekannte Varianten
        $folder = $this->mkdir($t, 'Ordner');
        $this->assertError($this->preview($folder['id'], 'thumb', $t), 404, 'not_found');
        self::assertSame(404, $this->preview($img['id'], 'huge', $t)->getStatusCode());
    }

    public function testRawUsesDcrawPathAndBrokenFileFailsOnce(): void
    {
        $t = $this->login($this->createUser());
        // Werkzeug-Attrappe für dcraw_emu: liefert ein „entwickeltes“ TIFF (die RAW-Datei selbst hat keine Vorschau)
        $tiff = $this->dir . '/dev.tif';
        file_put_contents($this->dir . '/dev.jpg', MediaFlowTest::jpeg(3000, 2000, 5));
        exec('vips copy ' . escapeshellarg($this->dir . '/dev.jpg') . ' ' . escapeshellarg($tiff), $o, $rc);
        self::assertSame(0, $rc);
        $fake = $this->dir . '/bin';
        @mkdir($fake);
        file_put_contents("$fake/dcraw_emu", "#!/bin/sh\nfor last; do :; done\necho \"\$@\" >> " . escapeshellarg($this->dir . '/calls') . "\ncp " . escapeshellarg($tiff) . " \"\$last.tiff\"\n");
        chmod("$fake/dcraw_emu", 0755);
        $raw = $this->uploadFile($t, random_bytes(4000), 'DSC_0001.NEF');
        self::assertFalse($raw['preview']['thumb']);
        $broken = $this->uploadFile($t, 'kein Bild', 'kaputt.jpg');
        $oldPath = (string) getenv('PATH');
        putenv("PATH=$fake:$oldPath");
        try {
            $this->runJobs(['files.preview']);
        } finally {
            putenv("PATH=$oldPath");
        }
        self::assertStringContainsString('-T -h -w', (string) file_get_contents($this->dir . '/calls'));
        $p = $this->node($raw['id'], $t)['preview'];
        self::assertTrue($p['thumb'] && $p['large']);
        self::assertSame([2048, 1365], $this->dims($this->preview($raw['id'], 'large', $t)));
        self::assertSame('nef', $this->db->value('SELECT file_ext FROM file_previews WHERE state = ?', ['done']));

        // nicht darstellbar: einmal versucht, „failed“, Vorschau null, kein weiterer Job
        self::assertNull($this->node($broken['id'], $t)['preview']);
        $row = $this->db->one("SELECT state, attempts, last_error FROM file_previews WHERE state = 'failed'");
        self::assertSame(['failed', 1], [$row['state'] ?? null, $row['attempts'] ?? null]);
        self::assertNotEmpty($row['last_error']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'files.preview' AND state = 'queued'"));
        // erneuter Job (z. B. nach --retry-failed ohne Zurücksetzen) ändert nichts
        $this->c->get(FilePreviewHandler::class)->handle(['blob_id' => (string) $this->db->value("SELECT blob_id FROM file_previews WHERE state = 'failed'")]);
        self::assertSame(1, (int) $this->db->value("SELECT attempts FROM file_previews WHERE state = 'failed'"));
    }

    public function testInsta360AndGpanoDetection(): void
    {
        $t = $this->login($this->createUser());
        $insp = MediaFlowTest::jpeg(800, 400, 3) . Insta360Trailer::build([0x101 => Insta360TrailerTest::meta(), 0x300 => random_bytes(56)]);
        $a = $this->uploadFile($t, $insp, 'IMG_20250301_101500_00_007.insp');
        $pano = $this->dir . '/pano.jpg';
        file_put_contents($pano, MediaFlowTest::jpeg(800, 400, 12));
        exec('exiftool -q -overwrite_original -XMP-GPano:ProjectionType=equirectangular -XMP-GPano:UsePanoramaViewer=True ' . escapeshellarg($pano), $o, $rc);
        self::assertSame(0, $rc);
        $b = $this->uploadFile($t, (string) file_get_contents($pano), 'PANO_0001.jpg');
        $plain = $this->uploadFile($t, MediaFlowTest::jpeg(800, 400, 13), 'breit.jpg');
        $this->runJobs(['files.preview']);

        $p = $this->node($a['id'], $t)['preview'];
        self::assertSame('dual_fisheye', $p['projection']);
        self::assertSame('side_by_side', $p['projectionParams']['layout']);
        self::assertSame('Insta360 X5', $p['projectionParams']['camera']);
        self::assertArrayNotHasKey('calibration', $p['projectionParams']);
        // Vorschau equirektangular umgerechnet (2:1), thumb aus large
        self::assertSame([320, 160], $this->dims($this->preview($a['id'], 'thumb', $t)));
        self::assertSame([2048, 1024], $this->dims($this->preview($a['id'], 'large', $t)));
        self::assertSame('equirectangular', $this->node($b['id'], $t)['preview']['projection']);
        // 2:1 ohne Metadaten bleibt normal
        self::assertNull($this->node($plain['id'], $t)['preview']['projection']);
    }

    public function testAccessVersionsTrashAndMembers(): void
    {
        $owner = $this->login($this->createUser());
        $member = $this->login($this->createUser('active', 'mitglied@example.org'));
        $other = $this->login($this->createUser('active', 'fremd@example.org'));
        $folder = $this->mkdir($owner, 'Familie');
        $v1 = $this->uploadFile($owner, MediaFlowTest::jpeg(400, 300, 1), 'bild.jpg', $folder['id']);
        $v2 = $this->uploadFile($owner, MediaFlowTest::jpeg(300, 400, 2), 'bild.jpg', $folder['id']);
        self::assertSame($v1['id'], $v2['id']);
        $this->share($owner, $folder['id'], 'mitglied@example.org', 'viewer', $member);
        $this->runJobs(['files.preview']);

        self::assertSame([240, 320], $this->dims($this->preview($v2['id'], 'thumb', $owner)));
        self::assertSame([320, 240], $this->dims($this->preview($v2['id'], 'thumb', $owner, '?version=' . $v1['versionId'])));
        self::assertSame([240, 320], $this->dims($this->preview($v2['id'], 'thumb', $member)));
        self::assertTrue($this->getJson('/files/folders/' . $folder['id'] . '/children', $member)['items'][0]['preview']['thumb']);
        foreach (['thumb', 'large'] as $variant) {
            $this->assertError($this->preview($v2['id'], $variant, $other), 404, 'not_found');
        }
        $this->assertError($this->preview($v2['id'], 'thumb', $owner, '?version=00000000-0000-0000-0000-000000000000'), 404, 'not_found');

        // Papierkorb: Eigentümer sieht die Vorschau weiter, Mitglieder nicht
        $this->request('DELETE', '/files/nodes/' . $v2['id'], null, [], $owner);
        self::assertSame(200, $this->preview($v2['id'], 'thumb', $owner)->getStatusCode());
        $this->assertError($this->preview($v2['id'], 'thumb', $member), 404, 'not_found');
        self::assertTrue($this->getJson('/files/trash', $owner)['items'][0]['preview']['thumb']);
    }

    public function testWorkspacePublicPreviewsOnlyWithViewAndInSubtree(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $inside = $this->uploadFile($owner, MediaFlowTest::jpeg(600, 400, 1), 'innen.jpg', $target['id']);
        $outside = $this->uploadFile($owner, MediaFlowTest::jpeg(600, 400, 2), 'draussen.jpg');
        $this->runJobs(['files.preview']);
        $res = $this->request('POST', '/workspaces', ['name' => 'W', 'folderId' => $target['id']], [], $owner);
        $ws = $this->json($res);
        $tokens = [];
        foreach ([['canUpload' => false, 'canView' => true], ['canUpload' => true, 'canView' => false]] as $opts) {
            $link = $this->json($this->request('POST', '/workspaces/' . $ws['id'] . '/links', $opts + ['label' => 'L'], [], $owner));
            self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m));
            $tokens[] = $m[1];
        }
        [$view, $upload] = $tokens;
        $pub = fn (string $path, string $token): ResponseInterface => $this->request('GET', '/public/workspace' . $path, null, ['X-Workspace-Token' => $token]);

        $items = $this->json($pub('/folders/root/children', $view))['items'];
        self::assertSame(['thumb' => true, 'large' => true, 'width' => 600, 'height' => 400, 'durationMs' => null, 'projection' => null, 'projectionParams' => null, 'playback' => []], $items[0]['preview']);
        $res = $pub('/nodes/' . $inside['id'] . '/thumb', $view);
        self::assertSame([320, 213], $this->dims($res));
        self::assertSame('private, max-age=86400', $res->getHeaderLine('Cache-Control'));
        self::assertSame('noindex, nofollow', $res->getHeaderLine('X-Robots-Tag'));
        self::assertSame([600, 400], $this->dims($pub('/nodes/' . $inside['id'] . '/large', $view)));
        // außerhalb des Teilbaums, Ordner, root → 404; Nur-Hochladen-Link → 403; ohne Token → 404
        foreach (['/nodes/' . $outside['id'] . '/thumb', '/nodes/' . $outside['id'] . '/large', '/nodes/root/thumb', '/nodes/' . $target['id'] . '/large'] as $path) {
            $this->assertError($pub($path, $view), 404, 'not_found');
        }
        $this->assertError($pub('/nodes/' . $inside['id'] . '/large', $upload), 403, 'forbidden');
        $this->assertError($this->request('GET', '/public/workspace/nodes/' . $inside['id'] . '/thumb'), 404, 'not_found');
        // übrige Antworten bleiben no-store
        self::assertSame('no-store', $pub('/folders/root/children', $view)->getHeaderLine('Cache-Control'));
        // Papierkorb → 404
        $this->request('DELETE', '/files/nodes/' . $inside['id'], null, [], $owner);
        $this->assertError($pub('/nodes/' . $inside['id'] . '/thumb', $view), 404, 'not_found');
    }

    /**
     * Zwischenspeicher (FilePreviewCache): gleich nach der Erzeugung gefüllt, verschlüsselt, Treffer ohne Box (Box
     * „down“ und Box-Datei weg), 304 ohne Lesen, Fehlschlag liest einmal von der Box und legt ab, Löschen entfernt.
     */
    public function testPreviewCacheServesWithoutStorageBox(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $f = $this->uploadFile($owner, MediaFlowTest::jpeg(2400, 1600, 31), 'cache.jpg', $target['id']);
        $this->runJobs(['files.preview']);
        $ws = $this->json($this->request('POST', '/workspaces', ['name' => 'W', 'folderId' => $target['id']], [], $owner));
        $link = $this->json($this->request('POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'L', 'canView' => true, 'canUpload' => false], [], $owner));
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m));
        $pub = fn (string $variant, array $h = []): ResponseInterface => $this->request('GET', '/public/workspace/nodes/' . $f['id'] . '/' . $variant, null, $h + ['X-Workspace-Token' => $m[1]]);
        $cacheDir = POLDER_TEST_TMP . '/cache/file-previews';
        $ids = $this->db->one('SELECT thumb_blob_id, large_blob_id FROM file_previews');
        self::assertIsArray($ids);
        $entry = fn (string $variant): string => $cacheDir . '/' . $variant . '/' . substr((string) $ids[$variant . '_blob_id'], 0, 2) . '/' . $ids[$variant . '_blob_id'];

        // direkt nach der Erzeugung (Spool-Kopie noch da) schon im Zwischenspeicher – verschlüsselt
        foreach (['thumb', 'large'] as $variant) {
            self::assertFileExists($entry($variant));
            self::assertStringNotContainsString('WEBP', (string) file_get_contents($entry($variant)));
        }
        $thumb = (string) $this->preview($f['id'], 'thumb', $owner)->getBody();
        $large = (string) $this->preview($f['id'], 'large', $owner)->getBody();

        // gespeichert (Spool-Kopie weg), dann Box nicht erreichbar und Box-Dateien fort: Treffer kommen trotzdem
        $this->runJobs(['storage.store']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file_preview' AND spool_path IS NOT NULL"));
        $box = $this->c->get(StorageBox::class);
        $keys = array_column($this->db->all("SELECT storage_key FROM blobs WHERE kind = 'file_preview'"), 'storage_key');
        foreach ($keys as $key) {
            rename($box->pathFor((string) $key), $box->pathFor((string) $key) . '.weg');
        }
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down\n");
        $res = $this->preview($f['id'], 'thumb', $owner);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($thumb, (string) $res->getBody());
        $res = $pub('thumb');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($thumb, (string) $res->getBody());
        self::assertSame('private, max-age=86400', $res->getHeaderLine('Cache-Control'));
        self::assertSame($large, (string) $pub('large')->getBody());

        // ohne Zwischenspeicher und ohne Box: 304 für bekannte Bilder geht trotzdem (es wird nichts gelesen), sonst 503
        exec('rm -rf ' . escapeshellarg($cacheDir));
        $etag = $res->getHeaderLine('ETag');
        self::assertSame('"' . $ids['thumb_blob_id'] . '"', $etag);
        $nm = $pub('thumb', ['If-None-Match' => $etag]);
        self::assertSame(304, $nm->getStatusCode());
        self::assertSame('', (string) $nm->getBody());
        self::assertSame($etag, $nm->getHeaderLine('ETag'));
        self::assertSame(304, $this->preview($f['id'], 'thumb', $owner, '', ['If-None-Match' => 'W/"x", ' . $etag])->getStatusCode());
        $this->assertError($pub('thumb'), 503, 'storage_unavailable');

        // Box wieder da: einmal von der Box gelesen und abgelegt, danach wieder ohne Box
        foreach ($keys as $key) {
            rename($box->pathFor((string) $key) . '.weg', $box->pathFor((string) $key));
        }
        @unlink(POLDER_TEST_TMP . '/storage.state');
        self::assertSame($thumb, (string) $pub('thumb')->getBody());
        self::assertFileExists($entry('thumb'));
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down\n");
        self::assertSame($thumb, (string) $pub('thumb')->getBody());
        @unlink(POLDER_TEST_TMP . '/storage.state');

        // endgültig gelöscht: Einträge weg, nichts mehr ausgeliefert
        self::assertSame($large, (string) $pub('large')->getBody());
        self::assertFileExists($entry('large'));
        $content = (string) $this->db->value('SELECT blob_id FROM file_versions WHERE node_id = ?', [$f['id']]);
        $this->request('DELETE', '/files/nodes/' . $f['id'], null, [], $owner);
        self::assertSame(204, $this->request('DELETE', '/files/trash/' . $f['id'], null, [], $owner)->getStatusCode());
        self::assertFileDoesNotExist($entry('thumb'));
        self::assertFileDoesNotExist($entry('large'));
        self::assertSame(404, $this->preview($f['id'], 'thumb', $owner)->getStatusCode());
        // selbst ein übrig gebliebener Eintrag (z. B. nach einem Rollback) wird nie ausgeliefert: die DB entscheidet zuerst
        $this->c->get(FilePreviewCache::class)->put((string) $ids['thumb_blob_id'], 'thumb', $thumb);
        try {
            $this->c->get(FilePreviews::class)->read($content, 'thumb');
            self::fail('gelöschte Vorschau ausgeliefert');
        } catch (ApiException $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testDedupSharesPreviewAndDeletionRemovesIt(): void
    {
        $uid = $this->createUser();
        $t = $this->login($uid);
        $content = MediaFlowTest::jpeg(500, 500, 9);
        $a = $this->uploadFile($t, $content, 'a.jpg');
        $b = $this->uploadFile($t, $content, 'b.jpeg');
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_previews'));
        $this->runJobs(['files.preview', 'storage.store']);
        self::assertTrue($this->node($b['id'], $t)['preview']['thumb']);

        // eine Kopie endgültig gelöscht: Vorschau bleibt für die andere
        $this->request('DELETE', '/files/nodes/' . $a['id'], null, [], $t);
        self::assertSame(204, $this->request('DELETE', '/files/trash/' . $a['id'], null, [], $t)->getStatusCode());
        self::assertSame(200, $this->preview($b['id'], 'thumb', $t)->getStatusCode());
        // letzte Kopie gelöscht: Zeile weg, Vorschau-Blobs gelöscht (auch auf der Box)
        $keys = array_column($this->db->all("SELECT storage_key FROM blobs WHERE kind = 'file_preview'"), 'storage_key');
        self::assertCount(2, $keys);
        $this->request('DELETE', '/files/nodes/' . $b['id'], null, [], $t);
        $this->request('DELETE', '/files/trash/' . $b['id'], null, [], $t);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_previews'));
        $this->runJobs(['storage.delete']);
        self::assertSame(['deleted', 'deleted'], array_column($this->db->all("SELECT state FROM blobs WHERE kind = 'file_preview'"), 'state'));
        foreach ($keys as $key) {
            self::assertFileDoesNotExist($this->c->get(StorageBox::class)->pathFor((string) $key));
        }

        // alte Version aufgeräumt: ihre Vorschau geht mit, die der aktuellen bleibt
        $f = $this->uploadFile($t, MediaFlowTest::jpeg(200, 100, 1), 'v.jpg');
        $this->uploadFile($t, MediaFlowTest::jpeg(100, 200, 2), 'v.jpg');
        $this->runJobs(['files.preview']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM file_previews'));
        $this->db->exec("UPDATE file_versions SET created_at = now() - interval '40 days' WHERE id = ?", [$f['versionId']]);
        self::assertSame(1, $this->c->get(FileService::class)->pruneVersions(30, 100));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_previews'));
        self::assertSame(200, $this->preview($f['id'], 'thumb', $t)->getStatusCode());
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file_preview' AND state = 'deleting'"));

        // Umbenennen in einen Bildtyp plant die Vorschau ein
        $x = $this->uploadFile($t, MediaFlowTest::jpeg(64, 64, 4), 'bild.dat');
        self::assertNull($x['preview']);
        $this->request('PATCH', '/files/nodes/' . $x['id'], ['name' => 'bild.jpg'], [], $t);
        $this->runJobs(['files.preview']);
        self::assertTrue($this->node($x['id'], $t)['preview']['thumb']);
    }

    public function testBackfillIsThrottledNewestFirstAndIndexed(): void
    {
        $uid = $this->createUser();
        $t = $this->login($uid);
        // Bestand ohne Vorschau-Zeilen (wie vor der Migration): 5 Bilder, 2 Texte, 1 Bild im Papierkorb
        $ids = [];
        foreach (['a.jpg', 'b.png', 'notiz.txt', 'c.mp4', 'd.heic', 'liste.csv', 'e.dng'] as $i => $name) {
            $ids[$name] = $this->uploadFile($t, "Inhalt $i", $name)['id'];
            $this->db->exec("UPDATE file_versions SET created_at = now() - make_interval(hours => ?) WHERE node_id = ?", [10 - $i, $ids[$name]]);
        }
        $gone = $this->uploadFile($t, 'weg', 'weg.jpg');
        $this->request('DELETE', '/files/nodes/' . $gone['id'], null, [], $t);
        $this->db->exec('DELETE FROM file_previews');
        $this->db->exec("DELETE FROM jobs WHERE type = 'files.preview'");

        $backfill = new FilePreviewBackfill(
            $this->db,
            $this->c->get(JobQueue::class),
            Config::fromArray(POLDER_TEST_ENV + ['FILE_PREVIEW_BACKFILL_PER_HOUR' => '3']),
            new NullLogger(),
        );
        self::assertSame(['found' => 5, 'queued' => 3], $backfill->run());
        // neueste zuerst, gleichmäßig über die Stunde verteilt, gedrosselte Priorität
        $jobs = $this->db->all(
            "SELECT payload->>'blob_id' AS blob, priority, round(extract(epoch FROM run_after - now()) / 60) AS min
             FROM jobs WHERE type = 'files.preview' ORDER BY run_after",
        );
        $blobOf = fn (string $name): string => (string) $this->db->value('SELECT v.blob_id FROM file_nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?', [$ids[$name]]);
        self::assertSame([$blobOf('e.dng'), $blobOf('d.heic'), $blobOf('c.mp4')], array_column($jobs, 'blob'));
        self::assertSame([310, 310, 310], array_map('intval', array_column($jobs, 'priority')));
        self::assertSame([0, 20, 40], array_map('intval', array_column($jobs, 'min')));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM file_previews WHERE lane = 1 AND blob_id = ?", [$blobOf('a.jpg')]));
        // Kontingent der Stunde ist verbraucht, solange die Jobs warten
        self::assertSame(['found' => 0, 'queued' => 0], $backfill->run());
        $this->db->exec("UPDATE jobs SET state = 'done' WHERE type = 'files.preview'");
        $this->db->exec("UPDATE file_previews SET state = 'failed' WHERE blob_id IN (?, ?, ?)", [$blobOf('e.dng'), $blobOf('d.heic'), $blobOf('c.mp4')]);
        self::assertSame(['found' => 0, 'queued' => 2], $backfill->run());
        self::assertTrue($backfill->status()['walk_done']);
        // abgeschaltet
        $off = new FilePreviewBackfill($this->db, $this->c->get(JobQueue::class), Config::fromArray(POLDER_TEST_ENV + ['FILE_PREVIEW_BACKFILL_PER_HOUR' => '0']), new NullLogger());
        self::assertSame(['found' => 0, 'queued' => 0], $off->run());

        // CLI
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        $code = $this->c->get(\Polder\Cli\Application::class)->run(['polder', 'files:previews', '--status'], new \Polder\Cli\Output($out, $out));
        rewind($out);
        $text = (string) stream_get_contents($out);
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('Inventory recorded: yes', $text);
        self::assertStringContainsString('throttled', $text);
    }

    public function testImportsAreThrottledUploadsAndWorkspaceLinksImmediate(): void
    {
        $uid = $this->createUser();
        $t = $this->login($uid);
        $content = MediaFlowTest::jpeg(300, 200, 21);
        $tmp = $this->c->get(\Polder\Storage\Spool::class)->path('tmp', 'import-' . bin2hex(random_bytes(4)));
        file_put_contents($tmp, $content);
        $this->c->get(\Polder\Files\FileImportService::class)->importFile($uid, 'Google Drive/Fotos/x.jpg', $tmp, hash('sha256', $content), strlen($content), new \DateTimeImmutable('2020-01-01T00:00:00Z'), 'google_drive');
        self::assertSame(['state' => 'pending', 'lane' => 1], $this->db->one('SELECT state, lane FROM file_previews'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'files.preview'"));
        // derselbe Inhalt kommt per Upload: Vorschau wird vorgezogen
        $this->uploadFile($t, $content, 'kopie.jpg');
        self::assertSame(0, (int) $this->db->value('SELECT lane FROM file_previews'));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM jobs WHERE type = 'files.preview' AND state = 'queued'"));

        // Workspace-Link-Upload: sofort eingeplant
        $target = $this->mkdir($t, 'Ziel');
        $ws = $this->json($this->request('POST', '/workspaces', ['name' => 'W', 'folderId' => $target['id']], [], $t));
        $link = $this->json($this->request('POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'L', 'canUpload' => true, 'canView' => false], [], $t));
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m));
        $h = ['X-Workspace-Token' => $m[1]];
        $img = MediaFlowTest::jpeg(200, 300, 22);
        $res = $this->request('POST', '/public/workspace/uploads', ['name' => 'gast.jpg', 'size' => strlen($img), 'sha256' => hash('sha256', $img), 'modifiedAt' => '2024-05-01T08:00:00Z'], $h);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $this->json($res)['uploadId'];
        self::assertSame(204, $this->request('PATCH', "/public/workspace/uploads/$id", $img, $h + ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'])->getStatusCode());
        self::assertSame(201, $this->request('POST', "/public/workspace/uploads/$id/complete", null, $h)->getStatusCode());
        self::assertSame(['lane' => 0, 'file_ext' => 'jpg'], $this->db->one("SELECT lane, file_ext FROM file_previews WHERE blob_id = (SELECT blob_id FROM file_contents WHERE sha256 = ?)", [\Polder\Db\Database::bytes((string) hash('sha256', $img, true))]));
        $this->runJobs(['files.preview']);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM file_previews WHERE state = 'done'"));
    }

    public function testCandidateQueriesUseIndexes(): void
    {
        $uid = $this->createUser();
        // großer Bestand (wie ein Drive-Import): 30 000 Dateien, nur Datenbankzeilen
        $this->db->exec(
            "WITH b AS (
                INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state)
                SELECT gen_random_uuid(), ?, 1, 'k' || g, 'file', 10, 'verified' FROM generate_series(1, 30000) g RETURNING id
             ), n AS (
                INSERT INTO file_nodes (id, owner_id, name, kind, size, mime)
                SELECT gen_random_uuid(), ?, 'f' || row_number() OVER () || '.jpg', 'file', 10, 'image/jpeg' FROM b RETURNING id
             ), pairs AS (
                SELECT b.id AS blob_id, n.id AS node_id FROM (SELECT id, row_number() OVER () r FROM b) b
                JOIN (SELECT id, row_number() OVER () r FROM n) n USING (r)
             )
             INSERT INTO file_versions (node_id, blob_id, sha256, size, modified_at, created_at)
             SELECT node_id, blob_id, sha256(blob_id::text::bytea), 10, now(), now() - random() * interval '300 days' FROM pairs",
            [$uid, $uid],
        );
        $this->db->exec("UPDATE file_nodes n SET current_version_id = v.id FROM file_versions v WHERE v.node_id = n.id");
        $this->db->exec("INSERT INTO file_previews (blob_id, owner_id, lane, sort_at, file_ext, state, thumb_blob_id)
            SELECT blob_id, ?, 1, created_at, 'jpg', CASE WHEN done THEN 'done' ELSE 'pending' END, CASE WHEN done THEN blob_id END
            FROM (SELECT blob_id, created_at, random() < 0.9 AS done FROM file_versions) v", [$uid]);
        $this->db->exec('ANALYZE blobs, file_nodes, file_versions, file_previews');

        $plan = fn (string $sql, array $params): string => implode("\n", array_column($this->db->all('EXPLAIN ' . $sql, $params), 'QUERY PLAN'));
        $walk = $plan(str_replace(':lim', '2000', FilePreviewBackfill::walkSql(true)), ['c' => '2026-01-01 00:00:00+00', 'i' => '00000000-0000-0000-0000-000000000000']);
        self::assertStringContainsString('file_versions_created_id_idx', $walk);
        self::assertStringNotContainsString('Seq Scan on file_versions', $walk);
        $pending = $plan(FilePreviewBackfill::PENDING_SQL, [600]);
        self::assertStringContainsString('file_previews_pending_idx', $pending);
        self::assertStringNotContainsString('Seq Scan', $pending);
        $waiting = $plan("SELECT count(*) FROM jobs WHERE queue = 'media' AND priority = ? AND state = 'queued'", [FilePreviews::PRIORITY_BACKFILL]);
        self::assertStringNotContainsString('Seq Scan on jobs', $this->db->transaction(function () use ($plan): string {
            $this->db->exec('SET LOCAL enable_seqscan = off');
            return $plan("SELECT count(*) FROM jobs WHERE queue = 'media' AND priority = ? AND state = 'queued'", [FilePreviews::PRIORITY_BACKFILL]);
        }));
        self::assertNotSame('', $waiting);
    }

    public function testToolsRunNiced(): void
    {
        $base = (int) trim(ExternalTool::run(['nice'], 10)['stdout']);
        $niced = ExternalTool::niced(19, fn (): array => ExternalTool::run(['nice'], 10));
        self::assertSame(min(19, $base + 19), (int) trim($niced['stdout']));
        self::assertSame($base, (int) trim(ExternalTool::run(['nice'], 10)['stdout']));
    }
}
