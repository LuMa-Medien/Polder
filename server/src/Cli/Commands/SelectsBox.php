<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\StoragePool;

/** Option --box=<name|nr> für storage:*-Befehle: eine Box oder (ohne Option) alle. */
trait SelectsBox
{
    /**
     * @param array<string, string|bool> $opts
     * @return list<int>|null null = ungültige Angabe (Meldung ist schon ausgegeben)
     */
    private function selectedBoxes(StoragePool $pool, array $opts, Output $out): ?array
    {
        if (!isset($opts['box'])) {
            return $pool->ids();
        }
        $id = is_string($opts['box']) ? $pool->resolve($opts['box']) : null;
        if ($id === null) {
            $out->error(Translator::t('cli.storage.unknown_box', ['box' => is_string($opts['box']) ? $opts['box'] : '']));
            return null;
        }
        return [$id];
    }
}
