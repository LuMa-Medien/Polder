<?php

declare(strict_types=1);

namespace Polder\Jobs;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Modules\Modules;
use Polder\Notify\Notifier;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Langlaufender Worker für eine Queue (systemd: polder-worker@<queue>).
 * Beendet sich sauber bei SIGTERM; systemd startet ihn bei Speicher-/Jobgrenze neu.
 *
 * Die Jobgrenze gilt erst nach einer Mindestlaufzeit: Viele sehr kurze Jobs (z. B. preview.ensure ohne
 * Arbeit) würden den Worker sonst so oft neu starten, dass systemd ihn wegen StartLimitBurst stoppt.
 */
final class WorkerRunner
{
    public const MIN_RUNTIME = 300;
    public const MAX_MEMORY_MB = 256;

    private ?\PDO $listening = null;

    /** @param array<string, class-string<JobHandler>> $handlers Jobtyp → Handler (config/jobs.php) */
    public function __construct(
        private readonly Database $db,
        private readonly JobQueue $queue,
        private readonly ContainerInterface $container,
        private readonly LoggerInterface $log,
        private readonly Notifier $notifier,
        private readonly array $handlers,
        private readonly StopSignal $stop = new StopSignal(),
        private readonly ?Modules $modules = null,
    ) {
    }

    public function run(string $queueName, int $maxJobs = 500, int $maxMemoryMb = self::MAX_MEMORY_MB, int $minRuntime = self::MIN_RUNTIME): int
    {
        if (!in_array($queueName, JobQueue::QUEUES, true)) {
            throw new \InvalidArgumentException("Unbekannte Queue $queueName");
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop->request());
            pcntl_signal(SIGINT, fn () => $this->stop->request());
        }
        $host = gethostname() ?: 'host';
        $prefix = "$queueName@$host:";
        $workerId = $prefix . getmypid();
        $this->queue->releaseOwn($prefix);
        $this->listen($queueName);
        $this->log->info('Worker gestartet', ['queue' => $queueName, 'worker' => $workerId]);

