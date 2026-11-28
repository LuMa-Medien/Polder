<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Verfügbarkeit der Server (docs/API.md „Dashboard: Verfügbarkeit der Server“), maßgeblich aus Sicht der Cloud:
 * Jeder Heartbeat setzt devices.last_seen_at; liegt zwischen zwei Heartbeats eines Servers mehr als GAP_SECONDS
 * (mehr als drei Takte à 20 s plus Spielraum für langsame Antworten), war er in dieser Zeit nicht erreichbar – der
 * Ausfall wird beim ersten Kontakt danach gespeichert (letzter Kontakt davor → erster Kontakt danach). Ursache
 * geschätzt aus den Startzeiten, die der Agent meldet: Startzeit des Rechners geändert → „reboot“, nur die des Agents
 * → „agent_restart“, sonst „network“. Ein laufender Ausfall (seit last_seen_at) wird beim Lesen ergänzt.
 *
 * Nur für den Eigentümer (GET /devices/{id}/ops, Dashboard „online seit …“) – nie auf Displays (DisplayPresenter
 * übernimmt nur seine Positivliste), nie in Push/Mail; die bisherigen Offline-Hinweise bleiben unverändert.
 * Aufbewahrung 365 Tage. Alle Zeiten aus der Uhr der Datenbank (wie last_seen_at).
 */
