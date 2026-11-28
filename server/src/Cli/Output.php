<?php

declare(strict_types=1);

namespace Polder\Cli;

use Polder\I18n\Translator;

final class Output
{
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    /**
     * @param resource|null $out Standard: STDOUT (Tests übergeben php://memory)
     * @param resource|null $err Standard: STDERR
     */
    public function __construct($out = null, $err = null)
    {
        $this->out = $out ?? STDOUT;
        $this->err = $err ?? STDERR;
    }

    public function line(string $s = ''): void
    {
        fwrite($this->out, Translator::render($s) . PHP_EOL);
    }

    public function error(string $s): void
    {
        fwrite($this->err, Translator::render($s) . PHP_EOL);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string|int|float|bool|null>> $rows
     */
    public function table(array $headers, array $rows): void
    {
        $cell = static fn (mixed $c): string => is_bool($c) ? Translator::t($c ? 'cli.yes' : 'cli.no') : Translator::render((string) $c);
        $headers = array_map($cell, $headers);
        $rows = array_map(static fn (array $r): array => array_map($cell, array_values($r)), $rows);
        $w = array_map('mb_strlen', $headers);
        foreach ($rows as $r) {
            foreach ($r as $i => $c) {
                $w[$i] = max($w[$i] ?? 0, mb_strlen($c));
            }
        }
        $fmt = function (array $cells) use ($w): string {
            $o = [];
            foreach (array_values($cells) as $i => $c) {
                $o[] = $c . str_repeat(' ', max(0, $w[$i] - mb_strlen($c)));
            }
            return rtrim(implode('  ', $o));
        };
        $this->line($fmt($headers));
        $this->line(implode('  ', array_map(fn ($n) => str_repeat('-', $n), $w)));
        foreach ($rows as $r) {
            $this->line($fmt($r));
        }
    }
}