        $started = microtime(true);
        $done = 0;
        // Einstellungen aus der Verwaltung: Ändert ein Administrator etwas, beendet sich der Worker zwischen zwei
        // Jobs (systemd startet ihn mit der neuen Konfiguration neu, Restart=always)
        $settingsStamp = $this->settingsStamp();
        $settingsCheckedAt = microtime(true);
        while (!$this->stop->requested() && memory_get_usage(true) < $maxMemoryMb * 1048576
            && ($done < $maxJobs || microtime(true) - $started < $minRuntime)) {
            if (microtime(true) - $settingsCheckedAt >= 60) {
                $settingsCheckedAt = microtime(true);
                if ($this->settingsStamp() !== $settingsStamp) {
                    $this->log->info('Einstellungen geändert – Worker startet neu', ['queue' => $queueName]);
                    break;
                }
            }
            try {
                $job = $this->queue->reserve($queueName, $workerId, $this->blockedTypes());
            } catch (\PDOException $e) {
                $this->log->error('DB-Fehler beim Holen eines Jobs', ['error' => $e->getMessage()]);
                $this->db->disconnect();
                sleep(5);
                continue;
            }
            if ($job === null) {
                $this->waitForWork($queueName);
                continue;
            }
            $this->process($job, $workerId);
            $done++;
        }
        $this->log->info('Worker beendet', ['queue' => $queueName, 'jobs' => $done]);
        return 0;
    }

    /** @param array{id: int, queue: string, type: string, payload: array<string, mixed>, attempts: int, max_attempts: int} $job */
    /** Stand der Einstellungen (letzte Änderung); null ohne Tabelle (vor der Migration). */
    private function settingsStamp(): ?string
    {
        try {
            $v = $this->db->value("SELECT max(updated_at)::text || ':' || count(*) FROM instance_settings WHERE key ~ '^[A-Z]'");
            return is_string($v) ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Jobtypen abgeschalteter Module (Modules::JOBS): Sie bleiben in der Warteschlange, bis das Modul wieder
     * aktiv ist. Bei einem Fehler beim Lesen der Einstellung gilt alles als aktiv.
     *
     * @return list<string>
     */
    private function blockedTypes(): array
    {
        try {
            return ($this->modules ?? $this->container->get(Modules::class))->blockedJobTypes();
        } catch (\Throwable) {
            return [];
        }
    }

    private function process(array $job, string $workerId): void
    {
        $class = $this->handlers[$job['type']] ?? null;
        $start = microtime(true);
        try {
            if ($class === null) {
                throw new \RuntimeException("Kein Handler für Jobtyp {$job['type']}");
            }
            /** @var JobHandler $handler */
            $handler = $this->container->get($class);
            $handler->handle($job['payload']);
            $this->queue->complete($job['id'], $workerId);
            $this->log->debug('Job erledigt', ['id' => $job['id'], 'type' => $job['type'], 'ms' => (int) ((microtime(true) - $start) * 1000)]);
        } catch (RetryLater $e) {
            if ($e->countsAttempt && $job['attempts'] >= $job['max_attempts']) {
                // Zustand bessert sich nicht von selbst: nach max_attempts endgültig fehlgeschlagen
                $this->failed($job, $e, $workerId);
                return;
            }
            $this->queue->postpone($job['id'], $e->seconds, $e->getMessage(), $workerId, $e->countsAttempt);
            $this->log->info('Job verschoben', ['id' => $job['id'], 'type' => $job['type'], 'reason' => $e->getMessage()]);
            if (!$this->stop->requested()) {
                sleep(min(5, $e->seconds));
            }
        } catch (\Throwable $e) {
            $this->failed($job, $e, $workerId);
        }
    }

    /** @param array{id: int, queue: string, type: string, payload: array<string, mixed>, attempts: int, max_attempts: int} $job */
    private function failed(array $job, \Throwable $e, string $workerId): void
    {
        $msg = get_class($e) . ': ' . $e->getMessage();
        try {
            $retry = $this->queue->fail($job['id'], $msg, $job['attempts'], $job['max_attempts'], $workerId);
        } catch (\PDOException) {
            $this->db->disconnect();
            $retry = true;
        }
        $this->log->error('Job fehlgeschlagen', ['id' => $job['id'], 'type' => $job['type'], 'attempt' => $job['attempts'], 'error' => $msg]);
        if (!$retry) {
            // Push/Mail ohne Inhalte: nur Jobtyp, Job-ID und Fehlerklasse (Fehlertext kann Dateinamen enthalten → nur Log)
            $this->notifier->send(
                Notifier::CRITICAL,
                Translator::m('notify.job_failed.title'),
                Translator::m('notify.job_failed.body', ['type' => (string) $job['type'], 'id' => $job['id'], 'attempts' => $job['attempts'], 'error' => self::shortClass($e)]),
                'job-failed:' . $job['type'],
            );
        }
    }

    private static function shortClass(\Throwable $e): string
    {
        $c = get_class($e);
        $p = strrpos($c, '\\');
        return $p === false ? $c : substr($c, $p + 1);
    }

    /** LISTEN (erneut), wenn die Verbindung neu aufgebaut wurde – LISTEN gilt nur je Verbindung. */
    private function listen(string $queueName): \PDO
    {
        $pdo = $this->db->pdo();
        if ($this->listening !== $pdo) {
            $pdo->exec('LISTEN ' . JobQueue::channel($queueName));
            $this->listening = $pdo;
        }
        return $pdo;
    }

    /** Bis zu 30 s auf NOTIFY warten, dann ohnehin erneut schauen (verzögerte Jobs). Aufgestaute Meldungen abräumen. */
    private function waitForWork(string $queueName): void
    {
        try {
            $pdo = $this->listen($queueName);
            if (self::notify($pdo, 30000) !== false) {
                while (self::notify($pdo, 0) !== false) {
                    // weitere Meldungen derselben Welle: ein reserve() genügt
                }
            }
        } catch (\PDOException $e) {
            $this->log->warning('Warten auf Jobs unterbrochen (DB)', ['error' => $e->getMessage()]);
            $this->db->disconnect();
            sleep(5);
        }
    }

    /** PHP 8.4+: Pdo\Pgsql::getNotify(); sonst (8.3) PDO::pgsqlGetNotify(). */
    private static function notify(\PDO $pdo, int $timeoutMs): mixed
    {
        if (method_exists($pdo, 'getNotify')) {
            return $pdo->getNotify(\PDO::FETCH_ASSOC, $timeoutMs);
        }
        return $pdo->pgsqlGetNotify(\PDO::FETCH_ASSOC, $timeoutMs);
    }
}
