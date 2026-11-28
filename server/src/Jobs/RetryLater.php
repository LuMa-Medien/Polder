<?php

declare(strict_types=1);

namespace Polder\Jobs;

/**
 * Job später erneut ausführen. Standard: zählt nicht als Versuch (z. B. Storage Box gerade weg).
 * Mit $countsAttempt zählt der Aufschub als Versuch – nach max_attempts endet der Job als „failed“
 * (für Zustände, die sich nicht von selbst bessern, z. B. fehlende Quelldatei).
 */
final class RetryLater extends \RuntimeException
{
    public function __construct(string $reason, public readonly int $seconds = 30, public readonly bool $countsAttempt = false)
    {
        parent::__construct($reason);
    }
}
