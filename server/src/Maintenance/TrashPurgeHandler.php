<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaDeleter;
use Psr\Log\LoggerInterface;

/** Job „trash.purge“ (Queue maintenance, täglich): Papierkorb nach Ablauf der Frist leeren. */
final class TrashPurgeHandler implements JobHandler
{
    private const BATCH = 1000;

    public function __construct(
        private readonly Database $db,
        private readonly MediaDeleter $deleter,
        private readonly JobQueue $jobs,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $days = $this->config->int('TRASH_RETENTION_DAYS', 30);
        $rows = $this->db->all(
            'SELECT id, user_id FROM media WHERE trashed_at IS NOT NULL AND trashed_at < now() - make_interval(days => ?)
             ORDER BY trashed_at LIMIT ?',
            [$days, self::BATCH],
        );
        $n = 0;
        foreach ($rows as $r) {
            if ($this->deleter->purge((int) $r['user_id'], (string) $r['id'], true, 'retention')) {
                $n++;
            }
        }
        if ($n > 0) {
            $this->log->info('Papierkorb geleert', ['count' => $n]);
        }
        if (count($rows) === self::BATCH) {
            $this->jobs->enqueue('maintenance', 'trash.purge', [], null, 0, 120);
        }
    }
}
