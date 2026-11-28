<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Import\ImportReport;
use Polder\Import\TakeoutPacker;

final class ImportReportCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'import:report';
    }

    public function description(): string
    {
        return Translator::t('cli.import_report.desc');
    }

    /**
     * Zusatz für eine in Stücke geteilte Datei: „ (Stücke .001–.004, 2 übernommen)“.
     *
     * @param array<string, mixed> $a
     */
    private static function pieces(array $a): string
    {
        if ($a['piece_bytes'] === null || $a['xz_bytes'] === null || $a['file_name'] === null) {
            return '';
        }
        $n = max(1, intdiv((int) $a['xz_bytes'] + (int) $a['piece_bytes'] - 1, (int) $a['piece_bytes']));
        $last = TakeoutPacker::pieceName('', $n, $n);
        return Translator::t('cli.import_report.pieces', ['first' => TakeoutPacker::pieceName('', 1, $n), 'last' => $last, 'done' => (int) $a['pieces_done']]);
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $runId = $args[0] ?? '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $runId) !== 1) {
            $out->error(Translator::t('cli.import_report.usage'));
            return 2;
        }
        $run = $this->db->one('SELECT state FROM import_runs WHERE id = ?', [$runId]);
        if ($run === null) {
            $out->error(Translator::t('cli.import.run_missing', ['id' => $runId]));
            return 1;
        }
        $report = new ImportReport($this->db);
        $s = $report->computeStats($runId);
        $problems = $report->problems($runId);

        $out->line(Translator::t('cli.import_report.title', ['id' => $runId, 'state' => $run['state']]));
        $out->line();
        $out->table(['cli.col.metric', 'cli.col.count'], [
            [Translator::t('cli.import_report.m_total'), $s['total']],
            [Translator::t('cli.import_report.m_imported'), $s['imported']],
            [Translator::t('cli.import_report.m_duplicates'), $s['duplicates']],
            [Translator::t('cli.import_report.m_no_json'), $s['without_json']],
            [Translator::t('cli.import_report.m_ambiguous'), $s['ambiguous']],
            [Translator::t('cli.import_report.m_errors'), $s['errors']],
            [Translator::t('cli.import_report.m_skipped'), $s['skipped']],
            [Translator::t('cli.import_report.m_orphan'), $s['orphan_json']],
            [Translator::t('cli.import_report.m_albums'), $s['albums']],
            [Translator::t('cli.import_report.m_mb'), (int) round($s['bytes'] / 1048576)],
        ]);
        $out->line();
        $out->line(Translator::t('cli.import.groups'));
        $out->table(['cli.col.group', 'cli.col.entries', 'cli.col.taken', 'cli.col.open', 'cli.col.errors', 'cli.col.data'], $report->groupTable($runId));
        $archives = $this->db->all(
            "SELECT product, part, state, file_name, entries, tar_bytes, xz_bytes, piece_bytes, pieces_done FROM import_packs WHERE run_id = ? ORDER BY product, part",
            [$runId],
        );
        if ($archives !== []) {
            $out->line();
            $out->line(Translator::t('cli.import_report.archives'));
            $out->table(['cli.col.product', 'cli.col.file', 'cli.col.entries', 'cli.col.uncompressed', 'cli.col.xz', 'cli.col.state'], array_map(static fn (array $a): array => [
                $a['product'],
                ($a['file_name'] ?? Translator::t('cli.import_report.part', ['n' => $a['part']])) . self::pieces($a),
                $a['entries'],
                ImportReport::size((int) $a['tar_bytes']),
                $a['xz_bytes'] !== null ? ImportReport::size((int) $a['xz_bytes']) : '',
                $a['state'],
            ], $archives));
        }
        $out->line();
        foreach ($report->completionLines($runId) as $l) {
            $out->line($l);
        }

        if (isset($opts['csv'])) {
            $file = is_string($opts['csv']) ? $opts['csv'] : '';
            if ($file === '') {
                $out->error(Translator::t('cli.import_report.csv_arg'));
                return 2;
            }
            $fh = @fopen($file, 'wb');
            if ($fh === false) {
                $out->error(Translator::t('cli.import_report.csv_unwritable', ['file' => $file]));
                return 1;
            }
            fputcsv($fh, [Translator::t('import.csv.category'), 'ZIP', Translator::t('import.csv.entry'), Translator::t('import.csv.reason')], ',', '"', '');
            foreach ($problems as $p) {
                fputcsv($fh, [Translator::t($p['category']), $p['zip'], $p['entry'], $p['reason']], ',', '"', '');
            }
            fclose($fh);
            $out->line();
            $out->line(Translator::t('cli.import_report.csv_written', ['n' => count($problems), 'file' => $file]));
            return 0;
        }

        $out->line();
        if ($problems === []) {
            $out->line(Translator::t('cli.import_report.no_problems'));
            return 0;
        }
        $out->line(Translator::t('cli.import_report.problems', ['n' => count($problems)]));
        $out->table(['cli.col.category', 'cli.col.path', 'cli.col.reason'], array_map(
            static fn (array $p): array => [$p['category'], ($p['zip'] !== '' && $p['zip'] !== '.' ? $p['zip'] . ' : ' : '') . $p['entry'], $p['reason']],
            $problems,
        ));
        return 0;
    }
}
