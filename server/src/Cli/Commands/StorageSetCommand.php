<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\StoragePool;

final class StorageSetCommand implements Command
{
    public function __construct(private readonly StoragePool $pool)
    {
    }

    public function name(): string
    {
        return 'storage:set';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_set.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $accepts = $opts['accepts-new'] ?? null;
        if (!isset($args[0]) || !in_array($accepts, ['0', '1'], true)) {
            $out->error(Translator::t('cli.storage_set.usage'));
            return 2;
        }
        $id = $this->pool->resolve($args[0]);
        if ($id === null) {
            $out->error(Translator::t('cli.storage.unknown_box', ['box' => $args[0]]));
            return 2;
        }
        $this->pool->setAcceptsNew($id, $accepts === '1');
        $out->line(Translator::t('cli.storage_set.result', ['name' => $this->pool->name($id), 'state' => Translator::t($accepts === '1' ? 'cli.storage_set.accepts' : 'cli.storage_set.rejects')]));
        if (!$this->pool->hasRoomForNew()) {
            $out->error(Translator::t('cli.storage_set.none_left'));
        }
        return 0;
    }
}
