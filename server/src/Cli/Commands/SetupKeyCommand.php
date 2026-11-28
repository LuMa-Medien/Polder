<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Setup\SetupService;

/** Einrichtungs-Key für den Web-Assistenten erzeugen (ersetzt einen älteren); nur bis zum Abschluss der Einrichtung. */
final class SetupKeyCommand implements Command
{
    public function __construct(private readonly SetupService $setup)
    {
    }

    public function name(): string
    {
        return 'setup:key';
    }

    public function description(): string
    {
        return Translator::t('cli.setup_key.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if ($this->setup->completed()) {
            $out->error(Translator::t('cli.setup_key.done'));
            return 1;
        }
        $key = $this->setup->newKey();
        if (isset($opts['quiet'])) {
            $out->line($key);
            return 0;
        }
        $out->line(Translator::t('cli.setup_key.title'));
        $out->line('');
        $out->line('    ' . $key);
        $out->line('');
        $out->line($this->setup->mode() === 'adopt'
            ? Translator::t('cli.setup_key.adopt')
            : Translator::t('cli.setup_key.new'));
        return 0;
    }
}
