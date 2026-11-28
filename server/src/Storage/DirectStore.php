<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;

/**
 * Direktmodus für sehr große Dateien (docs/KONZEPT.md Abschnitt 15): Inhalt wird beim Empfang verschlüsselt und als
 * Segmentdateien (LMC1 Version 2) direkt auf eine Storage Box geschrieben, statt als Ganzes im Spool zu liegen.
 *
 * - Schwelle: SPOOL_DIRECT_THRESHOLD_GB (Standard 4); außerdem jede Datei, die gerade nicht in den Spool passt
 *   (größer als der Platz über der Mindestreserve).
 * - Box: beim Beginn gewählt (meister freier Platz) – abzüglich der Reste laufender Direkt-Uploads je Box
 *   (Reservierung, ruhende Uploads älter als ein Tag zählen nicht).
 * - Zustand je Übertragung in direct_uploads (Kopf mit verschlüsseltem DEK, fertige Segmente, SHA-256-Stand).
 *   Abbruch, Ablauf und Duplikate geben die Segmente über storage.direct_discard wieder frei.
 * - Schutz der API vor hängenden Mounts (PHP-FPM schreibt selbst auf die Box): geschrieben wird nur auf eine Box, die
 *   der Watchdog gerade als gesund meldet („ok <zeit>“ in ihrer Zustandsdatei, nicht älter als STORAGE_STATE_MAX_AGE
 *   Sekunden – gelesen wird dafür nur die lokale Datei unter /run, nie der Mount); und höchstens
 *   SPOOL_DIRECT_MAX_WRITERS PHP-FPM-Prozesse gleichzeitig greifen schreibend auf eine Box zu (withWriterSlot,
 *   nicht blockierende Advisory-Locks). Ist kein Platz frei, gibt es sofort 503 statt zu warten – ein hängendes
 *   Schreiben bindet so höchstens diese Zahl von FPM-Prozessen, Fotos, Login und kleine Uploads laufen weiter.
 */
