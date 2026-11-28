<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Media\MediaDeleter;
use Psr\Log\LoggerInterface;

/**
 * Job „trash.empty“ (Queue media): Papierkorb eines Nutzers im Hintergrund leeren
 * (POST /trash/empty mit vielen Einträgen). Nur Medien, die vor dem Auftrag im Papierkorb lagen.
 * Payload: user_id, before (ISO-Zeitpunkt). Arbeitet in Stapeln und plant sich bei Bedarf neu ein.
 */
final class TrashEmptyHandler implements JobHandler
{
    public const BATCH = 500;

    public function __construct(
        private readonly Database $db,
        private readonly MediaDeleter $deleter,
        private readonly JobQueue $jobs,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $before = (string) ($payload['before'] ?? '');
        if ($userId <= 0 || strtotime($before) === false) {
            throw new \InvalidArgumentException('trash.empty: ungültige Nutzlast');
        }
        $ids = array_column($this->db->all(
            'SELECT id FROM media WHERE user_id = ? AND trashed_at IS NOT NULL AND trashed_at <= ?::timestamptz ORDER BY trashed_at LIMIT ?',
            [$userId, $before, self::BATCH],
        ), 'id');
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->deleter->purge($userId, (string) $id, true, 'user') ? 1 : 0;
        }
        $this->log->info('Papierkorb (Hintergrund) geleert', ['user' => $userId, 'count' => $n]);
        if (count($ids) === self::BATCH) {
            $this->jobs->enqueue('media', 'trash.empty', $payload, null, 0, 90);
        }
    }
}
