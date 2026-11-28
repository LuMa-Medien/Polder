<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Http\Time;

/**
 * Prüft das Feld „connectivity“ des Heartbeats (docs/API.md „Dashboard: Verfügbarkeit der Server“): Startzeit des
 * Rechners und des Agents sowie die Zusammenfassung der fehlgeschlagenen Verbindungsversuche (24 h).
 *
 * Nachsichtig wie MetricsInput: Unplausibles fällt weg, nie 422; kein Objekt (älterer Agent) → null.
 */
final class ConnectivityInput
{
    public const KINDS = ['timeout', 'dns', 'refused', 'reset', 'tls', 'http5xx', 'other'];
    private const MAX_COUNT = 1_000_000;

    /**
     * @return array{bootTime: string|null, agentStartedAt: string|null, failures: array<string, mixed>|null}|null
     */
    public static function normalize(mixed $raw, int $now): ?array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return null;
        }
        $f = $raw['failures'] ?? null;
        return [
            'bootTime' => self::time($raw['bootTime'] ?? null, $now),
            'agentStartedAt' => self::time($raw['agentStartedAt'] ?? null, $now),
            'failures' => self::failures($f, $now),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function failures(mixed $f, int $now): ?array
    {
        if (!is_array($f) || ($f !== [] && array_is_list($f))) {
            return null;
        }
        $byKind = [];
        foreach (self::KINDS as $k) {
            $n = $f['byKind'][$k] ?? null;
            $byKind[$k] = is_int($n) && $n >= 0 && $n <= self::MAX_COUNT ? $n : 0;
        }
        $streak = null;
        $s = $f['lastStreak'] ?? null;
        if (is_array($s)) {
            $from = self::time($s['from'] ?? null, $now);
            $to = self::time($s['to'] ?? null, $now);
            $attempts = $s['attempts'] ?? null;
            if ($from !== null && $to !== null && $from <= $to && is_int($attempts) && $attempts >= 1 && $attempts <= self::MAX_COUNT) {
                $streak = ['from' => $from, 'to' => $to, 'attempts' => $attempts,
                    'kind' => in_array($s['kind'] ?? null, self::KINDS, true) ? $s['kind'] : null];
            }
        }
        $window = $f['windowHours'] ?? null;
        return [
            'windowHours' => is_int($window) && $window >= 1 && $window <= 24 * 7 ? $window : 24,
            'total' => array_sum($byKind),
            'byKind' => $byKind,
            'lastAt' => self::time($f['lastAt'] ?? null, $now),
            'lastKind' => in_array($f['lastKind'] ?? null, self::KINDS, true) ? $f['lastKind'] : null,
            'lastStreak' => $streak,
        ];
    }

    /** Zeitpunkt ab 2000 und höchstens einen Tag in der Zukunft (Uhr des Servers geht vor), sonst null. */
    private static function time(mixed $v, int $now): ?string
    {
        $t = Time::parse($v);
        if ($t === null) {
            return null;
        }
        $ts = $t->getTimestamp();
        return $ts >= 946_684_800 && $ts <= $now + 86400 ? Time::fromUnix($ts) : null;
    }
}
