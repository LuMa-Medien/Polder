<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Db\Database;
use Psr\Log\LoggerInterface;

/**
 * LRV-Zuordnung für den Bestand nachziehen (Scheduler stündlich, nur DB): Neue und geänderte Dateien ordnet der
 * Trigger der Migration 0022 selbst zu; Dateien von vorher werden hier einmal durchlaufen – nur Knoten mit
 * Kamera-Namen (Teilindex file_nodes_lrv_walk_idx), nach ID mit Lesezeiger in system_state, je Lauf höchstens
 * WALK_MAX Knoten. Je Ordner und Aufnahme-Schlüssel genügt eine Neuermittlung (file_lrv_relink).
 */
final class FileLrvBackfill
{
    public const STATE_KEY = 'files.lrv_backfill';
    public const WALK_BATCH = 1000;
    public const WALK_MAX = 20000;
    /** Nächste Knoten mit Kamera-Namen ab dem Lesezeiger */
    public const WALK_SQL = "SELECT id, owner_id, parent_id, file_lrv_key(name) AS k FROM file_nodes
        WHERE file_lrv_key(name) IS NOT NULL AND id > coalesce(?::uuid, '00000000-0000-0000-0000-000000000000'::uuid)
        ORDER BY id LIMIT ?";

    public function __construct(private readonly Database $db, private readonly LoggerInterface $log)
    {
    }

    /**
     * @return array{scanned: int, linked: int, done: bool}
     */
    public function run(int $max = self::WALK_MAX): array
    {
        $state = $this->state();
        if ($state['done']) {
            return ['scanned' => 0, 'linked' => 0, 'done' => true];
        }
        $cursor = $state['cursor'];
        $scanned = 0;
        $before = $this->linkedCount();
        $done = false;
        while ($scanned < $max) {
            $limit = min(self::WALK_BATCH, $max - $scanned);
            $rows = $this->db->all(self::WALK_SQL, [$cursor, $limit]);
            $groups = [];
            foreach ($rows as $r) {
                $groups[$r['owner_id'] . '|' . ($r['parent_id'] ?? '') . '|' . $r['k']] = $r;
            }
            foreach ($groups as $r) {
                $this->db->exec('SELECT file_lrv_relink(?, ?::uuid, ?)', [(int) $r['owner_id'], $r['parent_id'], (string) $r['k']]);
            }
            $scanned += count($rows);
            if ($rows !== []) {
                $cursor = (string) $rows[count($rows) - 1]['id'];
            }
            if (count($rows) < $limit) {
                $done = true;
                break;
            }
            $this->saveState($cursor, false);
        }
        $this->saveState($done ? null : $cursor, $done);
        $linked = max(0, $this->linkedCount() - $before);
        if ($scanned > 0) {
            $this->log->info('LRV-Zuordnung nachgezogen', ['scanned' => $scanned, 'linked' => $linked, 'done' => $done]);
        }
        return ['scanned' => $scanned, 'linked' => $linked, 'done' => $done];
    }

    private function linkedCount(): int
    {
        return (int) $this->db->value('SELECT count(*) FROM file_nodes WHERE lrv_node_id IS NOT NULL');
    }

    /** @return array{cursor: ?string, done: bool} */
    private function state(): array
    {
        $v = $this->db->value('SELECT value FROM system_state WHERE key = ?', [self::STATE_KEY]);
        $s = is_string($v) ? json_decode($v, true) : null;
        if (!is_array($s)) {
            return ['cursor' => null, 'done' => false];
        }
        return ['cursor' => is_string($s['cursor'] ?? null) ? $s['cursor'] : null, 'done' => (bool) ($s['done'] ?? false)];
    }

    private function saveState(?string $cursor, bool $done): void
    {
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::STATE_KEY, ['cursor' => $cursor, 'done' => $done]],
        );
    }
}