final class Connectivity
{
    /** Lücke ohne Kontakt, ab der ein Ausfall zählt (Sekunden). */
    public const GAP_SECONDS = 90;
    /** Abweichung der Startzeit des Rechners, ab der ein Neustart angenommen wird (die Angabe schwankt leicht). */
    public const BOOT_TOLERANCE = 120;
    /** Abweichung der Startzeit des Agents, ab der ein Neustart des Agents angenommen wird. */
    public const AGENT_TOLERANCE = 5;
    public const RETENTION_DAYS = 365;
    public const MAX_LIST = 50;
    public const WINDOWS = ['h24' => 86400, 'd7' => 7 * 86400, 'd30' => 30 * 86400];
    public const CAUSES = ['reboot', 'agent_restart', 'network'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Ursache einer Lücke (alle Zeiten Unix-Sekunden; null = unbekannt). Ohne frühere Startzeit zählt, ob der
     * Rechner bzw. der Agent nach dem letzten Kontakt gestartet ist.
     */
    public static function cause(int $prevSeen, ?int $prevBoot, ?int $boot, ?int $prevAgent, ?int $agent): string
    {
        if ($boot !== null && ($prevBoot !== null ? abs($boot - $prevBoot) > self::BOOT_TOLERANCE : $boot > $prevSeen)) {
            return 'reboot';
        }
        if ($agent !== null && ($prevAgent !== null ? abs($agent - $prevAgent) > self::AGENT_TOLERANCE : $agent > $prevSeen)) {
            return 'agent_restart';
        }
        return 'network';
    }

    /**
     * Ausfall zwischen dem vorigen und diesem Kontakt oder null (kein voriger Kontakt bzw. Lücke zu kurz).
     *
     * @return array{start: int, end: int, cause: string}|null
     */
    public static function detect(?int $prevSeen, int $now, ?int $prevBoot, ?int $boot, ?int $prevAgent, ?int $agent): ?array
    {
        if ($prevSeen === null || $now - $prevSeen <= self::GAP_SECONDS) {
            return null;
        }
        return ['start' => $prevSeen, 'end' => $now, 'cause' => self::cause($prevSeen, $prevBoot, $boot, $prevAgent, $agent)];
    }

    /**
     * Kennzahlen eines Zeitfensters [$from, $to]: gezählt wird nur ab $trackingSince (vorher ist nichts bekannt).
     * Ausfälle mit end = null laufen noch (bis $to).
     *
     * @param list<array{start: int, end: int|null}> $outages
     * @return array{availabilityPercent: float|null, outages: int, downtimeSeconds: int, coveredSeconds: int}
     */
    public static function window(array $outages, int $from, int $to, ?int $trackingSince): array
    {
        $start = max($from, $trackingSince ?? $to);
        $covered = max(0, $to - $start);
        $down = 0;
        $n = 0;
        // überlappende Ausfälle zählen einmal (Vereinigung der Intervalle)
        $iv = [];
        foreach ($outages as $o) {
            $s = max($o['start'], $from);
            $e = min($o['end'] ?? $to, $to);
            if ($e <= $s) {
                continue;
            }
            $n++;
            $iv[] = [max($s, $start), $e];
        }
        usort($iv, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $curS = null;
        $curE = null;
        foreach ($iv as [$s, $e]) {
            if ($e <= $s) {
                continue;
            }
            if ($curE === null || $s > $curE) {
                if ($curE !== null) {
                    $down += $curE - $curS;
                }
                [$curS, $curE] = [$s, $e];
            } else {
                $curE = max($curE, $e);
            }
        }
        if ($curE !== null) {
            $down += $curE - $curS;
        }
        $down = min($down, $covered);
        return [
            'availabilityPercent' => $covered > 0 ? round(100 * (1 - $down / $covered), 3) : null,
            'outages' => $n,
            'downtimeSeconds' => $down,
            'coveredSeconds' => $covered,
        ];
    }

    /**
     * Nach einem Heartbeat: Ausfall speichern, falls die Lücke seit dem vorigen Kontakt zu groß war (nur Server).
     *
     * @param array{prevSeen: int|null, now: int, prevBoot: int|null, boot: int|null, prevAgent: int|null, agent: int|null, kind: string} $hb
     * @return array{start: int, end: int, cause: string}|null der gespeicherte Ausfall
     */
    public function onHeartbeat(string $deviceId, array $hb): ?array
    {
        if ($hb['kind'] !== 'server') {
            return null;
        }
        $o = self::detect($hb['prevSeen'], $hb['now'], $hb['prevBoot'], $hb['boot'], $hb['prevAgent'], $hb['agent']);
        if ($o === null) {
            return null;
        }
        $this->db->exec(
            'INSERT INTO device_outages (device_id, started_at, ended_at, cause) VALUES (?, to_timestamp(?), to_timestamp(?), ?)',
            [$deviceId, $o['start'], $o['end'], $o['cause']],
        );
        return $o;
    }

    /** Ausfälle älter als die Aufbewahrung löschen; liefert die Anzahl. */
    public function purge(): int
    {
        return $this->db->exec("DELETE FROM device_outages WHERE ended_at < now() - make_interval(days => ?)", [self::RETENTION_DAYS]);
    }

    /**
     * Verfügbarkeit eines Geräts für GET /devices/{id}/ops.
     *
     * @return array<string, mixed>
     */
    public function summary(string $deviceId): array
    {
        $row = $this->db->one(
            "SELECT extract(epoch FROM now())::bigint AS now, extract(epoch FROM last_seen_at)::bigint AS seen,
                    extract(epoch FROM connectivity_since)::bigint AS since, extract(epoch FROM boot_time)::bigint AS boot,
                    extract(epoch FROM agent_started_at)::bigint AS agent, agent_failures, kind
             FROM devices WHERE id = ?",
            [$deviceId],
        ) ?? [];
        $now = (int) ($row['now'] ?? time());
        $seen = isset($row['seen']) ? (int) $row['seen'] : null;
        $since = isset($row['since']) ? (int) $row['since'] : null;
        $list = array_map(fn (array $r): array => [
            'start' => (int) $r['s'], 'end' => (int) $r['e'], 'cause' => (string) $r['cause'],
        ], $this->db->all(
            'SELECT extract(epoch FROM started_at)::bigint AS s, extract(epoch FROM ended_at)::bigint AS e, cause FROM device_outages
             WHERE device_id = ? ORDER BY ended_at DESC LIMIT ' . self::MAX_LIST,
            [$deviceId],
        ));
        // für die Fenster alle Ausfälle der letzten 30 Tage (auch über MAX_LIST hinaus)
        $window = array_map(fn (array $r): array => ['start' => (int) $r['s'], 'end' => (int) $r['e']], $this->db->all(
            'SELECT extract(epoch FROM started_at)::bigint AS s, extract(epoch FROM ended_at)::bigint AS e FROM device_outages
             WHERE device_id = ? AND ended_at > to_timestamp(?)',
            [$deviceId, $now - self::WINDOWS['d30']],
        ));
        $ongoing = $seen !== null && $now - $seen > self::GAP_SECONDS ? ['start' => $seen, 'end' => null, 'cause' => null] : null;
        if ($ongoing !== null) {
            array_unshift($list, $ongoing);
            $window[] = ['start' => $seen, 'end' => null];
        }
        $windows = [];
        foreach (self::WINDOWS as $k => $secs) {
            $windows[$k] = self::window($window, $now - $secs, $now, $since);
        }
        $lastEnd = null;
        foreach ($list as $o) {
            if ($o['end'] !== null) {
                $lastEnd = max($lastEnd ?? 0, $o['end']);
            }
        }
        $failures = is_string($row['agent_failures'] ?? null) ? json_decode($row['agent_failures'], true) : null;
        return [
            'checkedAt' => Time::fromUnix($now),
            // Ausfälle werden nur für Server erfasst (PCs schlafen)
            'tracked' => ($row['kind'] ?? null) === 'server',
            'gapSeconds' => self::GAP_SECONDS,
            'trackingSince' => $since === null ? null : Time::fromUnix($since),
            'lastSeenAt' => $seen === null ? null : Time::fromUnix($seen),
            'online' => $ongoing === null && $seen !== null,
            'onlineSince' => $ongoing !== null || $seen === null ? null : Time::fromUnix(max($lastEnd ?? 0, $since ?? 0) ?: $seen),
            'sinceTrackingStart' => $ongoing === null && $seen !== null && $lastEnd === null,
            'offlineSince' => $ongoing === null ? null : Time::fromUnix($seen),
            'bootTime' => isset($row['boot']) ? Time::fromUnix((int) $row['boot']) : null,
            'agentStartedAt' => isset($row['agent']) ? Time::fromUnix((int) $row['agent']) : null,
            'windows' => $windows,
            'lastOutage' => $list === [] ? null : self::present($list[0], $now),
            'outages' => array_map(fn (array $o): array => self::present($o, $now), $list),
            'agentFailures' => is_array($failures) ? $failures : null,
        ];
    }

    /**
     * Kurzfassung je Server fürs Dashboard des Eigentümers (nicht auf Displays): online seit, offline seit, letzter
     * Ausfall und die 24-h-Werte.
     *
     * @param array<string, array<string, mixed>> $devices Zeilen aus DeviceRepository (id → Zeile)
     * @return array<string, array<string, mixed>>
     */
    public function dashboard(array $devices): array
    {
        if ($devices === []) {
            return [];
        }
        $ids = '{' . implode(',', array_map('strval', array_keys($devices))) . '}';
        $now = (int) $this->db->value('SELECT extract(epoch FROM now())::bigint');
        $last = [];
        foreach ($this->db->all(
            'SELECT DISTINCT ON (device_id) device_id, extract(epoch FROM started_at)::bigint AS s, extract(epoch FROM ended_at)::bigint AS e, cause
             FROM device_outages WHERE device_id = ANY(?::uuid[]) ORDER BY device_id, ended_at DESC',
            [$ids],
        ) as $r) {
            $last[(string) $r['device_id']] = ['start' => (int) $r['s'], 'end' => (int) $r['e'], 'cause' => (string) $r['cause']];
        }
        $day = [];
        foreach ($this->db->all(
            'SELECT device_id, extract(epoch FROM started_at)::bigint AS s, extract(epoch FROM ended_at)::bigint AS e
             FROM device_outages WHERE device_id = ANY(?::uuid[]) AND ended_at > to_timestamp(?)',
            [$ids, $now - 86400],
        ) as $r) {
            $day[(string) $r['device_id']][] = ['start' => (int) $r['s'], 'end' => (int) $r['e']];
        }
        $out = [];
        foreach ($devices as $id => $d) {
            if (($d['kind'] ?? null) !== 'server') {
                continue; // PCs schlafen: Lücken sind dort keine Ausfälle
            }
            $id = (string) $id;
            $seen = $d['last_seen_at'] === null ? null : (int) strtotime((string) $d['last_seen_at']);
            $since = ($d['connectivity_since'] ?? null) === null ? null : (int) strtotime((string) $d['connectivity_since']);
            $ongoing = $seen !== null && $now - $seen > self::GAP_SECONDS;
            $list = $day[$id] ?? [];
            if ($ongoing) {
                $list[] = ['start' => $seen, 'end' => null];
            }
            $w = self::window($list, $now - 86400, $now, $since);
            $l = $ongoing ? ['start' => $seen, 'end' => null, 'cause' => null] : ($last[$id] ?? null);
            $lastEnd = $last[$id]['end'] ?? null;
            $out[$id] = [
                'onlineSince' => $ongoing || $seen === null || $since === null ? null : Time::fromUnix(max($lastEnd ?? 0, $since)),
                'sinceTrackingStart' => !$ongoing && $seen !== null && $since !== null && $lastEnd === null,
                'offlineSince' => $ongoing ? Time::fromUnix($seen) : null,
                'lastOutage' => $l === null ? null : self::present($l, $now),
                'outages24h' => $w['outages'],
                'downtime24hSeconds' => $w['downtimeSeconds'],
                'availability24h' => $w['availabilityPercent'],
            ];
        }
        return $out;
    }

    /**
     * @param array{start: int, end: int|null, cause?: string|null} $o
     * @return array{startedAt: string, endedAt: string|null, durationSeconds: int, cause: string|null, ongoing: bool}
     */
    private static function present(array $o, int $now): array
    {
        return [
            'startedAt' => Time::fromUnix($o['start']),
            'endedAt' => $o['end'] === null ? null : Time::fromUnix($o['end']),
            'durationSeconds' => max(0, ($o['end'] ?? $now) - $o['start']),
            'cause' => $o['cause'] ?? null,
            'ongoing' => $o['end'] === null,
        ];
    }
}
