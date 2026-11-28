<?php

declare(strict_types=1);

namespace Polder\Cli;

interface Command
{
    public function name(): string;

    public function description(): string;

    /**
     * @param list<string> $args Positionsargumente
     * @param array<string, string|bool> $opts --key=value bzw. --flag
     * @return int Exit-Code
     */
    public function run(array $args, array $opts, Output $out): int;
}
