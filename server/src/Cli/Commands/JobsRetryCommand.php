<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;

final class JobsRetryCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'jobs:retry';
    }

    public function description(): string
    {
        return Translator::t('cli.jobs_retry.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if (isset($opts['all-failed'])) {
            $ids = array_map(fn (array $r): int => (int) $r['id'], $this->db->all("SELECT id FROM jobs WHERE state = 'failed' ORDER BY id"));
        } elseif (isset($args[0]) && ctype_digit($args[0])) {
            $ids = [(int) $args[0]];
        } else {
            $out->error(Translator::t('cli.jobs_retry.usage'));
            return 2;
        }
        $retried = 0;
        $skipped = 0;
        foreach ($ids as $id) {
            // Gibt es schon einen wartenden Job mit gleichem unique_key, wäre ein zweiter überflüssig
            $n = $this->db->exec(
                "UPDATE jobs j SET state = 'queued', attempts = 0, run_after = now(), last_error = NULL, finished_at = NULL, locked_by = NULL
                 WHERE j.id = ? AND j.state = 'failed'
                   AND (j.unique_key IS NULL OR NOT EXISTS (
                        SELECT 1 FROM jobs o WHERE o.unique_key = j.unique_key AND o.state IN ('queued', 'running') AND o.id <> j.id))",
                [$id],
            );
            $n > 0 ? $retried++ : $skipped++;
        }
        $queues = $this->db->all("SELECT DISTINCT queue FROM jobs WHERE state = 'queued' AND run_after <= now()");
        foreach ($queues as $q) {
            $this->db->exec('SELECT pg_notify(?, ?)', [\Polder\Jobs\JobQueue::channel((string) $q['queue']), $q['queue']]);
        }
        $out->line(Translator::t('cli.jobs_retry.done', ['n' => $retried, 'skipped' => $skipped > 0 ? Translator::t('cli.jobs_retry.skipped', ['n' => $skipped]) : '']));
        return $retried > 0 || $ids === [] ? 0 : 1;
    }
}
