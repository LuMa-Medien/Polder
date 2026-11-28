<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\Crypto\LmcFormat;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Job „storage.delete“ (Queue storage): Datei eines Blobs im Zustand „deleting“ von seiner Box
 * (und ggf. aus dem Spool) entfernen, danach „deleted“. Ohne Box (nur im Spool) wird nur die
 * Spool-Datei gelöscht; ist die Box des Blobs weg, wartet nur dieser Job.
 */
final class StorageDeleteHandler implements JobHandler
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
        $blob = $this->db->one('SELECT * FROM blobs WHERE id = ?', [$blobId]);
        if ($blob === null || $blob['state'] === 'deleted') {
            return;
        }
        if ($blob['state'] !== 'deleting') {
            // Auch ein zwischenzeitlich anders markierter Blob (z. B. „failed“ nach Scrub/Speicherprüfung)
            // wird gelöscht, wenn sein Medium endgültig gelöscht wurde.
            if (!$this->orphanedOriginal($blob)) {
                return;
            }
            $this->db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state NOT IN ('deleting', 'deleted')", [$blobId]);
        }
        if ($blob['box_id'] !== null) {
            $box = $this->pool->boxFor($blob);
            if (!$box->isAvailable()) {
                throw new RetryLater('Storage Box ' . $blob['box_id'] . ' nicht erreichbar', 60);
            }
            try {
                if ($blob['segment_exp'] !== null) {
                    // Geteilte Ablage (Direktmodus): alle Segmente, dann die Kopfdatei
                    $box->deleteSegmented(
                        (string) $blob['storage_key'],
                        LmcFormat::segmentCount((int) $blob['size_plain'], LmcFormat::DEFAULT_CHUNK, (int) $blob['segment_exp']),
                    );
                } else {
                    $box->delete((string) $blob['storage_key']);
                }
                foreach ($box->partFilesFor((string) $blob['storage_key']) as $part) {
                    @unlink($part);
                }
            } catch (StorageUnavailableException $e) {
                throw new RetryLater($e->getMessage(), 60);
            }
        }
        $spool = (string) ($blob['spool_path'] ?? '');
        if ($spool !== '' && is_file($spool)) {
            @unlink($spool);
        }
        $this->db->exec(
            "UPDATE blobs SET state = 'deleted', deleted_at = now(), spool_path = NULL WHERE id = ? AND state = 'deleting'",
            [$blobId],
        );
        $this->log->info('Blob gelöscht', ['blob' => $blobId, 'kind' => $blob['kind']]);
    }

    /**
     * Original-Blob, auf den kein Medium mehr zeigt (Medium endgültig gelöscht). Originale werden
     * immer in derselben Transaktion wie ihr Medium angelegt – ohne Medium gibt es sie nur nach dem Löschen.
     *
     * @param array<string, mixed> $blob
     */
    private function orphanedOriginal(array $blob): bool
    {
        if ($blob['kind'] === 'file') {
            // Datei-Inhalt: weder Version noch Deduplizierungs-Eintrag zeigt mehr darauf
            return !(bool) $this->db->value(
                'SELECT EXISTS (SELECT 1 FROM file_versions WHERE blob_id = ?) OR EXISTS (SELECT 1 FROM file_contents WHERE blob_id = ?)',
                [$blob['id'], $blob['id']],
            );
        }
        return $blob['kind'] === 'original'
            && !(bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM media WHERE original_blob_id = ?)', [$blob['id']]);
    }
}
