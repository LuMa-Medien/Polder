<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Import\ImportReport;
use Polder\Import\ImportRunner;

final class ImportStatusCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'import:status';
    }

    public function description(): string
    {
        return Translator::t('cli.import_status.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $runId = $args[0] ?? '';
        if ($runId === '') {
            $rows = $this->db->all('SELECT id, user_id, state, stats, products, started_at, finished_at FROM import_runs ORDER BY started_at DESC LIMIT 20');
            if ($rows === []) {
                $out->line(Translator::t('cli.import_status.none'));
                return 0;
            }
            $table = [];
            foreach ($rows as $r) {
                $st = json_decode((string) $r['stats'], true) ?: [];
                $table[] = [$r['id'], $r['user_id'], $r['state'], implode(',', ImportRunner::parseProducts($r['products'])), self::progress($st), (string) $r['started_at']];
            }
            $out->table(['cli.col.run', 'cli.col.user', 'cli.col.phase', 'cli.col.products', 'cli.col.progress', 'cli.col.started'], $table);
            return 0;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $runId) !== 1) {
            $out->error(Translator::t('cli.import_status.bad_id'));
            return 2;
        }
        $r = $this->db->one('SELECT * FROM import_runs WHERE id = ?', [$runId]);
        if ($r === null) {
            $out->error(Translator::t('cli.import.run_missing', ['id' => $runId]));
            return 1;
        }
        $st = json_decode((string) $r['stats'], true) ?: [];
        $out->line(Translator::t('cli.import_status.l_run', ['v' => $r['id']]));
        $out->line(Translator::t('cli.import_status.l_user', ['v' => $r['user_id']]));
        $out->line(Translator::t('cli.import_status.l_source', ['v' => $r['source_dir']]));
        $out->line(Translator::t('cli.import_status.l_products', ['v' => implode(', ', ImportRunner::parseProducts($r['products']))]));
        if ($r['staging_dir'] !== null) {
            $out->line(Translator::t('cli.import_status.l_staging', ['v' => $r['staging_dir']]));
        }
        $out->line(Translator::t('cli.import_status.l_phase', ['v' => $r['state'] . (self::progress($st) !== '' ? ' (' . self::progress($st) . ')' : '')]));
        $out->line(Translator::t('cli.import_status.l_started', ['v' => $r['started_at'] . ($r['finished_at'] !== null ? Translator::t('cli.import_status.finished', ['at' => $r['finished_at']]) : '')]));
        if (!empty($st['error'])) {
            $out->line(Translator::t('cli.import_status.l_error', ['v' => $st['error']]));
        }
        $job = $this->db->one(
            "SELECT state, attempts, last_error FROM jobs WHERE type = 'import.run' AND payload->>'run_id' = ? ORDER BY id DESC LIMIT 1",
            [$runId],
        );
        if ($job !== null) {
            $out->line(Translator::t('cli.import_status.l_job', ['state' => $job['state'], 'attempts' => $job['attempts'], 'err' => $job['last_error'] ? ' – ' . mb_substr((string) $job['last_error'], 0, 120) : '']));
        }
        $out->line();
        $report = new ImportReport($this->db);
        $out->line(Translator::t('cli.import_status.by_group'));
        $out->table(['cli.col.group', 'cli.col.entries', 'cli.col.taken', 'cli.col.open', 'cli.col.errors', 'cli.col.data'], $report->groupTable($runId));
        $out->line();
        $counts = $report->stateCounts($runId);
        $out->line(Translator::t('cli.import_status.by_state'));
        $out->table(['cli.col.state', 'cli.col.count'], array_map(fn ($k, $v) => [$k, $v], array_keys($counts), array_values($counts)));
        if ($r['state'] === 'done') {
            $s = (new ImportReport($this->db))->computeStats($runId);
            $out->line();
            $out->line(Translator::t('cli.import_status.stats', [
                'total' => $s['total'],
                'imported' => $s['imported'],
                'duplicates' => $s['duplicates'],
                'no_json' => $s['without_json'],
                'errors' => $s['errors'],
                'gb' => sprintf('%.2f', $s['bytes'] / 1073741824),
            ]));
        }
        $out->line();
        foreach ($report->completionLines($runId) as $l) {
            $out->line($l);
        }
        return 0;
    }

    /** @param array<string, mixed> $st */
    private static function progress(array $st): string
    {
        $p = $st['progress'] ?? null;
        if (is_array($p) && isset($p['done'], $p['total'])) {
            return Translator::t('cli.import_status.phase_progress', ['phase' => (string) ($p['phase'] ?? ''), 'done' => (int) $p['done'], 'total' => (int) $p['total']]);
        }
        if (isset($st['imported'], $st['total'])) {
            return Translator::t('cli.import_status.imported_of', ['done' => (int) $st['imported'], 'total' => (int) $st['total']]);
        }
        return '';
    }
}
