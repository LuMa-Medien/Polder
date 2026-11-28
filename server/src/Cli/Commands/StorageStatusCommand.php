<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;

final class StorageStatusCommand implements Command
{
    use SelectsBox;

    public function __construct(
        private readonly Database $db,
        private readonly StoragePool $pool,
        private readonly Spool $spool,
        private readonly Config $config,
        private readonly KeyRing $keys,
    ) {
    }

    public function name(): string
    {
        return 'storage:status';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_status.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $boxIds = $this->selectedBoxes($this->pool, $opts, $out);
        if ($boxIds === null) {
            return 2;
        }
        $available = true;
        foreach ($boxIds as $id) {
            $box = $this->pool->box($id);
            $up = $box->isAvailable();
            // Box ohne Daten (z. B. neu, noch leer) macht den Status nicht schlecht
            $available = $available && ($up || !$this->pool->hasData($id));
            $watchdog = trim((string) @file_get_contents($box->stateFile()));
            $out->line(Translator::t('cli.storage_status.box', ['name' => $this->pool->name($id), 'state' => Translator::t($up ? 'cli.storage_status.reachable' : 'cli.storage_status.unreachable'), 'root' => $box->root(), 'watchdog' => $watchdog !== '' ? "  Watchdog: $watchdog" : '', 'verify' => $up && !$box->isVerifyAvailable() ? '  ' . Translator::t('cli.storage_status.verify_unreachable', ['root' => $box->verifyRoot()]) : '']));
        }
        $free = $this->spool->freePercent();
        $out->line(Translator::t('cli.storage_status.spool', [
            'free' => sprintf('%.1f', $free),
            'warn' => $this->config->int('SPOOL_WARN_FREE_PERCENT', 25),
            'min' => $this->config->int('SPOOL_MIN_FREE_PERCENT', 15),
            'root' => $this->spool->root(),
        ]));
        $out->line();

        // Mit --box nur Blobs dieser Box; sonst alle, nach Box gruppiert („Spool“ = noch auf keiner Box)
        $filter = isset($opts['box']) ? ' AND box_id = ' . $boxIds[0] : '';
        $out->line(Translator::t('cli.storage_status.blobs'));
        $rows = $this->db->all(
            "SELECT coalesce(s.name, 'Spool') AS box, b.kind, b.state, count(*) AS n, coalesce(sum(b.size_plain), 0) AS bytes,
                    min(b.created_at) AS oldest
             FROM blobs b LEFT JOIN storage_boxes s ON s.id = b.box_id WHERE true $filter
             GROUP BY b.box_id, s.name, b.kind, b.state ORDER BY b.box_id NULLS FIRST, b.kind, b.state",
        );
        $out->table(['cli.col.box', 'cli.col.kind', 'cli.col.state', 'cli.col.count', 'cli.col.gb', 'cli.col.oldest'], array_map(fn (array $r): array => [
            (string) $r['box'], (string) $r['kind'], (string) $r['state'], (int) $r['n'], sprintf('%.2f', (int) $r['bytes'] / 1e9),
            substr((string) $r['oldest'], 0, 16),
        ], $rows));
        $never = (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'verified' AND last_scrubbed_at IS NULL$filter");
        $oldest = $this->db->value("SELECT min(last_scrubbed_at) FROM blobs WHERE state = 'verified'$filter");
        $out->line(Translator::t('cli.storage_status.scrub', ['never' => $never, 'oldest' => $oldest === null ? '–' : substr((string) $oldest, 0, 16)]));
        $out->line();

        // Hauptschlüssel-Versionen: gibt es noch Dateien mit einer älteren Version?
        $current = $this->keys->currentVersion();
        $versions = $this->db->all(
            "SELECT kek_version, count(*) AS n FROM blobs WHERE state NOT IN ('deleting', 'deleted') AND kek_version IS NOT NULL$filter
             GROUP BY kek_version ORDER BY kek_version",
        );
        $old = 0;
        $parts = [];
        foreach ($versions as $v) {
            $parts[] = 'v' . (int) $v['kek_version'] . ': ' . (int) $v['n'];
            if ((int) $v['kek_version'] !== $current) {
                $old += (int) $v['n'];
            }
        }
        $out->line(Translator::t('cli.storage_status.kek', ['current' => $current, 'parts' => $parts === [] ? '' : ' (' . implode(', ', $parts) . ')', 'old' => $old > 0 ? ' – ' . Translator::t('cli.storage_status.kek_old', ['n' => $old, 'current' => $current]) : ' – ' . Translator::t('cli.storage_status.kek_none_old')]));
        $out->line();

        $failedBlobs = $this->db->all(
            "SELECT id, kind, coalesce(last_error, '') AS last_error, coalesce(last_scrubbed_at, stored_at, created_at) AS at
             FROM blobs WHERE state = 'failed'$filter ORDER BY id LIMIT 50",
        );
        if ($failedBlobs !== []) {
            $out->line(Translator::t('cli.storage_status.bad_blobs'));
            $out->table(['cli.col.blob', 'cli.col.kind', 'cli.col.since', 'cli.col.last_error'], array_map(fn (array $r): array => [
                (string) $r['id'], (string) $r['kind'], substr((string) $r['at'], 0, 16), mb_substr((string) $r['last_error'], 0, 120),
            ], $failedBlobs));
            $out->line(Translator::t('cli.storage_status.recovery'));
            $out->line();
        }

        $out->line(Translator::t('cli.storage_status.jobs'));
        $jobs = $this->db->all(
            "SELECT queue, count(*) FILTER (WHERE state = 'queued') AS queued,
                    count(*) FILTER (WHERE state = 'queued' AND run_after <= now()) AS due,
                    count(*) FILTER (WHERE state = 'running') AS running,
                    count(*) FILTER (WHERE state = 'failed') AS failed
             FROM jobs GROUP BY queue ORDER BY queue",
        );
        $out->table(['cli.col.queue', 'cli.col.queued', 'cli.col.due', 'cli.col.running', 'cli.col.failed'], array_map(fn (array $r): array => [
            (string) $r['queue'], (int) $r['queued'], (int) $r['due'], (int) $r['running'], (int) $r['failed'],
        ], $jobs));
        $failed = (int) $this->db->value("SELECT count(*) FROM jobs WHERE state = 'failed'");
        if ($failed > 0) {
            $out->line(Translator::t('cli.storage_status.failed_jobs', ['n' => $failed]));
        }
        $badBlobs = (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'failed'$filter");
        return $available && $badBlobs === 0 ? 0 : 1;
    }
}
