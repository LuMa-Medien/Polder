<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\Time;
use Polder\Playback\PlaybackVersions;

/**
 * Media-Objekt der API (docs/API.md). Zugehörige Daten (Herkunft, Alben, Personen,
 * Verknüpfungen, Vorschauen) werden je Seite gesammelt geladen – keine N+1-Abfragen.
 */
final class MediaPresenter
{
    private readonly int $retentionDays;

    public function __construct(private readonly Database $db, Config $config, private readonly PlaybackVersions $playbacks)
    {
        $this->retentionDays = $config->int('TRASH_RETENTION_DAYS', 30);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentOne(int $userId, array $row): array
    {
        return $this->presentMany($userId, [$row])[0];
    }

    /**
     * @param list<array<string, mixed>> $rows Zeilen aus MediaRepository (mit sha_hex, blob_state)
     * @return list<array<string, mixed>>
     */
    public function presentMany(int $userId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn (array $r): string => (string) $r['id'], $rows);
        $idArr = Sql::uuidArray($ids);

        $sources = [];
        foreach ($this->db->all(
            'SELECT id, media_id, origin, device_name, relative_path, bucket_display_name, owner_package_name,
                    original_filename, takeout_path, takeout_album, takeout_device_folder, is_primary, created_at
             FROM media_sources WHERE user_id = ? AND media_id = ANY(?::uuid[])
             ORDER BY is_primary DESC, created_at, id',
            [$userId, $idArr],
        ) as $s) {
            $sources[(string) $s['media_id']][] = [
                'id' => (string) $s['id'],
                'origin' => (string) $s['origin'],
                'deviceName' => $s['device_name'],
                'relativePath' => $s['relative_path'],
                'bucketDisplayName' => $s['bucket_display_name'],
                'ownerPackageName' => $s['owner_package_name'],
                'originalFilename' => (string) $s['original_filename'],
                'takeoutPath' => $s['takeout_path'],
                'takeoutAlbum' => $s['takeout_album'],
                'takeoutDeviceFolder' => $s['takeout_device_folder'],
                'isPrimary' => (bool) $s['is_primary'],
                'createdAt' => Time::iso($s['created_at']),
            ];
        }

        $albums = [];
        foreach ($this->db->all(
            'SELECT ai.media_id, ai.album_id FROM album_items ai JOIN albums a ON a.id = ai.album_id
             WHERE a.user_id = ? AND ai.media_id = ANY(?::uuid[]) ORDER BY a.title, a.id',
            [$userId, $idArr],
        ) as $a) {
            $albums[(string) $a['media_id']][] = (string) $a['album_id'];
        }

        $people = [];
        foreach ($this->db->all(
            'SELECT mp.media_id, mp.person_id FROM media_people mp JOIN people p ON p.id = mp.person_id
             WHERE p.user_id = ? AND mp.media_id = ANY(?::uuid[]) ORDER BY p.name, p.id',
            [$userId, $idArr],
        ) as $p) {
            $people[(string) $p['media_id']][] = (string) $p['person_id'];
        }

        $links = [];
        foreach ($this->db->all(
            // zwei Indexzugriffe statt OR (sonst Seq Scan über alle Verknüpfungen)
            'SELECT l.media_id, l.related_media_id, l.kind, m.trashed_at IS NOT NULL AS from_trashed
             FROM media_links l JOIN media m ON m.id = l.media_id
             WHERE m.user_id = ? AND l.media_id = ANY(?::uuid[])
             UNION
             SELECT l.media_id, l.related_media_id, l.kind, m.trashed_at IS NOT NULL AS from_trashed
             FROM media_links l JOIN media m ON m.id = l.media_id
             WHERE m.user_id = ? AND l.related_media_id = ANY(?::uuid[])
             ORDER BY 3, 1, 2',
            [$userId, $idArr, $userId, $idArr],
        ) as $l) {
            $from = (string) $l['media_id'];
            $to = (string) $l['related_media_id'];
            $kind = (string) $l['kind'];
            $links[$from][] = ['kind' => $kind, 'mediaId' => $to, 'direction' => 'out'];
            if ($kind === 'edited_from' && $l['from_trashed']) {
                // Bearbeitete Version im Papierkorb: das Original ist nicht mehr durch sie vertreten und wird wieder
                // gezeigt (Clients blenden Medien mit eingehendem edited_from aus). Archiviert vertritt sie es weiter.
                continue;
            }
            $links[$to][] = ['kind' => $kind, 'mediaId' => $from, 'direction' => 'in'];
        }

        $previews = [];
        foreach ($this->db->all(
            'SELECT media_id, variant FROM previews WHERE user_id = ? AND media_id = ANY(?::uuid[])',
            [$userId, $idArr],
        ) as $p) {
            $previews[(string) $p['media_id']][(string) $p['variant']] = true;
        }

        // Leichte Streaming-Quellen (Proxy-Video der Kamera, proxy_of) der Videos dieser Seite
        $playback = [];
        $videoIds = array_values(array_map(fn (array $r): string => (string) $r['id'], array_filter($rows, fn (array $r): bool => $r['media_type'] === 'video')));
        if ($videoIds !== []) {
            foreach ($this->db->all(
                "SELECT l.related_media_id AS original_id, p.id, p.mime, p.size, p.width, p.height, p.video_codec, p.projection, p.projection_params
                 FROM media_links l JOIN media p ON p.id = l.media_id
                 WHERE l.kind = 'proxy_of' AND p.user_id = ? AND p.trashed_at IS NULL AND l.related_media_id = ANY(?::uuid[])
                 ORDER BY p.width DESC NULLS LAST, p.id",
                [$userId, Sql::uuidArray($videoIds)],
            ) as $p) {
                $playback[(string) $p['original_id']][] = [
                    'source' => 'proxy',
                    'mediaId' => (string) $p['id'],
                    'mimeType' => (string) $p['mime'],
                    'size' => (int) $p['size'],
                    'width' => self::intOrNull($p['width']),
                    'height' => self::intOrNull($p['height']),
                    'videoCodec' => $p['video_codec'],
                    'projection' => $p['projection'],
                    'projectionParams' => self::projectionParams($p['projection_params']),
                ];
            }
            // vom PC erzeugte Abspielversionen (source generated) nach den Proxy-Videos der Kamera
            foreach ($this->playbacks->forMedia($userId, $videoIds) as $mediaId => $entries) {
                $playback[$mediaId] = array_merge($playback[$mediaId] ?? [], $entries);
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $id = (string) $r['id'];
            $out[] = $this->presentRow($r, $sources[$id] ?? [], $albums[$id] ?? [], $people[$id] ?? [], $links[$id] ?? [], $previews[$id] ?? [])
                + ['playback' => $playback[$id] ?? []];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $r
     * @param list<array<string, mixed>> $sources
     * @param list<string> $albumIds
     * @param list<string> $personIds
     * @param list<array<string, string>> $links
     * @param array<string, bool> $previews
     * @return array<string, mixed>
     */
    private function presentRow(array $r, array $sources, array $albumIds, array $personIds, array $links, array $previews): array
    {
        $trashedAt = Time::iso($r['trashed_at']);
        $purgeAt = null;
        if ($r['trashed_at'] !== null) {
            $purgeAt = Time::iso((new \DateTimeImmutable((string) $r['trashed_at']))->modify("+{$this->retentionDays} days")->format(DATE_ATOM));
        }
        return [
            'id' => (string) $r['id'],
            'sha256' => (string) $r['sha_hex'],
            'mediaType' => (string) $r['media_type'],
            'mimeType' => (string) $r['mime'],
            'isRaw' => (bool) $r['is_raw'],
            'fileExt' => $r['file_ext'],
            'size' => (int) $r['size'],
            'width' => self::intOrNull($r['width']),
            'height' => self::intOrNull($r['height']),
            'durationMs' => self::intOrNull($r['duration_ms']),
            'takenAt' => Time::iso($r['taken_at']),
            'takenAtOffsetMin' => self::intOrNull($r['taken_at_offset_min']),
            'takenAtSource' => (string) $r['taken_at_source'],
            'latitude' => self::floatOrNull($r['latitude']),
            'longitude' => self::floatOrNull($r['longitude']),
            'altitude' => self::floatOrNull($r['altitude']),
            'description' => $r['description'],
            'isFavorite' => (bool) $r['is_favorite'],
            'archivedAt' => Time::iso($r['archived_at']),
            'trashedAt' => $trashedAt,
            'purgeAt' => $purgeAt,
            'backupState' => self::backupState((string) ($r['blob_state'] ?? '')),
            'previews' => ['thumb' => $previews['thumb'] ?? false, 'large' => $previews['large'] ?? false],
            'projection' => $r['projection'] ?? null,
            'projectionSource' => $r['projection_source'] ?? null,
            'projectionParams' => self::projectionParams($r['projection_params'] ?? null),
            'videoCodec' => $r['video_codec'] ?? null,
            'sources' => $sources,
            'albumIds' => $albumIds,
            'personIds' => $personIds,
            'links' => $links,
            'createdAt' => Time::iso($r['created_at']),
            'updatedAt' => Time::iso($r['updated_at']),
        ];
    }

    /**
     * blobs.state → backupState: spooled → pending, stored → stored, verified → verified,
     * failed → failed (gesicherte Kopie defekt; die App lädt die Datei erneut hoch, falls sie sie hat).
     */
    public static function backupState(string $blobState): string
    {
        return match ($blobState) {
            'verified' => 'verified',
            'stored' => 'stored',
            'failed' => 'failed',
            default => 'pending',
        };
    }

    /**
     * projection_params (jsonb) für die API: ohne die Roh-Kalibrierung der Kamera (bleibt serverseitig).
     *
     * @return array<string, mixed>|null
     */
    public static function projectionParams(mixed $json): ?array
    {
        $p = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($p)) {
            return null;
        }
        unset($p['calibration']);
        return $p;
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function floatOrNull(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
