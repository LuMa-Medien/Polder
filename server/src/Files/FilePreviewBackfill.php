<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;

/**
 * Gedrosselte Vorschau-Erzeugung für den Bestand und für Importe (Scheduler stündlich, CLI files:previews).
 *
 * 1. Bestand erfassen (walk): Versionen werden von neu nach alt über einen Lesezeiger (created_at, id) in
 *    system_state durchlaufen (Index file_versions_created_id_idx, je Lauf höchstens WALK_MAX Versionen) – nur
 *    aktuelle Versionen passender Typen bekommen eine offene Zeile (lane 1). Ist der Zeiger unten angekommen, ist der
 *    Bestand erfasst; neue Dateien plant FileService selbst ein.
 * 2. Einplanen (enqueue): je Stunde höchstens FILE_PREVIEW_BACKFILL_PER_HOUR (Standard 600) Jobs files.preview für
 *    die neuesten offenen Zeilen (Index file_previews_pending_idx), gleichmäßig über die Stunde verteilt. Noch
 *    wartende gedrosselte Jobs zählen mit – liegt der Worker zurück, kommt nichts hinzu.
 */
final class FilePreviewBackfill
{
    public const STATE_KEY = 'files.preview_backfill';
    public const WALK_BATCH = 2000;
    public const WALK_MAX = 20000;
    /** Nächste Kandidaten: offene Zeilen, neueste zuerst (Index file_previews_pending_idx) */
    public const PENDING_SQL = "SELECT blob_id FROM file_previews WHERE state = 'pending' ORDER BY sort_at DESC LIMIT ?";

    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $jobs,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    public function perHour(): int
    {
        return max(0, $this->config->int('FILE_PREVIEW_BACKFILL_PER_HOUR', 600));
    }

    /**
     * Stündlicher Lauf.
     *
     * @param int|null $count Anzahl Jobs (null = Restkontingent der Stunde)
     * @param int $spreadSeconds Verteilung der Jobs (0 = sofort)
     * @return array{found: int, queued: int} neu erfasste Dateien, eingeplante Jobs
     */
    public function run(?int $count = null, int $spreadSeconds = 3600): array
    {
        $perHour = $this->perHour();
        if ($count === null && $perHour === 0) {
            return ['found' => 0, 'queued' => 0];
        }
        $found = $this->walk();
        $budget = $count ?? max(0, $perHour - $this->waiting());
        $queued = $this->enqueue($budget, $spreadSeconds);
        if ($found > 0 || $queued > 0) {
            $this->log->info('Datei-Vorschauen nachgezogen', ['found' => $found, 'queued' => $queued]);
        }
        return ['found' => $found, 'queued' => $queued];
    }

    /** Wartende gedrosselte Jobs (Index jobs_pick_idx: Queue, Priorität). */
    public function waiting(): int
    {
        return (int) $this->db->value(
            "SELECT count(*) FROM jobs WHERE queue = 'media' AND priority = ? AND state = 'queued'",
            [FilePreviews::PRIORITY_BACKFILL],
        );
    }

