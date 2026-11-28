<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Job „backup.tree_cache“ {repoId, snapshotId}: Ordnerbaum eines Snapshots für den Zwischenspeicher aufbauen
 * (SnapshotTreeCache) – ein einziger Lauf „restic ls --recursive --json --no-lock <Snapshot>“, gestreamt verarbeitet,
 * restic mit nice. Höchstens ein Aufbau je Repository gleichzeitig (Advisory-Lock); ein Fehlschlag wird am Eintrag
 * vermerkt (frühestens nach einer Stunde erneut) und nicht wiederholt. Ins Log kommen keine Pfade oder Namen.
 */
final class BackupTreeCacheHandler implements JobHandler
{
    public const TIMEOUT = 2 * 3600;

    public function __construct(
        private readonly Database $db,
        private readonly RepoContext $context,
        private readonly ResticRunner $restic,
        private readonly SnapshotTreeCache $trees,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $snapshotId = $payload['snapshotId'] ?? null;
        if (!is_string($snapshotId) || !preg_match('/^[0-9a-f]{64}$/', $snapshotId)) {
            return;
        }
        $ctx = $this->context->load($payload);
        if ($ctx === null) {
            return;
        }
        $repoId = (string) $ctx['repo']['id'];
        if (!(bool) $this->db->value('SELECT pg_try_advisory_lock(?::int, hashtext(?))', [SnapshotTreeCache::LOCK_CLASS, $repoId])) {
            throw new RetryLater('Ordnerbaum dieses Repositorys wird gerade aufgebaut', 15);
        }
        $start = microtime(true);
        try {
            $result = $this->trees->build(
                $ctx['repo'],
                $snapshotId,
                fn (): \Generator => $this->restic->stream($ctx['path'], $ctx['password'], ['ls', '--recursive', '--json', '--no-lock', $snapshotId], self::TIMEOUT, true),
            );
            if ($result['state'] !== 'skipped') {
                $this->log->info('Ordnerbaum zwischengespeichert', [
                    'repo' => $repoId, 'state' => $result['state'], 'entries' => $result['entries'], 'bytes' => $result['bytes'],
                    'ms' => (int) ((microtime(true) - $start) * 1000),
                ]);
            }
        } catch (ResticException $e) {
            // Meldung von restic kann Pfade enthalten: nur Exit-Code ins Log
            $this->log->warning('Ordnerbaum nicht aufgebaut (restic)', ['repo' => $repoId, 'exit' => $e->exitCode]);
        } finally {
            $this->db->value('SELECT pg_advisory_unlock(?::int, hashtext(?))', [SnapshotTreeCache::LOCK_CLASS, $repoId]);
        }
    }
}
