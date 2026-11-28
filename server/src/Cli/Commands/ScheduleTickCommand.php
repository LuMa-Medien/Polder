<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Maintenance\Scheduler;

final class ScheduleTickCommand implements Command
{
    public function __construct(private readonly Scheduler $scheduler)
    {
    }

    public function name(): string
    {
        return 'schedule:tick';
    }

    public function description(): string
    {
        return Translator::t('cli.schedule_tick.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $planned = $this->scheduler->tick();
        $out->line($planned === [] ? Translator::t('cli.schedule_tick.nothing') : Translator::t('cli.schedule_tick.planned', ['list' => implode(', ', $planned)]));
        return 0;
    }
}
