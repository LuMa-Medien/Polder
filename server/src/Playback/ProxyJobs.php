<?php

declare(strict_types=1);

namespace Polder\Playback;

use Polder\Backup\DeviceRepository;
use Polder\Backup\DeviceSettings;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Time;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaPresenter;
use Polder\Media\Projection;
use Polder\Storage\DirectBlob;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Upload\UploadService;
use Psr\Log\LoggerInterface;

/**
 * Proxy-Jobs (docs/API.md „Vom PC erzeugte Abspielversionen“): Desktop-Geräte (polder-agent, kind desktop, Einstellung
 * proxyJobs.enabled) erzeugen für 360°-Videos, die Browser nicht abspielen (zwei Videospuren, HEVC & Co., zu breit),
 * eine leichte Abspielversion und laden sie hoch.
 *
 * Vergabe: nur eigene Inhalte des Kontos (Dateien, deren Eigentümer der Nutzer ist, und eigene Medien), nur Videos mit
 * erkannter Projektion ohne LRV bzw. Proxy-Video und ohne erzeugte Version; neueste zuerst. Je Gerät höchstens ein Job
 * (Sperre LEASE_SECONDS, verlängert per heartbeat, freigegeben per release); nach MAX_FAILURES Fehlschlägen wird ein
 * Inhalt nicht mehr angeboten. Die Vergabe läuft unter einer Sperre je Nutzer (zwei PCs bekommen nie denselben Job).
 *
 * Solange ein Gerät einen gültigen Job auf ein Medium hält, darf sein Agent-Token dessen Original laden
 * (agentMayReadMedia, AgentScopeMiddleware) – sonst nie. Dateien liest ein Agent ohnehin (Datei-Synchronisation).
 */
final class ProxyJobs
{
    public const LEASE_SECONDS = 21600;
    public const MAX_FAILURES = 3;
    /** Codecs, die Browser in <video> abspielen (sonst braucht es eine Abspielversion) */
    public const BROWSER_CODECS = ['h264', 'vp8', 'vp9', 'av1'];
    /** Breiter dekodieren viele Geräte H.264 nicht (Level 5.2: 4096 px) */
    public const MAX_BROWSER_WIDTH = 4096;
    public const MAX_UPLOAD_BYTES = 53_687_091_200;
    public const MAX_ERROR_LENGTH = 4000;

