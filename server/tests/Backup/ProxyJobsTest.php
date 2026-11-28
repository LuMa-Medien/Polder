<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;
use Polder\Jobs\JobQueue;
use Polder\Playback\ProxyJobs;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StoragePool;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Vom PC erzeugte 360°-Abspielversionen (docs/API.md „Vom PC erzeugte Abspielversionen“): Einstellung proxyJobs,
 * Vergabe (nur eigene Inhalte, nur kind desktop, Sperre, Fehlschläge), Original-Abruf nur im Job, Hochladen über die
 * Upload-Pipeline (auch Direktmodus), Abspielen, Verfall und Mediathek (source generated).
 */
final class ProxyJobsTest extends BackupTestCase
{
    private const TWO_TRACKS = ['layout' => 'two_tracks', 'fovDeg' => 190.0, 'yawDeg' => 0.0, 'pitchDeg' => 0.0, 'rollDeg' => 0.0, 'camera' => 'Insta360 X5'];
    private const SBS = ['layout' => 'side_by_side', 'fovDeg' => 190.0, 'yawDeg' => 0.0, 'pitchDeg' => 0.0, 'rollDeg' => 0.0];

    private int $uid;
    private string $web;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->web = $this->login($this->uid, 'Browser');
    }

    // --- Hilfen ------------------------------------------------------------------------------------

    /** @return array<string, mixed> FileNode */
    private function uploadFile(string $token, string $content, string $name, ?string $parentId = null): array
    {
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'parentId' => $parentId, 'name' => $name,
            'modifiedAt' => '2025-01-01T12:00:00Z',
        ], [], $token);
        if ($res->getStatusCode() === 201) {
            $id = (string) $this->json($res)['uploadId'];
            self::assertSame(204, $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $token)->getStatusCode());
            $res = $this->request('POST', "/uploads/$id/complete", null, [], $token);
        }
        self::assertContains($res->getStatusCode(), [200, 201], (string) $res->getBody());
        return $this->json($res)['file'];
    }

    /**
     * Vorschau-Metadaten eines Knotens als erzeugt eintragen (Erkennung testet FilePreviewsTest).
     *
     * @param array<string, mixed> $params
     */
    private function fakePreview(string $nodeId, array $params = self::TWO_TRACKS, string $codec = 'hevc', int $width = 3840): void
    {
        $r = $this->db->one('SELECT v.blob_id, n.owner_id FROM file_nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.id = ?', [$nodeId]);
        self::assertNotNull($r);
        $thumb = Uuid::v4();
        $this->db->exec(
            "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, state) VALUES (?, ?, 1, ?, 'file_preview', 1, 'verified')",
            [$thumb, (int) $r['owner_id'], StorageBox::keyFor($thumb)],
        );
        $this->db->exec(
            "UPDATE file_previews SET state = 'done', thumb_blob_id = ?, width = ?, height = ?, duration_ms = 60000,
                    projection = 'dual_fisheye', projection_params = ?::jsonb, video_codec = ? WHERE blob_id = ?",
            [$thumb, $width, $width, json_encode($params), $codec, $r['blob_id']],
        );
    }

    /**
     * Insta360-Original als Datei (zwei Spuren, HEVC).
     *
     * @return array<string, mixed>
     */
    private function insv(string $token, string $name = 'VID_20250101_120000_00_001.insv', ?string $parent = null, ?string $content = null): array
    {
        $file = $this->uploadFile($token, $content ?? random_bytes(4000), $name, $parent);
        $this->fakePreview($file['id']);
        return $file;
    }

    private function media360(string $name = 'VID_20250101_120000_00_009.insv'): string
    {
        $id = $this->uploadViaApi($this->web, random_bytes(5000), $name, ['mediaType' => 'video', 'mimeType' => 'video/mp4']);
        $this->db->exec(
            "UPDATE media SET projection = 'dual_fisheye', projection_source = 'camera', projection_params = ?::jsonb, video_codec = 'hevc',
                    width = 3840, height = 3840, duration_ms = 30000 WHERE id = ?",
            [json_encode(self::TWO_TRACKS), $id],
        );
        return $id;
    }

    /** Einstellung proxyJobs im Web setzen (vollständige Einstellungen, wie die Web-Oberfläche). */
    private function setProxyJobs(string $deviceId, bool $enabled): void
    {
        $settings = $this->json($this->request('GET', "/devices/$deviceId", null, [], $this->web))['settings'];
        $settings['proxyJobs'] = ['enabled' => $enabled, 'window' => ['from' => '22:00', 'to' => '07:00'], 'onlyOnAC' => true];
        $res = $this->request('PATCH', "/devices/$deviceId", ['settings' => $settings], [], $this->web);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array{device: string, token: string} */
    private function desktop(string $name = 'Arbeits-PC', bool $enabled = true): array
    {
        $a = $this->pairAgent($this->web, $name, 'desktop', Uuid::v4());
        if ($enabled) {
            $this->setProxyJobs($a['device'], true);
        }
        return $a;
    }

    /** @return list<array<string, mixed>> */
    private function jobs(string $agentToken): array
    {
        $res = $this->request('GET', '/devices/self/proxy-jobs?limit=1', null, [], $agentToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res)['jobs'];
    }

    private function post(string $path, string $token, mixed $body = null): ResponseInterface
    {
        return $this->request('POST', $path, is_array($body) ? $body : null, [], $token);
    }

    /**
     * Abspielversion zu einem Job hochladen (wie polder-agent): Upload öffnen, Stücke, complete.
     *
     * @return ResponseInterface Antwort von complete
     */
    private function uploadPlayback(string $agentToken, string $jobId, string $content, int $piece = 0): ResponseInterface
    {
        $res = $this->post("/devices/self/proxy-jobs/$jobId/upload", $agentToken, [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'width' => 2880, 'height' => 1440,
            'videoCodec' => 'h264', 'durationMs' => 60000, 'projection' => 'dual_fisheye', 'projectionParams' => self::SBS,
        ]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $up = $this->json($res);
        $piece = $piece > 0 ? $piece : strlen($content);
        for ($off = (int) $up['offset']; $off < strlen($content); $off += $piece) {
            $r = $this->request('PATCH', "/uploads/{$up['uploadId']}", substr($content, $off, $piece), ['Upload-Offset' => (string) $off, 'Content-Type' => 'application/offset+octet-stream'], $agentToken);
            self::assertSame(204, $r->getStatusCode(), (string) $r->getBody());
        }
        return $this->post("/uploads/{$up['uploadId']}/complete", $agentToken);
    }

    // --- Tests -------------------------------------------------------------------------------------

    public function testSettingDefaultsValidationAndKeepWhenMissing(): void
    {
        $a = $this->pairAgent($this->web, 'PC', 'desktop');
        $d = $this->json($this->request('GET', "/devices/{$a['device']}", null, [], $this->web));
        self::assertSame(['enabled' => false, 'window' => ['from' => '22:00', 'to' => '07:00'], 'onlyOnAC' => true], $d['settings']['proxyJobs']);
        // Agent liest sie über /agent/config
        self::assertSame(false, $this->json($this->request('GET', '/agent/config', null, [], $a['token']))['settings']['proxyJobs']['enabled']);

        $settings = $d['settings'];
        foreach ([
            ['enabled' => 'ja', 'window' => null, 'onlyOnAC' => true],
            ['enabled' => true, 'window' => ['from' => '25:00', 'to' => '07:00'], 'onlyOnAC' => true],
            ['enabled' => true, 'onlyOnAC' => true],
            ['enabled' => true, 'window' => null, 'onlyOnAC' => true, 'gpu' => true],
            'an',
        ] as $bad) {
            $res = $this->request('PATCH', "/devices/{$a['device']}", ['settings' => ['proxyJobs' => $bad] + $settings], [], $this->web);
            self::assertSame(422, $res->getStatusCode(), json_encode($bad) . (string) $res->getBody());
            self::assertNotEmpty(array_filter(array_keys($this->json($res)['error']['fields']), fn (string $k): bool => str_starts_with($k, 'settings.proxyJobs')));
        }
        $settings['proxyJobs'] = ['enabled' => true, 'window' => null, 'onlyOnAC' => false];
        self::assertSame(200, $this->request('PATCH', "/devices/{$a['device']}", ['settings' => $settings], [], $this->web)->getStatusCode());
        // ältere Clients ohne das Feld: gespeicherter Stand bleibt
        unset($settings['proxyJobs']);
        $d = $this->json($this->request('PATCH', "/devices/{$a['device']}", ['settings' => $settings], [], $this->web));
        self::assertSame(['enabled' => true, 'window' => null, 'onlyOnAC' => false], $d['settings']['proxyJobs']);
        // Agent-Token ändert nur syncFolders (proxyJobs wird ignoriert)
        $this->request('PATCH', "/devices/{$a['device']}", ['settings' => ['syncFolders' => [], 'proxyJobs' => ['enabled' => false, 'window' => null, 'onlyOnAC' => true]]], [], $a['token']);
        self::assertTrue($this->json($this->request('GET', "/devices/{$a['device']}", null, [], $this->web))['settings']['proxyJobs']['enabled']);
    }

    public function testJobsOnlyForEnabledDesktopsAndOwnContent(): void
    {
        $file = $this->insv($this->web);
        // Web-Sitzung: kein Gerät → 404
        $this->assertError($this->request('GET', '/devices/self/proxy-jobs', null, [], $this->web), 404, 'not_found');
        // Einstellung aus → keine Jobs
        $pc = $this->desktop('PC', false);
        self::assertSame([], $this->jobs($pc['token']));
        // Server (auch mit eingeschalteter Einstellung) → keine Jobs
        $server = $this->pairAgent($this->web, 'Server', 'server', Uuid::v4());
        $this->db->exec("UPDATE devices SET settings = jsonb_set(settings, '{proxyJobs}', '{\"enabled\": true, \"window\": null, \"onlyOnAC\": false}') WHERE id = ?", [$server['device']]);
        self::assertSame([], $this->jobs($server['token']));
        $this->assertError($this->request('GET', '/devices/self/proxy-jobs?limit=0', null, [], $pc['token']), 400, 'bad_request');

        // Inhalte anderer Konten (auch in einer Freigabe) nie
        $other = $this->createUser('active', 'anderer@example.org');
        $otherToken = $this->login($other);
        $this->insv($otherToken, 'VID_20250303_120000_00_001.insv');
        // kein Bedarf: side_by_side H.264, LRV vorhanden, ohne Projektion
        $sbs = $this->uploadFile($this->web, random_bytes(3001), 'VID_20250404_120000_00_001.insv');
        $this->fakePreview($sbs['id'], self::SBS, 'h264', 2880);
        $withLrv = $this->insv($this->web, 'VID_20250505_120000_00_001.insv');
        $this->uploadFile($this->web, random_bytes(700), 'LRV_20250505_120000_01_001.lrv');
        self::assertNotNull($this->db->value('SELECT lrv_node_id FROM file_nodes WHERE id = ?', [$withLrv['id']]));
        $this->uploadFile($this->web, random_bytes(3002), 'VID_20250606_120000_00_001.insv'); // Vorschau steht aus

        $this->setProxyJobs($pc['device'], true);
        $jobs = $this->jobs($pc['token']);
        self::assertCount(1, $jobs);
        self::assertSame(['target' => 'file', 'id' => $file['id'], 'versionId' => $file['versionId'], 'size' => 4000,
            'name' => 'VID_20250101_120000_00_001.insv', 'projection' => 'dual_fisheye', 'videoCodec' => 'hevc', 'durationMs' => 60000],
            array_intersect_key($jobs[0], array_flip(['target', 'id', 'versionId', 'size', 'name', 'projection', 'videoCodec', 'durationMs'])));
        self::assertSame('two_tracks', $jobs[0]['projectionParams']['layout']);
        self::assertArrayNotHasKey('calibration', $jobs[0]['projectionParams']);
        self::assertNotNull($jobs[0]['leaseUntil']);
        // derselbe Job bei erneuter Abfrage (ein Job je Gerät)
        self::assertSame($jobs[0]['jobId'], $this->jobs($pc['token'])[0]['jobId']);
        // ausgeschaltet → keine Jobs, gehaltener Job wird frei
        $this->setProxyJobs($pc['device'], false);
        self::assertSame([], $this->jobs($pc['token']));
        self::assertNull($this->db->value('SELECT device_id FROM proxy_jobs'));
    }

    public function testLeaseHeartbeatReleaseAndThreeFailures(): void
    {
        $a = $this->insv($this->web, 'VID_20250101_120000_00_001.insv');
        $b = $this->insv($this->web, 'VID_20250101_130000_00_002.insv');
        $pc1 = $this->desktop('PC 1');
        $pc2 = $this->desktop('PC 2');
        $j1 = $this->jobs($pc1['token'])[0];
        $j2 = $this->jobs($pc2['token'])[0];
        self::assertNotSame($j1['id'], $j2['id'], 'zwei PCs bekommen nie denselben Inhalt');
        self::assertEqualsCanonicalizing([$a['id'], $b['id']], [$j1['id'], $j2['id']]);
        $pc3 = $this->desktop('PC 3');
        self::assertSame([], $this->jobs($pc3['token']), 'alles vergeben');

        // fremdes Gerät: Heartbeat/Release/Fail/Upload → 404
        $this->assertError($this->post("/devices/self/proxy-jobs/{$j1['jobId']}/heartbeat", $pc2['token']), 404, 'not_found');
        $this->assertError($this->post("/devices/self/proxy-jobs/{$j1['jobId']}/release", $pc3['token']), 404, 'not_found');
        $this->assertError($this->post("/devices/self/proxy-jobs/{$j1['jobId']}/fail", $pc3['token'], ['error' => 'x']), 404, 'not_found');

        // Heartbeat verlängert die Sperre (6 h)
        $this->db->exec("UPDATE proxy_jobs SET lease_until = now() + interval '1 minute' WHERE id = ?", [$j1['jobId']]);
        $res = $this->post("/devices/self/proxy-jobs/{$j1['jobId']}/heartbeat", $pc1['token']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertGreaterThan(time() + 5 * 3600, strtotime((string) $this->json($res)['leaseUntil']));

        // Sperre abgelaufen → ein anderes Gerät übernimmt; das alte bekommt 404
        $this->db->exec("UPDATE proxy_jobs SET lease_until = now() - interval '1 minute' WHERE id = ?", [$j1['jobId']]);
        self::assertSame($j1['jobId'], $this->jobs($pc3['token'])[0]['jobId']);
        $this->assertError($this->post("/devices/self/proxy-jobs/{$j1['jobId']}/heartbeat", $pc1['token']), 404, 'not_found');

        // release → frei für andere
        self::assertSame(204, $this->post("/devices/self/proxy-jobs/{$j1['jobId']}/release", $pc3['token'])->getStatusCode());
        self::assertSame($j1['jobId'], $this->jobs($pc1['token'])[0]['jobId']);

        // drei Fehlschläge → nicht mehr angeboten
        $this->assertError($this->post("/devices/self/proxy-jobs/{$j1['jobId']}/fail", $pc1['token'], []), 422, 'validation_failed');
        foreach ([$pc1, $pc3, $pc1] as $i => $pc) {
            $job = $this->jobs($pc['token']);
            self::assertSame($j1['jobId'], $job[0]['jobId'] ?? null, "Versuch $i");
            self::assertSame(204, $this->post("/devices/self/proxy-jobs/{$j1['jobId']}/fail", $pc['token'], ['error' => 'ffmpeg: Fehler ' . $i])->getStatusCode());
        }
        self::assertSame([3, 'ffmpeg: Fehler 2'], array_values($this->db->one('SELECT failures, last_error FROM proxy_jobs WHERE id = ?', [$j1['jobId']]) ?? []));
        self::assertSame([], $this->jobs($pc1['token']));
        self::assertSame([], $this->jobs($pc3['token']));
    }

    public function testUploadCreatesPlaybackAndNewVersionExpiresIt(): void
    {
        $file = $this->insv($this->web);
        $pc = $this->desktop();
        $job = $this->jobs($pc['token'])[0];
        // Original laden: Datei-Inhalt mit Version (Agent-Token)
        $res = $this->request('GET', "/files/nodes/{$file['id']}/content?version={$job['versionId']}", null, ['Range' => 'bytes=0-99'], $pc['token']);
        self::assertSame(206, $res->getStatusCode());

        // ungültige Angaben → 422 (u. a. two_tracks ist keine Abspielversion)
        $res = $this->post("/devices/self/proxy-jobs/{$job['jobId']}/upload", $pc['token'], [
            'sha256' => 'xyz', 'size' => 0, 'width' => 2880, 'height' => 1440, 'videoCodec' => 'H 264', 'projection' => 'cube',
            'projectionParams' => ['layout' => 'two_tracks'],
        ]);
        self::assertSame(422, $res->getStatusCode());
        self::assertEqualsCanonicalizing(['sha256', 'size', 'videoCodec', 'projection'], array_keys($this->json($res)['error']['fields']));

        $cursor = $this->json($this->request('GET', '/files/changes', null, [], $this->web))['cursor'];
        $content = random_bytes(6000);
        $res = $this->uploadPlayback($pc['token'], $job['jobId'], $content, 2500);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $pb = $this->json($res)['playback'];
        self::assertSame(['generated', 6000, 2880, 1440, 'h264', 'dual_fisheye', 'side_by_side'],
            [$pb['source'], $pb['size'], $pb['width'], $pb['height'], $pb['videoCodec'], $pb['projection'], $pb['projectionParams']['layout']]);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM proxy_jobs'));
        self::assertSame([], $this->jobs($pc['token']), 'erledigt');

        // erscheint in preview.playback und im Änderungs-Feed
        $node = $this->json($this->request('GET', "/files/nodes/{$file['id']}", null, [], $this->web));
        self::assertSame([['source' => 'generated', 'id' => $pb['id'], 'mimeType' => 'video/mp4', 'size' => 6000, 'width' => 2880, 'height' => 1440,
            'videoCodec' => 'h264', 'projection' => 'dual_fisheye']], array_map(fn (array $p): array => array_diff_key($p, ['projectionParams' => 1]), $node['preview']['playback']));
        $feed = $this->json($this->request('GET', '/files/changes?cursor=' . urlencode($cursor), null, [], $this->web));
        self::assertContains($file['id'], array_column($feed['nodes'], 'id'));

        // abspielen (Range), Blob als eigener Typ gespeichert und geprüft
        $res = $this->request('GET', "/files/nodes/{$file['id']}/playback/{$pb['id']}", null, ['Range' => 'bytes=1000-1999'], $this->web);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 1000, 1000), (string) $res->getBody());
        $blobId = (string) $this->db->value('SELECT blob_id FROM playback_versions WHERE id = ?', [$pb['id']]);
        $this->runJobs(['storage.store']);
        self::assertSame(['playback', 'verified', $this->uid], array_values($this->db->one('SELECT kind, state, user_id FROM blobs WHERE id = ?', [$blobId]) ?? []));
        $res = $this->request('GET', "/files/nodes/{$file['id']}/playback/{$pb['id']}", null, [], $this->web);
        self::assertSame($content, (string) $res->getBody(), 'von der Storage Box');
        // fremd → 404
        $stranger = $this->login($this->createUser('active', 'x@example.org'));
        $this->assertError($this->request('GET', "/files/nodes/{$file['id']}/playback/{$pb['id']}", null, [], $stranger), 404, 'not_found');

        // neue Version des Originals → Abspielversion verfällt (Blob wird gelöscht), neuer Job für die neue Version
        $cursor = $this->json($this->request('GET', '/files/changes', null, [], $this->web))['cursor'];
        $v2 = $this->insv($this->web, 'VID_20250101_120000_00_001.insv', null, random_bytes(4100));
        self::assertSame($file['id'], $v2['id']);
        self::assertSame([], $v2['preview']['playback']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM playback_versions'));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blobId]));
        $this->assertError($this->request('GET', "/files/nodes/{$file['id']}/playback/{$pb['id']}", null, [], $this->web), 404, 'not_found');
        self::assertContains($file['id'], array_column($this->json($this->request('GET', '/files/changes?cursor=' . urlencode($cursor), null, [], $this->web))['nodes'], 'id'));
        $job2 = $this->jobs($pc['token'])[0];
        self::assertSame($v2['versionId'], $job2['versionId']);

        // während des Erzeugens neue Version → Abschluss verwirft den Inhalt (404), Job weg
        $res = $this->post("/devices/self/proxy-jobs/{$job2['jobId']}/upload", $pc['token'], [
            'sha256' => hash('sha256', $content), 'size' => strlen($content), 'width' => 2880, 'height' => 1440,
            'videoCodec' => 'h264', 'durationMs' => 1, 'projection' => 'dual_fisheye', 'projectionParams' => self::SBS,
        ]);
        $up = $this->json($res)['uploadId'];
        $this->request('PATCH', "/uploads/$up", $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $pc['token']);
        $this->insv($this->web, 'VID_20250101_120000_00_001.insv', null, random_bytes(4200));
        $this->assertError($this->post("/uploads/$up/complete", $pc['token']), 404, 'not_found');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'playback' AND state NOT IN ('deleting', 'deleted')"));
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$up]));

        // endgültiges Löschen des Originals löscht die Abspielversion mit
        $job3 = $this->jobs($pc['token'])[0];
        self::assertSame(201, $this->uploadPlayback($pc['token'], $job3['jobId'], random_bytes(3000))->getStatusCode());
        $blob3 = (string) $this->db->value('SELECT blob_id FROM playback_versions');
        $this->request('DELETE', "/files/nodes/{$file['id']}", null, [], $this->web);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM playback_versions'), 'Papierkorb behält sie');
        self::assertSame(204, $this->request('DELETE', "/files/trash/{$file['id']}", null, [], $this->web)->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM playback_versions'));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob3]));
    }

    public function testRestoredVersionKeepsPlayback(): void
    {
        // v1 = A, v2 = B, v3 = A (wiederhergestellt) – Abspielversion zu v3
        $file = $this->insv($this->web);
        $v1 = (string) $file['versionId'];
        $this->insv($this->web, 'VID_20250101_120000_00_001.insv', null, random_bytes(4001));
        $restore = "/files/nodes/{$file['id']}/versions/$v1/restore";
        self::assertSame(200, $this->request('POST', $restore, null, [], $this->web)->getStatusCode());
        $pc = $this->desktop();
        $job = $this->jobs($pc['token'])[0];
        $pb = $this->json($this->uploadPlayback($pc['token'], $job['jobId'], random_bytes(2000)))['playback'];
        // v1 erneut wiederherstellen → v4 mit demselben Inhalt wie v3: die Abspielversion zieht mit
        $res = $this->request('POST', $restore, null, [], $this->web);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $node = $this->json($this->request('GET', "/files/nodes/{$file['id']}", null, [], $this->web));
        self::assertNotSame($job['versionId'], $node['versionId']);
        self::assertSame($pb['id'], $node['preview']['playback'][0]['id'] ?? null);
        self::assertSame($node['versionId'], $this->db->value('SELECT file_version_id FROM playback_versions WHERE id = ?', [$pb['id']]));
    }

    public function testAgentMayLoadMediaOriginalOnlyForLeasedJob(): void
    {
        $mediaId = $this->media360();
        $otherMedia = $this->uploadViaApi($this->web, random_bytes(3000), 'IMG_2.jpg');
        $pc = $this->desktop();
        $this->assertError($this->request('GET', "/media/$mediaId/original", null, [], $pc['token']), 403, 'forbidden');

        $job = $this->jobs($pc['token'])[0];
        self::assertSame(['media', $mediaId, null, 5000], [$job['target'], $job['id'], $job['versionId'], $job['size']]);
        self::assertSame('VID_20250101_120000_00_009.insv', $job['name']);
        $res = $this->request('GET', "/media/$mediaId/original", null, ['Range' => 'bytes=0-9'], $pc['token']);
        self::assertSame(206, $res->getStatusCode(), (string) $res->getBody());
        // nur genau dieses Medium, keine anderen Foto-Endpunkte
        $this->assertError($this->request('GET', "/media/$otherMedia/original", null, [], $pc['token']), 403, 'forbidden');
        $this->assertError($this->request('GET', "/media/$mediaId", null, [], $pc['token']), 403, 'forbidden');
        // anderes Gerät ohne Job: nein
        $pc2 = $this->desktop('PC 2');
        $this->assertError($this->request('GET', "/media/$mediaId/original", null, [], $pc2['token']), 403, 'forbidden');
        // Sperre abgelaufen bzw. freigegeben: nein
        $this->db->exec("UPDATE proxy_jobs SET lease_until = now() - interval '1 second'");
        $this->assertError($this->request('GET', "/media/$mediaId/original", null, [], $pc['token']), 403, 'forbidden');
        $this->db->exec("UPDATE proxy_jobs SET lease_until = now() + interval '1 hour'");
        self::assertSame(206, $this->request('GET', "/media/$mediaId/original", null, ['Range' => 'bytes=0-9'], $pc['token'])->getStatusCode());
        $this->post("/devices/self/proxy-jobs/{$job['jobId']}/release", $pc['token']);
        $this->assertError($this->request('GET', "/media/$mediaId/original", null, [], $pc['token']), 403, 'forbidden');
    }

    public function testMediaGeneratedPlaybackSyncAndPurge(): void
    {
        $mediaId = $this->media360();
        // Original mit Proxy-Video der Kamera braucht keinen Job; LRV selbst auch nicht
        $withProxy = $this->media360('VID_20250202_120000_00_003.insv');
        $lrv = $this->uploadViaApi($this->web, random_bytes(900), 'LRV_20250202_120000_01_003.lrv', ['mediaType' => 'video', 'mimeType' => 'video/mp4']);
        $this->db->exec("INSERT INTO media_links (media_id, related_media_id, kind) VALUES (?, ?, 'proxy_of')", [$lrv, $withProxy]);
        $this->db->exec("UPDATE media SET projection = 'dual_fisheye', projection_params = ?::jsonb, video_codec = 'hevc' WHERE id = ?", [json_encode(self::SBS), $lrv]);

        $pc = $this->desktop();
        $job = $this->jobs($pc['token'])[0];
        self::assertSame($mediaId, $job['id']);
        $cursor = (string) $this->json($this->request('GET', '/sync/state', null, [], $this->web))['cursor'];
        $content = random_bytes(7000);
        $res = $this->uploadPlayback($pc['token'], $job['jobId'], $content);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $pb = $this->json($res)['playback'];
        self::assertSame($mediaId, $pb['mediaId']);
        self::assertSame([], $this->jobs($pc['token']));

        $m = $this->json($this->request('GET', "/media/$mediaId", null, [], $this->web));
        self::assertSame([['source' => 'generated', 'id' => $pb['id'], 'mediaId' => $mediaId, 'mimeType' => 'video/mp4', 'size' => 7000,
            'width' => 2880, 'height' => 1440, 'videoCodec' => 'h264', 'projection' => 'dual_fisheye']],
            array_map(fn (array $p): array => array_diff_key($p, ['projectionParams' => 1]), $m['playback']));
        // proxy bleibt wie bisher (mediaId = LRV)
        $p = $this->json($this->request('GET', "/media/$withProxy", null, [], $this->web))['playback'];
        self::assertSame(['proxy', $lrv], [$p[0]['source'], $p[0]['mediaId']]);
        // Sync-Feed: Original geändert
        $feed = $this->json($this->request('GET', '/sync/changes?cursor=' . urlencode($cursor), null, [], $this->web));
        self::assertContains($mediaId, array_column($feed['media'], 'id'));

        $res = $this->request('GET', "/media/$mediaId/playback/{$pb['id']}", null, ['Range' => 'bytes=7-16'], $this->web);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 7, 10), (string) $res->getBody());
        self::assertSame('video/mp4', $res->getHeaderLine('Content-Type'));
        $this->assertError($this->request('GET', "/media/$withProxy/playback/{$pb['id']}", null, [], $this->web), 404, 'not_found');
        $stranger = $this->login($this->createUser('active', 'y@example.org'));
        $this->assertError($this->request('GET', "/media/$mediaId/playback/{$pb['id']}", null, [], $stranger), 404, 'not_found');
        // Agent-Token: Abspielen gehört nicht zu seinen Endpunkten
        $this->assertError($this->request('GET', "/media/$mediaId/playback/{$pb['id']}", null, [], $pc['token']), 403, 'forbidden');

        // endgültig löschen → Abspielversion samt Blob weg
        $blob = (string) $this->db->value('SELECT blob_id FROM playback_versions WHERE id = ?', [$pb['id']]);
        $this->request('DELETE', "/media/$mediaId", null, [], $this->web);
        self::assertSame(204, $this->request('DELETE', "/trash/$mediaId", null, [], $this->web)->getStatusCode());
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM playback_versions'));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob]));
    }

    public function testDirectModeUpload(): void
    {
        $this->c->set(DirectStore::class, new DirectStore(
            $this->db,
            $this->c->get(StoragePool::class),
            $this->c->get(KeyRing::class),
            $this->c->get(Spool::class),
            $this->c->get(JobQueue::class),
            $this->c->get(LoggerInterface::class),
            1048576,
            1,
        ));
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'ok ' . time() . "\n");
        $file = $this->insv($this->web);
        $pc = $this->desktop();
        $job = $this->jobs($pc['token'])[0];
        $content = random_bytes(3 * 1048576 + 123);
        $res = $this->uploadPlayback($pc['token'], $job['jobId'], $content, 1048576);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $pb = $this->json($res)['playback'];
        $blob = $this->db->one('SELECT b.kind, b.segment_exp, b.spool_path FROM blobs b JOIN playback_versions p ON p.blob_id = b.id WHERE p.id = ?', [$pb['id']]);
        self::assertSame(['playback', 1, null], array_values($blob ?? []));
        $this->runJobs(['storage.store']);
        $res = $this->request('GET', "/files/nodes/{$file['id']}/playback/{$pb['id']}", null, ['Range' => 'bytes=2097000-2098000'], $this->web);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 2097000, 1001), (string) $res->getBody());
    }

    public function testCandidateQueriesUseIndexes(): void
    {
        $this->db->exec('SET enable_seqscan = off');
        try {
            $params = ['u' => 1, 'd' => Uuid::v4(), 'f' => ProxyJobs::MAX_FAILURES, 'w' => ProxyJobs::MAX_BROWSER_WIDTH];
            // ohne Vollscan (Teilindizes bzw. Indizes je Nutzer)
            foreach ([ProxyJobs::fileCandidateSql(), ProxyJobs::mediaCandidateSql()] as $sql) {
                $plan = implode("\n", array_column($this->db->all('EXPLAIN ' . $sql, $params), 'QUERY PLAN'));
                self::assertStringNotContainsString('Seq Scan', $plan, $plan);
            }
            $plan = implode("\n", array_column($this->db->all('EXPLAIN ' . ProxyJobs::mediaCandidateSql(), $params), 'QUERY PLAN'));
            self::assertStringContainsString('media_projection_video_idx', $plan);
        } finally {
            $this->db->exec('SET enable_seqscan = on');
        }
    }
}
