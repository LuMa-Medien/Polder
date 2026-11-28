<?php

declare(strict_types=1);

namespace Polder\Jobs;

/**
 * Gemeinsamer Halt-Wunsch im Worker-Prozess (SIGTERM/SIGINT): lange Jobs wie der Takeout-Import
 * prüfen ihn zwischen zwei Dateien und unterbrechen sauber.
 */
final class StopSignal
{
    private bool $requested = false;

    public function request(): void
    {
        $this->requested = true;
    }

    public function requested(): bool
    {
        return $this->requested;
    }
}
