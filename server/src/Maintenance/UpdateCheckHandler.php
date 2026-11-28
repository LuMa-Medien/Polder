<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use Polder\Jobs\JobHandler;

/**
 * Job „update.check“ (Queue maintenance, täglich): neueste Polder-Version abfragen (UpdateCheck::run).
 */
final class UpdateCheckHandler implements JobHandler
{
    public function __construct(private readonly UpdateCheck $check)
    {
    }

    public function handle(array $payload): void
    {
        $this->check->run();
    }
}
