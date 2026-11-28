<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcReader;
use Polder\Crypto\PackReader;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaTypes;
use Polder\Media\PreviewStore;
use Psr\Log\LoggerInterface;

/**
 * Wiederherstellung ohne Datenbank (bin/polder recover:scan): liest alle Dateien unter
 * <Box>/data aller eingetragenen Storage Boxen (bzw. nur einer, --box). LMC1-Köpfe enthalten die
 * Metadaten → users (gesperrt bis zur Freischaltung), blobs (mit der Box, auf der die Datei liegt),
 * media, media_sources. LMP1-Indizes → preview_packs/previews für vorhandene Medien. Vorhandene Zeilen
 * bleiben unverändert (mehrfach ausführbar). Weitere Boxen müssen vorher wieder eingetragen sein
 * (polder storage:register --conf=/etc/polder/storageboxes.d/box<N>.conf).
 */
final class RecoveryScanner
{
    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @param callable(string): void|null $progress
     * @param int|null $boxId nur diese Box (Standard: alle eingetragenen; alle müssen erreichbar sein)
     * @return array{files: int, originals: int, originals_existing: int, users_created: int, packs: int, packs_existing: int, previews: int, errors: list<string>, boxes: list<string>}
     * @throws StorageUnavailableException eine der Boxen ist nicht erreichbar
     */
    public function scan(bool $dryRun, ?callable $progress = null, ?int $boxId = null): array
    {
        $boxIds = $boxId !== null ? [$boxId] : $this->pool->ids();
        foreach ($boxIds as $id) {
            if (!$this->pool->isAvailable($id)) {
                throw new StorageUnavailableException('Storage Box ' . $this->pool->name($id) . ' nicht erreichbar');
            }
        }
        if (!$dryRun) {
            $this->pool->ensurePrimaryRow();
        }
        $report = ['files' => 0, 'originals' => 0, 'originals_existing' => 0, 'users_created' => 0, 'packs' => 0, 'packs_existing' => 0, 'previews' => 0, 'errors' => [], 'boxes' => []];
        $originals = [];
        $packs = [];
        foreach ($boxIds as $id) {
            $report['boxes'][] = $this->pool->name($id);
            foreach ($this->files($this->pool->box($id)) as $path) {
                $report['files']++;
                $magic = (string) @file_get_contents($path, false, null, 0, 4);
                if ($magic === 'LMC1') {
                    $originals[] = [$id, $path];
                } elseif ($magic === 'LMP1') {
                    $packs[] = [$id, $path];
                } else {
                    $report['errors'][] = $this->label($id, $path) . ': unbekanntes Format';
                }
            }
        }
        $userMap = [];
        $recoveredMedia = [];
        // Dry-Run: welche Medien es nach der Wiederherstellung gäbe (für die Paketauswertung)
        $virtualMedia = [];
        foreach ($originals as $i => [$id, $path]) {
            try {
                $this->recoverOriginal($id, $path, $dryRun, $userMap, $report, $recoveredMedia, $virtualMedia);
            } catch (\Throwable $e) {
                $report['errors'][] = $this->label($id, $path) . ': ' . $e->getMessage();
            }
            if ($progress !== null && ($i + 1) % 1000 === 0) {
                $progress(($i + 1) . ' Originale gelesen …');
            }
        }
        foreach ($packs as [$id, $path]) {
            try {
                $this->recoverPack($id, $path, $dryRun, $report, $virtualMedia);
            } catch (\Throwable $e) {
                $report['errors'][] = $this->label($id, $path) . ': ' . $e->getMessage();
            }
        }
        if (!$dryRun) {
            foreach ($recoveredMedia as $mediaId) {
                $this->jobs->enqueue('media', 'media.extract', ['media_id' => $mediaId], 'extract:' . $mediaId, 0, 140);
                $this->jobs->enqueue('media', 'preview.ensure', ['media_id' => $mediaId], 'ensure:' . $mediaId, 3600, 150);
            }
        }
        $this->log->info('Wiederherstellung', ['dry_run' => $dryRun] + array_diff_key($report, ['errors' => 1]) + ['errors' => count($report['errors'])]);
        return $report;
    }

    /** Dateiname für Fehlermeldungen; bei weiteren Boxen mit Box-Namen davor. */
    private function label(int $boxId, string $path): string
    {
        return ($boxId === StoragePool::PRIMARY ? '' : $this->pool->name($boxId) . '/') . basename($path);
    }

