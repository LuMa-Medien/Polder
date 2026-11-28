<?php

declare(strict_types=1);

namespace Polder\Jobs;

use Polder\Db\Database;

/**
 * Jobqueue in PostgreSQL. Worker holen Jobs mit FOR UPDATE SKIP LOCKED und
 * werden per NOTIFY auf dem Kanal ihrer Queue (polder_jobs_<queue>) geweckt.
 */
final class JobQueue
{
    /** Queues und ihre Worker-Instanzen (systemd polder-worker@<queue>). */
    public const QUEUES = ['storage', 'media', 'packs', 'maintenance', 'import', 'backup'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return int|null Job-ID; null, wenn ein Job mit gleichem unique_key schon wartet/läuft
     */
    public function enqueue(
        string $queue,
        string $type,
        array $payload = [],
        ?string $uniqueKey = null,
        int $delaySeconds = 0,
        int $priority = 100,
        int $maxAttempts = 20,
    ): ?int {
        if (!in_array($queue, self::QUEUES, true)) {
            throw new \InvalidArgumentException("Unbekannte Queue $queue");
        }
        $id = $this->db->value(
            "INSERT INTO jobs (queue, type, payload, unique_key, run_after, priority, max_attempts)
             VALUES (:q, :t, :p::jsonb, :u, now() + make_interval(secs => :d), :prio, :max)
             ON CONFLICT (unique_key) WHERE state IN ('queued', 'running') AND unique_key IS NOT NULL DO NOTHING
             RETURNING id",
            ['q' => $queue, 't' => $type, 'p' => $payload ?: new \stdClass(), 'u' => $uniqueKey, 'd' => $delaySeconds, 'prio' => $priority, 'max' => $maxAttempts],
        );
        $this->db->exec('SELECT pg_notify(?, ?)', [self::channel($queue), $queue]);
        return $id === null ? null : (int) $id;
    }

    /** NOTIFY-Kanal einer Queue: jeder Worker wird nur für seine eigene Queue geweckt. */
    public static function channel(string $queue): string
    {
        return 'polder_jobs_' . $queue;
    }

    /**
     * Nächsten fälligen Job der Queue übernehmen.
     *
     * @param list<string> $excludeTypes Jobtypen, die jetzt nicht angenommen werden (abgeschaltete Module): Solche
     *        Jobs bleiben unverändert in der Warteschlange (kein Versuch verbraucht) und laufen nach dem Einschalten
     * @return array{id: int, queue: string, type: string, payload: array<string, mixed>, attempts: int, max_attempts: int}|null
     */
    public function reserve(string $queue, string $workerId, array $excludeTypes = []): ?array
    {
        $row = $this->db->one(
            "UPDATE jobs SET state = 'running', locked_by = :w, locked_at = now(), attempts = attempts + 1
             WHERE id = (
                SELECT id FROM jobs WHERE queue = :q AND state = 'queued' AND run_after <= now()
                AND NOT (type = ANY(:ex::text[]))
                ORDER BY priority, run_after, id LIMIT 1 FOR UPDATE SKIP LOCKED)
             RETURNING id, queue, type, payload, attempts, max_attempts",
            ['q' => $queue, 'w' => $workerId, 'ex' => '{' . implode(',', array_map(static fn (string $t): string => '"' . $t . '"', $excludeTypes)) . '}'],
        );
        if ($row === null) {
            return null;
        }
        $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
        return $row;
    }

    /**
     * Mit $workerId nur, wenn der Job noch diesem Worker gehört (nach releaseStale könnte ihn
     * inzwischen ein anderer Worker halten).
     */
    public function complete(int $id, ?string $workerId = null): void
    {
        $this->db->exec(
            "UPDATE jobs SET state = 'done', finished_at = now(), locked_by = NULL WHERE id = ? AND (?::text IS NULL OR locked_by = ?::text OR locked_by IS NULL)",
            [$id, $workerId, $workerId],
        );
    }

    /** Fehler: erneut einplanen mit wachsendem Abstand, nach max_attempts endgültig 'failed'. */
    public function fail(int $id, string $error, int $attempts, int $maxAttempts, ?string $workerId = null): bool
    {
        if ($attempts >= $maxAttempts) {
            $this->db->exec(
                "UPDATE jobs SET state = 'failed', last_error = ?, finished_at = now(), locked_by = NULL
                 WHERE id = ? AND (?::text IS NULL OR locked_by = ?::text OR locked_by IS NULL)",
                [mb_substr($error, 0, 4000), $id, $workerId, $workerId],
            );
            return false;
        }
        $delay = min(3600, (int) (10 * 2 ** min($attempts, 9)));
        $this->db->exec(
            "UPDATE jobs SET state = 'queued', last_error = ?, run_after = now() + make_interval(secs => ?), locked_by = NULL
             WHERE id = ? AND (?::text IS NULL OR locked_by = ?::text OR locked_by IS NULL)",
            [mb_substr($error, 0, 4000), $delay, $id, $workerId, $workerId],
        );
        return true;
    }

    /**
     * Später erneut. Standard: ohne den Versuch zu zählen (z. B. Storage Box gerade weg);
     * mit $countAttempt bleibt der Versuch gezählt (Grenze max_attempts gilt).
     */
    public function postpone(int $id, int $seconds, string $reason, ?string $workerId = null, bool $countAttempt = false): void
    {
        $this->db->exec(
            "UPDATE jobs SET state = 'queued', attempts = CASE WHEN ? THEN attempts ELSE greatest(attempts - 1, 0) END, last_error = ?,
                    run_after = now() + make_interval(secs => ?), locked_by = NULL
             WHERE id = ? AND (?::text IS NULL OR locked_by = ?::text OR locked_by IS NULL)",
            [$countAttempt, $reason, $seconds, $id, $workerId, $workerId],
        );
    }

    /** Hängende Jobs (Worker abgestürzt) wieder freigeben. Imports laufen stundenlang und setzen selbst einen Heartbeat. */
    public function releaseStale(int $olderThanSeconds = 7200): int
    {
        return $this->db->exec(
            "UPDATE jobs SET state = 'queued', locked_by = NULL
             WHERE state = 'running' AND queue <> 'import' AND locked_at < now() - make_interval(secs => ?)",
            [$olderThanSeconds],
        );
    }

    /**
     * Beim Start eines Workers: unterbrochene Jobs dieser Queue auf diesem Host zurücksetzen –
     * aber nur solche, deren Worker-Prozess (PID in locked_by = "<queue>@<host>:<pid>") nicht mehr
     * läuft. Jobs eines zweiten, noch laufenden Workers derselben Queue bleiben unangetastet.
     *
     * @param (callable(int): bool)|null $isAlive PID-Prüfung (Standard: posix_kill($pid, 0) bzw. /proc/<pid>)
     */
    public function releaseOwn(string $workerPrefix, ?callable $isAlive = null): int
    {
        $isAlive ??= self::pidAlive(...);
        $rows = $this->db->all(
            "SELECT id, locked_by FROM jobs WHERE state = 'running' AND starts_with(locked_by, ?)",
            [$workerPrefix],
        );
        $released = 0;
        foreach ($rows as $r) {
            $pid = substr((string) $r['locked_by'], strlen($workerPrefix));
            if (preg_match('/^\d+$/', $pid) && $isAlive((int) $pid)) {
                continue;
            }
            $released += $this->db->exec(
                "UPDATE jobs SET state = 'queued', locked_by = NULL WHERE id = ? AND state = 'running' AND locked_by = ?",
                [$r['id'], $r['locked_by']],
            );
        }
        return $released;
    }

    public static function pidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if ($pid === getmypid()) {
            return false; // eigener, gerade gestarteter Prozess: alte Einträge mit gleicher PID sind verwaist
        }
        if (function_exists('posix_kill')) {
            // Signal 0 prüft nur die Existenz; EPERM (fremder Benutzer) heißt ebenfalls „läuft“
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }
        return is_dir('/proc/' . $pid);
    }

    public function purgeFinished(int $days = 14): int
    {
        return $this->db->exec(
            "DELETE FROM jobs WHERE state = 'done' AND finished_at < now() - make_interval(days => ?)",
            [$days],
        );
    }
}