    /**
     * Bestand ein Stück weiter erfassen.
     *
     * @return int neu angelegte offene Zeilen
     */
    public function walk(int $max = self::WALK_MAX): int
    {
        $state = $this->state();
        if ($state['done']) {
            return 0;
        }
        $found = 0;
        $scanned = 0;
        $cursor = $state['cursor'];
        while ($scanned < $max) {
            $params = ['lim' => min(self::WALK_BATCH, $max - $scanned)];
            if ($cursor !== null) {
                $params += ['c' => $cursor[0], 'i' => $cursor[1]];
            }
            $rows = $this->db->all(self::walkSql($cursor !== null), $params);
            if ($rows === []) {
                $this->saveState(null, true);
                return $found;
            }
            foreach ($rows as $r) {
                if ($r['current'] !== true) {
                    continue;
                }
                $type = FilePreviewTypes::of((string) $r['name'], $r['mime'] === null ? null : (string) $r['mime'], (int) $r['size']);
                if ($type === null) {
                    continue;
                }
                $found += $this->db->exec(
                    'INSERT INTO file_previews (blob_id, owner_id, lane, sort_at, file_ext, mime)
                     SELECT ?, ?, 1, ?::timestamptz, ?, ? WHERE EXISTS (SELECT 1 FROM blobs WHERE id = ? AND kind = \'file\')
                     ON CONFLICT (blob_id) DO NOTHING',
                    [$r['blob_id'], (int) $r['owner_id'], $r['created_at'], $type['ext'], $type['mime'], $r['blob_id']],
                );
            }
            $last = $rows[count($rows) - 1];
            $cursor = [(string) $last['created_at'], (string) $last['id']];
            $scanned += count($rows);
            $this->saveState($cursor, false);
            if (count($rows) < $params['lim']) {
                $this->saveState(null, true);
                break;
            }
        }
        return $found;
    }

    /**
     * Jobs für die neuesten offenen Zeilen einplanen. Offene Zeilen mit wartendem Job (Uploads, frühere Läufe) werden
     * nicht doppelt eingeplant, verbrauchen aber Kontingent – so bleibt die Last auch bei vielen Uploads begrenzt; eine
     * Zeile, deren Job verloren ging, kommt so wieder an die Reihe.
     *
     * @return int eingeplante Jobs
     */
    public function enqueue(int $count, int $spreadSeconds = 3600): int
    {
        if ($count <= 0) {
            return 0;
        }
        $ids = array_column($this->db->all(self::PENDING_SQL, [$count]), 'blob_id');
        $n = 0;
        foreach ($ids as $i => $blobId) {
            $delay = $spreadSeconds > 0 ? intdiv($i * $spreadSeconds, max(1, count($ids))) : 0;
            // schon wartende Jobs (gleicher Schlüssel) bleiben, wie sie sind
            if ($this->jobs->enqueue('media', FilePreviews::JOB, ['blob_id' => (string) $blobId], FilePreviews::jobKey((string) $blobId),
                $delay, FilePreviews::PRIORITY_BACKFILL, FilePreviews::JOB_MAX_ATTEMPTS) !== null) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Ausschnitt des Bestands ab dem Lesezeiger (:c, :i) bzw. von oben: nur :lim Versionen über den Index rückwärts,
     * dann je Version die Knotenzeile (Primärschlüssel).
     */
    public static function walkSql(bool $withCursor): string
    {
        $where = $withCursor ? 'WHERE (created_at, id) < (:c::timestamptz, :i::uuid)' : '';
        return "SELECT v.id, v.created_at::text AS created_at, v.blob_id, v.size, n.name, n.mime, n.owner_id,
                       (n.current_version_id = v.id AND n.trashed_at IS NULL) AS current
                FROM (SELECT id, created_at, blob_id, size, node_id FROM file_versions $where
                      ORDER BY created_at DESC, id DESC LIMIT :lim) v
                JOIN file_nodes n ON n.id = v.node_id
                ORDER BY v.created_at DESC, v.id DESC";
    }

    /**
     * Stand für files:previews --status.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $rows = $this->db->all('SELECT state, lane, count(*) AS n FROM file_previews GROUP BY state, lane ORDER BY state, lane');
        $state = $this->state();
        return [
            'counts' => array_map(static fn (array $r): array => ['state' => (string) $r['state'], 'lane' => (int) $r['lane'], 'n' => (int) $r['n']], $rows),
            'jobs' => (int) $this->db->value(
                "SELECT count(*) FROM jobs WHERE type = ? AND state IN ('queued', 'running')",
                [FilePreviews::JOB],
            ),
            'walk_done' => $state['done'],
            'walk_cursor' => $state['cursor'][0] ?? null,
            'per_hour' => $this->perHour(),
        ];
    }

    /** @return array{cursor: array{0: string, 1: string}|null, done: bool} */
    private function state(): array
    {
        $v = $this->db->value('SELECT value FROM system_state WHERE key = ?', [self::STATE_KEY]);
        $s = is_string($v) ? json_decode($v, true) : null;
        if (!is_array($s)) {
            return ['cursor' => null, 'done' => false];
        }
        $c = $s['cursor'] ?? null;
        $cursor = is_array($c) && isset($c[0], $c[1]) && is_string($c[0]) && is_string($c[1]) ? [$c[0], $c[1]] : null;
        return ['cursor' => $cursor, 'done' => (bool) ($s['done'] ?? false)];
    }

    /** @param array{0: string, 1: string}|null $cursor */
    private function saveState(?array $cursor, bool $done): void
    {
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::STATE_KEY, ['cursor' => $cursor, 'done' => $done]],
        );
    }
}