    public function __construct(
        private readonly Database $db,
        private readonly DeviceRepository $devices,
        private readonly UploadService $uploads,
        private readonly JobQueue $jobs,
        private readonly Spool $spool,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * Gerät der Agent-Sitzung (nicht widerrufen); andere Sitzungen → 404 (wie /agent/*).
     *
     * @return array<string, mixed>
     */
    public function device(int $userId, string $sessionId): array
    {
        return $this->devices->agentForSession($userId, $sessionId) ?? throw ApiException::notFound();
    }

    /**
     * Gerät nimmt Jobs an: PC (kind desktop) mit eingeschalteter Einstellung proxyJobs.
     *
     * @param array<string, mixed> $device
     */
    public static function enabled(array $device): bool
    {
        if ($device['kind'] !== 'desktop' || $device['revoked_at'] !== null) {
            return false;
        }
        $settings = DeviceSettings::fromStored($device['settings'], 'desktop');
        return ($settings['proxyJobs']['enabled'] ?? false) === true;
    }

    /**
     * GET /devices/self/proxy-jobs: den Job des Geräts liefern bzw. den nächsten vergeben.
     *
     * @param array<string, mixed> $device
     * @return list<array<string, mixed>>
     */
    public function next(array $device, int $limit): array
    {
        $deviceId = (string) $device['id'];
        $userId = (int) $device['user_id'];
        if ($limit < 1 || !self::enabled($device)) {
            // ausgeschaltet: auch einen gehaltenen Job freigeben (ein anderer PC darf ihn übernehmen)
            $this->db->exec('UPDATE proxy_jobs SET device_id = NULL, lease_until = NULL, updated_at = now() WHERE device_id = ?', [$deviceId]);
            return [];
        }
        $jobId = $this->db->transaction(function (Database $db) use ($deviceId, $userId): ?string {
            self::lockUser($db, $userId);
            $own = $db->value('SELECT id FROM proxy_jobs WHERE device_id = ? FOR UPDATE', [$deviceId]);
            if ($own !== null) {
                if ($this->details($db, (string) $own) !== null) {
                    // schon vergeben: derselbe Job (abgelaufene Sperre wird erneuert)
                    $db->exec(
                        'UPDATE proxy_jobs SET lease_until = greatest(lease_until, now() + make_interval(secs => ?)), updated_at = now() WHERE id = ?',
                        [self::LEASE_SECONDS, $own],
                    );
                    return (string) $own;
                }
                $db->exec('DELETE FROM proxy_jobs WHERE id = ?', [$own]);
            }
            $candidate = $this->candidate($db, $userId, $deviceId);
            if ($candidate === null) {
                return null;
            }
            $conflict = $candidate['target'] === 'file' ? '(file_version_id) WHERE file_version_id IS NOT NULL' : '(media_id) WHERE media_id IS NOT NULL';
            return (string) $db->value(
                "INSERT INTO proxy_jobs (user_id, target, file_version_id, media_id, device_id, lease_until)
                 VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?))
                 ON CONFLICT $conflict DO UPDATE SET device_id = EXCLUDED.device_id, lease_until = EXCLUDED.lease_until, updated_at = now()
                 RETURNING id",
                [$userId, $candidate['target'], $candidate['version_id'], $candidate['media_id'], $deviceId, self::LEASE_SECONDS],
            );
        });
        if ($jobId === null) {
            return [];
        }
        $d = $this->details($this->db, $jobId);
        if ($d === null) {
            return [];
        }
        $this->log->info('Proxy-Job vergeben', ['device' => $deviceId, 'job' => $jobId, 'target' => $d['target']]);
        return [self::present($d)];
    }

    /**
     * Sperre verlängern. Der Job muss dem Gerät gehören und noch gültig sein (sonst 404, der Agent bricht ab).
     *
     * @param array<string, mixed> $device
     * @return array{jobId: string, leaseUntil: ?string}
     */
    public function heartbeat(array $device, string $jobId): array
    {
        $this->own($device, $jobId);
        $until = $this->db->value(
            'UPDATE proxy_jobs SET lease_until = now() + make_interval(secs => ?), updated_at = now()
             WHERE id = ? AND device_id = ? RETURNING lease_until',
            [self::LEASE_SECONDS, $jobId, $device['id']],
        ) ?? throw ApiException::notFound();
        return ['jobId' => $jobId, 'leaseUntil' => Time::iso($until)];
    }

    /** @param array<string, mixed> $device */
    public function release(array $device, string $jobId): void
    {
        if ($this->db->exec(
            'UPDATE proxy_jobs SET device_id = NULL, lease_until = NULL, updated_at = now() WHERE id = ? AND device_id = ?',
            [$jobId, $device['id']],
        ) === 0) {
            throw ApiException::notFound();
        }
    }

    /**
     * Fehlschlag melden: Job wird frei, nach MAX_FAILURES nicht mehr angeboten.
     *
     * @param array<string, mixed> $device
     */
    public function fail(array $device, string $jobId, string $error): void
    {
        $failures = $this->db->value(
            'UPDATE proxy_jobs SET device_id = NULL, lease_until = NULL, failures = failures + 1, last_error = ?, updated_at = now()
             WHERE id = ? AND device_id = ? RETURNING failures',
            [mb_substr($error, 0, self::MAX_ERROR_LENGTH), $jobId, $device['id']],
        ) ?? throw ApiException::notFound();
        $this->log->warning('Proxy-Job fehlgeschlagen', ['device' => $device['id'], 'job' => $jobId, 'failures' => (int) $failures, 'error' => mb_substr($error, 0, 500)]);
    }