final class DirectStore
{
    /** Ruhende Direkt-Uploads reservieren nach so vielen Sekunden keinen Platz mehr auf der Box. */
    public const RESERVE_IDLE = 86400;
    /** Direkt-Übertragungen ohne Upload (Import), die so lange nicht vorankamen, gelten als abgebrochen. */
    public const STALE_IMPORT = 86400;
    /** Erster Schlüssel der Advisory-Locks für Schreib-Plätze („LDWR“). */
    private const SLOT_LOCK = 1279547218;

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly KeyRing $keys,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
        private readonly int $thresholdBytes = 4_000_000_000,
        private readonly int $segmentExp = 6,
        private readonly int $maxWriters = 2,
        private readonly bool $requireWatchdog = true,
        private readonly int $stateMaxAge = 60,
    ) {
        if ($segmentExp < 0 || $segmentExp > LmcFormat::MAX_SEGMENT_EXP) {
            throw new \InvalidArgumentException('SPOOL_DIRECT_SEGMENT_MB muss eine Zweierpotenz zwischen 1 und 1024 sein');
        }
    }

    /** Segment-Exponent aus SPOOL_DIRECT_SEGMENT_MB (Zweierpotenz 1 … 1024 MiB bei 1-MiB-Chunks). */
    public static function segmentExpForMb(int $mb): int
    {
        if ($mb < 1 || $mb > 1024 || ($mb & ($mb - 1)) !== 0) {
            throw new \InvalidArgumentException('SPOOL_DIRECT_SEGMENT_MB muss eine Zweierpotenz zwischen 1 und 1024 sein');
        }
        return (int) round(log($mb, 2));
    }

    public function thresholdBytes(): int
    {
        return $this->thresholdBytes;
    }

    /** Klartext-Bytes je Segment (bei $exp = null: Einstellung für neue Uploads). */
    public function segmentBytes(?int $exp = null): int
    {
        return LmcFormat::DEFAULT_CHUNK << ($exp ?? $this->segmentExp);
    }

    /**
     * Geht eine Datei dieser Größe direkt auf die Box? Ab der Schwelle, oder wenn sie mindestens ein Segment groß ist
     * und gerade nicht in den Spool passt (Platz über der Mindestreserve). Kleinere Dateien warten wie bisher (507 bzw.
     * SpoolGuard), bis der Storage-Worker Platz geschaffen hat.
     */
    public function wants(int $size): bool
    {
        return $size > 0 && ($size >= $this->thresholdBytes
            || ($size >= $this->segmentBytes() && $size > $this->spool->roomBytes()));
    }

    /** Platz im Spool, den ein Direkt-Upload höchstens belegt (ein Segment + ein Stück). */
    public function spoolBudget(): int
    {
        return $this->segmentBytes() + 16 * 1048576;
    }

    /**
     * Neue Direkt-Übertragung beginnen: Box wählen (mit Reservierung), Kopf mit frischem DEK erzeugen, Zeile anlegen.
     *
     * @return array<string, mixed> Zeile aus direct_uploads
     * @throws StorageUnavailableException keine Box erreichbar bzw. kein Platz
     */
    public function begin(int $userId, int $size, ?string $uploadId = null): array
    {
        // Boxen, die der Watchdog nicht als gesund meldet, gar nicht erst ansehen (kein Zugriff auf ihren Mount)
        $boxId = $this->pool->placeNew($size, $this->reservedByBox(), fn (int $id): bool => $this->healthy($id));
        if (!$this->healthy($boxId) || !$this->pool->isAvailable($boxId)) {
            throw new StorageUnavailableException('Storage Box ' . $boxId . ' nicht erreichbar');
        }
        $blobId = Uuid::v4();
        ['pre' => $pre, 'dek' => $dek] = LmcFormat::newHead($this->keys, $blobId, $size, $this->segmentExp);
        sodium_memzero($dek);
        $row = $this->db->one(
            'INSERT INTO direct_uploads (blob_id, upload_id, user_id, box_id, storage_key, size, segment_exp, head)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING *',
            [$blobId, $uploadId, $userId, $boxId, StorageBox::keyFor($blobId), $size, $this->segmentExp, Database::bytes($pre)],
        ) ?? throw new \RuntimeException('Direkt-Upload nicht angelegt');
        $this->log->info('Direkt-Upload begonnen', ['user' => $userId, 'upload' => $uploadId, 'blob' => $blobId, 'box' => $boxId, 'size' => $size]);
        return $row;
    }

    /** @return array<string, mixed>|null offene oder verworfene Direkt-Übertragung eines Uploads */
    public function forUpload(string $uploadId): ?array
    {
        return $this->db->one('SELECT * FROM direct_uploads WHERE upload_id = ?', [$uploadId]);
    }

    /** @return array<string, mixed>|null */
    public function row(string $blobId): ?array
    {
        return $this->db->one('SELECT * FROM direct_uploads WHERE blob_id = ?', [$blobId]);
    }

    /**
     * Schreiber für Segmente ab $offset (Segmentgrenze). Prüft, dass die Box erreichbar ist.
     *
     * @param array<string, mixed> $row
     * @throws StorageUnavailableException
     */
    public function writer(array $row, int $offset): DirectSegmentWriter
    {
        $this->assertHealthy((int) $row['box_id']);
        $box = $this->pool->box((int) $row['box_id']);
        $box->assertAvailable();
        $head = LmcFormat::openHead((string) $row['head'], $this->keys);
        if ($head['segment_exp'] === null || Uuid::fromBytes($head['fid']) !== (string) $row['blob_id'] || $head['plain_size'] !== (int) $row['size']) {
            throw new StorageException('Kopf des Direkt-Uploads passt nicht zur Zeile');
        }
        return new DirectSegmentWriter($box, (string) $row['storage_key'], $head, $offset);
    }

    /**
     * Meldet der Watchdog Box $boxId gerade als gesund? Liest nur die lokale Zustandsdatei, nie den Mount. Ohne
     * SPOOL_DIRECT_REQUIRE_WATCHDOG (Entwicklung ohne Watchdog) immer true.
     */
    public function healthy(int $boxId): bool
    {
        return !$this->requireWatchdog || $this->pool->box($boxId)->watchdogHealthy($this->stateMaxAge);
    }

    /** @throws StorageUnavailableException Box laut Watchdog nicht gesund */
    public function assertHealthy(int $boxId): void
    {
        if (!$this->healthy($boxId)) {
            throw new StorageUnavailableException('Storage Box ' . $boxId . ' laut Watchdog nicht gesund (oder Zustand veraltet)');
        }
    }

    /**
     * $fn mit einem von SPOOL_DIRECT_MAX_WRITERS Schreib-Plätzen ausführen (PHP-FPM: Segment schreiben, Box wählen).
     * Nicht blockierend: ist keiner frei, sofort DirectBusyException (→ 503 mit kurzem Retry-After). Session-Locks
     * der eigenen DB-Verbindung; endet der Prozess, gibt PostgreSQL sie frei.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     * @throws DirectBusyException
     */
    public function withWriterSlot(callable $fn): mixed
    {
        $slot = null;
        for ($i = 0; $i < max(1, $this->maxWriters); $i++) {
            if ((bool) $this->db->value('SELECT pg_try_advisory_lock(?::int, ?::int)', [self::SLOT_LOCK, $i])) {
                $slot = $i;
                break;
            }
        }
        if ($slot === null) {
            throw new DirectBusyException('Alle Schreib-Plätze für Direkt-Uploads belegt');
        }
        try {
            return $fn();
        } finally {
            try {
                $this->db->value('SELECT pg_advisory_unlock(?::int, ?::int)', [self::SLOT_LOCK, $slot]);
            } catch (\Throwable $e) {
                // Verbindung weg: der Lock ist damit ohnehin frei
                $this->log->warning('Schreib-Platz nicht freigegeben', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Segmentdatei entfernen, die nach einem Verwerfen noch geschrieben wurde.
     *
     * @param array<string, mixed> $row
     */
    public function removeSegment(array $row, int $k): void
    {
        try {
            $box = $this->pool->box((int) $row['box_id']);
            $p = $box->pathFor(StorageBox::segmentKey((string) $row['storage_key'], $k));
            if (is_file($p)) {
                @unlink($p);
            }
        } catch (\Throwable $e) {
            $this->log->warning('Segment eines verworfenen Direkt-Uploads nicht entfernt', ['blob' => $row['blob_id'], 'error' => $e->getMessage()]);
        }
    }

    /** Fortschritt einer Übertragung ohne Upload (Import) vermerken; false = inzwischen verworfen. */
    public function recordFlush(string $blobId, int $flushed, ?string $hashState): bool
    {
        return $this->db->exec(
            "UPDATE direct_uploads SET flushed = ?, flushed_hash = ?, updated_at = now() WHERE blob_id = ? AND state = 'open'",
            [$flushed, $hashState, $blobId],
        ) > 0;
    }

    /**
     * Übertragung(en) verwerfen: Zeilen auf „discard“, Löschjob einplanen. Bereits übernommene (Blob angelegt) gibt
     * es hier nicht mehr – adopt() löscht ihre Zeile.
     *
     * @param list<string> $blobIds
     */
    public function discard(array $blobIds): int
    {
        $n = 0;
        foreach ($blobIds as $id) {
            $n += $this->db->exec("UPDATE direct_uploads SET state = 'discard', updated_at = now() WHERE blob_id = ?", [$id]);
            $this->jobs->enqueue('storage', 'storage.direct_discard', ['blob_id' => $id], 'direct-discard:' . $id, 0, 90);
        }
        return $n;
    }

    /** @param list<string> $uploadIds */
    public function discardForUploads(array $uploadIds): int
    {
        if ($uploadIds === []) {
            return 0;
        }
        $ids = array_map('strval', array_column($this->db->all(
            'SELECT blob_id FROM direct_uploads WHERE upload_id = ANY(?::uuid[])',
            ['{' . implode(',', $uploadIds) . '}'],
        ), 'blob_id'));
        return $this->discard($ids);
    }

    /**
     * Wartung: liegengebliebene Übertragungen verwerfen – Upload nicht mehr offen bzw. abgelaufen, Import ohne
     * Fortschritt seit STALE_IMPORT, oder Zeilen „discard“, deren Löschjob fehlt. Zeilen, deren Blob schon existiert
     * (Absturz nach dem Anlegen), werden nur entfernt.
     */
    public function cleanup(): int
    {
        $this->db->exec('DELETE FROM direct_uploads d WHERE EXISTS (SELECT 1 FROM blobs b WHERE b.id = d.blob_id)');
        $ids = array_map('strval', array_column($this->db->all(
            "SELECT d.blob_id FROM direct_uploads d LEFT JOIN uploads u ON u.id = d.upload_id
             WHERE d.state = 'discard'
                OR (d.upload_id IS NULL AND d.updated_at < now() - make_interval(secs => ?))
                OR (d.upload_id IS NOT NULL AND (u.id IS NULL OR u.state <> 'open' OR u.expires_at < now()))
             LIMIT 1000",
            [self::STALE_IMPORT],
        ), 'blob_id'));
        // Upload-ID gelöscht (ON DELETE SET NULL) ist von einem Import nicht zu unterscheiden: deshalb STALE_IMPORT
        return $ids === [] ? 0 : $this->discard($ids);
    }

    /** @return array<int, int> Box-ID → noch ausstehende Bytes laufender Direkt-Uploads */
    public function reservedByBox(): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT box_id, coalesce(sum(greatest(size - flushed, 0)), 0) AS bytes FROM direct_uploads
             WHERE state = 'open' AND updated_at > now() - make_interval(secs => ?) GROUP BY box_id",
            [self::RESERVE_IDLE],
        ) as $r) {
            $out[(int) $r['box_id']] = (int) $r['bytes'];
        }
        return $out;
    }
}
