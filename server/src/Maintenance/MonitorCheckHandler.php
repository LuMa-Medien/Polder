<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Jobs\JobHandler;
use Polder\Metrics\MetricsStore;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;
use Psr\Log\LoggerInterface;

/**
 * Job „monitor.check“ (Queue maintenance, alle 5 Minuten): Spool-Füllstand, Erreichbarkeit
 * jeder Storage Box, Belegung des Speicherpools (Messung alle 10 Minuten, „Speicher voll“ bzw.
 * Warnung ab 85 %), fehlerhafte Blobs, fehlgeschlagene Jobs, Rückstau im Spool.
 */
final class MonitorCheckHandler implements JobHandler
{
    /** Entprell-Schlüssel „Box nicht erreichbar“ (Box 1; weitere Boxen: storage-down-<id>), geteilt mit dem Watchdog. */
    public const STORAGE_DOWN_KEY = 'storage-down';
    public const STORAGE_WARN_KEY = 'storage-warn';
    public const STORAGE_DOWN_AFTER = 300;
    public const BACKLOG_SECONDS = 7200;

    public function __construct(
        private readonly Database $db,
        private readonly Spool $spool,
        private readonly StoragePool $pool,
        private readonly Notifier $notifier,
        private readonly Config $config,
        private readonly LoggerInterface $log,
        private readonly MetricsStore $metrics,
    ) {
    }

    public function handle(array $payload): void
    {
        $now = time();
        $checkTime = (float) $this->db->value('SELECT extract(epoch FROM clock_timestamp())');
        $this->checkSpool();
        foreach ($this->pool->ids() as $boxId) {
            $this->checkStorage($boxId, $now);
        }
        $this->checkCapacity();
        $this->checkFailedBlobs();
        $this->checkFailedJobs($checkTime);
        $this->checkBacklog();
        $this->setState('monitor:last_check', ['at' => $checkTime]);
        $this->log->debug('Überwachung geprüft');
    }

    private function checkSpool(): void
    {
        $free = $this->spool->freePercent();
        $min = $this->config->int('SPOOL_MIN_FREE_PERCENT', 15);
        $warn = $this->config->int('SPOOL_WARN_FREE_PERCENT', 25);
        if ($free < $min) {
            $this->notifier->send(Notifier::CRITICAL, Translator::m('notify.spool_critical.title'),
                Translator::m('notify.spool_critical.body', ['free' => round($free, 1), 'limit' => $min]),
                'spool-critical', 3600);
        } elseif ($free < $warn) {
            $this->notifier->send(Notifier::WARNING, Translator::m('notify.spool_warning.title'),
                Translator::m('notify.spool_warning.body', ['free' => round($free, 1), 'limit' => $warn]),
                'spool-warning', 6 * 3600);
        }
    }

    private function checkStorage(int $boxId, int $now): void
    {
        $primary = $boxId === StoragePool::PRIMARY;
        $key = $primary ? 'monitor:storage_down_since' : 'monitor:storage_down_since:' . $boxId;
        if ($this->pool->isAvailable($boxId)) {
            $this->deleteState($key);
            return;
        }
        // Zeitpunkt des Ausfalls: aus der Watchdog-Zustandsdatei, sonst selbst gemerkt
        $since = $this->stateTimestamp($key);
        $since = $since === null ? null : (int) $since;
        if ($since === null) {
            $since = $now;
            $this->setState($key, ['at' => $now]);
        }
        $watchdogSince = $this->watchdogDownSince($this->pool->box($boxId)->stateFile());
        if ($watchdogSince !== null) {
            $since = min($since, $watchdogSince);
        }
        if ($now - $since <= self::STORAGE_DOWN_AFTER) {
            return;
        }
        if (count($this->pool->ids()) === 1) {
            $this->notifier->send(Notifier::CRITICAL, Translator::m('notify.storage_down.title'),
                Translator::m('notify.storage_down.body', ['since' => gmdate('Y-m-d H:i', $since)]),
                self::STORAGE_DOWN_KEY, 3600);
            return;
        }
        $name = $this->pool->name($boxId);
        $this->notifier->send(Notifier::CRITICAL, $primary ? Translator::m('notify.storage_down.title') : Translator::m('notify.storage_box_down.title', ['name' => $name]),
            Translator::m('notify.storage_box_down.body', ['name' => $name, 'since' => gmdate('Y-m-d H:i', $since)]),
            $primary ? self::STORAGE_DOWN_KEY : self::STORAGE_DOWN_KEY . '-' . $boxId, 3600);
    }