    /**
     * POST /devices/self/proxy-jobs/{jobId}/upload: fortsetzbaren Upload (Art „playback“) öffnen; weiter wie
     * /uploads/{id} (Direktmodus inklusive), Abschluss über completeUpload.
     *
     * @param array<string, mixed> $device
     * @return array<string, mixed> Upload-Zeile
     */
    public function openUpload(array $device, string $sessionId, string $jobId, Input $in): array
    {
        $sha = $in->string('sha256', true, 64, '/^[0-9a-fA-F]{64}$/');
        $size = $in->int('size', true, 1, self::MAX_UPLOAD_BYTES);
        $width = $in->int('width', true, 16, 16384);
        $height = $in->int('height', true, 16, 16384);
        $codec = $in->string('videoCodec', true, 32, '/^[a-z0-9_.-]+$/');
        $duration = $in->int('durationMs', false, 0, 86_400_000);
        $projection = $in->enum('projection', Projection::TYPES, true);
        $params = self::params($in, $projection);
        $in->validate();
        $this->own($device, $jobId);
        $this->db->exec('UPDATE proxy_jobs SET lease_until = now() + make_interval(secs => ?), updated_at = now() WHERE id = ?', [self::LEASE_SECONDS, $jobId]);
        return $this->uploads->openPlayback((int) $device['user_id'], $sessionId, strtolower((string) $sha), (int) $size, [
            'key' => 'proxy:' . $jobId,
            'jobId' => $jobId,
            'deviceId' => (string) $device['id'],
            'width' => $width,
            'height' => $height,
            'videoCodec' => $codec,
            'durationMs' => $duration,
            'projection' => $projection,
            'projectionParams' => $params,
        ]);
    }

    /**
     * Abschluss eines Uploads der Art „playback“ (POST /uploads/{id}/complete mit dem Agent-Token des Geräts, das den
     * Job hält): Blob anlegen (Spool → storage.store bzw. Direktmodus), Abspielversion eintragen, Job erledigt. Ist der
     * Job inzwischen ungültig (neue Version, gelöscht), wird der Inhalt verworfen → 404.
     *
     * @return array<string, mixed> Eintrag wie in playback (source generated)
     */
    public function completeUpload(int $userId, string $sessionId, string $uploadId): array
    {
        $device = $this->device($userId, $sessionId);
        $upload = $this->uploads->get($userId, $uploadId);
        $t = json_decode((string) $upload['target'], true);
        if (!is_array($t) || ($t['deviceId'] ?? null) !== (string) $device['id'] || !is_string($t['jobId'] ?? null)) {
            throw ApiException::notFound();
        }
        $jobId = $t['jobId'];
        $result = $this->uploads->finish($userId, $uploadId, function (array $upload, string|DirectBlob $path, string $sha) use ($device, $jobId, $t): ?array {
            $linked = null;
            try {
                return $this->db->transaction(function (Database $db) use ($device, $jobId, $t, $upload, $path, $sha, &$linked): ?array {
                    $userId = (int) $device['user_id'];
                    self::lockUser($db, $userId);
                    $job = $db->one('SELECT * FROM proxy_jobs WHERE id = ? AND device_id = ? FOR UPDATE', [$jobId, $device['id']]);
                    $d = $job === null ? null : $this->details($db, $jobId);
                    if ($job === null || $d === null) {
                        // Original hat sich geändert bzw. ist weg: nichts übernehmen
                        $db->exec("UPDATE uploads SET state = 'aborted', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
                        if ($path instanceof DirectBlob) {
                            $path->release($db, $this->jobs);
                        }
                        return null;
                    }
                    $size = (int) $upload['size'];
                    if ($path instanceof DirectBlob) {
                        $blobId = $path->blobId;
                        $path->adopt($db, $userId, 'playback', $this->jobs, 60);
                    } else {
                        $blobId = Uuid::v4();
                        $target = $this->spool->path('objects', $blobId);
                        Spool::linkDurably($path, $target);
                        $linked = $target;
                        $db->exec(
                            "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
                             VALUES (?, ?, ?, 'playback', ?, 'spooled', ?)",
                            [$blobId, $userId, StorageBox::keyFor($blobId), $size, $target],
                        );
                        $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 60);
                    }
                    $id = (string) $db->value(
                        'INSERT INTO playback_versions (user_id, target, file_version_id, media_id, blob_id, sha256, size, width, height,
                                duration_ms, video_codec, projection, projection_params, device_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?) RETURNING id',
                        [$userId, $job['target'], $job['file_version_id'], $job['media_id'], $blobId, Database::bytes($sha), $size,
                         (int) $t['width'], (int) $t['height'], $t['durationMs'] ?? null, (string) $t['videoCodec'], (string) $t['projection'],
                         $t['projectionParams'] ?? new \stdClass(), $device['id']],
                    );
                    $db->exec('DELETE FROM proxy_jobs WHERE id = ?', [$jobId]);
                    $db->exec("UPDATE uploads SET state = 'complete', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
                    return [
                        'source' => 'generated',
                        'id' => $id,
                        'target' => (string) $job['target'],
                        'mimeType' => 'video/mp4',
                        'size' => $size,
                        'width' => (int) $t['width'],
                        'height' => (int) $t['height'],
                        'videoCodec' => (string) $t['videoCodec'],
                        'projection' => (string) $t['projection'],
                        'projectionParams' => MediaPresenter::projectionParams(json_encode($t['projectionParams'] ?? new \stdClass())),
                    ] + ($job['target'] === 'media' ? ['mediaId' => (string) $job['media_id']] : ['nodeId' => (string) $d['id'], 'versionId' => (string) $job['file_version_id']]);
                });
            } catch (\Throwable $e) {
                if (is_string($linked) && is_file($linked)) {
                    @unlink($linked);
                }
                throw $e;
            }
        });
        if ($result === null) {
            throw ApiException::notFound('err.job_no_longer_valid_original_changed_or_deleted');
        }
        $this->log->info('Abspielversion gespeichert', ['device' => $device['id'], 'job' => $jobId, 'playback' => $result['id']]);
        return $result;
    }

