<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaPresenter;
use Polder\Media\OriginalReader;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;
use Polder\Storage\StorageUnavailableException;

/**
 * Vorschauen für Dateien (docs/API.md „Vorschauen für Dateien“): je Inhalt (Datei-Blob) eine Zeile in file_previews,
 * gleiche Inhalte teilen sich die Vorschau. Die WebP-Bilder (thumb ≈ 320 px, large ≈ 2048 px) sind eigene Blobs
 * (kind file_preview) und laufen durch den normalen Speicherweg (storage.store: LMC1 → Storage Box → Zurücklesen →
 * verified); ausgeliefert wird aus dem lokalen, verschlüsselten Zwischenspeicher (FilePreviewCache), sonst aus dem
 * Spool bzw. von der Box (OriginalReader) – das Ergebnis landet dann im Zwischenspeicher. Frisch erzeugte Bilder legt
 * storeImage gleich hinein.
 *
 * Einplanen (schedule) passiert mit jeder neuen Version in derselben Transaktion (FileService): Uploads, Sync,
 * Workspace-Links und Direktmodus sofort (Job files.preview, Queue media mit niedriger Priorität – Medien-Jobs gehen
 * immer vor), Importe (Google Drive/Takeout) und der Bestand gedrosselt (FilePreviewBackfill). Gelöscht wird mit dem
 * Inhalt (FileContentStore::collect → discard); der Papierkorb behält die Vorschau (Wiederherstellen, Papierkorb-Liste).
 */
