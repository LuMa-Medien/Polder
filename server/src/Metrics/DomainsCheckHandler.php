<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Jobs\JobHandler;

/**
 * Job „domains.check“ (Queue maintenance, täglich): Ablauf der Domain-Registrierungen per RDAP (DomainExpiry::run).
 */
final class DomainsCheckHandler implements JobHandler
{
    public function __construct(private readonly DomainExpiry $domains)
    {
    }

    public function handle(array $payload): void
    {
        $this->domains->run();
    }
}
