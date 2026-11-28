<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Metrics\Connectivity;
use Polder\Metrics\ConnectivityInput;
use PHPUnit\Framework\TestCase;

/** Erkennung von Ausfällen und Verfügbarkeit (reine Logik, ohne Datenbank). */
final class ConnectivityTest extends TestCase
{
    /** 2026-11-08T10:30:00Z */
    private const T = 1_794_133_800;

    public function testGapsBelowTheLimitAreNoOutage(): void
    {
        self::assertNull(Connectivity::detect(null, self::T, null, null, null, null), 'erster Kontakt');
        self::assertNull(Connectivity::detect(self::T - 20, self::T, null, null, null, null));
        self::assertNull(Connectivity::detect(self::T - Connectivity::GAP_SECONDS, self::T, null, null, null, null), 'genau an der Grenze');
        self::assertSame(['start' => self::T - 91, 'end' => self::T, 'cause' => 'network'],
            Connectivity::detect(self::T - 91, self::T, null, null, null, null));
    }

    public function testCauseRebootVsAgentRestartVsNetwork(): void
    {
        $seen = self::T - 600;
        $boot = self::T - 86400 * 10;
        $agent = self::T - 86400;
        // nichts geändert: Netz
        self::assertSame('network', Connectivity::cause($seen, $boot, $boot + 3, $agent, $agent));
        // Startzeit des Rechners schwankt um wenige Sekunden: kein Neustart
        self::assertSame('network', Connectivity::cause($seen, $boot, $boot + Connectivity::BOOT_TOLERANCE, $agent, $agent + 2));
        // Rechner neu gestartet (der Agent damit auch): Neustart
        self::assertSame('reboot', Connectivity::cause($seen, $boot, self::T - 120, $agent, self::T - 100));
        // nur der Agent neu gestartet (Update)
        self::assertSame('agent_restart', Connectivity::cause($seen, $boot, $boot, $agent, self::T - 30));
        // ohne frühere Startzeiten (erste Meldung eines neuen Agents): gestartet nach dem letzten Kontakt?
        self::assertSame('reboot', Connectivity::cause($seen, null, self::T - 120, null, null));
        self::assertSame('network', Connectivity::cause($seen, null, $boot, null, $agent));
        self::assertSame('agent_restart', Connectivity::cause($seen, null, $boot, null, self::T - 30));
        // ältere Agents ohne Angaben
        self::assertSame('network', Connectivity::cause($seen, $boot, null, $agent, null));
    }

    public function testAvailabilityWindow(): void
    {
        $to = self::T;
        $day = 86400;
        // keine Ausfälle, vollständig erfasst
        self::assertSame(['availabilityPercent' => 100.0, 'outages' => 0, 'downtimeSeconds' => 0, 'coveredSeconds' => $day],
            Connectivity::window([], $to - $day, $to, $to - 30 * $day));
        // 864 s Ausfall = 1 % von 24 h; ein Ausfall vor dem Fenster zählt nicht, einer am Rand anteilig
        $w = Connectivity::window([
            ['start' => $to - 3600, 'end' => $to - 3600 + 864],
            ['start' => $to - 2 * $day, 'end' => $to - 2 * $day + 600],
            ['start' => $to - $day - 100, 'end' => $to - $day + 100],
        ], $to - $day, $to, $to - 30 * $day);
        self::assertSame(['availabilityPercent' => 98.884, 'outages' => 2, 'downtimeSeconds' => 964, 'coveredSeconds' => $day], $w);
        // laufender Ausfall (end null) bis jetzt
        $w = Connectivity::window([['start' => $to - 600, 'end' => null]], $to - $day, $to, $to - 30 * $day);
        self::assertSame(600, $w['downtimeSeconds']);
        self::assertSame(1, $w['outages']);
        // überlappende Ausfälle zählen in der Dauer nur einmal
        $w = Connectivity::window([['start' => $to - 1000, 'end' => $to - 500], ['start' => $to - 700, 'end' => $to - 100]], $to - $day, $to, $to - $day);
        self::assertSame(900, $w['downtimeSeconds']);
        // erst seit 12 h erfasst: Anteil bezogen auf 12 h
        $w = Connectivity::window([['start' => $to - 3600, 'end' => $to - 3600 + 432]], $to - $day, $to, $to - $day / 2);
        self::assertSame(['availabilityPercent' => 99.0, 'outages' => 1, 'downtimeSeconds' => 432, 'coveredSeconds' => $day / 2], $w);
        // noch gar nicht erfasst
        self::assertNull(Connectivity::window([], $to - $day, $to, null)['availabilityPercent']);
        // ganz ausgefallen
        self::assertSame(0.0, Connectivity::window([['start' => $to - 2 * $day, 'end' => null]], $to - $day, $to, $to - 3 * $day)['availabilityPercent']);
    }

    public function testConnectivityInput(): void
    {
        $now = self::T;
        self::assertNull(ConnectivityInput::normalize(null, $now));
        self::assertNull(ConnectivityInput::normalize([1, 2], $now));
        $n = ConnectivityInput::normalize([
            'bootTime' => '2026-11-01T08:00:00Z', 'agentStartedAt' => '0001-01-01T00:00:00Z',
            'failures' => ['windowHours' => 24, 'total' => 999, 'byKind' => ['timeout' => 3, 'dns' => 1, 'evil' => 7, 'reset' => -1],
                'lastAt' => '2026-11-08T10:00:00Z', 'lastKind' => 'dns',
                'lastStreak' => ['from' => '2026-11-08T09:59:00Z', 'to' => '2026-11-08T10:00:00Z', 'attempts' => 4, 'kind' => 'timeout']],
        ], $now);
        self::assertSame('2026-11-01T08:00:00Z', $n['bootTime']);
        self::assertNull($n['agentStartedAt'], 'Jahr 1 verworfen');
        self::assertSame(4, $n['failures']['total'], 'Summe aus den bekannten Arten');
        self::assertSame(['timeout' => 3, 'dns' => 1, 'refused' => 0, 'reset' => 0, 'tls' => 0, 'http5xx' => 0, 'other' => 0], $n['failures']['byKind']);
        self::assertSame(4, $n['failures']['lastStreak']['attempts']);
        // Zeitpunkt weit in der Zukunft bzw. verdrehte Folge: verworfen
        $n = ConnectivityInput::normalize(['bootTime' => '2099-01-01T00:00:00Z', 'failures' => ['lastStreak' => ['from' => '2026-11-08T10:00:00Z', 'to' => '2026-11-08T09:00:00Z', 'attempts' => 1]]], $now);
        self::assertNull($n['bootTime']);
        self::assertNull($n['failures']['lastStreak']);
    }
}