final class FilePreviews
{
    public const VARIANTS = ['thumb', 'large'];
    public const JOB = 'files.preview';
    /** Niedriger als alle Medien-Jobs der Queue media (dort 90…150) */
    public const PRIORITY = 300;
    public const PRIORITY_BACKFILL = 310;
    public const JOB_MAX_ATTEMPTS = 10;
    /** Herkünfte, deren Vorschauen gedrosselt erzeugt werden (große Importe) */
    public const THROTTLED_ORIGINS = ['google_drive', 'google_takeout'];

    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly Spool $spool,
        private readonly OriginalReader $reader,
        private readonly FilePreviewCache $cache,
    ) {
    }

    /**
     * Vorschau für einen Inhalt einplanen (in der Transaktion, die die Version anlegt). Ohne passenden Typ nichts.
     * Gibt es die Zeile schon (gleicher Inhalt), bleibt sie – nur eine gedrosselt wartende wird bei einem Upload
     * vorgezogen.
     */
    public function schedule(Database $db, string $blobId, int $ownerId, string $name, ?string $mime, int $size, string $origin): void
    {
        $type = FilePreviewTypes::of($name, $mime, $size);
        if ($type === null) {
            return;
        }
        $lane = in_array($origin, self::THROTTLED_ORIGINS, true) ? 1 : 0;
        $row = $db->one(
            "INSERT INTO file_previews (blob_id, owner_id, lane, file_ext, mime) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (blob_id) DO UPDATE SET lane = 0, updated_at = now()
                WHERE file_previews.state = 'pending' AND file_previews.lane = 1 AND EXCLUDED.lane = 0
             RETURNING lane",
            [$blobId, $ownerId, $lane, $type['ext'], $type['mime']],
        );
        if ($row !== null && (int) $row['lane'] === 0) {
            // kurz warten: meist ist der Inhalt dann gespeichert (Spool-Kopie bzw. Kopf des Direkt-Uploads da)
            $this->jobs->enqueue('media', self::JOB, ['blob_id' => $blobId], self::jobKey($blobId), 30, self::PRIORITY, self::JOB_MAX_ATTEMPTS);
        }
    }

    public static function jobKey(string $blobId): string
    {
        return 'file-preview:' . $blobId;
    }

    /**
     * Inhalt wird gelöscht (keine Version zeigt mehr darauf): Zeile entfernen, Vorschau-Blobs zum Löschen markieren.
     * In der löschenden Transaktion aufrufen.
     */
    public function discard(Database $db, string $blobId): void
    {
        $row = $db->one('DELETE FROM file_previews WHERE blob_id = ? RETURNING thumb_blob_id, large_blob_id', [$blobId]);
        if ($row === null) {
            return;
        }
        foreach ([$row['thumb_blob_id'], $row['large_blob_id']] as $id) {
            if ($id !== null) {
                $this->dropBlob($db, (string) $id);
            }
        }
    }

    /**
     * Vorschau-Blob zum Löschen markieren (storage.delete) und aus dem Zwischenspeicher nehmen (ausgeliefert würde er
     * ohnehin nicht mehr: read prüft den Blob-Zustand vor dem Zwischenspeicher).
     */
    public function dropBlob(Database $db, string $previewBlobId): void
    {
        if ($db->exec(
            "UPDATE blobs SET state = 'deleting' WHERE id = ? AND kind = 'file_preview' AND state NOT IN ('deleting', 'deleted')",
            [$previewBlobId],
        ) > 0) {
            $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $previewBlobId], 'delete:' . $previewBlobId, 0, 80);
        }
        $this->cache->forget($previewBlobId);
    }

    /**
     * Derselbe Inhalt bekommt einen neuen Blob (defekte Kopie ersetzt, FileContentStore::obtain): die Vorschau zieht
     * mit; eine fehlgeschlagene wird mit dem neuen Inhalt erneut versucht.
     */
    public function moveTo(Database $db, string $oldBlobId, string $newBlobId): void
    {
        $row = $db->one(
            "UPDATE file_previews SET blob_id = ?,
                    state = CASE WHEN state = 'failed' THEN 'pending' ELSE state END,
                    attempts = CASE WHEN state = 'failed' THEN 0 ELSE attempts END, updated_at = now()
             WHERE blob_id = ? AND NOT EXISTS (SELECT 1 FROM file_previews WHERE blob_id = ?)
             RETURNING state, lane",
            [$newBlobId, $oldBlobId, $newBlobId],
        );
        if ($row !== null && $row['state'] === 'pending' && (int) $row['lane'] === 0) {
            $this->jobs->enqueue('media', self::JOB, ['blob_id' => $newBlobId], self::jobKey($newBlobId), 30, self::PRIORITY, self::JOB_MAX_ATTEMPTS);
        }
    }

    /**
     * Erzeugtes Bild als Vorschau-Blob übernehmen: in den Spool (objects/<id>), Blob anlegen, Speichern einplanen und
     * gleich in den Zwischenspeicher legen (die erste Ansicht muss nicht auf die Box warten). In der Transaktion
     * aufrufen, die file_previews aktualisiert; $tmpFile wird verschoben. Wird die Transaktion zurückgerollt, bleibt
     * höchstens ein nie ausgelieferter Eintrag, den die Größengrenze verdrängt.
     *
     * @param 'thumb'|'large' $variant
     * @return string ID des Vorschau-Blobs
     */
    public function storeImage(Database $db, int $ownerId, string $tmpFile, string $variant): string
    {
        $blobId = Uuid::v4();
        $target = $this->spool->path('objects', $blobId);
        $size = (int) filesize($tmpFile);
        $data = $this->cache->limit($variant) > 0 ? @file_get_contents($tmpFile) : false;
        if (is_string($data) && strlen($data) === $size) {
            $this->cache->put($blobId, $variant, $data);
        }
        Spool::moveDurably($tmpFile, $target);
        $db->exec(
            "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
             VALUES (?, ?, ?, 'file_preview', ?, 'spooled', ?)",
            [$blobId, $ownerId, StorageBox::keyFor($blobId), $size, $target],
        );
        // nach Uploads (50/60) und Löschungen, damit Vorschauen nie Originale aufhalten
        $this->jobs->enqueue('storage', 'storage.store', ['blob_id' => $blobId], 'store:' . $blobId, 0, 150);
        return $blobId;
    }

    /**
     * Vorschau-Blob eines Inhalts suchen (ohne zu lesen – für 304 genügt das). Zugriff auf den Knoten ist bereits
     * geprüft. Gelöschte oder fehlerhafte Blobs gibt es hier nie, daher liefert auch der Zwischenspeicher sie nie aus.
     *
     * @return array{id: string, size: int, variant: string, etag: string}
     * @throws ApiException 404, wenn (noch) keine Vorschau
     */
    public function find(string $contentBlobId, string $variant): array
    {
        if (!in_array($variant, self::VARIANTS, true)) {
            throw ApiException::notFound();
        }
        $p = $this->db->one(
            "SELECT b.id, b.size_plain FROM file_previews fp
             JOIN blobs b ON b.id = (CASE WHEN ? = 'thumb' THEN fp.thumb_blob_id ELSE fp.large_blob_id END)
             WHERE fp.blob_id = ? AND fp.state = 'done' AND b.kind = 'file_preview' AND b.state NOT IN ('deleting', 'deleted', 'failed')",
            [$variant, $contentBlobId],
        );
        if ($p === null) {
            throw ApiException::notFound('err.no_preview_available');
        }
        $id = (string) $p['id'];
        return ['id' => $id, 'size' => (int) $p['size_plain'], 'variant' => $variant, 'etag' => '"' . $id . '"'];
    }

    /**
     * Bilddaten eines mit find() gefundenen Vorschau-Blobs: aus dem Zwischenspeicher, sonst aus Spool/Box (danach
     * zwischengespeichert).
     *
     * @param array{id: string, size: int, variant: string, etag: string} $p
     * @throws StorageUnavailableException
     */
    public function data(array $p): string
    {
        $size = $p['size'];
        $cached = $this->cache->get($p['id'], $p['variant'], $size);
        if ($cached !== null) {
            return $cached;
        }
        $data = '';
        if ($size > 0) {
            foreach (($this->reader->open(['original_blob_id' => $p['id']]))(0, $size - 1) as $chunk) {
                $data .= $chunk;
            }
        }
        if (strlen($data) !== $size) {
            throw new \RuntimeException('Vorschau unvollständig gelesen: ' . $p['id']);
        }
        $this->cache->put($p['id'], $p['variant'], $data);
        return $data;
    }

    /**
     * Vorschaubild eines Inhalts lesen (find + data). Zugriff auf den Knoten ist bereits geprüft.
     *
     * @return array{data: string, etag: string}
     * @throws ApiException 404, wenn (noch) keine Vorschau
     * @throws StorageUnavailableException
     */
    public function read(string $contentBlobId, string $variant): array
    {
        $p = $this->find($contentBlobId, $variant);
        return ['data' => $this->data($p), 'etag' => $p['etag']];
    }

    /**
     * Feld „preview“ eines FileNode aus einer Zeile von FileRepository (Spalten preview_*). null = Typ ohne Vorschau
     * oder Erzeugung fehlgeschlagen.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>|null
     */
    public static function present(array $r, bool $withCodec = true): ?array
    {
        if (($r['kind'] ?? null) !== 'file' || FilePreviewTypes::of((string) $r['name'], $r['mime'] === null ? null : (string) $r['mime'], (int) $r['size']) === null) {
            return null;
        }
        if (($r['preview_state'] ?? null) === 'failed') {
            return null;
        }
        $out = [
            'thumb' => (bool) ($r['preview_thumb'] ?? false),
            'large' => (bool) ($r['preview_large'] ?? false),
            'width' => self::intOrNull($r['preview_width'] ?? null),
            'height' => self::intOrNull($r['preview_height'] ?? null),
            'durationMs' => self::intOrNull($r['preview_duration_ms'] ?? null),
            'projection' => isset($r['preview_projection']) ? (string) $r['preview_projection'] : null,
            'projectionParams' => isset($r['preview_projection']) ? MediaPresenter::projectionParams($r['preview_projection_params'] ?? null) : null,
        ];
        if ($withCodec) {
            $out['videoCodec'] = isset($r['preview_video_codec']) ? (string) $r['preview_video_codec'] : null;
        }
        // 360°-Abspielversionen (LRV der Kamera, vom PC erzeugt); ohne Projektion []
        $out['playback'] = FilePlaybacks::present($r, $out, $withCodec);
        return $out;
    }

    /**
     * Metadaten für den verschlüsselten Kopf eines Vorschau-Blobs (Wiederherstellung ohne DB übergeht ihn; die
     * Vorschau lässt sich jederzeit neu erzeugen).
     *
     * @return array<string, mixed>
     */
    public static function headerMeta(string $blobId): array
    {
        return ['v' => 1, 'kind' => 'file_preview', 'blob_id' => $blobId];
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }
}
