<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Settings\SettingsRegistry;

/**
 * Wirksamen Wert einer Einstellung ausgeben (Verwaltung vor polder.env vor Standard), z. B. für
 * deploy/bin/polder-build-clients. Geheime Werte werden nie ausgegeben.
 */
final class SettingsGetCommand implements Command
{
    public function __construct(private readonly Config $config)
    {
    }

    public function name(): string
    {
        return 'settings:get';
    }

    public function description(): string
    {
        return Translator::t('cli.settings_get.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $key = $args[0] ?? '';
        $defs = SettingsRegistry::all();
        if (!isset($defs[$key])) {
            $out->error(Translator::t('cli.settings_get.unknown', ['list' => implode(', ', array_keys($defs))]));
            return 2;
        }
        $v = $this->config->get($key, $defs[$key]['default'] ?? null);
        if (SettingsRegistry::isSecret($key)) {
            $out->line(Translator::t($v === null ? 'cli.settings_get.empty' : 'cli.settings_get.set'));
            return 0;
        }
        $out->line($v ?? '');
        return 0;
    }
}
