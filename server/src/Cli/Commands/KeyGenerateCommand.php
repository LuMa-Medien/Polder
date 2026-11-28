<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Config\Config;
use Polder\Crypto\KeyRing;

final class KeyGenerateCommand implements Command
{
    public function __construct(private readonly Config $config)
    {
    }

    public function name(): string
    {
        return 'key:generate';
    }

    public function description(): string
    {
        return Translator::t('cli.key_generate.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        $version = isset($opts['version']) ? (int) $opts['version'] : $this->config->int('KEK_CURRENT_VERSION', 1);
        $dir = $this->config->path('KEY_DIR');
        $b64 = KeyRing::generate($dir, $version);
        $out->line(Translator::t('cli.key_generate.created', ['version' => $version, 'dir' => $dir]));
        $out->line('');
        $out->line(Translator::t('cli.key_generate.backup_now'));
        $out->line('');
        $out->line("kek-$version: $b64");
        return 0;
    }
}
