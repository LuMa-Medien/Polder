<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\RecoveryScanner;
use Polder\Storage\StoragePool;

final class RecoverScanCommand implements Command
{
    use SelectsBox;

    public function __construct(private readonly RecoveryScanner $scanner, private readonly StoragePool $pool)
    {
    }

    public function name(): string
    {
        return 'recover:scan';
    }

    public function description(): string
    {
        return Translator::t('cli.recover_scan.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $dry = isset($opts['dry-run']);
        $boxIds = $this->selectedBoxes($this->pool, $opts, $out);
        if ($boxIds === null) {
            return 2;
        }
        try {
            $r = $this->scanner->scan($dry, fn (string $msg) => $out->line($msg), isset($opts['box']) ? $boxIds[0] : null);
        } catch (\Throwable $e) {
            $out->error(Translator::t('cli.abort', ['reason' => $e->getMessage()]));
            if (!isset($opts['box'])) {
                $out->error(Translator::t('cli.recover_scan.one_box'));
            }
            return 1;
        }
        $out->line(Translator::t($dry ? 'cli.recover_scan.dry' : 'cli.recover_scan.complete'));
        $out->line(Translator::t('cli.recover_scan.l_boxes', ['v' => implode(', ', $r['boxes'])]));
        $out->line(Translator::t('cli.recover_scan.l_files', ['v' => $r['files']]));
        $out->line(Translator::t('cli.recover_scan.l_originals', ['what' => Translator::t($dry ? 'cli.recover_scan.restorable' : 'cli.recover_scan.restored'), 'n' => $r['originals'], 'existing' => $r['originals_existing']]));
        $out->line(Translator::t('cli.recover_scan.l_users', ['n' => $r['users_created']]));
        $out->line(Translator::t('cli.recover_scan.l_packs', ['n' => $r['packs'], 'existing' => $r['packs_existing'], 'previews' => $r['previews']]));
        $out->line(Translator::t('cli.recover_scan.not_included'));
        if ($r['errors'] !== []) {
            $out->line(Translator::t('cli.recover_scan.errors', ['n' => count($r['errors'])]));
            foreach (array_slice($r['errors'], 0, 200) as $e) {
                $out->line('  ' . $e);
            }
        }
        return $r['errors'] === [] ? 0 : 1;
    }
}
