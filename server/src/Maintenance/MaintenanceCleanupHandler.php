<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\Backup\DeviceBrowse;
use Polder\Backup\SnapshotTreeCache;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Files\FilePreviewCache;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Media\SyncService;
use Polder\Storage\DirectStore;
use Polder\Storage\SpoolRelease;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;
use Polder\Workspace\WorkspaceActivity;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;

/**
 * Job „maintenance.cleanup“ (Queue maintenance, stündlich): abgelaufene Uploads, verwaiste
 * Spool-Dateien, alte Sitzungen, hängende/erledigte Jobs, Original-Blobs ohne Medium.
 * Einmal täglich zusätzlich liegengebliebene Arbeitsdateien (*.part, älter als 1 Tag) auf allen erreichbaren Boxen.
 * Gehaltene Spool-Kopien geprüfter Originale freigeben (SpoolRelease::MAX_HOLD bzw. bei knappem Spool).
 * Änderungsprotokoll: Einträge älter als CHANGES_RETENTION_DAYS (Standard 365) löschen; ältere Cursor
 * bekommen dann 409 cursor_invalid (App: Erstsynchronisierung).
 * Ordnerauswahl: alte Anfragen/Ergebnisse (DeviceBrowse::KEEP_SECONDS) löschen.
 * Datei-Cache (CACHE_DIR, u. a. Versionen einer Datei im Backup): abgelaufene Einträge löschen.
 * Zwischenspeicher der Datei-Vorschauen (FilePreviewCache): auf die Größengrenzen zurückschneiden.
 * Ordnerbaum-Zwischenspeicher der Backups (SnapshotTreeCache): unbenutzte (7 Tage), verwaiste und zu viele Einträge löschen.
 * Workspaces: Aktivität älter als 90 Tage, abgelaufene Link-Sitzungen und alte Fehlversuche löschen.
 * Direktmodus: liegengebliebene Direkt-Uploads (Upload abgebrochen/abgelaufen, Import ohne Fortschritt) verwerfen –
 * vor den abgelaufenen Uploads, damit ihre Segmente sofort und nicht erst nach einem Tag gelöscht werden.
 */
