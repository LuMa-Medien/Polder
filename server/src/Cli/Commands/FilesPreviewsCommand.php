<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Files\FilePreviewBackfill;
use Polder\Files\FilePreviews;

/**
 * Vorschauen für Dateien: Stand anzeigen (--status, Standard), sofort N Dateien nachziehen (--backfill-now=N, ohne
 * Verteilung über die Stunde; zählt nicht gegen FILE_PREVIEW_BACKFILL_PER_HOUR) und fehlgeschlagene erneut versuchen
 * (--retry-failed, z. B. nach dem Nachinstallieren eines Decoders).
 */
final class FilesPreviewsCommand implements Command
{
    public function __construct(
        private readonly FilePreviewBackfill $backfill,
        private readonly Database $db,
    ) {
    }

    public function name(): string
    {
        return 'files:previews';
    }

    public function description(): string
    {
        return Translator::t('cli.files_previews.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if (isset($opts['retry-failed'])) {
            $n = $this->db->exec(
                "UPDATE file_previews SET state = 'pending', attempts = 0, last_error = NULL, lane = 1, updated_at = now() WHERE state = 'failed'",
            );
            $out->line(Translator::t('cli.files_previews.retry', ['n' => $n]));
        }
        if (isset($opts['backfill-now'])) {
            $n = $opts['backfill-now'];
            if (!is_string($n) || !ctype_digit($n) || (int) $n < 1 || (int) $n > 100000) {
                $out->error(Translator::t('cli.files_previews.backfill_arg'));
                return 2;
            }
            $r = $this->backfill->run((int) $n, 0);
            $out->line(Translator::t('cli.files_previews.backfill', ['found' => $r['found'], 'queued' => $r['queued']]));
        }
        if (isset($opts['status']) || (!isset($opts['backfill-now']) && !isset($opts['retry-failed']))) {
            $s = $this->backfill->status();
            $out->table(['cli.col.state', 'cli.col.track', 'cli.col.count'], array_map(
                static fn (array $r): array => [$r['state'], Translator::t($r['lane'] === 0 ? 'cli.files_previews.lane_now' : 'cli.files_previews.lane_throttled'), (string) $r['n']],
                $s['counts'],
            ));
            $out->line(Translator::t('cli.files_previews.jobs', ['job' => FilePreviews::JOB, 'n' => $s['jobs']]));
            $out->line(Translator::t('cli.files_previews.walk', ['state' => $s['walk_done'] ? Translator::t('cli.yes') : Translator::t('cli.files_previews.walk_no', ['cursor' => $s['walk_cursor'] ?? Translator::t('cli.files_previews.start')])]));
            $out->line(Translator::t('cli.files_previews.throttle', ['n' => $s['per_hour']]));
        }
        return 0;
    }
}