    /**
     * Darf diese Agent-Sitzung das Original des Mediums laden? Nur mit einem gültigen, vergebenen Job auf genau dieses
     * Medium (Gerät aktiv, Einstellung an).
     */
    public function agentMayReadMedia(int $userId, string $sessionId, string $mediaId): bool
    {
        if (!Uuid::isValid($mediaId)) {
            return false;
        }
        $device = $this->devices->agentForSession($userId, $sessionId);
        if ($device === null || !self::enabled($device)) {
            return false;
        }
        return $this->db->value(
            'SELECT 1 FROM proxy_jobs j JOIN media m ON m.id = j.media_id AND m.user_id = j.user_id
             WHERE j.device_id = ? AND j.user_id = ? AND j.media_id = ? AND j.lease_until > now() AND m.trashed_at IS NULL',
            [$device['id'], $userId, strtolower($mediaId)],
        ) !== null;
    }

    /**
     * Job gehört dem Gerät und ist noch gültig, sonst 404. Ein ungültiger (Original geändert, gelöscht, schon erzeugt)
     * wird entfernt; ausgeschaltete Einstellung gibt ihn frei.
     *
     * @param array<string, mixed> $device
     */
    private function own(array $device, string $jobId): void
    {
        if ($this->db->value('SELECT 1 FROM proxy_jobs WHERE id = ? AND device_id = ?', [$jobId, $device['id']]) === null) {
            throw ApiException::notFound();
        }
        if (!self::enabled($device)) {
            $this->release($device, $jobId);
            throw ApiException::notFound('err.proxy_jobs_are_turned_off_for_this_device');
        }
        if ($this->details($this->db, $jobId) === null) {
            $this->db->exec('DELETE FROM proxy_jobs WHERE id = ?', [$jobId]);
            throw ApiException::notFound('err.job_no_longer_valid_original_changed_or_deleted');
        }
    }

