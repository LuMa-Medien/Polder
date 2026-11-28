<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\LmcFormat;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Job „storage.direct_discard“ (Queue storage): Segmente einer verworfenen Direkt-Übertragung (Abbruch, Ablauf,
 * Duplikat, falscher Hash) von der Box löschen und die Zeile in direct_uploads entfernen. Gehört die ID inzwischen
 * einem Blob (Übernahme hat gewonnen), wird nichts gelöscht – dann gilt der Blob.
 */
final class DirectDiscardHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $blobId = (string) ($payload['blob_id'] ?? '');
        $row = $this->db->one('SELECT * FROM direct_uploads WHERE blob_id = ?', [$blobId]);
        if ($row === null) {
            return;
        }
        if ($this->db->value('SELECT 1 FROM blobs WHERE id = ?', [$blobId]) !== null) {
            $this->db->exec('DELETE FROM direct_uploads WHERE blob_id = ?', [$blobId]);
            return;
        }
        if ($row['state'] !== 'discard') {
            return;
        }
        $box = $this->pool->box((int) $row['box_id']);
        if (!$box->isAvailable()) {
            throw new RetryLater('Storage Box ' . $row['box_id'] . ' nicht erreichbar', 300);
        }
        try {
            $box->deleteSegmented(
                (string) $row['storage_key'],
                LmcFormat::segmentCount((int) $row['size'], LmcFormat::DEFAULT_CHUNK, (int) $row['segment_exp']),
            );
        } catch (StorageUnavailableException $e) {
            throw new RetryLater($e->getMessage(), 300);
        }
        $this->db->exec("DELETE FROM direct_uploads WHERE blob_id = ? AND state = 'discard'", [$blobId]);
        $this->log->info('Verworfener Direkt-Upload von der Box entfernt', ['blob' => $blobId, 'box' => $row['box_id']]);
    }
}
