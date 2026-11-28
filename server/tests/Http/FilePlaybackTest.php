<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Crypto\Uuid;
use Polder\Files\FileLrvBackfill;
use Polder\Storage\StorageBox;

/**
 * 360°-Abspielversionen in „Dateien“ (docs/API.md „360°-Abspielversionen“): LRV-Zuordnung (Namensvarianten,
 * Groß-/Kleinschreibung, Ordnerwechsel, Papierkorb, Löschen, Bestand), preview.playback, Abspielen mit Range,
 * Rechte (fremd 404, Mitglied ok) und Workspaces (nur im Teilbaum, signierte URL).
 * Die Vorschau-Metadaten (Projektion, Maße, Codec) werden direkt gesetzt – die Erkennung testet FilePreviewsTest.
 */
final class FilePlaybackTest extends FilesTestCase
{
    private const DUAL = ['layout' => 'two_tracks', 'fovDeg' => 190.0, 'yawDeg' => 0.0, 'pitchDeg' => 0.0, 'rollDeg' => 0.0, 'camera' => 'Insta360 X5'];

    /**
     * Vorschau eines Knotens als fertig erzeugt eintragen (Metadaten wie FilePreviewHandler).
     *
     * @param array<string, mixed> $params
     */
    private function fakePreview(string $nodeId, ?string $projection, array $params = [], string $codec = 'hevc', int $width = 3840, int $height = 3840): void
    {
        $r = $this->db->one('SELECT v.blob_id, n.owner_id FROM file_nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?', [$nodeId]);
        self::assertNotNull($r);
        $thumb = Uuid::v4();
        $this->db->exec(
            "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state) VALUES (?, ?, 1, ?, 'file_preview', 1, 'verified')",
            [$thumb, (int) $r['owner_id'], StorageBox::keyFor($thumb)],
        );
        self::assertSame(1, $this->db->exec(
            "UPDATE file_previews SET state = 'done', thumb_blob_id = ?, width = ?, height = ?, duration_ms = 60000, projection = ?,
                    projection_params = ?::jsonb, video_codec = ? WHERE blob_id = ?",
            [$thumb, $width, $height, $projection, $projection === null ? null : json_encode($params), $codec, $r['blob_id']],
        ));
    }

    /** @return array<string, mixed> FileNode */
    private function node(string $id, string $token): array
    {
        return $this->getJson("/files/nodes/$id", $token);
    }

    /** @return list<array<string, mixed>> */
    private function playback(string $id, string $token): array
    {
        $p = $this->node($id, $token)['preview'];
        self::assertIsArray($p);
        return $p['playback'];
    }

    /** @phpstan-impure */
    private function lrvOf(string $id): ?string
    {
        $v = $this->db->value('SELECT lrv_node_id FROM file_nodes WHERE id = ?', [$id]);
        return $v === null ? null : (string) $v;
    }

