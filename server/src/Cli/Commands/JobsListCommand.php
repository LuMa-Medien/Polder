<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;

final class JobsListCommand implements Command
{
    private const STATES = ['queued', 'running', 'done', 'failed'];

    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'jobs:list';
    }

    public function description(): string
    {
        return Translator::t('cli.jobs_list.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $where = [];
        $params = [];
        if (isset($opts['state'])) {
            if (!in_array($opts['state'], self::STATES, true)) {
                $out->error(Translator::t('cli.jobs_list.state_arg', ['states' => implode('|', self::STATES)]));
                return 2;
            }
            $where[] = 'state = ?';
            $params[] = (string) $opts['state'];
        } else {
            $where[] = "state <> 'done'";
        }
        if (isset($opts['queue'])) {
            $where[] = 'queue = ?';
            $params[] = (string) $opts['queue'];
        }
        $params[] = isset($opts['limit']) ? max(1, (int) $opts['limit']) : 50;
        $rows = $this->db->all(
            "SELECT id, queue, type, state, attempts, max_attempts, to_char(run_after, 'YYYY-MM-DD HH24:MI') AS run_after,
                    payload::text AS payload, last_error
             FROM jobs WHERE " . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT ?',
            $params,
        );
        if ($rows === []) {
            $out->line(Translator::t('cli.jobs_list.none'));
            return 0;
        }
        $out->table(['cli.col.id', 'cli.col.queue', 'cli.col.type', 'cli.col.state', 'cli.col.attempts', 'cli.col.from', 'cli.col.payload', 'cli.col.last_error'], array_map(fn (array $r): array => [
            (int) $r['id'], (string) $r['queue'], (string) $r['type'], (string) $r['state'],
            $r['attempts'] . '/' . $r['max_attempts'], $r['run_after'], mb_substr((string) $r['payload'], 0, 60),
            mb_substr(str_replace("\n", ' ', (string) $r['last_error']), 0, 80),
        ], $rows));
        return 0;
    }
}
