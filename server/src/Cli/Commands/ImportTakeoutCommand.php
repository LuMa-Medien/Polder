<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Import\ImportFailed;
use Polder\Import\ImportInterrupted;
use Polder\Import\ImportLocked;
use Polder\Import\ImportOptions;
use Polder\Import\ImportReport;
use Polder\Import\ImportRunner;
use Polder\Import\TakeoutPacker;
use Polder\Import\TakeoutPaths;
use Polder\Import\Source\DirectorySource;
use Polder\Import\Source\SourceFinder;
use Polder\Jobs\JobQueue;
use Polder\Storage\Spool;

final class ImportTakeoutCommand implements Command
{
    public function __construct(
        private readonly Database $db,
        private readonly ImportRunner $runner,
        private readonly JobQueue $jobs,
        private readonly Spool $spool,
    ) {
    }

    public function name(): string
    {
        return 'import:takeout';
    }

    public function description(): string
    {
        return Translator::t('cli.import_takeout.desc');
    }

    /**
     * Liegen neben den ZIP-Dateien weitere Dateien im Importverzeichnis (halb kopierte Downloads, fremde Daten auf der
     * Freigabe)? Die liest der Import als „entpackten Export“ mit – Mediendateien als Fotos, der Rest nach „Sonstiges“.
     */
    private function warnAboutLooseFiles(string $dir, Output $out): void
    {
        if (!is_dir($dir)) {
            return;
        }
        try {
            $sources = (new SourceFinder($dir))->discover();
        } catch (\RuntimeException) {
            return;
        }
        $loose = array_values(array_filter($sources, static fn ($s): bool => $s instanceof DirectorySource));
        if ($loose === [] || count($sources) === 1) {
            return;
        }
        $names = [];
        $n = 0;
        foreach ($loose[0]->entries() as $e) {
            if (++$n <= 5) {
                $names[] = $e->name;
            }
        }
        $out->line(Translator::t('cli.import_takeout.loose_files', ['n' => $n, 'names' => implode(', ', $names)]));
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $maxGb = isset($opts['max-pending-gb']) && is_string($opts['max-pending-gb']) ? (float) $opts['max-pending-gb'] : null;
        if ($maxGb !== null && $maxGb <= 0) {
            $out->error(Translator::t('cli.import_takeout.max_pending'));
            return 2;
        }
        $foreground = isset($opts['foreground']);

        if (isset($opts['resume'])) {
            foreach (['products', 'staging-dir', 'part-gb'] as $fixed) {
                if (isset($opts[$fixed])) {
                    $out->error(Translator::t('cli.import_takeout.fixed_opt', ['opt' => $fixed]));
                    return 2;
                }
            }
            $runId = is_string($opts['resume']) ? $opts['resume'] : '';
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $runId) !== 1) {
                $out->error(Translator::t('cli.import_takeout.resume_arg'));
                return 2;
            }
            $row = $this->db->one('SELECT state FROM import_runs WHERE id = ?', [$runId]);
            if ($row === null) {
                $out->error(Translator::t('cli.import.run_missing', ['id' => $runId]));
                return 1;
            }
            if ($row['state'] === 'done') {
                $retry = $this->runner->retryableErrors($runId);
                $unread = count((new ImportReport($this->db))->unreadSources($runId) ?? []);
                if ($retry === 0 && $unread === 0) {
                    $out->line(Translator::t('cli.import_takeout.already_done', ['id' => $runId]));
                    return 0;
                }
                if ($unread > 0) {
                    $out->line(Translator::t('cli.import_takeout.done_unread', ['id' => $runId, 'n' => $unread]));
                }
                if ($retry > 0) {
                    $out->line(Translator::t('cli.import_takeout.done_retry', ['id' => $runId, 'n' => $retry]));
                }
            }
        } else {
            $user = isset($opts['user']) && is_string($opts['user']) ? (int) $opts['user'] : 0;
            $dir = $args[0] ?? '';
            if ($user <= 0 || $dir === '') {
                $out->error(Translator::t('cli.import_takeout.usage'));
                return 2;
            }
            if (!(bool) $this->db->value('SELECT EXISTS (SELECT 1 FROM users WHERE id = ?)', [$user])) {
                $out->error(Translator::t('cli.import_takeout.no_user', ['id' => $user]));
                return 1;
            }
            $real = realpath($dir);
            if ($real === false || (!is_dir($real) && !is_file($real))) {
                $out->error(Translator::t('cli.import_takeout.no_dir', ['dir' => $dir]));
                return 1;
            }
            try {
                $products = ImportRunner::normalizeProducts(
                    isset($opts['products']) && is_string($opts['products']) ? explode(',', $opts['products']) : TakeoutPaths::GROUPS,
                );
            } catch (\InvalidArgumentException $e) {
                $out->error('--products: ' . $e->getMessage());
                return 2;
            }
            $partGb = isset($opts['part-gb']) && is_string($opts['part-gb']) ? (float) $opts['part-gb'] : null;
            if ($partGb !== null && $partGb <= 0) {
                $out->error(Translator::t('cli.import_takeout.part_gb'));
                return 2;
            }
            $staging = null;
            if (isset($opts['staging-dir'])) {
                $staging = is_string($opts['staging-dir']) ? rtrim($opts['staging-dir'], '/') : '';
                if ($staging === '' || !str_starts_with($staging, '/')) {
                    $out->error(Translator::t('cli.import_takeout.staging_abs'));
                    return 2;
                }
                $base = is_dir($real) ? $real : dirname($real);
                if (str_starts_with($staging . '/', $base . '/') && !str_contains($staging, '/.luma-staging')) {
                    $out->error(Translator::t('cli.import_takeout.staging_inside'));
                    return 2;
                }
            }
            if (in_array(TakeoutPaths::GROUP_OTHER, $products, true)) {
                $check = $staging ?? dirname(TakeoutPacker::defaultStagingDir($real, '0'));
                $probe = $check;
                while (!is_dir($probe) && dirname($probe) !== $probe) {
                    $probe = dirname($probe);
                }
                if (!is_writable($probe)) {
                    $out->error(Translator::t('cli.import_takeout.staging_unwritable', ['dir' => $check]));
                    return 1;
                }
                $a = @stat($probe);
                $b = @stat($this->spool->root());
                if ($a !== false && $b !== false && $a['dev'] === $b['dev']) {
                    $out->line(Translator::t('cli.import_takeout.staging_same_disk', ['dir' => $check]));
                }
            }
            $this->warnAboutLooseFiles($real, $out);
            $runId = $this->runner->createRun($user, $real, $maxGb, $products, $staging, $partGb);
            $out->line(Translator::t('cli.import_takeout.created', ['id' => $runId, 'products' => implode(', ', $products)]));
        }

        if (!$foreground) {
            $payload = ['run_id' => $runId, 'retry_errors' => isset($opts['resume'])];
            if ($maxGb !== null) {
                $payload['max_pending_gb'] = $maxGb;
            }
            $jobId = $this->jobs->enqueue('import', 'import.run', $payload, 'import:' . $runId);
            $out->line($jobId === null
                ? Translator::t('cli.import_takeout.job_exists')
                : Translator::t('cli.import_takeout.job_queued', ['job' => $jobId, 'id' => $runId]));
            return 0;
        }

        // Vordergrund: Abbruch per Strg+C/SIGTERM sauber zwischen zwei Dateien
        $stop = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function () use (&$stop): void {
                $stop = true;
            });
            pcntl_signal(SIGTERM, static function () use (&$stop): void {
                $stop = true;
            });
        }
        $options = new ImportOptions(
            retryErrors: isset($opts['resume']),
            maxPendingBytes: $maxGb === null ? null : (int) ($maxGb * 1073741824),
            progress: static fn (string $line) => $out->line($line),
            shouldStop: static fn (): bool => $stop,
        );
        try {
            $this->runner->run($runId, $options);
        } catch (ImportInterrupted $e) {
            $out->error(Translator::t('cli.import_takeout.paused', ['reason' => $e->getMessage(), 'id' => $runId]));
            return 130;
        } catch (ImportLocked $e) {
            $out->error($e->getMessage());
            return 1;
        } catch (ImportFailed $e) {
            $out->error(Translator::t('cli.import_takeout.failed', ['reason' => $e->getMessage()]));
            $out->error(Translator::t('cli.import_takeout.after_fix', ['id' => $runId]));
            return 1;
        }
        $report = new ImportReport($this->db);
        $s = $report->computeStats($runId);
        $out->line();
        $out->line(Translator::t('cli.import_takeout.finished', [
            'total' => $s['total'],
            'imported' => $s['imported'],
            'duplicates' => $s['duplicates'],
            'no_json' => $s['without_json'],
            'errors' => $s['errors'],
            'id' => $runId,
        ]));
        $out->table(['cli.col.group', 'cli.col.entries', 'cli.col.taken', 'cli.col.open', 'cli.col.errors', 'cli.col.data'], $report->groupTable($runId));
        foreach ($report->completionLines($runId) as $l) {
            $out->line($l);
        }
        return 0;
    }
}
