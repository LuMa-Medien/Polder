<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\Uuid;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.delete_repo“: löscht das Repository-Verzeichnis eines entfernten Geräts – erst 7 Tage nach der
 * Anforderung im Web (DELETE /devices/{id}?deleteBackups=true). Symlinks werden nicht verfolgt.
 */
final class BackupDeleteRepoHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly BackupRepos $repos,
        private readonly LoggerInterface $log,
        private readonly SnapshotTreeCache $trees,
    ) {
    }

    public function handle(array $payload): void
    {
        $id = $payload['repoId'] ?? null;
        if (!is_string($id) || !Uuid::isValid($id)) {
            return;
        }
        $repo = $this->db->one(
            "SELECT *, extract(epoch FROM delete_after - now())::bigint AS wait FROM backup_repos WHERE id = ? AND state = 'deleting'",
            [$id],
        );
        if ($repo === null) {
            return;
        }
        if ((int) $repo['wait'] > 0) {
            throw new RetryLater('Löschfrist läuft noch', (int) $repo['wait'] + 60);
        }
        if (!$this->repos->isAvailable((int) $repo['box_id'])) {
            throw new RetryLater('Storage Box ' . $repo['box_id'] . ' nicht erreichbar', 600);
        }
        $path = $this->repos->path($repo);
        if (basename($path) !== strtolower($id)) {
            throw new \RuntimeException('Unerwarteter Repository-Pfad');
        }
        if (is_dir($path) && !is_link($path)) {
            self::removeTree($path);
        }
        clearstatcache(true, $path);
        if (file_exists($path)) {
            throw new \RuntimeException('Repository-Verzeichnis ließ sich nicht vollständig löschen');
        }
        $this->trees->dropRepo($id);
        $this->db->transaction(function (Database $db) use ($id): void {
            $db->exec('DELETE FROM backup_snapshots WHERE repo_id = ?', [$id]);
            $db->exec("UPDATE backup_repos SET state = 'deleted', size_bytes = 0, snapshot_count = 0, updated_at = now() WHERE id = ?", [$id]);
        });
        $this->log->info('Backup-Repository gelöscht', ['repo' => $id]);
    }

    private static function removeTree(string $dir): void
    {
        $items = @scandir($dir);
        if ($items === false) {
            throw new \RuntimeException('Verzeichnis nicht lesbar');
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            if (is_dir($p) && !is_link($p)) {
                self::removeTree($p);
            } elseif (!@unlink($p) && file_exists($p)) {
                throw new \RuntimeException('Datei nicht löschbar');
            }
        }
        if (!@rmdir($dir) && is_dir($dir)) {
            throw new \RuntimeException('Verzeichnis nicht löschbar');
        }
    }
}