    /** Belegung auf der Box: Datei bzw. Kopfdatei + alle Segmente (geteilte Ablage). */
    private static function encSize(LmcReader $reader, string $path): int
    {
        $size = (int) filesize($path);
        $exp = $reader->segmentExp();
        if ($exp !== null) {
            $count = \Polder\Crypto\LmcFormat::segmentCount($reader->plainSize(), $reader->chunkSize(), $exp);
            for ($k = 0; $k < $count; $k++) {
                $size += \Polder\Crypto\LmcFormat::segmentSize($reader->plainSize(), $reader->chunkSize(), $exp, $k);
            }
        }
        return $size;
    }

    /**
     * Blob- bzw. Kopfdateien (32 Hex-Zeichen); Segmentdateien (<id>.s<k>) gehören zu ihrer Kopfdatei.
     *
     * @return \Generator<int, string>
     */
    private function files(StorageBox $box): \Generator
    {
        $root = $box->root() . '/data';
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!preg_match('#/[0-9a-f]{2}$#', $dir)) {
                continue;
            }
            foreach (scandir($dir) ?: [] as $name) {
                if (preg_match('/^[0-9a-f]{32}$/', $name)) {
                    yield $dir . '/' . $name;
                }
            }
        }
    }

    /**
     * @param array<string, int|null> $userMap
     * @param array<string, mixed> $report
     * @param list<string> $recovered
     * @param array<string, array{user_id: int|null, period: string}> $virtual
     */
    private function recoverOriginal(int $boxId, string $path, bool $dryRun, array &$userMap, array &$report, array &$recovered, array &$virtual): void
    {
        $reader = new LmcReader($path, $this->keys);
        $blobId = $reader->fileId();
        $key = StorageBox::keyFor($blobId);
        if ('data/' . basename(dirname($path)) . '/' . basename($path) !== $key) {
            throw new \RuntimeException('Dateiname passt nicht zur Datei-ID im Kopf');
        }
        if ($reader->segmentExp() !== null) {
            // Geteilte Ablage (Direktmodus): nur vollständige Dateien übernehmen (alle Segmente da, Längen stimmen)
            $reader->verifyLayout();
        }
        $meta = $reader->meta();
        if (in_array($meta['kind'] ?? null, ['file', 'file_preview', 'playback'], true)) {
            // Datei-Blob (Bereich „Dateien“): Kopf enthält Eigentümer, Name, Ordnerpfad, SHA-256 – die
            // Wiederherstellung von Dateien ohne Datenbank ist noch nicht umgesetzt, kein Medium anlegen.
            // Vorschauen von Dateien und 360°-Abspielversionen lassen sich jederzeit neu erzeugen.
            return;
        }
        $mediaId = (string) ($meta['media_id'] ?? '');
        $user = is_array($meta['user'] ?? null) ? $meta['user'] : [];
        $sub = (string) ($user['google_sub'] ?? '');
        if (!Uuid::isValid($mediaId) || $sub === '' || !is_string($meta['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $meta['sha256'])) {
            throw new \RuntimeException('Metadaten unvollständig');
        }
        $period = MediaTypes::period((string) ($meta['taken_at'] ?? 'now'), isset($meta['taken_at_offset_min']) ? (int) $meta['taken_at_offset_min'] : null);

        if ($this->db->value('SELECT 1 FROM blobs WHERE id = ?', [$blobId]) !== null
            || $this->db->value('SELECT 1 FROM media WHERE id = ?', [$mediaId]) !== null) {
            $report['originals_existing']++;
            $uid = $this->db->value('SELECT user_id FROM media WHERE id = ?', [$mediaId]);
            $virtual[$mediaId] = ['user_id' => $uid === null ? null : (int) $uid, 'period' => $period];
            return;
        }

        if (!array_key_exists($sub, $userMap)) {
            $existing = $this->db->value('SELECT id FROM users WHERE google_sub = ?', [$sub]);
            if ($existing !== null) {
                $userMap[$sub] = (int) $existing;
            } elseif ($dryRun) {
                $userMap[$sub] = null;
                $report['users_created']++;
            } else {
                $userMap[$sub] = (int) $this->db->value(
                    "INSERT INTO users (google_sub, email, status) VALUES (?, ?, 'blocked') RETURNING id",
                    [$sub, (string) ($user['email'] ?? 'unbekannt')],
                );
                $report['users_created']++;
                $this->db->exec("INSERT INTO audit_log (user_id, event, details) VALUES (?, 'account_recovered', '{}'::jsonb)", [$userMap[$sub]]);
            }
        }
        $userId = $userMap[$sub];
        $virtual[$mediaId] = ['user_id' => $userId, 'period' => $period];
        $report['originals']++;
        if ($dryRun || $userId === null) {
            return;
        }

        $sha = (string) hex2bin($meta['sha256']);
        if ($this->db->value('SELECT 1 FROM media WHERE user_id = ? AND sha256 = ?', [$userId, Database::bytes($sha)]) !== null) {
            $report['originals']--;
            $report['originals_existing']++;
            return;
        }
        $sources = array_values(array_filter((array) ($meta['sources'] ?? []), 'is_array'));
        $primary = null;
        foreach ($sources as $s) {
            if (!empty($s['is_primary'])) {
                $primary = $s;
                break;
            }
        }
        $primary ??= $sources[0] ?? [];
        $ext = MediaTypes::ext((string) ($primary['original_filename'] ?? ''));
        $this->db->transaction(function (Database $db) use ($boxId, $blobId, $key, $userId, $reader, $path, $mediaId, $sha, $meta, $ext, $sources): void {
            $db->exec(
                "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, size_enc, kek_version, state, stored_at, verified_at, segment_exp)
                 VALUES (?, ?, ?, ?, 'original', ?, ?, ?, 'verified', now(), now(), ?)",
                [$blobId, $userId, $boxId, $key, $reader->plainSize(), self::encSize($reader, $path), $reader->kekVersion(), $reader->segmentExp()],
            );
            $type = in_array($meta['media_type'] ?? null, ['image', 'video'], true) ? $meta['media_type'] : (MediaTypes::typeForExt($ext) ?? 'image');
            // Herkunft des Datums aus dem Kopf (ältere Köpfe ohne Angabe: „mediastore“ = verlässlich, damit
            // media.extract das gesicherte Datum nicht wie eine unsichere Angabe überschreibt)
            $source = in_array($meta['taken_at_source'] ?? null, ['exif', 'json', 'mediastore', 'file', 'upload'], true)
                ? (string) $meta['taken_at_source'] : 'mediastore';
            $db->exec(
                'INSERT INTO media (id, user_id, original_blob_id, sha256, media_type, mime, is_raw, file_ext, size, taken_at,
                    taken_at_offset_min, taken_at_source, latitude, longitude, description, is_favorite, archived_at, trashed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz, ?::timestamptz)',
                [
                    $mediaId, $userId, $blobId, Database::bytes($sha), $type,
                    (string) ($meta['mime'] ?? MediaTypes::mimeForExt($ext)), (bool) ($meta['is_raw'] ?? MediaTypes::isRaw($ext)),
                    $ext !== '' ? $ext : null, (int) ($meta['size'] ?? $reader->plainSize()),
                    (string) ($meta['taken_at'] ?? gmdate('c')),
                    isset($meta['taken_at_offset_min']) ? (int) $meta['taken_at_offset_min'] : null,
                    $source,
                    is_numeric($meta['latitude'] ?? null) ? (float) $meta['latitude'] : null,
                    is_numeric($meta['longitude'] ?? null) ? (float) $meta['longitude'] : null,
                    is_string($meta['description'] ?? null) ? $meta['description'] : null,
                    (bool) ($meta['is_favorite'] ?? false),
                    is_string($meta['archived_at'] ?? null) ? $meta['archived_at'] : null,
                    is_string($meta['trashed_at'] ?? null) ? $meta['trashed_at'] : null,
                ],
            );
            $hasPrimary = false;
            foreach ($sources as $s) {
                $isPrimary = !$hasPrimary && !empty($s['is_primary']);
                $hasPrimary = $hasPrimary || $isPrimary;
                $db->exec(
                    'INSERT INTO media_sources (media_id, user_id, origin, device_name, relative_path, bucket_display_name,
                        owner_package_name, original_filename, mediastore_date_added, mediastore_date_modified,
                        takeout_path, takeout_album, takeout_device_folder, is_primary)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
                    [
                        $mediaId, $userId, in_array($s['origin'] ?? null, ['device', 'google_takeout'], true) ? $s['origin'] : 'device',
                        $s['device_name'] ?? null, $s['relative_path'] ?? null, $s['bucket_display_name'] ?? null,
                        $s['owner_package_name'] ?? null, (string) ($s['original_filename'] ?? ($mediaId . ($ext !== '' ? ".$ext" : ''))),
                        is_numeric($s['mediastore_date_added'] ?? null) ? (int) $s['mediastore_date_added'] : null,
                        is_numeric($s['mediastore_date_modified'] ?? null) ? (int) $s['mediastore_date_modified'] : null,
                        $s['takeout_path'] ?? null, $s['takeout_album'] ?? null, $s['takeout_device_folder'] ?? null, $isPrimary,
                    ],
                );
            }
        });
        $recovered[] = $mediaId;
    }

    /**
     * @param array<string, mixed> $report
     * @param array<string, array{user_id: int|null, period: string}> $virtual
     */
    private function recoverPack(int $boxId, string $path, bool $dryRun, array &$report, array $virtual): void
    {
        $reader = new PackReader($path, $this->keys);
        $packId = $reader->packId();
        $key = StorageBox::keyFor($packId);
        if ($this->db->value('SELECT 1 FROM blobs WHERE id = ?', [$packId]) !== null) {
            $report['packs_existing']++;
            return;
        }
        $index = $reader->index();
        $entries = [];
        $userId = null;
        $period = null;
        $variant = null;
        foreach ($index as $e) {
            $info = $virtual[$e['m']] ?? null;
            if ($info === null && !$dryRun) {
                $row = $this->db->one('SELECT user_id, taken_at, taken_at_offset_min FROM media WHERE id = ?', [$e['m']]);
                if ($row !== null) {
                    $info = ['user_id' => (int) $row['user_id'], 'period' => MediaTypes::period((string) $row['taken_at'], $row['taken_at_offset_min'] === null ? null : (int) $row['taken_at_offset_min'])];
                }
            }
            if ($info === null) {
                continue; // Medium gibt es nicht (mehr)
            }
            $userId ??= $info['user_id'];
            $period ??= $info['period'];
            $variant ??= $e['v'];
            if ($info['user_id'] !== $userId || $e['v'] !== $variant) {
                continue;
            }
            $entries[] = $e;
        }
        if ($entries === [] || $variant === null || $period === null) {
            return;
        }
        $report['packs']++;
        $report['previews'] += count($entries);
        if ($dryRun || $userId === null) {
            return;
        }
        // Einträge VOR der Transaktion lesen (SMB): eine lange offene Transaktion hielte den Änderungs-Feed an
        $data = [];
        foreach ($entries as $e) {
            $entry = $reader->entry($e['i'], $e['o'], $e['l']);
            $dims = @getimagesizefromstring($entry['data']);
            $data[] = [
                'format' => PreviewStore::detectFormat($entry['data']) ?? 'webp',
                'size' => strlen($entry['data']),
                'width' => is_array($dims) ? (int) $dims[0] : null,
                'height' => is_array($dims) ? (int) $dims[1] : null,
            ];
        }
        $size = (int) filesize($path);
        $kek = \Polder\Crypto\PackFormat::kekVersion($path);
        $this->db->transaction(function (Database $db) use ($boxId, $packId, $key, $userId, $period, $variant, $size, $kek, $index, $entries, $data, &$report): void {
            $db->exec(
                "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, size_enc, kek_version, state, stored_at, verified_at)
                 VALUES (?, ?, ?, ?, 'pack', ?, ?, ?, 'verified', now(), now())",
                [$packId, $userId, $boxId, $key, $size, $size, $kek],
            );
            $db->exec('SELECT pg_advisory_xact_lock(hashtext(?))', ["pack:$userId:$period:$variant"]);
            $segment = (int) $db->value(
                'SELECT coalesce(max(segment), 0) + 1 FROM preview_packs WHERE user_id = ? AND period = ? AND variant = ?',
                [$userId, $period, $variant],
            );
            $db->exec(
                'INSERT INTO preview_packs (id, user_id, period, variant, segment, blob_id, entry_count, size_plain)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$packId, $userId, $period, $variant, $segment, $packId, count($index), $size],
            );
            $inserted = 0;
            foreach ($entries as $k => $e) {
                $d = $data[$k];
                $inserted += $db->exec(
                    "INSERT INTO previews (media_id, variant, user_id, period, pack_id, pack_index, pack_offset, pack_length,
                        size, width, height, format, generated_by)
                     SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'server' WHERE EXISTS (SELECT 1 FROM media WHERE id = ? AND user_id = ?)
                     ON CONFLICT (media_id, variant) DO NOTHING",
                    [
                        $e['m'], $variant, $userId, $period, $packId, $e['i'], $e['o'], $e['l'], $d['size'],
                        $d['width'], $d['height'], $d['format'],
                        $e['m'], $userId,
                    ],
                );
            }
            $report['previews'] += $inserted - count($entries);
        });
    }
}
