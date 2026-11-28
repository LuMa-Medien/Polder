<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Db\Migrator;

final class DbMigrateCommand implements Command
{
    public function __construct(private readonly Database $db)
    {
    }

    public function name(): string
    {
        return 'db:migrate';
    }

    public function description(): string
    {
        return Translator::t('cli.db_migrate.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $applied = (new Migrator($this->db, dirname(__DIR__, 3) . '/migrations'))->migrate();
        $out->line($applied === [] ? Translator::t('cli.db_migrate.current') : Translator::t('cli.db_migrate.applied', ['list' => implode(', ', $applied)]));
        return 0;
    }
}
