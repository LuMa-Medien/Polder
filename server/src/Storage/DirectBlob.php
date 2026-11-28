<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\LmcFormat;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;

/**
 * Inhalt, der schon vollständig als Segmente auf einer Storage Box liegt (Direktmodus) – Gegenstück zur
 * Klartextdatei im Spool bei IngestService::ingest() und FileContentStore::obtain().
 *
 * adopt() legt den Blob mit der vorab vergebenen ID an (Zustand „stored“, ohne Spool-Kopie, Kopf in lmc_head) und
 * entfernt die Zeile in direct_uploads – in derselben Transaktion wie Medium bzw. Datei. Wird der Inhalt nicht
 * gebraucht (Duplikat), gibt release() die Segmente zum Löschen frei. Der Storage-Worker schreibt danach die
 * Kopfdatei mit den endgültigen Metadaten und prüft alles über den Prüf-Mount (storage.store) – erst dann „verified“.
 */
final class DirectBlob
{
    public function __construct(
        public readonly string $blobId,
        public readonly int $boxId,
        public readonly int $size,
        public readonly int $segmentExp,
        public readonly string $head,
    ) {
    }

    /** @param array<string, mixed> $row Zeile aus direct_uploads */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['blob_id'],
            (int) $row['box_id'],
            (int) $row['size'],
            (int) $row['segment_exp'],
            (string) $row['head'],
        );
    }

    /** KEK-Version des Kopfes (Bytes 6..8). */
    public function kekVersion(): int
    {
        return (int) unpack('n', substr($this->head, 6, 2))[1];
    }

    /**
     * Blob anlegen (in der Transaktion des Aufrufers). $kind: original | file.
     */
    public function adopt(Database $db, int $userId, string $kind, JobQueue $jobs, int $priority): void
    {
        $owned = $db->value("SELECT 1 FROM direct_uploads WHERE blob_id = ? AND state = 'open' FOR UPDATE", [$this->blobId]);
        if ($owned === null) {
            throw new StorageException('Direkt-Upload nicht mehr offen (verworfen?)');
        }
        if (strlen($this->head) !== LmcFormat::PRE_HEADER) {
            throw new StorageException('Kopf des Direkt-Uploads ungültig');
        }
        $db->exec(
            "INSERT INTO blobs (id, user_id, box_id, storage_key, kind, size_plain, kek_version, state, stored_at, segment_exp, lmc_head)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'stored', now(), ?, ?)",
            [$this->blobId, $userId, $this->boxId, StorageBox::keyFor($this->blobId), $kind, $this->size, $this->kekVersion(),
                $this->segmentExp, Database::bytes($this->head)],
        );
        $db->exec('DELETE FROM direct_uploads WHERE blob_id = ?', [$this->blobId]);
        $jobs->enqueue('storage', 'storage.store', ['blob_id' => $this->blobId], 'store:' . $this->blobId, 0, $priority);
    }

    /** Inhalt wird nicht gebraucht (Duplikat): Segmente zum Löschen freigeben (in der Transaktion des Aufrufers). */
    public function release(Database $db, JobQueue $jobs): void
    {
        $db->exec("UPDATE direct_uploads SET state = 'discard', updated_at = now() WHERE blob_id = ?", [$this->blobId]);
        $jobs->enqueue('storage', 'storage.direct_discard', ['blob_id' => $this->blobId], 'direct-discard:' . $this->blobId, 0, 90);
    }
}
