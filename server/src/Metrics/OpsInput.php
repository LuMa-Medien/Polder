<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Http\Time;

/**
 * Prüft das Feld „ops“ des Heartbeats: selten wechselnde Betriebsdaten eines Servers (docs/API.md „Dashboard:
 * Betriebsdaten der Server“) – Zustand wichtiger Dienste, TLS-Zertifikate, ausstehende Paket-Updates, Neustart nötig.
 *
 * Nachsichtig wie MetricsInput: Unplausibles fällt weg, nie 422; unbekannte Felder werden ignoriert. Kein Objekt
 * (älterer Agent, Windows/macOS) → null, der gespeicherte Stand bleibt dann unverändert.
 */
final class OpsInput
{
    public const MAX_UNITS = 30;
    public const MAX_FAILED_NAMES = 20;
    /** Zustände von systemd (ActiveState); Unbekanntes wird zu „unknown“. */
    public const STATES = ['active', 'reloading', 'refreshing', 'inactive', 'failed', 'activating', 'deactivating', 'maintenance'];
    /** Gilt als laufend (alles andere ist bei einem gemeldeten Dienst ein Ausfall). */
    public const OK_STATES = ['active', 'reloading', 'refreshing', 'activating'];

    /**
     * Normalisierte Betriebsdaten oder null (kein Objekt).
     *
     * @return array<string, mixed>|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (!self::isObject($raw)) {
            return null;
        }
        /** @var array<string, mixed> $raw */
        return [
            'services' => self::services($raw['services'] ?? null),
            'tls' => self::tls($raw['tls'] ?? null),
            'updates' => self::updates($raw['updates'] ?? null),
            'rebootRequired' => is_bool($raw['rebootRequired'] ?? null) ? $raw['rebootRequired'] : null,
            'storage' => self::storage($raw['storage'] ?? null),
        ];
    }

    /**
     * Kurzfassung des Speichers: degradierte Software-RAIDs (md…) und Datenträger mit SMART-Fehler (Gerätename).
     *
     * @return array{raidDegraded: list<string>, smartFailing: list<string>}|null
     */
    private static function storage(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $names = function (mixed $list, string $re): array {
            $out = [];
            foreach (is_array($list) && array_is_list($list) ? $list : [] as $n) {
                if (is_string($n) && preg_match($re, $n) && !in_array($n, $out, true) && count($out) < 32) {
                    $out[] = $n;
                }
            }
            return $out;
        };
        return [
            'raidDegraded' => $names($v['raidDegraded'] ?? null, '/^md[0-9a-z_]{1,30}$/D'),
            'smartFailing' => $names($v['smartFailing'] ?? null, '~^[a-z0-9_][a-z0-9_/-]{0,39}$~D'),
        ];
    }

    /**
     * Dienste: erkannte wichtige Units (Name aus einer festen Liste des Agents, Unit-Name, Zustand) und die Anzahl
     * fehlgeschlagener Units insgesamt samt (gekürzter) Namensliste.
     *
     * @return array{units: list<array{name: string, unit: string, state: string}>, failedCount: int, failedUnits: list<string>}|null
     */
    private static function services(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $units = [];
        $seen = [];
        foreach (is_array($v['units'] ?? null) && array_is_list($v['units']) ? $v['units'] : [] as $u) {
            if (count($units) >= self::MAX_UNITS) {
                break;
            }
            if (!self::isObject($u)) {
                continue;
            }
            $name = is_string($u['name'] ?? null) && preg_match('/^[a-z0-9][a-z0-9._-]{0,39}$/', $u['name']) ? $u['name'] : null;
            $unit = self::unitName($u['unit'] ?? null);
            if ($name === null || $unit === null || isset($seen[$unit])) {
                continue;
            }
            $seen[$unit] = true;
            $state = $u['state'] ?? null;
            $units[] = ['name' => $name, 'unit' => $unit, 'state' => in_array($state, self::STATES, true) ? $state : 'unknown'];
        }
        $failedCount = self::int($v['failedCount'] ?? null, 0, 100_000);
        $failed = [];
        foreach (is_array($v['failedUnits'] ?? null) && array_is_list($v['failedUnits']) ? $v['failedUnits'] : [] as $f) {
            $f = self::unitName($f);
            if ($f !== null && !in_array($f, $failed, true) && count($failed) < self::MAX_FAILED_NAMES) {
                $failed[] = $f;
            }
        }
        if ($units === [] && $failedCount === null) {
            return null;
        }
        return ['units' => $units, 'failedCount' => max($failedCount ?? 0, count($failed)), 'failedUnits' => $failed];
    }

    /**
     * TLS: Anzahl der lokal konfigurierten Zertifikate, frühestes Ablaufdatum mit Domain, Anzahl bald ablaufender.
     *
     * @return array{certificates: int, earliestExpiry: string|null, domain: string|null}|null
     */
    private static function tls(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $count = self::int($v['certificates'] ?? null, 0, 100_000);
        if ($count === null) {
            return null;
        }
        $expiry = Time::parse($v['earliestExpiry'] ?? null);
        $domain = $v['domain'] ?? null;
        $domain = is_string($domain) && strlen($domain) <= 253 && preg_match('/^(\*\.)?[A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?$/', $domain) ? strtolower($domain) : null;
        return [
            'certificates' => $count,
            'earliestExpiry' => $count === 0 || $expiry === null ? null : Time::iso($expiry->format(DATE_ATOM)),
            'domain' => $count === 0 || $expiry === null ? null : $domain,
        ];
    }

    /** @return array{pending: int, security: int, checkedAt: string|null}|null */
    private static function updates(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $pending = self::int($v['pending'] ?? null, 0, 1_000_000);
        if ($pending === null) {
            return null;
        }
        $security = self::int($v['security'] ?? null, 0, $pending) ?? 0;
        $checked = Time::parse($v['checkedAt'] ?? null);
        return ['pending' => $pending, 'security' => $security, 'checkedAt' => $checked === null ? null : Time::iso($checked->format(DATE_ATOM))];
    }

    /** systemd-Unit-Name (Buchstaben, Ziffern, „:_.@\-“, mit Typ-Endung). */
    private static function unitName(mixed $v): ?string
    {
        return is_string($v) && strlen($v) <= 256 && preg_match('/^[A-Za-z0-9:_.@\\\\-]+\.(service|socket|timer|mount|automount|swap|target|path|slice|scope|device)$/', $v) ? $v : null;
    }

    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    private static function int(mixed $v, int $min, int $max): ?int
    {
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            $v = (int) $v;
        }
        return is_int($v) && $v >= $min && $v <= $max ? $v : null;
    }
}
