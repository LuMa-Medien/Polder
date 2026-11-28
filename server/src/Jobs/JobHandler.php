<?php

declare(strict_types=1);

namespace Polder\Jobs;

interface JobHandler
{
    /**
     * Führt einen Job aus. Ausnahmen → Wiederholung mit Backoff;
     * RetryLater → Wiederholung ohne Zählung des Versuchs.
     *
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): void;
}