    /**
     * Angaben eines noch gültigen Jobs (Original aktuell, nicht im Papierkorb, noch ohne erzeugte Version) oder null.
     *
     * @return array<string, mixed>|null
     */
    private function details(Database $db, string $jobId): ?array
    {
        $job = $db->one('SELECT id, target, file_version_id, media_id, user_id, lease_until FROM proxy_jobs WHERE id = ?', [$jobId]);
        if ($job === null) {
            return null;
        }
        if ($job['target'] === 'file') {
            $d = $db->one(
                "SELECT n.id, n.name, v.id AS version_id, v.size, fp.projection, fp.projection_params, fp.video_codec, fp.duration_ms
                 FROM file_versions v
                 JOIN file_nodes n ON n.id = v.node_id AND n.current_version_id = v.id
                 JOIN file_previews fp ON fp.blob_id = v.blob_id
                 WHERE v.id = ? AND n.owner_id = ? AND n.trashed_at IS NULL AND fp.projection IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM playback_versions p WHERE p.file_version_id = v.id)",
                [$job['file_version_id'], $job['user_id']],
            );
        } else {
            $d = $db->one(
                "SELECT m.id, NULL AS version_id, m.size, m.projection, m.projection_params, m.video_codec, m.duration_ms,
                        coalesce((SELECT s.original_filename FROM media_sources s WHERE s.media_id = m.id
                                  ORDER BY s.is_primary DESC, s.created_at LIMIT 1), m.id::text) AS name
                 FROM media m
                 WHERE m.id = ? AND m.user_id = ? AND m.trashed_at IS NULL AND m.projection IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM playback_versions p WHERE p.media_id = m.id)",
                [$job['media_id'], $job['user_id']],
            );
        }
        return $d === null ? null : $d + ['job_id' => (string) $job['id'], 'target' => (string) $job['target'], 'lease_until' => $job['lease_until']];
    }

    /**
     * Nächster Kandidat (neueste zuerst; Dateien und Medien gemeinsam nach Anlage). Inhalte, die ein anderes Gerät gerade
     * hält oder die schon MAX_FAILURES Mal fehlschlugen, fallen weg.
     *
     * @return array{target: string, version_id: ?string, media_id: ?string}|null
     */
    private function candidate(Database $db, int $userId, string $deviceId): ?array
    {
        $params = ['u' => $userId, 'd' => $deviceId, 'f' => self::MAX_FAILURES, 'w' => self::MAX_BROWSER_WIDTH];
        $file = $db->one(self::fileCandidateSql(), $params);
        $media = $db->one(self::mediaCandidateSql(), $params);
        if ($file === null && $media === null) {
            return null;
        }
        if ($media === null || ($file !== null && strtotime((string) $file['created_at']) >= strtotime((string) $media['created_at']))) {
            return ['target' => 'file', 'version_id' => (string) $file['version_id'], 'media_id' => null];
        }
        return ['target' => 'media', 'version_id' => null, 'media_id' => (string) $media['id']];
    }

    /** Braucht eine Abspielversion: zwei Videospuren, kein Browser-Codec oder zu breit (SQL, Tabellen-Alias $a). */
    private static function needsPlaybackSql(string $a): string
    {
        $codecs = "'" . implode("', '", self::BROWSER_CODECS) . "'";
        return "($a.projection_params->>'layout' = 'two_tracks'
                 OR ($a.video_codec IS NOT NULL AND lower($a.video_codec) NOT IN ($codecs))
                 OR $a.width > :w)";
    }

    /** Kandidat unter den Dateien (Index file_previews_projection_idx: nur Inhalte mit Projektion). */
    public static function fileCandidateSql(): string
    {
        return "SELECT v.id AS version_id, v.created_at
            FROM file_previews fp
            JOIN file_versions v ON v.blob_id = fp.blob_id
            JOIN file_nodes n ON n.id = v.node_id AND n.current_version_id = v.id
            WHERE fp.owner_id = :u AND fp.projection IS NOT NULL AND fp.state = 'done'
              AND fp.mime LIKE 'video/%' AND fp.file_ext <> 'lrv'
              AND n.owner_id = :u AND n.kind = 'file' AND n.trashed_at IS NULL AND n.lrv_node_id IS NULL
              AND " . self::needsPlaybackSql('fp') . "
              AND NOT EXISTS (SELECT 1 FROM playback_versions p WHERE p.file_version_id = v.id)
              AND NOT EXISTS (SELECT 1 FROM proxy_jobs j WHERE j.file_version_id = v.id
                              AND (j.failures >= :f OR (j.device_id IS NOT NULL AND j.device_id <> :d AND j.lease_until > now())))
            ORDER BY v.created_at DESC, v.id DESC LIMIT 1";
    }

    /** Kandidat unter den Medien (Index media_projection_video_idx); LRV-Proxys selbst und Originale mit Proxy fallen weg. */
    public static function mediaCandidateSql(): string
    {
        return "SELECT m.id, m.created_at
            FROM media m
            WHERE m.user_id = :u AND m.media_type = 'video' AND m.projection IS NOT NULL AND m.trashed_at IS NULL
              AND lower(coalesce(m.file_ext, '')) <> 'lrv'
              AND " . self::needsPlaybackSql('m') . "
              AND NOT EXISTS (SELECT 1 FROM media_links l WHERE l.media_id = m.id AND l.kind = 'proxy_of')
              AND NOT EXISTS (SELECT 1 FROM media_links l JOIN media p ON p.id = l.media_id
                              WHERE l.related_media_id = m.id AND l.kind = 'proxy_of' AND p.trashed_at IS NULL)
              AND NOT EXISTS (SELECT 1 FROM playback_versions p WHERE p.media_id = m.id)
              AND NOT EXISTS (SELECT 1 FROM proxy_jobs j WHERE j.media_id = m.id
                              AND (j.failures >= :f OR (j.device_id IS NOT NULL AND j.device_id <> :d AND j.lease_until > now())))
            ORDER BY m.created_at DESC, m.id DESC LIMIT 1";
    }

    /**
     * Job-Objekt der API.
     *
     * @param array<string, mixed> $d aus details()
     * @return array<string, mixed>
     */
    private static function present(array $d): array
    {
        return [
            'jobId' => $d['job_id'],
            'target' => $d['target'],
            'id' => (string) $d['id'],
            'versionId' => $d['version_id'] === null ? null : (string) $d['version_id'],
            'size' => (int) $d['size'],
            'name' => (string) $d['name'],
            'projection' => (string) $d['projection'],
            'projectionParams' => MediaPresenter::projectionParams($d['projection_params']),
            'videoCodec' => $d['video_codec'] === null ? null : (string) $d['video_codec'],
            'durationMs' => $d['duration_ms'] === null ? null : (int) $d['duration_ms'],
            'leaseUntil' => Time::iso($d['lease_until']),
        ];
    }

    /**
     * projectionParams der hochgeladenen Version prüfen (Bereiche wie PATCH /media/{id}) und vervollständigen.
     *
     * @return array<string, mixed>|null
     */
    private static function params(Input $in, ?string $projection): ?array
    {
        $p = $in->object('projectionParams', true);
        $current = [];
        foreach (['yawDeg', 'pitchDeg', 'rollDeg'] as $k) {
            $v = $p->float($k, -360.0, 360.0);
            if ($v !== null) {
                $current[$k] = $v;
            }
        }
        $fov = $p->float('fovDeg', 150.0, 240.0);
        if ($fov !== null) {
            $current['fovDeg'] = $fov;
        }
        $layout = $p->enum('layout', ['side_by_side', 'two_tracks']);
        if ($layout !== null) {
            $current['layout'] = $layout;
        }
        $stereo = $p->enum('stereo', ['top_bottom', 'left_right']);
        if ($stereo !== null) {
            $current['stereo'] = $stereo;
        }
        $camera = $p->string('camera', false, 64);
        if ($camera !== null) {
            $current['camera'] = $camera;
        }
        $in->merge('projectionParams', $p);
        if ($projection === null) {
            return null;
        }
        if ($projection === Projection::DUAL_FISHEYE && ($current['layout'] ?? 'side_by_side') !== 'side_by_side') {
            $in->addError('projectionParams.layout', 'err.playback_versions_are_side_by_side');
        }
        return Projection::manualParams($projection, $current, 'video');
    }

    /** Vergabe und Abschluss je Nutzer nacheinander (zwei PCs bekommen nie denselben Job). */
    private static function lockUser(Database $db, int $userId): void
    {
        $db->exec('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['polder-proxy-jobs', (string) $userId]);
    }
}
