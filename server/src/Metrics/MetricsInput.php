<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Http\Time;

/**
 * Prüft das Feld „metrics“ des Heartbeats (docs/API.md „Dashboard“).
 *
 * Streng, aber nachsichtig wie bei den Medien-Metadaten: Unplausible oder falsch getypte Werte werden
 * verworfen (der Wert bzw. die Gruppe fehlt dann), nie 422 – der Heartbeat selbst darf daran nicht
 * scheitern. Unbekannte Felder werden ignoriert. Fehlt „metrics“ (älterer Agent), gibt es nichts zu prüfen.
 */
final class MetricsInput
{
    public const MAX_FILESYSTEMS = 50;
    /** Obergrenzen gegen Unsinn: 1 PB Speicher, 100 GB/s Durchsatz, 100 Jahre Laufzeit. */
    private const MAX_BYTES = 1_000_000_000_000_000;
    private const MAX_BPS = 100_000_000_000;
    private const MAX_UPTIME = 3_155_760_000;
    /** Anfragen bzw. Abfragen je Sekunde höchstens (gegen Unsinn) */
    private const MAX_RATE = 100_000_000;
    public const MAX_DATABASES = 20;
    /** Herkunft der Webserver-Werte */
    public const WEB_SOURCES = ['nginx', 'apache', 'logs'];

