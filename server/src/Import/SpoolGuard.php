<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Db\Database;
use Polder\Storage\Spool;
use Psr\Log\LoggerInterface;
use Polder\I18n\Translator;

/**
 * Spool-Schutz des Imports: wartet, bis genug Platz frei ist und der Storage-Worker
 * hinterherkommt, bevor die nächste Datei in den Spool kopiert wird.
 */
final class SpoolGuard
{
    public function __construct(private readonly Database $db, private readonly Spool $spool, private readonly LoggerInterface $log)
    {
    }

    /**
     * Bytes in Originalen und Dateien (Drive, Takeout-Archive), die noch im Spool liegen: wartend (spooled), geschrieben aber noch nicht geprüft
     * (stored) und geprüfte, deren Spool-Kopie für Metadaten/Vorschauen noch gehalten wird.
     *
     * @phpstan-impure
     */
    public function pendingBytes(): int
    {
        return (int) $this->db->value(
            "SELECT coalesce(sum(size_plain), 0) FROM blobs
             WHERE kind IN ('original', 'file') AND spool_path IS NOT NULL AND state IN ('spooled', 'stored', 'verified', 'failed')",
        );
    }

    /**
     * @throws \RuntimeException wenn die Datei grundsätzlich nicht in den Spool passt (Warten würde nichts ändern)
     */
    public function waitForRoom(int $size, int $maxPendingBytes, ImportOptions $opts, ?callable $tick = null): void
    {
        while (true) {
            $pending = $this->pendingBytes();
            $roomOk = $this->spool->acceptsUploads($size);
            if ($roomOk && $pending <= $maxPendingBytes) {
                return;
            }
            if ($pending === 0 && !$roomOk && $this->spool->acceptsUploads(0)) {
                throw new SpoolTooSmall(Translator::t('import.err.no_room', ['size' => $size]));
            }
            $msg = Translator::t('import.log.waiting_worker', [
                'gb' => number_format($pending / 1073741824, 1, '.', ''),
                'free' => number_format($this->spool->freePercent(), 0, '.', ''),
                's' => $opts->waitSeconds,
            ]);
            $this->log->info($msg);
            $opts->log($msg);
            if ($tick !== null) {
                $tick();
            }
            if ($opts->stopRequested()) {
                throw new ImportInterrupted(Translator::t('import.err.aborted_spool'));
            }
            $opts->sleep($opts->waitSeconds);
        }
    }
}
