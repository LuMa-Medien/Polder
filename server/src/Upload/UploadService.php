<?php

declare(strict_types=1);

namespace Polder\Upload;

use Polder\I18n\Translator;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\ApiException;
use Polder\Media\IngestService;
use Polder\Notify\Notifier;
use Polder\Storage\DirectBlob;
use Polder\Storage\DirectBusyException;
use Polder\Storage\DirectStore;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;

/**
 * Fortsetzbare Uploads (tus-ähnlich): anlegen, Stücke anhängen, abschließen.
 * Daten landen in spool/uploads/<id>.part und werden mit fsync gesichert.
 *
 * Direktmodus (sehr große Dateien, DirectStore): spool/uploads/<id>.part hält nur den Rest seit dem letzten fertigen
 * Segment (höchstens ein Segment, Standard 64 MiB). Ist ein Segment voll bzw. die Datei zu Ende, wird es verschlüsselt
 * auf die Storage Box geschrieben und erst danach – zusammen mit dem SHA-256-Zwischenstand – in der Datenbank
 * bestätigt. Box weg → 503 storage_unavailable mit Retry-After und dem bestätigten Offset; der Client setzt fort.
 */
final class UploadService
{
    public const CHUNK_SIZE = 8_388_608;
    public const MAX_PATCH = 16_777_216;
    public const TTL_DAYS = 7;
    private const READ_BLOCK = 1_048_576;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly IngestService $ingest,
        private readonly LoggerInterface $log,
        private readonly StoragePool $pool,
        private readonly Notifier $notifier,
        private readonly DirectStore $direct,
    ) {
    }

    /**
     * Offenen Upload anlegen oder fortsetzen.
     *
     * @return array<string, mixed> Upload-Zeile
     */
    public function open(int $userId, string $sessionId, UploadRequest $req): array
    {
        return $this->openUpload($userId, $sessionId, $req->sha256Hex, $req->size, $req->toMetadata(), null);
    }

    /**
     * Offenen Datei-Upload (Dateien, POST /files/uploads) anlegen oder fortsetzen. $target beschreibt das
     * Ziel (Ordner, Name, Konfliktregel …); $target['key'] trennt offene Uploads desselben Inhalts in
     * verschiedene Ziele. Abschluss über finish() (FileService::completeUpload).
     *
     * @param array<string, mixed> $target
     * @return array<string, mixed> Upload-Zeile
     */
    public function openFile(int $userId, string $sessionId, string $sha256Hex, int $size, array $target): array
    {
        if (!is_string($target['key'] ?? null) || $target['key'] === '') {
            throw new \InvalidArgumentException('Upload-Ziel ohne Schlüssel');
        }
        return $this->openUpload($userId, $sessionId, $sha256Hex, $size, [], $target);
    }

    /**
     * Offenen Upload über einen Workspace-Link (POST /public/workspace/uploads) anlegen oder fortsetzen. Gehört dem
     * Eigentümer des Workspace (Speicher, Kontingent), ist aber an den Link gebunden: nur über ihn erreichbar
     * (get/append/finish mit $linkId), nie über /uploads/{id}. Ohne Sitzung des Eigentümers.
     *
     * @param array<string, mixed> $target
     * @return array<string, mixed> Upload-Zeile
     */
    public function openWorkspace(int $ownerId, string $linkId, string $sha256Hex, int $size, array $target): array
    {
        if (!is_string($target['key'] ?? null) || !str_starts_with($target['key'], 'ws:' . $linkId . ':')) {
            throw new \InvalidArgumentException('Upload-Ziel ohne Schlüssel des Links');
        }
        return $this->openUpload($ownerId, null, $sha256Hex, $size, [], $target, $linkId);
    }

    /**
     * Offenen Upload einer vom PC erzeugten Abspielversion (POST /devices/self/proxy-jobs/{jobId}/upload) anlegen oder
     * fortsetzen. $target['key'] = „proxy:<jobId>“; Abschluss über finish() (Polder\Playback\ProxyJobs::completeUpload).
     *
     * @param array<string, mixed> $target
     * @return array<string, mixed> Upload-Zeile
     */
    public function openPlayback(int $userId, string $sessionId, string $sha256Hex, int $size, array $target): array
    {
        if (!is_string($target['key'] ?? null) || !str_starts_with($target['key'], 'proxy:')) {
            throw new \InvalidArgumentException('Upload-Ziel ohne Schlüssel des Proxy-Jobs');
        }
        return $this->openUpload($userId, $sessionId, $sha256Hex, $size, [], $target, null, 'playback');
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, mixed>|null $target null = Medien-Upload
     * @param string|null $linkId Workspace-Link (Art „workspace“)
     * @param string|null $kind Art abweichend von media/file/workspace (playback)
     * @return array<string, mixed>
     */
    private function openUpload(int $userId, ?string $sessionId, string $sha256Hex, int $size, array $metadata, ?array $target, ?string $linkId = null, ?string $kind = null): array
    {
        $shaBin = (string) hex2bin($sha256Hex);
        $kind ??= $target === null ? 'media' : ($linkId === null ? 'file' : 'workspace');
        $key = $target === null ? null : (string) $target['key'];
        $existing = $this->db->one(
            "SELECT * FROM uploads WHERE user_id = ? AND sha256 = ? AND state = 'open' AND kind = ?
               AND (target->>'key') IS NOT DISTINCT FROM ?",
            [$userId, Database::bytes($shaBin), $kind, $key],
        );
        if ($existing !== null) {
            $expired = strtotime((string) $existing['expires_at']) < time();
            if (!$expired && (int) $existing['size'] === $size) {
                return $this->db->one(
                    "UPDATE uploads SET metadata = ?::jsonb, target = ?::jsonb, session_id = ?, updated_at = now(),
                            expires_at = now() + make_interval(days => ?)
                     WHERE id = ? AND user_id = ? RETURNING *",
                    [$metadata, $target, $sessionId, self::TTL_DAYS, $existing['id'], $userId],
                ) ?? throw ApiException::notFound();
            }
            // Abgelaufen oder andere Größe: alten Upload verwerfen und neu beginnen
            $this->discard($existing);
        }
        $direct = $this->direct->wants($size);
        if ($direct) {
            // Direktmodus: im Spool liegt höchstens ein Segment (+ ein Stück) – nur dafür muss Platz sein
            if (!$this->spool->acceptsUploads($this->direct->spoolBudget())) {
                throw self::insufficientStorage();
            }
        } else {
            // Platz für diesen Upload UND die ausstehenden Reste offener Uploads, an denen gerade gearbeitet wird
            // (seit einem Tag ruhende Uploads reservieren nichts – sonst blockieren angekündigte 100 GiB alle anderen;
            // Direkt-Uploads belegen den Spool nicht)
            $pending = (int) $this->db->value(
                "SELECT coalesce(sum(greatest(size - received, 0)), 0) FROM uploads u
                 WHERE state = 'open' AND expires_at > now() AND updated_at > now() - interval '1 day'
                   AND NOT EXISTS (SELECT 1 FROM direct_uploads d WHERE d.upload_id = u.id)",
            );
            if (!$this->spool->acceptsUploads($size + $pending)) {
                throw self::insufficientStorage();
            }
        }
        $this->assertPoolHasRoom($size);
        $id = Uuid::v4();
        $path = $this->spool->path('uploads', $id . '.part');
        if (@file_put_contents($path, '') === false) {
            throw new \RuntimeException('Upload-Datei kann nicht angelegt werden');
        }
        try {
            // ON CONFLICT ohne Ziel: greift für Medien (uploads_open_idx) und Dateien (uploads_open_file_idx)
            $row = $this->db->one(
                "INSERT INTO uploads (id, user_id, session_id, sha256, size, spool_path, metadata, kind, target, workspace_link_id, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, now() + make_interval(days => ?))
                 ON CONFLICT DO NOTHING
                 RETURNING *",
                [$id, $userId, $sessionId, Database::bytes($shaBin), $size, $path, $metadata, $kind, $target, $linkId, self::TTL_DAYS],
            );
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        if ($row === null) {
            // Paralleler Aufruf mit gleichem Hash (und Ziel) war schneller
            @unlink($path);
            $row = $this->db->one(
                "SELECT * FROM uploads WHERE user_id = ? AND sha256 = ? AND state = 'open' AND kind = ?
                   AND (target->>'key') IS NOT DISTINCT FROM ?",
                [$userId, Database::bytes($shaBin), $kind, $key],
            ) ?? throw ApiException::conflict('err.upload_is_being_created_right_now');
            return $row;
        }
        if ($direct) {
            try {
                // Box wählen greift auf Mounts zu: nur mit einem Schreib-Platz (hängende Box bindet nicht alle FPM-Prozesse)
                $this->direct->withWriterSlot(fn (): array => $this->direct->begin($userId, $size, (string) $row['id']));
            } catch (\Polder\Storage\StorageException $e) {
                // Ohne gesunde Box mit Platz (bzw. ohne freien Schreib-Platz) kein Direkt-Upload: nichts anlegen, später erneut
                $this->discard($row);
                $this->log->warning('Direkt-Upload nicht begonnen: Storage Box nicht verfügbar', ['user' => $userId, 'size' => $size, 'error' => $e->getMessage()]);
                throw self::storageUnavailable(0, $e);
            } catch (\Throwable $e) {
                $this->discard($row);
                throw $e;
            }
        }
        $this->log->info('Upload angelegt', ['user' => $userId, 'upload' => $row['id'], 'size' => $size, 'kind' => $kind, 'direct' => $direct]);
        return $row;
    }

    /**
     * 503 storage_unavailable mit dem bestätigten Stand (Direktmodus: Box beim Schreiben eines Segments weg bzw. laut
     * Watchdog nicht gesund – Retry-After 60; alle Schreib-Plätze belegt – Retry-After 15).
     */
    private static function storageUnavailable(int $offset, ?\Throwable $why = null): ApiException
    {
        return new ApiException(
            503,
            'storage_unavailable',
            'Storage Box gerade nicht erreichbar, später fortsetzen',
            ['offset' => $offset],
            ['Retry-After' => $why instanceof DirectBusyException ? '15' : '60'],
        );
    }

    /**
     * @param string|null $linkId null = eigene Uploads (ohne Workspace-Uploads), sonst nur Uploads dieses Workspace-Links
     * @return array<string, mixed> offener, nicht abgelaufener Upload des Nutzers
     */
    public function get(int $userId, string $uploadId, ?string $linkId = null): array
    {
        $row = $this->db->one(
            "SELECT * FROM uploads WHERE id = ? AND user_id = ? AND state = 'open' AND expires_at > now()
               AND workspace_link_id IS NOT DISTINCT FROM ?::uuid",
            [$uploadId, $userId, $linkId],
        );
        return $row ?? throw ApiException::notFound();
    }

    /**
     * Stück anhängen. Liefert den neuen Offset.
     */
    public function append(int $userId, string $uploadId, int $offset, StreamInterface $body, ?int $contentLength, ?string $linkId = null): int
    {
        $upload = $this->get($userId, $uploadId, $linkId);
        $size = (int) $upload['size'];
        if ($contentLength !== null && ($contentLength > self::MAX_PATCH || $offset + $contentLength > $size)) {
            throw ApiException::payloadTooLarge('err.chunk_too_large_or_beyond_the_announced_size');
        }
        // Auch laufende Uploads dürfen den Spool nicht volllaufen lassen
        $incoming = $contentLength ?? min(self::MAX_PATCH, max(0, $size - (int) $upload['received']));
        if (!$this->spool->acceptsUploads($incoming)) {
            throw self::insufficientStorage();
        }
        $direct = $this->direct->forUpload((string) $upload['id']);
        return $this->withLock($upload, function ($fh) use ($upload, $offset, $body, $size, $userId, $direct): int {
            if ($direct !== null) {
                return $this->appendDirect($upload, $direct, $fh, $offset, $body, $userId);
            }
            $received = $this->reconcile($upload, $fh);
            if ($offset !== $received) {
                throw new ApiException(409, 'offset_mismatch', 'err.upload_offset_does_not_match', ['offset' => $received]);
            }
            $limit = min(self::MAX_PATCH, $size - $received);
            // SHA-256 laufend mitrechnen (Zwischenstand je Upload), damit „complete“ die Datei nicht erneut lesen muss
            $hash = $received === 0 ? hash_init('sha256') : $this->loadHash($upload['id']);
            fseek($fh, $received);
            $written = 0;
            try {
                while (!$body->eof()) {
                    $data = $body->read(self::READ_BLOCK);
                    if ($data === '') {
                        break;
                    }
                    if ($written + strlen($data) > $limit) {
                        throw ApiException::payloadTooLarge($written + strlen($data) > self::MAX_PATCH
                            ? 'Stück größer als 16 MiB' : 'Daten über die angekündigte Größe hinaus');
                    }
                    if ($hash !== null) {
                        hash_update($hash, $data);
                    }
                    $off = 0;
                    $len = strlen($data);
                    while ($off < $len) {
                        $n = fwrite($fh, $off === 0 ? $data : substr($data, $off));
                        if ($n === false || $n === 0) {
                            throw new \RuntimeException('Schreiben in den Spool fehlgeschlagen');
                        }
                        $off += $n;
                    }
                    $written += $len;
                }
                if (!fflush($fh) || !fsync($fh)) {
                    throw new \RuntimeException('fsync im Spool fehlgeschlagen');
                }
            } catch (\Throwable $e) {
                // Nichts Halbes stehen lassen: auf den bestätigten Stand zurück
                ftruncate($fh, $received);
                throw $e;
            }
            $new = $received + $written;
            // Jedes erfolgreiche Stück verlängert die Gültigkeit (7 Tage ab jetzt)
            $this->db->exec(
                'UPDATE uploads SET received = ?, hash_state = ?, updated_at = now(), expires_at = now() + make_interval(days => ?) WHERE id = ? AND user_id = ?',
                [$new, $hash === null ? null : base64_encode(serialize($hash)), self::TTL_DAYS, $upload['id'], $userId],
            );
            return $new;
        });
    }

    /**
     * Stück im Direktmodus (unter der Dateisperre): in den Rest-Puffer im Spool schreiben; jedes volle Segment (bzw.
     * das Ende der Datei) sofort verschlüsselt auf die Box schreiben und dann – gemeinsam mit dem Hash-Zwischenstand –
     * bestätigen. Bei einem Fehler gilt der zuletzt bestätigte Stand (Puffer wird darauf zurückgesetzt).
     *
     * @param array<string, mixed> $upload
     * @param array<string, mixed> $direct Zeile aus direct_uploads
     * @param resource $fh Rest-Puffer (uploads/<id>.part)
     */
    private function appendDirect(array $upload, array $direct, $fh, int $offset, StreamInterface $body, int $userId): int
    {
        $size = (int) $upload['size'];
        [$received, $flushed, $hash] = $this->reconcileDirect($upload, $direct, $fh);
        if ($offset !== $received) {
            throw new ApiException(409, 'offset_mismatch', 'err.upload_offset_does_not_match', ['offset' => $received]);
        }
        $segBytes = $this->direct->segmentBytes((int) $direct['segment_exp']);
        $limit = min(self::MAX_PATCH, $size - $received);
        // zuletzt bestätigter Stand (DB): darauf wird bei einem Fehler zurückgesetzt
        $okReceived = $received;
        $okFlushed = $flushed;
        $written = 0;
        try {
            while (!$body->eof()) {
                $data = $body->read(self::READ_BLOCK);
                if ($data === '') {
                    break;
                }
                if ($written + strlen($data) > $limit) {
                    throw ApiException::payloadTooLarge($written + strlen($data) > self::MAX_PATCH
                        ? 'Stück größer als 16 MiB' : 'Daten über die angekündigte Größe hinaus');
                }
                $written += strlen($data);
                while ($data !== '') {
                    $room = min($segBytes - ($received - $flushed), $size - $received);
                    $part = strlen($data) > $room ? substr($data, 0, $room) : $data;
                    $data = strlen($data) > $room ? substr($data, $room) : '';
                    if (fseek($fh, $received - $flushed) !== 0) {
                        throw new \RuntimeException('Positionieren im Spool fehlgeschlagen');
                    }
                    self::writeAll($fh, $part);
                    hash_update($hash, $part);
                    $received += strlen($part);
                    if ($received - $flushed < $segBytes && $received < $size) {
                        continue;
                    }
                    // Segment voll bzw. Datei zu Ende: auf die Box, dann bestätigen
                    if (!fflush($fh) || !fsync($fh)) {
                        throw new \RuntimeException('fsync im Spool fehlgeschlagen');
                    }
                    $k = intdiv($flushed, $segBytes);
                    $this->flushSegment($direct, $fh, $flushed, $received - $flushed);
                    $state = base64_encode(serialize(hash_copy($hash)));
                    $confirmed = $this->db->transaction(function (Database $db) use ($upload, $direct, $received, $state, $userId): bool {
                        $n = $db->exec(
                            "UPDATE direct_uploads SET flushed = ?, flushed_hash = ?, updated_at = now() WHERE blob_id = ? AND state = 'open'",
                            [$received, $state, $direct['blob_id']],
                        );
                        $m = $db->exec(
                            "UPDATE uploads SET received = ?, hash_state = ?, updated_at = now(), expires_at = now() + make_interval(days => ?)
                             WHERE id = ? AND user_id = ? AND state = 'open'",
                            [$received, $state, self::TTL_DAYS, $upload['id'], $userId],
                        );
                        return $n > 0 && $m > 0;
                    });
                    if (!$confirmed) {
                        // Währenddessen verworfen (Abbruch, Widerruf des Links): eben geschriebenes Segment nicht liegen lassen
                        $this->direct->removeSegment($direct, $k);
                        throw ApiException::notFound();
                    }
                    $flushed = $okFlushed = $okReceived = $received;
                    ftruncate($fh, 0);
                }
            }
            if (!fflush($fh) || !fsync($fh)) {
                throw new \RuntimeException('fsync im Spool fehlgeschlagen');
            }
        } catch (\Throwable $e) {
            // Nichts Halbes stehen lassen: Puffer auf den bestätigten Stand zurück
            ftruncate($fh, $okReceived - $okFlushed);
            if ($e instanceof \Polder\Storage\StorageException || $e instanceof \Polder\Crypto\KeyUnavailableException) {
                // Box (oder Hauptschlüssel) gerade nicht nutzbar: kein Fehler der Daten – der Client setzt später fort
                $this->log->warning('Direkt-Upload: Segment nicht geschrieben', ['upload' => $upload['id'], 'offset' => $okReceived, 'error' => $e->getMessage()]);
                throw self::storageUnavailable($okReceived, $e);
            }
            throw $e;
        }
        if ($received !== $okReceived) {
            $this->db->exec(
                'UPDATE uploads SET received = ?, hash_state = ?, updated_at = now(), expires_at = now() + make_interval(days => ?) WHERE id = ? AND user_id = ?',
                [$received, base64_encode(serialize($hash)), self::TTL_DAYS, $upload['id'], $userId],
            );
        }
        return $received;
    }

    /**
     * Rest-Puffer ($len Bytes ab Anfang) als Segment ab Klartext-Position $flushed auf die Box schreiben.
     *
     * @param array<string, mixed> $direct
     * @param resource $fh
     */
    private function flushSegment(array $direct, $fh, int $flushed, int $len): void
    {
        // Höchstens SPOOL_DIRECT_MAX_WRITERS FPM-Prozesse schreiben gleichzeitig; sonst sofort 503 statt warten
        $this->direct->withWriterSlot(fn () => $this->writeSegment($direct, $fh, $flushed, $len));
    }

    /**
     * @param array<string, mixed> $direct
     * @param resource $fh
     */
    private function writeSegment(array $direct, $fh, int $flushed, int $len): void
    {
        $writer = $this->direct->writer($direct, $flushed);
        try {
            if (fseek($fh, 0) !== 0) {
                throw new \RuntimeException('Positionieren im Spool fehlgeschlagen');
            }
            $left = $len;
            while ($left > 0) {
                $data = fread($fh, min(self::READ_BLOCK, $left));
                if ($data === false || $data === '') {
                    throw new \RuntimeException('Rest-Puffer im Spool unvollständig');
                }
                $writer->push($data);
                $left -= strlen($data);
            }
            if ($writer->hasOpenSegment()) {
                throw new \LogicException('Segment nicht abgeschlossen');
            }
        } catch (\Throwable $e) {
            $writer->abort();
            throw $e;
        }
    }

    /**
     * Direktmodus: Stand aus der DB mit dem Rest-Puffer abgleichen. Puffer länger als bestätigt (Abbruch vor dem
     * DB-Vermerk) → kürzen; kürzer (Absturz ohne fsync) → auf das letzte fertige Segment zurück.
     *
     * @param array<string, mixed> $upload
     * @param array<string, mixed> $direct
     * @param resource $fh
     * @return array{0: int, 1: int, 2: \HashContext} received, flushed, Hash-Zwischenstand bei received
     */
    private function reconcileDirect(array $upload, array $direct, $fh): array
    {
        $row = $this->db->one('SELECT received, state, hash_state FROM uploads WHERE id = ?', [$upload['id']]);
        $d = $this->db->one('SELECT flushed, flushed_hash, state FROM direct_uploads WHERE blob_id = ?', [$direct['blob_id']]);
        if ($row === null || $row['state'] !== 'open' || $d === null || $d['state'] !== 'open') {
            throw ApiException::notFound();
        }
        $received = (int) $row['received'];
        $flushed = (int) $d['flushed'];
        $hash = $received === 0 ? hash_init('sha256') : self::unserializeHash($row['hash_state']);
        $stat = fstat($fh);
        $actual = $stat === false ? 0 : (int) $stat['size'];
        if ($received >= $flushed && $actual >= $received - $flushed && $hash !== null) {
            if ($actual > $received - $flushed) {
                ftruncate($fh, $received - $flushed);
            }
            return [$received, $flushed, $hash];
        }
        // Puffer bzw. Zwischenstand passt nicht: auf das letzte bestätigte Segment zurück
        $hash = $flushed === 0 ? hash_init('sha256') : self::unserializeHash($d['flushed_hash']);
        if ($hash === null) {
            // Nicht fortsetzbar (sollte nie vorkommen): verwerfen, der Client beginnt neu
            $this->discard($upload);
            $this->log->warning('Direkt-Upload verworfen: Hash-Zwischenstand fehlt', ['upload' => $upload['id']]);
            throw ApiException::notFound();
        }
        ftruncate($fh, 0);
        $this->db->exec(
            'UPDATE uploads SET received = ?, hash_state = ? WHERE id = ?',
            [$flushed, $flushed === 0 ? null : (string) $d['flushed_hash'], $upload['id']],
        );
        $this->log->warning('Direkt-Upload auf das letzte Segment zurückgesetzt', ['upload' => $upload['id'], 'offset' => $flushed]);
        return [$flushed, $flushed, $hash];
    }

    /** @param resource $fh */
    private static function writeAll($fh, string $data): void
    {
        $off = 0;
        $len = strlen($data);
        while ($off < $len) {
            $n = fwrite($fh, $off === 0 ? $data : substr($data, $off));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Schreiben in den Spool fehlgeschlagen');
            }
            $off += $n;
        }
    }

    private static function unserializeHash(mixed $raw): ?\HashContext
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $bin = base64_decode($raw, true);
        $ctx = $bin === false ? false : @unserialize($bin, ['allowed_classes' => [\HashContext::class]]);
        return $ctx instanceof \HashContext ? $ctx : null;
    }

    /**
     * Abschließen: Größe und SHA-256 prüfen, Medium anlegen.
     *
     * @return array{media_id: string, created: bool, repaired: bool}
     */
    public function complete(int $userId, string $sessionId, ?string $sessionDeviceName, string $uploadId): array
    {
        $upload = $this->get($userId, $uploadId);
        if (($upload['kind'] ?? 'media') !== 'media') {
            throw ApiException::conflict('err.not_a_media_upload');
        }
        return $this->finish($userId, $uploadId, function (array $upload, string|DirectBlob $path, string $sha) use ($userId, $sessionId, $sessionDeviceName): array {
            $metadata = json_decode((string) $upload['metadata'], true) ?: [];
            $source = is_array($metadata['source'] ?? null) ? $metadata['source'] : [];
            $meta = is_array($metadata['meta'] ?? null) ? $metadata['meta'] : [];
            // Medium anlegen und Upload als „complete“ markieren in EINER Transaktion. Die Upload-Datei
            // wird nur verknüpft (nicht verschoben): Bricht etwas ab, bleibt der Upload samt Datei
            // vollständig erhalten und „complete“ kann einfach wiederholt werden.
            $result = $this->ingest->ingest(
                $userId,
                $path,
                $sha,
                UploadRequest::ingestMeta($meta, $source),
                UploadRequest::ingestSource($source, $sessionDeviceName),
                $sessionId,
                1800,
                function (Database $db) use ($upload): void {
                    $db->exec("UPDATE uploads SET state = 'complete', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
                },
                true,
            );
            $this->log->info('Upload abgeschlossen', ['user' => $userId, 'upload' => $upload['id'], 'media' => $result['media_id'], 'created' => $result['created']]);
            return $result;
        });
    }

    /**
     * Gemeinsamer Abschluss für Medien- und Datei-Uploads: unter der Dateisperre Größe und SHA-256
     * prüfen (falsch → Upload verwerfen, 422 hash_mismatch), dann $ingest($upload, $pfad, $sha256Binär)
     * aufrufen. $ingest legt in EINER Transaktion an, was entstehen soll, markiert dabei den Upload als
     * „complete“ und übernimmt die Upload-Datei nur per Hardlink. Danach wird die Upload-Datei gelöscht;
     * wirft $ingest, bleibt der Upload samt Datei erhalten (Abschluss kann wiederholt werden).
     *
     * Direktmodus: statt eines Pfads bekommt $ingest einen DirectBlob (Inhalt liegt schon als Segmente auf der Box);
     * IngestService/FileContentStore übernehmen ihn als Blob oder geben ihn (Duplikat) zum Löschen frei.
     *
     * @template T
     * @param callable(array<string, mixed>, string|DirectBlob, string): T $ingest
     * @return T
     */
    public function finish(int $userId, string $uploadId, callable $ingest, ?string $linkId = null): mixed
    {
        $upload = $this->get($userId, $uploadId, $linkId);
        $direct = $this->direct->forUpload((string) $upload['id']);
        return $this->withLock($upload, function ($fh) use ($upload, $userId, $ingest, $direct): mixed {
            if ($direct !== null) {
                return $this->finishDirect($upload, $direct, $fh, $userId, $ingest);
            }
            $received = $this->reconcile($upload, $fh);
            $size = (int) $upload['size'];
            if ($received < $size) {
                throw new ApiException(409, 'upload_incomplete', 'err.upload_is_not_complete_yet', ['offset' => $received]);
            }
            $path = (string) $upload['spool_path'];
            // Zwischenstand aus den PATCH-Aufrufen; nur wenn er fehlt (z. B. nach Absturz), die Datei neu lesen
            $ctx = $this->loadHash($upload['id']);
            if ($ctx === null) {
                $ctx = hash_init('sha256');
                fseek($fh, 0);
                while (!feof($fh)) {
                    $data = fread($fh, self::READ_BLOCK);
                    if ($data === false) {
                        throw new \RuntimeException('Upload-Datei nicht lesbar');
                    }
                    hash_update($ctx, $data);
                }
            }
            $sha = hash_final($ctx, true);
            if ($received !== $size || !hash_equals((string) $upload['sha256'], $sha)) {
                $this->discard($upload);
                $this->log->warning('Upload verworfen: Hash/Größe passt nicht', ['user' => $userId, 'upload' => $upload['id']]);
                throw new ApiException(422, 'hash_mismatch', 'err.uploaded_data_does_not_match_the_announced_sha_2');
            }
            $result = $ingest($upload, $path, $sha);
            @unlink($path);
            return $result;
        });
    }

    /**
     * Abschluss im Direktmodus: alle Bytes da, alle Segmente bestätigt, SHA-256 aus dem Zwischenstand stimmt.
     *
     * @template T
     * @param array<string, mixed> $upload
     * @param array<string, mixed> $direct
     * @param resource $fh
     * @param callable(array<string, mixed>, string|DirectBlob, string): T $ingest
     * @return T
     */
    private function finishDirect(array $upload, array $direct, $fh, int $userId, callable $ingest): mixed
    {
        [$received, $flushed, $hash] = $this->reconcileDirect($upload, $direct, $fh);
        $size = (int) $upload['size'];
        if ($received < $size) {
            throw new ApiException(409, 'upload_incomplete', 'err.upload_is_not_complete_yet', ['offset' => $received]);
        }
        if ($flushed !== $size) {
            // Kann nicht entstehen (das letzte Segment wird mit dem letzten Byte geschrieben) – nie halb übernehmen
            throw new ApiException(409, 'upload_incomplete', 'err.upload_is_not_completely_stored_yet', ['offset' => $flushed]);
        }
        $sha = hash_final($hash, true);
        if (!hash_equals((string) $upload['sha256'], $sha)) {
            $this->discard($upload);
            $this->log->warning('Direkt-Upload verworfen: Hash passt nicht', ['user' => $userId, 'upload' => $upload['id']]);
            throw new ApiException(422, 'hash_mismatch', 'err.uploaded_data_does_not_match_the_announced_sha_2');
        }
        $fresh = $this->direct->row((string) $direct['blob_id']) ?? throw ApiException::notFound();
        try {
            $result = $ingest($upload, DirectBlob::fromRow($fresh), $sha);
        } catch (\Polder\Storage\StorageException $e) {
            // Während des Abschlusses verworfen (Abbruch, Widerruf des Links): wie ein verschwundener Upload behandeln
            if (($this->direct->row((string) $direct['blob_id'])['state'] ?? null) !== 'open') {
                throw ApiException::notFound();
            }
            throw $e;
        }
        @unlink((string) $upload['spool_path']);
        return $result;
    }

    /**
     * Speicherpool voll (keine Box mit accepts_new hat noch Platz über der Reserve): keine neuen Uploads,
     * kritische Meldung an die Admins (entprellt, gleicher Schlüssel wie monitor.check).
     */
    private function assertPoolHasRoom(int $bytes): void
    {
        if ($this->pool->hasRoomForNew($bytes)) {
            return;
        }
        $this->log->critical('Upload abgelehnt: kein Platz auf den Storage Boxen', ['size' => $bytes]);
        $this->notifier->send(
            Notifier::CRITICAL,
            StoragePool::FULL_TITLE,
            Translator::m('notify.storage_full.body_upload'),
            StoragePool::FULL_DEDUPE,
            12 * 3600,
        );
        throw new ApiException(507, 'insufficient_storage', 'err.storage_full_try_again_later', [], ['Retry-After' => '3600']);
    }

    private static function insufficientStorage(): ApiException
    {
        return new ApiException(507, 'insufficient_storage', 'err.server_storage_almost_full_try_again_later', [], ['Retry-After' => '3600']);
    }

    public function abort(int $userId, string $uploadId, ?string $linkId = null): void
    {
        $upload = $this->get($userId, $uploadId, $linkId);
        $this->discard($upload);
    }

    /**
     * Alle offenen Uploads eines Workspace-Links verwerfen (Widerruf, Löschen des Workspace): sofort wirksam, auch
     * für gerade laufende Stücke (deren Daten landen in einer gelöschten Datei, der Abschluss findet den Upload
     * nicht mehr).
     *
     * @param list<string> $linkIds
     */
    public function discardForLinks(array $linkIds): int
    {
        if ($linkIds === []) {
            return 0;
        }
        $rows = $this->db->all(
            "UPDATE uploads SET state = 'aborted', updated_at = now()
             WHERE state = 'open' AND kind = 'workspace' AND workspace_link_id = ANY(?::uuid[]) RETURNING id, spool_path",
            [Sql::uuidArray($linkIds)],
        );
        foreach ($rows as $r) {
            @unlink((string) $r['spool_path']);
        }
        $this->direct->discardForUploads(array_map(fn (array $r): string => (string) $r['id'], $rows));
        return count($rows);
    }

    /** @param array<string, mixed> $upload */
    private function discard(array $upload): void
    {
        $this->db->exec("UPDATE uploads SET state = 'aborted', updated_at = now() WHERE id = ? AND state = 'open'", [$upload['id']]);
        @unlink((string) $upload['spool_path']);
        // Direktmodus: schon geschriebene Segmente von der Box entfernen (Job storage.direct_discard)
        $this->direct->discardForUploads([(string) $upload['id']]);
    }

    /**
     * Datei exklusiv sperren (parallele PATCH/complete desselben Uploads).
     *
     * @template T
     * @param array<string, mixed> $upload
     * @param callable(resource): T $fn
     * @return T
     */
    private function withLock(array $upload, callable $fn): mixed
    {
        $path = (string) $upload['spool_path'];
        // Nie eine leere Datei neu anlegen ('c+b' täte das): fehlt sie, ist der Upload nicht fortsetzbar
        $fh = @fopen($path, 'r+b');
        if ($fh === false) {
            $this->discard($upload);
            $this->log->warning('Upload verworfen: Datei fehlt im Spool', ['upload' => $upload['id']]);
            throw ApiException::notFound();
        }
        try {
            if (!flock($fh, LOCK_EX | LOCK_NB)) {
                throw new ApiException(409, 'offset_mismatch', 'err.upload_is_being_written_right_now', ['offset' => (int) $upload['received']]);
            }
            return $fn($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Datei und DB-Stand abgleichen (Absturz zwischen Schreiben und DB-Update).
     *
     * @param array<string, mixed> $upload
     * @param resource $fh
     */
    private function reconcile(array $upload, $fh): int
    {
        // Stand nach der Sperre frisch lesen (inzwischen abgeschlossen/verworfen → nicht mehr offen)
        $row = $this->db->one('SELECT received, state FROM uploads WHERE id = ?', [$upload['id']]);
        if ($row === null || $row['state'] !== 'open') {
            throw ApiException::notFound();
        }
        $received = (int) $row['received'];
        $stat = fstat($fh);
        $actual = $stat === false ? 0 : (int) $stat['size'];
        if ($actual > $received) {
            ftruncate($fh, $received);
        } elseif ($actual < $received) {
            // Datei kürzer als bestätigt (Absturz): Zwischenstand des Hashes passt nicht mehr
            $received = $actual;
            $this->db->exec('UPDATE uploads SET received = ?, hash_state = NULL WHERE id = ?', [$received, $upload['id']]);
        }
        return $received;
    }

    /** Hash-Zwischenstand passend zu „received“ (oder null → beim Abschluss neu rechnen). */
    private function loadHash(mixed $uploadId): ?\HashContext
    {
        $raw = $this->db->value('SELECT hash_state FROM uploads WHERE id = ?', [(string) $uploadId]);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $bin = base64_decode($raw, true);
        $ctx = $bin === false ? false : @unserialize($bin, ['allowed_classes' => [\HashContext::class]]);
        return $ctx instanceof \HashContext ? $ctx : null;
    }
}