    public function testLrvAssignmentNameVariantsCaseFoldersTrashAndDelete(): void
    {
        $t = $this->login($this->createUser());
        $dir = $this->mkdir($t, 'Kamera')['id'];
        $other = $this->mkdir($t, 'Anderswo')['id'];
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv', $dir);
        $this->fakePreview($orig['id'], 'dual_fisheye', self::DUAL);
        self::assertSame([], $this->playback($orig['id'], $t), 'noch keine LRV');

        // andere Nr., andere Zeit, anderer Ordner, falsche Endung: keine Zuordnung
        $this->uploadFile($t, random_bytes(500), 'LRV_20250101_120000_01_002.lrv', $dir);
        $this->uploadFile($t, random_bytes(501), 'LRV_20250101_120001_01_001.lrv', $dir);
        $this->uploadFile($t, random_bytes(502), 'LRV_20250101_120000_01_001.lrv', $other);
        $this->uploadFile($t, random_bytes(503), 'LRV_20250101_120000_01_001.mp4', $dir);
        self::assertNull($this->lrvOf($orig['id']));

        // Groß-/Kleinschreibung egal, Linsenkennung NN darf abweichen (_00_ ↔ _11_)
        $content = random_bytes(700);
        $lrv = $this->uploadFile($t, $content, 'lrv_20250101_120000_11_001.LRV', $dir);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));
        $p = $this->playback($orig['id'], $t);
        self::assertCount(1, $p);
        // LRV-Vorschau steht noch aus: Projektion wie die Kamera (side_by_side), Parameter vom Original
        self::assertSame(['source' => 'lrv', 'id' => $lrv['id'], 'mimeType' => 'video/mp4', 'size' => 700, 'width' => null, 'height' => null,
            'videoCodec' => null, 'projection' => 'dual_fisheye'], array_diff_key($p[0], ['projectionParams' => 1]));
        self::assertSame('side_by_side', $p[0]['projectionParams']['layout']);
        self::assertSame(190.0, (float) $p[0]['projectionParams']['fovDeg']);
        // LRV bleibt eine normale, sichtbare Datei (ihre eigene Vorschau hat keine Abspielquellen)
        self::assertContains('lrv_20250101_120000_11_001.LRV', $this->names($dir, $t));
        $this->fakePreview($lrv['id'], 'dual_fisheye', ['layout' => 'side_by_side', 'fovDeg' => 190.0, 'yawDeg' => 0.0, 'pitchDeg' => 0.0, 'rollDeg' => 0.0], 'h264', 1920, 960);
        $p = $this->playback($orig['id'], $t);
        self::assertSame([1920, 960, 'h264'], [$p[0]['width'], $p[0]['height'], $p[0]['videoCodec']]);
        self::assertSame([], $this->playback($lrv['id'], $t));

        // Umbenennen der LRV: Zuordnung weg, zurück: wieder da
        $this->request('PATCH', "/files/nodes/{$lrv['id']}", ['name' => 'Proxy.lrv'], [], $t);
        self::assertNull($this->lrvOf($orig['id']));
        $this->request('PATCH', "/files/nodes/{$lrv['id']}", ['name' => 'LRV_20250101_120000_01_001.lrv'], [], $t);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));

        // Original in einen anderen Ordner verschieben: dort liegt eine passende LRV (aus dem ersten Block)
        $res = $this->request('PATCH', "/files/nodes/{$orig['id']}", ['parentId' => $other], [], $t);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $there = (string) $this->db->value("SELECT id FROM file_nodes WHERE parent_id = ? AND name = 'LRV_20250101_120000_01_001.lrv'", [$other]);
        self::assertSame($there, $this->lrvOf($orig['id']));
        $this->request('PATCH', "/files/nodes/{$orig['id']}", ['parentId' => $dir], [], $t);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));

        // LRV in den Papierkorb: weg; wiederherstellen: wieder da
        $this->request('DELETE', "/files/nodes/{$lrv['id']}", null, [], $t);
        self::assertNull($this->lrvOf($orig['id']));
        self::assertSame([], $this->playback($orig['id'], $t));
        $this->request('POST', "/files/nodes/{$lrv['id']}/restore", null, [], $t);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));

        // ganzer Ordner im Papierkorb: beide gelöscht, Zuordnung bleibt (Eigentümer sieht sie im Papierkorb)
        $this->request('DELETE', "/files/nodes/$dir", null, [], $t);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));
        self::assertCount(1, $this->playback($orig['id'], $t));
        $this->request('POST', "/files/nodes/$dir/restore", null, [], $t);

        // Original umbenennen (kein Kamera-Name mehr) bzw. LRV endgültig löschen
        $this->request('PATCH', "/files/nodes/{$orig['id']}", ['name' => 'Urlaub.insv'], [], $t);
        self::assertNull($this->lrvOf($orig['id']));
        $this->request('PATCH', "/files/nodes/{$orig['id']}", ['name' => 'VID_20250101_120000_00_001.insv'], [], $t);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));
        $this->request('DELETE', "/files/nodes/{$lrv['id']}", null, [], $t);
        self::assertSame(204, $this->request('DELETE', "/files/trash/{$lrv['id']}", null, [], $t)->getStatusCode());
        self::assertNull($this->lrvOf($orig['id']));

        // LRV kommt vor dem Original: Zuordnung beim Anlegen des Originals
        $first = $this->uploadFile($t, random_bytes(800), 'LRV_20250202_101010_01_007.lrv', $dir);
        $late = $this->uploadFile($t, random_bytes(3001), 'VID_20250202_101010_00_007.insv', $dir);
        self::assertSame($first['id'], $this->lrvOf($late['id']));
    }

    public function testChangeFeedShowsNewPlayback(): void
    {
        $t = $this->login($this->createUser());
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv');
        $this->fakePreview($orig['id'], 'dual_fisheye', self::DUAL);
        $cursor = $this->getJson('/files/changes', $t)['cursor'];
        $lrv = $this->uploadFile($t, random_bytes(600), 'LRV_20250101_120000_01_001.lrv');
        $changes = $this->getJson('/files/changes?cursor=' . $cursor, $t);
        $byId = array_column($changes['nodes'], null, 'id');
        self::assertSame($lrv['id'], $byId[$orig['id']]['preview']['playback'][0]['id'] ?? null);
        // LRV-Vorschau fertig → Original erscheint erneut (Maße der Abspielquelle)
        $cursor = $changes['cursor'];
        $this->fakePreview($lrv['id'], 'dual_fisheye', ['layout' => 'side_by_side'], 'h264', 1920, 960);
        self::assertContains($orig['id'], array_column($this->getJson('/files/changes?cursor=' . $cursor, $t)['nodes'], 'id'));
    }

    public function testPlaybackEndpointRangeAndAccess(): void
    {
        $owner = $this->createUser();
        $t = $this->login($owner);
        $stranger = $this->login($this->createUser('active', 'fremd@example.org'));
        $memberToken = $this->login($this->createUser('active', 'mitglied@example.org'));
        $dir = $this->mkdir($t, 'Reise')['id'];
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv', $dir);
        $this->fakePreview($orig['id'], 'dual_fisheye', self::DUAL);
        $content = random_bytes(5000);
        $lrv = $this->uploadFile($t, $content, 'LRV_20250101_120000_01_001.lrv', $dir);

        $res = $this->request('GET', "/files/nodes/{$orig['id']}/playback/{$lrv['id']}", null, ['Range' => 'bytes=100-199'], $t);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 100, 100), (string) $res->getBody());
        self::assertSame('bytes 100-199/5000', $res->getHeaderLine('Content-Range'));
        self::assertSame('video/mp4', $res->getHeaderLine('Content-Type'));
        self::assertSame('"' . hash('sha256', $content) . '"', $res->getHeaderLine('ETag'));
        self::assertStringStartsWith('inline', $res->getHeaderLine('Content-Disposition'));
        $full = $this->request('GET', "/files/nodes/{$orig['id']}/playback/{$lrv['id']}", null, [], $t);
        self::assertSame($content, (string) $full->getBody());
        // gleichwertig: Inhalt der LRV
        self::assertSame($content, (string) $this->download($lrv['id'], $t)->getBody());

        // fremd → 404; unbekannte ID bzw. Knoten-ID, die keine Abspielquelle ist → 404
        $this->assertError($this->request('GET', "/files/nodes/{$orig['id']}/playback/{$lrv['id']}", null, [], $stranger), 404, 'not_found');
        $this->assertError($this->request('GET', "/files/nodes/{$orig['id']}/playback/" . Uuid::v4(), null, [], $t), 404, 'not_found');
        $this->assertError($this->request('GET', "/files/nodes/{$lrv['id']}/playback/{$orig['id']}", null, [], $t), 404, 'not_found');

        // Mitglied der Freigabe: darf abspielen
        $this->share($t, $dir, 'mitglied@example.org', 'viewer', $memberToken);
        self::assertSame($lrv['id'], $this->playback($orig['id'], $memberToken)[0]['id']);
        $res = $this->request('GET', "/files/nodes/{$orig['id']}/playback/{$lrv['id']}", null, ['Range' => 'bytes=0-9'], $memberToken);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 0, 10), (string) $res->getBody());
    }

    public function testWorkspaceChildrenAndSignedPlaybackOnlyInSubtree(): void
    {
        $owner = $this->createUser();
        $t = $this->login($owner);
        $folder = $this->mkdir($t, 'Teilen')['id'];
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv', $folder);
        $this->fakePreview($orig['id'], 'dual_fisheye', self::DUAL);
        $content = random_bytes(4000);
        $lrv = $this->uploadFile($t, $content, 'LRV_20250101_120000_01_001.lrv', $folder);

        $h = ['X-Workspace-Token' => $this->viewLink($t, $folder, 'Kunde')];

        $items = $this->json($this->request('GET', '/public/workspace/folders/root/children', null, $h))['items'];
        $byName = array_column($items, null, 'name');
        $p = $byName['VID_20250101_120000_00_001.insv']['preview']['playback'];
        self::assertSame($lrv['id'], $p[0]['id']);
        self::assertArrayNotHasKey('videoCodec', $p[0]);

        $res = $this->request('POST', "/public/workspace/nodes/{$orig['id']}/download", ['playbackId' => $lrv['id']], $h);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $url = (string) $this->json($res)['url'];
        $res = $this->request('GET', substr($url, strlen('/api/v1')), null, ['Range' => 'bytes=10-19']);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 10, 10), (string) $res->getBody());
        self::assertSame('video/mp4', $res->getHeaderLine('Content-Type'));
        // ohne playbackId wie bisher: Inhalt des Originals
        $plain = $this->json($this->request('POST', "/public/workspace/nodes/{$orig['id']}/download", null, $h))['url'];
        self::assertNotSame($url, $plain);
        // unbekannte Abspiel-ID → 404
        $this->assertError($this->request('POST', "/public/workspace/nodes/{$orig['id']}/download", ['playbackId' => Uuid::v4()], $h), 404, 'not_found');

        // Workspace zeigt nur einen Unterordner: Original darin, LRV daneben außerhalb → keine Abspielquelle über den Link
        $sub = $this->mkdir($t, 'Unter', $folder)['id'];
        $this->request('PATCH', "/files/nodes/{$orig['id']}", ['parentId' => $sub], [], $t);
        $h2 = ['X-Workspace-Token' => $this->viewLink($t, $sub, 'Unter')];
        self::assertSame([], $this->json($this->request('GET', '/public/workspace/folders/root/children', null, $h2))['items'][0]['preview']['playback'] ?? null);
        $this->assertError($this->request('POST', "/public/workspace/nodes/{$orig['id']}/download", ['playbackId' => $lrv['id']], $h2), 404, 'not_found');
        $this->request('PATCH', "/files/nodes/{$orig['id']}", ['parentId' => $folder], [], $t);

        // signierte URL wird beim Abruf erneut geprüft: LRV im Papierkorb → 404
        $this->request('DELETE', "/files/nodes/{$lrv['id']}", null, [], $t);
        $this->assertError($this->request('GET', substr($url, strlen('/api/v1'))), 404, 'not_found');
    }

    public function testBackfillLinksExistingFilesWithIndex(): void
    {
        $t = $this->login($this->createUser());
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv');
        $lrv = $this->uploadFile($t, random_bytes(600), 'LRV_20250101_120000_01_001.lrv');
        // Stand vor der Migration: keine Zuordnung
        $this->db->exec('ALTER TABLE file_nodes DISABLE TRIGGER file_nodes_changes_upd');
        $this->db->exec('UPDATE file_nodes SET lrv_node_id = NULL');
        $this->db->exec('ALTER TABLE file_nodes ENABLE TRIGGER file_nodes_changes_upd');
        self::assertNull($this->lrvOf($orig['id']));
        $b = $this->c->get(FileLrvBackfill::class);
        $r = $b->run(1);
        self::assertSame(['scanned' => 1, 'done' => false], ['scanned' => $r['scanned'], 'done' => $r['done']]);
        $r = $b->run();
        self::assertTrue($r['done']);
        self::assertSame($lrv['id'], $this->lrvOf($orig['id']));
        self::assertSame(['scanned' => 0, 'linked' => 0, 'done' => true], $b->run());

        // Lesezeiger und Zuordnung nutzen die Teilindizes
        $this->db->exec('SET enable_seqscan = off');
        try {
            $plan = implode("\n", array_column($this->db->all('EXPLAIN ' . str_replace(['?::uuid', 'LIMIT ?'], ["'00000000-0000-0000-0000-000000000000'::uuid", 'LIMIT 10'], FileLrvBackfill::WALK_SQL)), 'QUERY PLAN'));
            self::assertStringContainsString('file_nodes_lrv_walk_idx', $plan);
            $plan = implode("\n", array_column($this->db->all(
                "EXPLAIN SELECT id FROM file_nodes WHERE owner_id = 1
                   AND coalesce(parent_id, '00000000-0000-0000-0000-000000000000'::uuid) = '00000000-0000-0000-0000-000000000000'::uuid
                   AND file_lrv_key(name) = '20250101_120000_001'",
            ), 'QUERY PLAN'));
            self::assertStringContainsString('file_nodes_lrv_idx', $plan);
        } finally {
            $this->db->exec('SET enable_seqscan = on');
        }
    }

    public function testNoPlaybackWithoutProjection(): void
    {
        $t = $this->login($this->createUser());
        $orig = $this->uploadFile($t, random_bytes(3000), 'VID_20250101_120000_00_001.insv');
        $this->uploadFile($t, random_bytes(600), 'LRV_20250101_120000_01_001.lrv');
        // Vorschau steht aus bzw. ohne Projektion → []
        self::assertSame([], $this->playback($orig['id'], $t));
        $this->fakePreview($orig['id'], null);
        self::assertSame([], $this->playback($orig['id'], $t));
        $res = $this->request('GET', "/files/nodes/{$orig['id']}/playback/" . $this->lrvOf($orig['id']), null, [], $t);
        $this->assertError($res, 404, 'not_found');
        // andere Dateien: preview.playback = []
        $img = $this->uploadFile($t, random_bytes(100), 'Bild.jpg');
        self::assertSame([], $this->node($img['id'], $t)['preview']['playback']);
    }

    /** Workspace auf den Ordner mit einem Ansehen-Link; liefert das Link-Token. */
    private function viewLink(string $token, string $folderId, string $name): string
    {
        $res = $this->request('POST', '/workspaces', ['name' => $name, 'folderId' => $folderId], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $ws = $this->json($res);
        $res = $this->request('POST', "/workspaces/{$ws['id']}/links", ['label' => 'Ansehen', 'canView' => true, 'canUpload' => false], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $this->json($res)['url'], $m));
        return $m[1];
    }
}