    /**
     * Belegung des Speicherpools: Messwerte (statvfs) alle 10 Minuten erneuern; kein Platz mehr für Neues →
     * kritisch („Speicher voll – weitere Storage Box anbinden“), Box mit dem meisten Platz ab 85 % belegt → Warnung.
     */
    private function checkCapacity(): void
    {
        $this->pool->refreshStats(StoragePool::STATS_INTERVAL - 60);
        try {
            // Dashboard: Belegung der Pool-Boxen in die Messreihen (zusammen mit den Messungen der Agents)
            $this->metrics->recordPool($this->pool);
        } catch (\Throwable $e) {
            $this->log->warning('Belegung der Storage Boxen nicht ins Dashboard übernommen', ['error' => $e->getMessage()]);
        }
        if (!$this->pool->hasRoomForNew()) {
            $this->notifier->send(Notifier::CRITICAL, StoragePool::FULL_TITLE,
                Translator::m('notify.storage_full.body'),
                StoragePool::FULL_DEDUPE, 12 * 3600);
            return;
        }
        $candidate = $this->pool->placementCandidate();
        if ($candidate !== null && $candidate['used_percent'] >= StoragePool::WARN_USED_PERCENT) {
            $this->notifier->send(Notifier::WARNING, Translator::m('notify.storage_almost_full.title'),
                Translator::m('notify.storage_almost_full.body', ['name' => $candidate['name'], 'percent' => round((float) $candidate['used_percent'])]),
                self::STORAGE_WARN_KEY, 24 * 3600);
        }
    }

    private function checkFailedBlobs(): void
    {
        $n = (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'failed'");
        if ($n > 0) {
            $this->notifier->send(Notifier::CRITICAL, Translator::m('notify.failed_blobs.title'),
                Translator::m('notify.failed_blobs.body', ['count' => $n]),
                'blobs-failed', 12 * 3600);
        }
    }

    private function checkFailedJobs(float $checkTime): void
    {
        $last = $this->stateTimestamp('monitor:last_check') ?? ($checkTime - 300);
        $rows = $this->db->all(
            "SELECT type, count(*) AS n FROM jobs
             WHERE state = 'failed' AND finished_at > to_timestamp(?::double precision) AND finished_at <= to_timestamp(?::double precision)
             GROUP BY type ORDER BY type",
            [(string) $last, (string) $checkTime],
        );
        if ($rows !== []) {
            $parts = array_map(fn (array $r): string => $r['type'] . ' (' . $r['n'] . ')', $rows);
            $this->notifier->send(Notifier::WARNING, Translator::m('notify.jobs_failed.title'),
                Translator::m('notify.jobs_failed.body', ['jobs' => implode(', ', $parts)]),
                'jobs-failed', 3600);
        }
    }

    private function checkBacklog(): void
    {
        $row = $this->db->one(
            "SELECT count(*) AS n, coalesce(sum(size_plain), 0) AS bytes FROM blobs
             WHERE state IN ('spooled', 'stored') AND created_at < now() - make_interval(secs => ?)",
            [self::BACKLOG_SECONDS],
        );
        $n = (int) ($row['n'] ?? 0);
        if ($n > 0) {
            $this->notifier->send(Notifier::WARNING, Translator::m('notify.backlog.title'),
                Translator::m('notify.backlog.body', ['count' => $n, 'gb' => round((int) $row['bytes'] / 1e9, 1)]),
                'spool-backlog', 6 * 3600);
        }
    }

    private function watchdogDownSince(string $stateFile): ?int
    {
        $state = @file_get_contents($stateFile);
        if (is_string($state) && preg_match('/^down\s+(\d+)/', $state, $m) && (int) $m[1] > 0) {
            return (int) $m[1];
        }
        return null;
    }

    private function stateTimestamp(string $key): ?float
    {
        $v = $this->db->value('SELECT value->>\'at\' FROM system_state WHERE key = ?', [$key]);
        return is_numeric($v) ? (float) $v : null;
    }

    /** @param array<string, mixed> $value */
    private function setState(string $key, array $value): void
    {
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [$key, $value],
        );
    }

    private function deleteState(string $key): void
    {
        $this->db->exec('DELETE FROM system_state WHERE key = ?', [$key]);
    }
}
