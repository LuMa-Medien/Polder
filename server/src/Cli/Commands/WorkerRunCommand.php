<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Jobs\WorkerRunner;

final class WorkerRunCommand implements Command
{
    public function __construct(private readonly WorkerRunner $runner)
    {
    }

    public function name(): string
    {
        return 'worker:run';
    }

    public function description(): string
    {
        return Translator::t('cli.worker_run.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $queue = $args[0] ?? '';
        if ($queue === '') {
            $out->error(Translator::t('cli.worker_run.queue_missing'));
            return 2;
        }
        $once = isset($opts['once']);
        $max = $once ? 1 : (int) ($opts['max-jobs'] ?? 500);
        // --once: genau ein Job, ohne Mindestlaufzeit (Tests, Handbetrieb)
        return $this->runner->run($queue, $max, WorkerRunner::MAX_MEMORY_MB, $once ? 0 : WorkerRunner::MIN_RUNTIME);
    }
}
