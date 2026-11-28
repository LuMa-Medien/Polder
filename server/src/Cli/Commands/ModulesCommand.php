<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Modules\Modules;
use Polder\Setup\InstanceSettings;

/**
 * Module anzeigen und setzen (install.sh, Betrieb): „modules“ zeigt Zustand und Daten, „modules <liste>“ setzt die
 * aktiven Module (Verwaltung → Einstellungen, Schlüssel MODULES), „modules --suggest“ gibt die vorgeschlagene
 * Auswahl für die Übernahme aus (Module mit Daten, sonst alle). Abschalten löscht nichts.
 */
final class ModulesCommand implements Command
{
    public function __construct(private readonly Modules $modules, private readonly InstanceSettings $settings)
    {
    }

    public function name(): string
    {
        return 'modules';
    }

    public function description(): string
    {
        return Translator::t('cli.modules.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if (isset($opts['suggest'])) {
            $out->line(implode(',', $this->modules->suggested()));
            return 0;
        }
        if (isset($args[0])) {
            $chosen = Modules::parse($args[0]);
            $given = array_filter(array_map('trim', explode(',', $args[0])), static fn (string $s): bool => $s !== '');
            if ($chosen === [] || count($chosen) !== count(array_unique(array_map('strtolower', $given)))) {
                $out->error(Translator::t('cli.modules.at_least_one', ['ids' => implode(', ', Modules::ids())]));
                return 2;
            }
            $this->settings->set(Modules::SETTING, implode(',', $chosen));
            if (!isset($opts['quiet'])) {
                $out->line(Translator::t('cli.modules.active', ['list' => implode(', ', $chosen)]));
            }
            return 0;
        }
        $d = $this->modules->describe();
        foreach ($d['modules'] as $m) {
            $out->line(Translator::t('cli.modules.row', ['id' => str_pad((string) $m['id'], 10), 'state' => str_pad(Translator::t($m['enabled'] ? 'cli.modules.on' : 'cli.modules.off'), 6), 'data' => Translator::t($m['hasData'] ? 'cli.modules.has_data' : 'cli.modules.no_data')]));
        }
        return 0;
    }
}
