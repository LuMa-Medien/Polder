<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Jobs\JobHandler;
use Psr\Log\LoggerInterface;

/**
 * Job „metrics.rollup“ (Scheduler, in jedem Takt direkt): Dashboard-Messwerte zu Stunden/Tagen verdichten und
 * nach der Aufbewahrung löschen (MetricsStore::rollup), lange nicht gemeldete ignorierte Zertifikate entfernen
 * (OpsDetails::purge) und Ausfälle der Server nach 365 Tagen (Connectivity::purge). Nur Datenbank, wenige Zeilen je Lauf.
 */
final class MetricsRollupHandler implements JobHandler
{
    public function __construct(
        private readonly MetricsStore $metrics,
        private readonly OpsDetails $opsDetails,
        private readonly LoggerInterface $log,
        private readonly Connectivity $connectivity,
        private readonly OpsChanges $changes,
    ) {
    }

    public function handle(array $payload): void
    {
        $r = $this->metrics->rollup();
        // ignorierte Zertifikate, die der Agent seit 30 Tagen nicht mehr meldet
        $r['certIgnoresPurged'] = $this->opsDetails->purge();
        // Ausfälle der Server nach 365 Tagen
        $r['outagesPurged'] = $this->connectivity->purge();
        // Änderungsverlauf nach 90 Tagen
        $r['changesPurged'] = $this->changes->purge();
        $this->log->debug('Dashboard-Messwerte verdichtet', $r);
    }
}