    /**
     * Normalisierte Messwerte oder null (kein Objekt bzw. nichts Verwertbares).
     *
     * @return array<string, mixed>|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (!self::isObject($raw)) {
            return null;
        }
        /** @var array<string, mixed> $raw */
        $sampled = Time::parse($raw['sampledAt'] ?? null);
        $out = [
            'sampledAt' => $sampled === null ? null : Time::iso($sampled->format(DATE_ATOM)),
            'intervalSeconds' => self::int($raw['intervalSeconds'] ?? null, 1, 3600),
            'cpu' => self::cpu($raw['cpu'] ?? null),
            'load' => self::load($raw['load'] ?? null),
            'memory' => self::memory($raw['memory'] ?? null),
            'network' => self::network($raw['network'] ?? null),
            'disk' => self::disk($raw['disk'] ?? null),
            'uptimeSeconds' => self::int($raw['uptimeSeconds'] ?? null, 0, self::MAX_UPTIME),
            'processCount' => self::int($raw['processCount'] ?? null, 0, 10_000_000),
            'filesystems' => self::filesystems($raw['filesystems'] ?? null),
            // Betriebsdaten (docs/API.md „Dashboard: Betriebsdaten der Server“), nur Linux-Server mit neuerem Agent
            'web' => self::web($raw['web'] ?? null),
            'phpFpm' => self::phpFpm($raw['phpFpm'] ?? null),
            'databases' => self::databases($raw['databases'] ?? null),
        ];
        $useful = $out['cpu'] !== null || $out['load'] !== null || $out['memory'] !== null || $out['network'] !== null
            || $out['disk'] !== null || $out['uptimeSeconds'] !== null || $out['filesystems'] !== []
            || $out['web'] !== null || $out['phpFpm'] !== null || $out['databases'] !== null;
        return $useful ? $out : null;
    }

    /** @return array{percent: float, max: float, cores: int|null}|null */
    private static function cpu(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $percent = self::num($v['percent'] ?? null, 0, 100);
        if ($percent === null) {
            return null;
        }
        $max = self::num($v['max'] ?? null, 0, 100);
        return ['percent' => $percent, 'max' => max($percent, $max ?? $percent), 'cores' => self::int($v['cores'] ?? null, 1, 4096)];
    }

    /** @return list<float>|null [1 min, 5 min, 15 min] */
    private static function load(mixed $v): ?array
    {
        if (!is_array($v) || !array_is_list($v) || count($v) !== 3) {
            return null;
        }
        $out = [];
        foreach ($v as $x) {
            $n = self::num($x, 0, 100_000);
            if ($n === null) {
                return null;
            }
            $out[] = $n;
        }
        return $out;
    }

    /** @return array{totalBytes: int, usedBytes: int, maxUsedBytes: int, swapTotalBytes: int|null, swapUsedBytes: int|null}|null */
    private static function memory(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $total = self::int($v['totalBytes'] ?? null, 1, self::MAX_BYTES);
        $used = $total === null ? null : self::int($v['usedBytes'] ?? null, 0, $total);
        if ($total === null || $used === null) {
            return null;
        }
        $maxUsed = self::int($v['maxUsedBytes'] ?? null, 0, $total);
        $swapTotal = self::int($v['swapTotalBytes'] ?? null, 0, self::MAX_BYTES);
        $swapUsed = $swapTotal === null ? null : self::int($v['swapUsedBytes'] ?? null, 0, $swapTotal);
        return [
            'totalBytes' => $total,
            'usedBytes' => $used,
            'maxUsedBytes' => max($used, $maxUsed ?? $used),
            'swapTotalBytes' => $swapUsed === null ? null : $swapTotal,
            'swapUsedBytes' => $swapUsed,
        ];
    }

    /** @return array{rxBps: float, txBps: float, maxRxBps: float, maxTxBps: float}|null */
    private static function network(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $rx = self::num($v['rxBps'] ?? null, 0, self::MAX_BPS);
        $tx = self::num($v['txBps'] ?? null, 0, self::MAX_BPS);
        if ($rx === null || $tx === null) {
            return null;
        }
        return [
            'rxBps' => $rx,
            'txBps' => $tx,
            'maxRxBps' => max($rx, self::num($v['maxRxBps'] ?? null, 0, self::MAX_BPS) ?? $rx),
            'maxTxBps' => max($tx, self::num($v['maxTxBps'] ?? null, 0, self::MAX_BPS) ?? $tx),
        ];
    }

    /** @return array{readBps: float|null, writeBps: float|null}|null */
    private static function disk(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $read = self::num($v['readBps'] ?? null, 0, self::MAX_BPS);
        $write = self::num($v['writeBps'] ?? null, 0, self::MAX_BPS);
        return $read === null && $write === null ? null : ['readBps' => $read, 'writeBps' => $write];
    }

    /**
     * Webserver: Anfragen/s (stub_status, server-status oder Zugriffsprotokolle), Anteil 5xx in Prozent (nur aus
     * Protokollen), aktive Verbindungen.
     *
     * @return array{source: string|null, requestsPerSecond: float, maxRequestsPerSecond: float, errorPercent5xx: float|null, activeConnections: int|null}|null
     */
    private static function web(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $rps = self::num($v['requestsPerSecond'] ?? null, 0, self::MAX_RATE);
        if ($rps === null) {
            return null;
        }
        $source = $v['source'] ?? null;
        return [
            'source' => in_array($source, self::WEB_SOURCES, true) ? $source : null,
            'requestsPerSecond' => $rps,
            'maxRequestsPerSecond' => max($rps, self::num($v['maxRequestsPerSecond'] ?? null, 0, self::MAX_RATE) ?? $rps),
            'errorPercent5xx' => self::num($v['errorPercent5xx'] ?? null, 0, 100),
            'activeConnections' => self::int($v['activeConnections'] ?? null, 0, 10_000_000),
        ];
    }

    /** @return array{pools: int, processes: int, masters: int|null}|null */
    private static function phpFpm(mixed $v): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $pools = self::int($v['pools'] ?? null, 0, 100_000);
        $processes = self::int($v['processes'] ?? null, 0, 1_000_000);
        if ($pools === null || $processes === null) {
            return null;
        }
        return ['pools' => $pools, 'processes' => $processes, 'masters' => self::int($v['masters'] ?? null, 0, 1000)];
    }

    /**
     * Datenbank-Instanzen (nur lesend ermittelt: Verbindungen, Abfragen/s, langsame Abfragen je Minute), höchstens 20;
     * Einträge ohne Verbindungszahl fallen weg. Leere Liste → null.
     *
     * @return list<array{instance: string|null, engine: string|null, connections: int, queriesPerSecond: float|null, slowQueriesPerMinute: float|null}>|null
     */
    private static function databases(mixed $v): ?array
    {
        if (!is_array($v) || !array_is_list($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $db) {
            if (count($out) >= self::MAX_DATABASES) {
                break;
            }
            if (!self::isObject($db)) {
                continue;
            }
            $conn = self::int($db['connections'] ?? null, 0, 10_000_000);
            if ($conn === null) {
                continue;
            }
            $instance = self::text($db['instance'] ?? null, 100);
            $engine = $db['engine'] ?? null;
            $out[] = [
                'instance' => $instance !== null && preg_match('/^[a-z0-9][a-z0-9._-]*$/', $instance) ? $instance : null,
                'engine' => in_array($engine, ['mysql', 'mariadb', 'postgresql'], true) ? $engine : null,
                'connections' => $conn,
                'queriesPerSecond' => self::num($db['queriesPerSecond'] ?? null, 0, self::MAX_RATE),
                'slowQueriesPerMinute' => self::num($db['slowQueriesPerMinute'] ?? null, 0, self::MAX_RATE),
            ];
        }
        return $out === [] ? null : $out;
    }

    /**
     * Dateisysteme: höchstens 50, Mountpunkt eindeutig; Einträge ohne Mountpunkt oder Kapazität bzw. mit
     * Belegung über der Kapazität fallen weg.
     *
     * @return list<array<string, mixed>>
     */
    private static function filesystems(mixed $v): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $fs) {
            if (count($out) >= self::MAX_FILESYSTEMS) {
                break;
            }
            if (!self::isObject($fs)) {
                continue;
            }
            $mount = self::text($fs['mount'] ?? null, 1024);
            $total = self::int($fs['totalBytes'] ?? null, 1, self::MAX_BYTES);
            $used = $total === null ? null : self::int($fs['usedBytes'] ?? null, 0, $total);
            if ($mount === null || $used === null || isset($out[$mount])) {
                continue;
            }
            $fsType = self::text($fs['fsType'] ?? null, 64);
            $fsType = $fsType !== null && preg_match('/^[A-Za-z0-9._+-]+$/', $fsType) ? $fsType : null;
            $source = self::text($fs['source'] ?? null, 1024);
            $inodesTotal = self::int($fs['inodesTotal'] ?? null, 0, PHP_INT_MAX);
            $inodesUsed = $inodesTotal === null ? null : self::int($fs['inodesUsed'] ?? null, 0, $inodesTotal);
            $box = ($fs['storageBox'] ?? null) !== null ? StorageBoxIdent::validate($fs['storageBox']) : null;
            $out[$mount] = [
                'mount' => $mount,
                'fsType' => $fsType,
                'source' => $source,
                'totalBytes' => $total,
                'usedBytes' => $used,
                'inodesTotal' => $inodesUsed === null ? null : $inodesTotal,
                'inodesUsed' => $inodesUsed,
                // fehlt die Kennung (älterer bzw. anderer Agent), erkennt der Server sie selbst an der Quelle
                'storageBox' => $box ?? StorageBoxIdent::fromSource($source, $fsType),
            ];
        }
        return array_values($out);
    }

    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    private static function num(mixed $v, float $min, float $max): ?float
    {
        if (!is_int($v) && !is_float($v)) {
            return null;
        }
        $f = (float) $v;
        return is_finite($f) && $f >= $min && $f <= $max ? $f : null;
    }

    private static function int(mixed $v, int $min, int $max): ?int
    {
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            $v = (int) $v;
        }
        return is_int($v) && $v >= $min && $v <= $max ? $v : null;
    }

    /** Text ohne Steuerzeichen, gültiges UTF-8; leer/ungültig → null. */
    private static function text(mixed $v, int $maxLength): ?string
    {
        if (!is_string($v) || $v === '' || mb_strlen($v) > $maxLength || !mb_check_encoding($v, 'UTF-8') || preg_match('/\p{Cc}/u', $v)) {
            return null;
        }
        return $v;
    }
}
