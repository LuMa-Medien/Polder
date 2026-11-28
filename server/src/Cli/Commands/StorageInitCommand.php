<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Cli\Command;
use Polder\Storage\Spool;
use Polder\Storage\StoragePool;

final class StorageInitCommand implements Command
{
    use SelectsBox;

    public function __construct(private readonly StoragePool $pool, private readonly Spool $spool)
    {
    }

    public function name(): string
    {
        return 'storage:init';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_init.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $boxIds = $this->selectedBoxes($this->pool, $opts, $out);
        if ($boxIds === null) {
            return 2;
        }
        $this->spool->ensureDirs();
        $out->line(Translator::t('cli.storage_init.spool', ['dir' => $this->spool->root()]));
        foreach ($boxIds as $id) {
            $box = $this->pool->box($id);
            if (!isset($opts['box']) && $id !== StoragePool::PRIMARY && !$box->isAvailable()) {
                // Weitere Boxen legt polder-storage-add samt Marker an; ohne Marker ist der Mount nicht da –
                // dann nichts auf den leeren Mountpunkt schreiben
                $out->line(Translator::t('cli.storage_init.skipped', ['name' => $this->pool->name($id), 'root' => $box->root()]));
                continue;
            }
            $box->initialize();
            // Wurzel der restic-Repositories (Geräte-Backups) neben data/
            $restic = $this->pool->resticDir($id);
            if (!is_dir($restic) && !@mkdir($restic, 0770, true) && !is_dir($restic)) {
                $out->error(Translator::t('cli.storage_init.restic_fail', ['dir' => $restic]));
            }
            $out->line(Translator::t('cli.storage_init.box', ['name' => $this->pool->name($id), 'root' => $box->root(), 'yes' => Translator::t($box->isAvailable() ? 'cli.yes' : 'cli.no')]));
        }
        return 0;
    }
}
