<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.refresh“ (nach jedem gemeldeten Lauf, sonst stündlich): Snapshots (restic snapshots) in
 * backup_snapshots spiegeln, Größe (restic stats --mode raw-data) und Anzahl am Repository aktualisieren.
 * Ordnerbaum-Zwischenspeicher nicht mehr vorhandener Snapshots wird verworfen.
 */
final class BackupRefreshHandler implements JobHandler
{
    public function __construct(
        private readonly Database $db,
        private readonly RepoContext $context,
        private readonly ResticRunner $restic,
        private readonly LoggerInterface $log,
        private readonly SnapshotTreeCache $trees,
    ) {
    }

    public function handle(array $payload): void
    {
        $ctx = $this->context->load($payload);
        if ($ctx === null) {
            return;
        }
        $repoId = (string) $ctx['repo']['id'];
        try {
            $snapshots = $this->restic->json($ctx['path'], $ctx['password'], ['snapshots', '--no-lock'], 900);
            $stats = $this->restic->json($ctx['path'], $ctx['password'], ['stats', '--no-lock', '--mode', 'raw-data'], 3600);
        } catch (ResticException $e) {
            if ($e->isLocked()) {
                throw new RetryLater('Repository gesperrt', 600, true);
            }
            $this->db->exec('UPDATE backup_repos SET last_error = ?, updated_at = now() WHERE id = ?', [mb_substr($e->getMessage(), 0, 1000), $repoId]);
            if ($e->isWrongPassword()) {
                // Kein Wiederholen: Passwort passt nicht zum Repository (siehe BETRIEB.md)
                $this->log->error('Backup-Repository lässt sich mit dem Backup-Passwort nicht öffnen', ['repo' => $repoId]);
                return;
            }
            throw $e;
        }
        $list = is_array($snapshots) ? array_values(array_filter($snapshots, 'is_array')) : [];
        // Ordnerbaum-Zwischenspeicher vergessener Snapshots (forget/prune) gleich mit Datei entfernen
        $this->trees->dropMissing($repoId, array_values(array_filter(array_map(fn (array $s): mixed => $s['id'] ?? null, $list), 'is_string')));
        $this->db->transaction(function (Database $db) use ($repoId, $list, $stats): void {
            $ids = [];
            foreach ($list as $s) {
                $id = $s['id'] ?? null;
                $time = $s['time'] ?? null;
                if (!is_string($id) || !preg_match('/^[0-9a-f]{64}$/', $id) || !is_string($time)) {
                    continue;
                }
                $ids[] = $id;
                $db->exec(
                    'INSERT INTO backup_snapshots (repo_id, snapshot_id, time, hostname, paths, tags, summary)
                     VALUES (?, ?, ?::timestamptz, ?, ?::jsonb, ?::jsonb, ?::jsonb)
                     ON CONFLICT (repo_id, snapshot_id) DO UPDATE SET time = EXCLUDED.time, hostname = EXCLUDED.hostname,
                         paths = EXCLUDED.paths, tags = EXCLUDED.tags, summary = EXCLUDED.summary',
                    [$repoId, $id, $time, is_string($s['hostname'] ?? null) ? $s['hostname'] : null,
                     array_values(array_filter((array) ($s['paths'] ?? []), 'is_string')),
                     array_values(array_filter((array) ($s['tags'] ?? []), 'is_string')),
                     is_array($s['summary'] ?? null) ? $s['summary'] : null],
                );
            }
            $db->exec(
                'DELETE FROM backup_snapshots WHERE repo_id = ? AND NOT (snapshot_id = ANY(?::text[]))',
                [$repoId, '{' . implode(',', $ids) . '}'],
            );
            $size = is_array($stats) && is_numeric($stats['total_size'] ?? null) ? (int) $stats['total_size'] : null;
            $db->exec(
                'UPDATE backup_repos SET snapshot_count = ?, size_bytes = coalesce(?, size_bytes),
                        last_snapshot_at = (SELECT max(time) FROM backup_snapshots WHERE repo_id = ?),
                        last_refresh_at = now(), last_error = NULL, updated_at = now()
                 WHERE id = ?',
                [count($ids), $size, $repoId, $repoId],
            );
        });
    }
}
