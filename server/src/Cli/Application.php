<?php

declare(strict_types=1);

namespace Polder\Cli;

use Polder\I18n\Translator;
use Psr\Container\ContainerInterface;

/**
 * Minimaler CLI-Rahmen. Befehle werden in config/commands.php registriert.
 */
final class Application
{
    /** @param list<class-string<Command>> $commands */
    public function __construct(private readonly ContainerInterface $container, private readonly array $commands)
    {
    }

    /** @param list<string> $argv */
    public function run(array $argv, ?Output $out = null): int
    {
        array_shift($argv);
        // Sprache der Ausgaben: --lang=de|en, sonst POLDER_LANG/LC_ALL/LANG (de* → de), sonst Standard der Instanz
        $forced = null;
        foreach ($argv as $i => $a) {
            if (str_starts_with($a, '--lang=')) {
                $forced = substr($a, 7);
                unset($argv[$i]);
            }
        }
        $argv = array_values($argv);
        $forced ??= getenv('POLDER_LANG') ?: null;
        if ($forced === null) {
            foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $v) {
                $e = getenv($v);
                if (is_string($e) && $e !== '' && $e !== 'C' && $e !== 'POSIX') {
                    $forced = $e;
                    break;
                }
            }
        }
        $previous = Translator::forced();
        Translator::force($forced);
        try {
            return $this->dispatch($argv, $out ?? new Output());
        } finally {
            Translator::force($previous);
        }
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv, Output $out): int
    {
        $name = array_shift($argv);
        $map = [];
        foreach ($this->commands as $class) {
            /** @var Command $cmd */
            $cmd = $this->container->get($class);
            $map[$cmd->name()] = $cmd;
        }
        ksort($map);
        if ($name === null || $name === 'help' || $name === '--help') {
            $out->line(Translator::t('cli.help.title'));
            $out->line(Translator::t('cli.help.usage'));
            $out->line();
            foreach ($map as $n => $cmd) {
                $out->line(sprintf('  %-22s %s', $n, $cmd->description()));
            }
            return 0;
        }
        if (!isset($map[$name])) {
            $out->error(Translator::t('cli.unknown_command', ['name' => $name]));
            return 2;
        }
        [$args, $opts] = self::parse($argv);
        return $map[$name]->run($args, $opts, $out);
    }

    /**
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    public static function parse(array $argv): array
    {
        $args = [];
        $opts = [];
        foreach ($argv as $a) {
            if (str_starts_with($a, '--')) {
                $kv = explode('=', substr($a, 2), 2);
                $opts[$kv[0]] = $kv[1] ?? true;
            } else {
                $args[] = $a;
            }
        }
        return [$args, $opts];
    }
}