final class MaintenanceCleanupHandler implements JobHandler
{
    public const ORPHAN_AGE = 86400;
    public const BOX_PARTS_INTERVAL = 86400;
    private const BOX_PARTS_STATE = 'cleanup:box-parts';

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
        private readonly StoragePool $pool,
        private readonly SpoolRelease $spoolRelease,
        private readonly SyncService $sync,
        private readonly Config $config,
        private readonly CacheItemPoolInterface $cache,
        private readonly DirectStore $direct,
        private readonly FilePreviewCache $previewCache,
        private readonly SnapshotTreeCache $treeCache,
    ) {
    }

    public function handle(array $payload): void
    {
        $stats = [
            'direct' => $this->direct->cleanup(),
            'uploads' => $this->expiredUploads(),
            'orphans' => $this->orphans(max(0, (int) ($payload['orphan_age'] ?? self::ORPHAN_AGE))),
            'sessions' => $this->db->exec(
                "DELETE FROM sessions WHERE expires_at < now() - interval '30 days' OR revoked_at < now() - interval '30 days'",
            ),
            'stale_jobs' => $this->jobs->releaseStale(),
            'finished_jobs' => $this->jobs->purgeFinished(14),
            'orphan_blobs' => $this->orphanBlobs(),
            'box_parts' => $this->boxParts(max(0, (int) ($payload['orphan_age'] ?? self::ORPHAN_AGE))),
            'held_spool' => $this->spoolRelease->releaseExpired(),
            'changes' => $this->sync->prune(max(30, $this->config->int('CHANGES_RETENTION_DAYS', 365))),
            'device_browse' => (new DeviceBrowse($this->db))->cleanup(),
            'cache' => $this->pruneCache(),
            'file_preview_cache' => $this->previewCache->prune()['removed'],
            'backup_tree_cache' => $this->treeCache->sweep()['removed'],
            'workspaces' => (new WorkspaceActivity($this->db))->prune(),
        ];
        $this->log->info('Wartung erledigt', $stats);
    }

    /** Abgelaufene Einträge des Datei-Caches löschen (Symfony FilesystemAdapter::prune). */
    private function pruneCache(): bool
    {
        if (!$this->cache instanceof PruneableInterface) {
            return false;
        }
        try {
            return $this->cache->prune();
        } catch (\Throwable $e) {
            $this->log->warning('Datei-Cache nicht aufgeräumt', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Original-Blobs, deren Medium endgültig gelöscht ist, die aber nicht (mehr) auf „deleting“
     * stehen (z. B. von einer Prüfung als „failed“ markiert): Löschung nachholen.
     */
    private function orphanBlobs(): int
    {
        $ids = array_column($this->db->all(
            "SELECT b.id FROM blobs b
             WHERE b.kind = 'original' AND b.state NOT IN ('deleting', 'deleted')
               AND b.created_at < now() - interval '1 hour'
               AND NOT EXISTS (SELECT 1 FROM media m WHERE m.original_blob_id = b.id)
             LIMIT 1000",
        ), 'id');
        foreach ($ids as $id) {
            $this->db->exec("UPDATE blobs SET state = 'deleting' WHERE id = ? AND state NOT IN ('deleting', 'deleted')", [$id]);
            $this->jobs->enqueue('storage', 'storage.delete', ['blob_id' => $id], 'delete:' . $id, 0, 80);
        }
        if ($ids !== []) {
            $this->log->warning('Blobs ohne Medium zum Löschen eingeplant', ['count' => count($ids)]);
        }
        return count($ids);
    }

    /** Höchstens einmal täglich: alte *.part-Dateien im data/-Baum jeder erreichbaren Box entfernen. */
    private function boxParts(int $maxAge): int
    {
        $last = $this->db->value('SELECT extract(epoch FROM updated_at)::bigint FROM system_state WHERE key = ?', [self::BOX_PARTS_STATE]);
        if ($last !== null && (int) $last > time() - self::BOX_PARTS_INTERVAL) {
            return 0;
        }
        $n = 0;
        $done = 0;
        foreach ($this->pool->ids() as $id) {
            if (!$this->pool->isAvailable($id)) {
                continue;
            }
            try {
                $n += $this->pool->box($id)->cleanupPartFiles($maxAge);
                $done++;
            } catch (\Throwable $e) {
                $this->log->warning('Aufräumen der Arbeitsdateien auf der Box fehlgeschlagen', ['box' => $id, 'error' => $e->getMessage()]);
            }
        }
        if ($done === 0) {
            return 0;
        }
        $this->db->exec(
            "INSERT INTO system_state (key, value, updated_at) VALUES (?, '{}'::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET updated_at = now()",
            [self::BOX_PARTS_STATE],
        );
        if ($n > 0) {
            $this->log->info('Alte Arbeitsdateien auf der Box gelöscht', ['count' => $n]);
        }
        return $n;
    }

    private function expiredUploads(): int
    {
        $n = 0;
        $rows = $this->db->all(
            "SELECT id, spool_path, state FROM uploads
             WHERE (state = 'open' AND expires_at < now())
                OR (state IN ('complete', 'aborted') AND updated_at < now() - interval '7 days')
             LIMIT 5000",
        );
        foreach ($rows as $r) {
            $p = (string) $r['spool_path'];
            if ($r['state'] === 'open' && is_file($p)) {
                @unlink($p);
            }
            $n += $this->db->exec('DELETE FROM uploads WHERE id = ?', [$r['id']]);
        }
        return $n;
    }

    /** Spool-Dateien ohne zugehörige DB-Zeile (Abbruch zwischen Datei und Transaktion). */
    private function orphans(int $age): int
    {
        $removed = 0;
        $cutoff = time() - $age;
        // objects/<blob-id>, packs/<blob-id>
        foreach (['objects', 'packs'] as $dir) {
            $removed += $this->sweep($dir, $cutoff, function (array $names) use ($dir): array {
                $ids = array_values(array_filter($names, fn (string $n): bool => (bool) preg_match('/^[0-9a-f-]{36}$/', $n)));
                $known = $ids === [] ? [] : array_column($this->db->all(
                    'SELECT id::text AS id FROM blobs WHERE id = ANY(?::uuid[]) AND spool_path IS NOT NULL',
                    ['{' . implode(',', $ids) . '}'],
                ), 'id');
                return array_map(fn (string $n): string => $this->spool->path($dir, $n), array_values(array_diff($names, $known)));
            });
        }
        // uploads/<id>.part ohne offenen Upload
        $removed += $this->sweep('uploads', $cutoff, function (array $names): array {
            $paths = array_map(fn (string $n): string => $this->spool->path('uploads', $n), $names);
            $known = array_column($this->db->all(
                "SELECT spool_path FROM uploads WHERE state = 'open' AND spool_path = ANY(?::text[])",
                [self::textArray($paths)],
            ), 'spool_path');
            return array_values(array_diff($paths, $known));
        });
        // previews/<media>.<variante> ohne Vorschau-Zeile, die darauf zeigt
        $removed += $this->sweep('previews', $cutoff, function (array $names): array {
            $paths = array_map(fn (string $n): string => $this->spool->path('previews', $n), $names);
            $known = array_column($this->db->all(
                'SELECT spool_path FROM previews WHERE spool_path = ANY(?::text[])',
                [self::textArray($paths)],
            ), 'spool_path');
            return array_values(array_diff($paths, $known));
        });
        // tmp/: alles, was älter als einen Tag ist
        $removed += $this->sweep('tmp', $cutoff, fn (array $names): array => array_map(fn (string $n): string => $this->spool->path('tmp', $n), $names));
        return $removed;
    }

    /**
     * @param callable(list<string>): list<string> $orphanFilter erhält Dateinamen, liefert zu löschende Pfade
     */
    private function sweep(string $dir, int $cutoff, callable $orphanFilter): int
    {
        $base = $this->spool->root() . '/' . $dir;
        $handle = @opendir($base);
        if ($handle === false) {
            return 0;
        }
        $removed = 0;
        $batch = [];
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                continue;
            }
            // ctime: ändert sich auch beim Verschieben (rename behält die mtime)
            $ctime = @filectime($base . '/' . $name);
            if ($ctime === false || $ctime > $cutoff) {
                continue;
            }
            $batch[] = $name;
            if (count($batch) >= 500) {
                $removed += $this->removeOrphans($batch, $orphanFilter);
                $batch = [];
            }
        }
        closedir($handle);
        if ($batch !== []) {
            $removed += $this->removeOrphans($batch, $orphanFilter);
        }
        if ($removed > 0) {
            $this->log->info('Verwaiste Spool-Dateien gelöscht', ['dir' => $dir, 'count' => $removed]);
        }
        return $removed;
    }

    /**
     * @param list<string> $names
     * @param callable(list<string>): list<string> $orphanFilter
     */
    private function removeOrphans(array $names, callable $orphanFilter): int
    {
        $removed = 0;
        foreach ($orphanFilter($names) as $path) {
            if (is_dir($path)) {
                exec('rm -rf ' . escapeshellarg($path));
                $removed++;
            } elseif (is_file($path) && @unlink($path)) {
                $removed++;
            }
        }
        return $removed;
    }

    /** @param list<string> $values */
    private static function textArray(array $values): string
    {
        return '{' . implode(',', array_map(fn (string $v): string => '"' . addcslashes($v, '"\\') . '"', $values)) . '}';
    }
}
