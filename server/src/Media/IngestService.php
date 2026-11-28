<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Polder\Storage\DirectBlob;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;

/**
 * Gemeinsamer Weg für jede neue Datei (Handy-Upload und Takeout-Import):
 * Duplikatprüfung per SHA-256 je Nutzer, Medium + Herkunft anlegen, Speicher-Job einplanen.
 *
 * Metadaten ($meta, alle optional außer taken_at):
 *   media_type, mime, is_raw, file_ext, width, height, duration_ms, taken_at (ISO 8601),
 *   taken_at_offset_min, taken_at_source, latitude, longitude, altitude, description,
 *   is_favorite, archived (bool), trashed (bool)
 * Herkunft ($source):
 *   origin ('device'|'google_takeout'), original_filename (Pflicht), device_name, relative_path,
 *   bucket_display_name, owner_package_name, mediastore_id, mediastore_date_added,
 *   mediastore_date_modified, takeout_path, takeout_album, takeout_device_folder, raw_json (array)
 */
final class IngestService
{
    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
    ) {
    }

    /**
     * @param string|DirectBlob $plainPath Klartextdatei im Spool (gleiches Dateisystem); wird verschoben bzw. bei Duplikat
     *        gelöscht. Direktmodus: Inhalt liegt schon als Segmente auf der Box – wird als Blob übernommen bzw. bei
     *        einem Duplikat zum Löschen freigegeben.
     * @param string $sha256 binär (32 Byte), vom Aufrufer bereits gegen den Dateiinhalt geprüft
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $source
     * @param int $previewDelay Sekunden, bis der Server fehlende Vorschauen selbst erzeugt (Upload: 1800, Import: 0)
     * @param (callable(Database, array{media_id: string, created: bool, repaired: bool}): void)|null $inTransaction läuft am Ende
     *        derselben Transaktion (z. B. Upload als „complete“ markieren – alles oder nichts)
     * @param bool $keepSource Quelldatei nicht verschieben/löschen, sondern per Hardlink übernehmen; der Aufrufer
     *        entfernt sie nach dem Commit. Bricht die Transaktion ab, bleibt die Quelle unverändert erhalten.
     * @return array{media_id: string, created: bool, repaired: bool}
     */
    public function ingest(
        int $userId,
        string|DirectBlob $plainPath,
        string $sha256,
        array $meta,
        array $source,
        ?string $sessionId = null,
        int $previewDelay = 1800,
        ?callable $inTransaction = null,
        bool $keepSource = false,
    ): array {
        if (strlen($sha256) !== 32) {
            throw new \InvalidArgumentException('sha256 muss binär (32 Byte) sein');
        }
        $size = $plainPath instanceof DirectBlob ? $plainPath->size : (int) filesize($plainPath);
        $filename = (string) ($source['original_filename'] ?? '');
        if ($filename === '') {
            throw new \InvalidArgumentException('original_filename fehlt');
        }
        $ext = MediaTypes::ext($filename) ?: (string) ($meta['file_ext'] ?? '');
        $type = $meta['media_type'] ?? MediaTypes::typeForExt($ext);
        if ($type !== 'image' && $type !== 'video') {
            throw new \InvalidArgumentException("Nicht unterstützter Dateityp: $filename");
        }

        // Pfad eines angelegten Hardlinks (zum Aufräumen, falls die Transaktion abbricht)
        /** @var \ArrayObject<string, string> $state */
        $state = new \ArrayObject();
        try {
            return $this->db->transaction(function (Database $db) use (
                $userId, $plainPath, $sha256, $meta, $source, $sessionId, $previewDelay, $size, $ext, $type, $inTransaction, $keepSource, $state
            ): array {
                $result = $this->ingestInTransaction($db, $userId, $plainPath, $sha256, $meta, $source, $sessionId, $previewDelay, $size, $ext, $type, $keepSource, $state);
                if ($inTransaction !== null) {
                    $inTransaction($db, $result);
                }
                return $result;
            });
        } catch (\Throwable $e) {
            // Abgebrochen: Hardlink entfernen (Quelle bleibt), sonst verwaist er bis zur Spool-Bereinigung
            $linked = $state['linked'] ?? null;
            if (is_string($linked) && is_file($linked)) {
                @unlink($linked);
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $source
     * @param \ArrayObject<string, string> $state
     * @return array{media_id: string, created: bool, repaired: bool}
     */
    private function ingestInTransaction(
        Database $db,
        int $userId,
        string|DirectBlob $plainPath,
        string $sha256,
        array $meta,
        array $source,
        ?string $sessionId,
        int $previewDelay,
        int $size,
        string $ext,
        string $type,
        bool $keepSource,
        \ArrayObject $state,
    ): array {
        // Parallele Uploads derselben Datei (und endgültiges Löschen) serialisieren
        self::lockSha($db, $userId, $sha256);
        $existing = $db->one(
            'SELECT m.id, m.original_blob_id, b.state AS blob_state FROM media m JOIN blobs b ON b.id = m.original_blob_id
             WHERE m.user_id = ? AND m.sha256 = ? FOR UPDATE OF m',
            [$userId, Database::bytes($sha256)],
        );
        if ($existing !== null && $existing['blob_state'] === 'failed') {
            // Gesicherte Kopie ist defekt (Prüfung fehlgeschlagen, keine Spool-Kopie mehr): dieselbe Datei kam
            // erneut (Handy/Import) → als neues Original sichern, die defekte Box-Datei danach löschen.
            $this->addSource((string) $existing['id'], $userId, $source, $sessionId);
            $this->repairBlob($db, $userId, (string) $existing['id'], (string) $existing['original_blob_id'], $plainPath, $size, $keepSource, $state);
            return ['media_id' => (string) $existing['id'], 'created' => false, 'repaired' => true];
        }
        if ($existing !== null) {
            $this->addSource((string) $existing['id'], $userId, $source, $sessionId);
            if ($plainPath instanceof DirectBlob) {
                // Inhalt gibt es schon: die eben geschriebenen Segmente wieder freigeben
                $plainPath->release($db, $this->jobs);
            } elseif (!$keepSource) {
                @unlink($plainPath);
            }
            return ['media_id' => (string) $existing['id'], 'created' => false, 'repaired' => false];
        }

        $mediaId = Uuid::v4();
        $blobId = $this->newBlob($db, $userId, $plainPath, $size, $keepSource, $state);
        $mime = (string) ($meta['mime'] ?? MediaTypes::mimeForExt($ext));
        $takenAt = (string) ($meta['taken_at'] ?? gmdate('c'));
        $db->exec(
            'INSERT INTO media (id, user_id, original_blob_id, sha256, media_type, mime, is_raw, file_ext, size,
                width, height, duration_ms, taken_at, taken_at_offset_min, taken_at_source,
                latitude, longitude, altitude, description, is_favorite, archived_at, trashed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                CASE WHEN ? THEN now() END, CASE WHEN ? THEN now() END)',
            [
                $mediaId, $userId, $blobId, Database::bytes($sha256), $type, $mime,
                (bool) ($meta['is_raw'] ?? MediaTypes::isRaw($ext)), $ext ?: null, $size,
                self::intOrNull($meta['width'] ?? null), self::intOrNull($meta['height'] ?? null),
                self::intOrNull($meta['duration_ms'] ?? null), $takenAt,
                self::intOrNull($meta['taken_at_offset_min'] ?? null), (string) ($meta['taken_at_source'] ?? 'upload'),
                self::floatOrNull($meta['latitude'] ?? null), self::floatOrNull($meta['longitude'] ?? null),
                self::floatOrNull($meta['altitude'] ?? null),
                isset($meta['description']) && $meta['description'] !== '' ? (string) $meta['description'] : null,
                (bool) ($meta['is_favorite'] ?? false), (bool) ($meta['archived'] ?? false), (bool) ($meta['trashed'] ?? false),
            ],
        );
        $this->addSource($mediaId, $userId, $source, $sessionId);

        $this->jobs->enqueue('media', 'media.extract', ['media_id' => $mediaId], 'extract:' . $mediaId, 0, 100);
        // Insta360-Formate: Vorschau erzeugt immer der Server (equirektangular umgerechnet, KONZEPT-360.md) – nicht warten
        $delay = MediaTypes::isCamera360($ext) ? min($previewDelay, 120) : $previewDelay;
        $this->jobs->enqueue('media', 'preview.ensure', ['media_id' => $mediaId], 'ensure:' . $mediaId, $delay, 120);
        return ['media_id' => $mediaId, 'created' => true, 'repaired' => false];
    }

    /**
     * Defektes Original ersetzen: neuer Blob aus der Datei, alter Blob → „deleting“.
     *
     * @param \ArrayObject<string, string> $state
     */
    private function repairBlob(Database $db, int $userId, string $mediaId, string $oldBlobId, string|DirectBlob $plainPath, int $size, bool $keepSource, \ArrayObject $state): void
    {
        $blobId = $this->newBlob($db, $userId, $plainPath, $size, $keepSource, $state);
        $db->exec('UPDATE media SET original_blob_id = ? WHERE id = ?', [$blobId, $mediaId]);
        $db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state = 'failed'", [$oldBlobId]);
        $db->exec(
            "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'blob_repaired', ?::jsonb)",
            [$userId, ['media_id' => $mediaId, 'old_blob' => $oldBlobId, 'new_blob' => $blobId]],
        );
        $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $oldBlobId], 'delete:' . $oldBlobId, 0, 80);
    }

    /**
     * Original-Blob anlegen und Speicher-Job einplanen: Spool-Datei nach objects/<blob-id> verschieben bzw. verknüpfen,
     * oder (Direktmodus) den schon auf der Box liegenden Inhalt mit seiner vorab vergebenen ID übernehmen.
     *
     * @param \ArrayObject<string, string> $state
     * @return string Blob-ID
     */
    private function newBlob(Database $db, int $userId, string|DirectBlob $plainPath, int $size, bool $keepSource, \ArrayObject $state): string
    {
        if ($plainPath instanceof DirectBlob) {
            $plainPath->adopt($db, $userId, 'original', $this->jobs, 50);
            return $plainPath->blobId;
        }
        $blobId = Uuid::v4();
        $target = $this->spool->path('objects', $blobId);
        if ($keepSource) {
            Spool::linkDurably($plainPath, $target);
            $state['linked'] = $target;
        } else {
            Spool::moveDurably($plainPath, $target);
        }
        $db->exec(
            "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
             VALUES (?, ?, ?, 'original', ?, 'spooled', ?)",
            [$blobId, $userId, StorageBox::keyFor($blobId), $size, $target],
        );
        $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 50);
        return $blobId;
    }

    /**
     * Transaktionsweite Sperre je Nutzer + SHA-256 (Ingest, „exists“-Antwort, endgültiges Löschen).
     * Muss innerhalb einer Transaktion aufgerufen werden.
     *
     * @param string $sha256 binär (32 Byte)
     */
    public static function lockSha(Database $db, int $userId, string $sha256): void
    {
        $db->exec('SELECT pg_advisory_xact_lock(?::int, hashtext(?))', [$userId % 2147483647, bin2hex($sha256)]);
    }

    /**
     * Gibt es die Datei schon (Hash je Nutzer)? Dann unter derselben Sperre wie ingest()/purge()
     * die Herkunft ergänzen und die Medien-ID liefern, sonst null.
     *
     * @param string $sha256 binär
     * @param array<string, mixed> $source
     */
    public function addSourceIfExists(int $userId, string $sha256, array $source, ?string $sessionId = null): ?string
    {
        return $this->db->transaction(function (Database $db) use ($userId, $sha256, $source, $sessionId): ?string {
            self::lockSha($db, $userId, $sha256);
            $existing = $db->value(
                "SELECT m.id FROM media m JOIN blobs b ON b.id = m.original_blob_id
                 WHERE m.user_id = ? AND m.sha256 = ? AND b.state <> 'failed'",
                [$userId, Database::bytes($sha256)],
            );
            if ($existing === null) {
                // auch bei defekter gesicherter Kopie: Datei soll (erneut) hochgeladen werden
                return null;
            }
            $this->addSource((string) $existing, $userId, $source, $sessionId);
            return (string) $existing;
        });
    }

    /**
     * Herkunft ergänzen (gleiche Datei aus einem weiteren Ordner). Die erste Herkunft ist „primär“
     * und bestimmt den Ordner beim Zurückspielen.
     *
     * @param array<string, mixed> $source
     */
    public function addSource(string $mediaId, int $userId, array $source, ?string $sessionId = null): void
    {
        $hasPrimary = (bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM media_sources WHERE media_id = ? AND is_primary)', [$mediaId]);
        $this->db->exec(
            'INSERT INTO media_sources (media_id, user_id, origin, session_id, device_name, relative_path, bucket_display_name,
                owner_package_name, original_filename, mediastore_id, mediastore_date_added, mediastore_date_modified,
                takeout_path, takeout_album, takeout_device_folder, raw_json, is_primary)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
             ON CONFLICT DO NOTHING',
            [
                $mediaId, $userId, (string) ($source['origin'] ?? 'device'), $sessionId,
                self::strOrNull($source['device_name'] ?? null), self::strOrNull($source['relative_path'] ?? null),
                self::strOrNull($source['bucket_display_name'] ?? null), self::strOrNull($source['owner_package_name'] ?? null),
                (string) $source['original_filename'], self::intOrNull($source['mediastore_id'] ?? null),
                self::intOrNull($source['mediastore_date_added'] ?? null), self::intOrNull($source['mediastore_date_modified'] ?? null),
                self::strOrNull($source['takeout_path'] ?? null), self::strOrNull($source['takeout_album'] ?? null),
                self::strOrNull($source['takeout_device_folder'] ?? null),
                isset($source['raw_json']) ? json_encode($source['raw_json'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
                !$hasPrimary,
            ],
        );
    }

    private static function intOrNull(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }

    private static function floatOrNull(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    private static function strOrNull(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
