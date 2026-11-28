<?php

declare(strict_types=1);

namespace Polder\Packs;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Media\PreviewStore;
use Psr\Log\LoggerInterface;

/**
 * Job „previews.cleanup“ (Queue maintenance, stündlich): Spool-Dateien von Vorschauen löschen, deren
 * Paket auf der Box liegt und geprüft ist. Außerdem Sicherheitsnetz: Gruppen mit liegengebliebenen,
 * unverpackten Vorschauen bekommen einen packs.build-Job.
 */
final class PreviewsCleanupHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly LoggerInterface $log,
        private readonly JobQueue $jobs,
    ) {
    }

    public function handle(array $payload): void
    {
        $total = 0;
        do {
            $rows = $this->db->all(
                "UPDATE previews p SET spool_path = NULL
                 FROM (
                    SELECT p2.media_id, p2.variant, p2.spool_path FROM previews p2
                    JOIN preview_packs pp ON pp.id = p2.pack_id
                    JOIN blobs b ON b.id = pp.blob_id
                    WHERE p2.spool_path IS NOT NULL AND b.state = 'verified'
                    LIMIT 2000 FOR UPDATE OF p2 SKIP LOCKED
                 ) old
                 WHERE p.media_id = old.media_id AND p.variant = old.variant
                 RETURNING old.spool_path",
            );
            foreach ($rows as $r) {
                $f = (string) $r['spool_path'];
                if ($f !== '' && is_file($f)) {
                    @unlink($f);
                }
            }
            $total += count($rows);
        } while (count($rows) === 2000);
        if ($total > 0) {
            $this->log->info('Spool-Vorschauen aufgeräumt', ['count' => $total]);
        }
        $this->sweepUnpacked();
    }

    /** Unverpackte Vorschauen, die länger als die Sammelverzögerung warten → Paketbau einplanen. */
    public function sweepUnpacked(): int
    {
        $n = 0;
        foreach ($this->db->all(
            'SELECT DISTINCT user_id, period, variant FROM previews
             WHERE pack_id IS NULL AND spool_path IS NOT NULL AND created_at < now() - make_interval(secs => ?)',
            [2 * PreviewStore::PACK_DELAY],
        ) as $g) {
            $payload = ['user_id' => (int) $g['user_id'], 'period' => (string) $g['period'], 'variant' => (string) $g['variant']];
            $suffix = "{$g['user_id']}:{$g['period']}:{$g['variant']}";
            // Wartet/läuft schon ein Bau-Job, kümmert der sich (samt Folgejob) darum
            if ($this->jobs->enqueue('packs', 'packs.build', $payload, "packs.build:$suffix", 0, 100) !== null) {
                $n++;
            }
        }
        if ($n > 0) {
            $this->log->info('Paketbau für liegengebliebene Vorschauen eingeplant', ['groups' => $n]);
        }
        return $n;
    }
}
