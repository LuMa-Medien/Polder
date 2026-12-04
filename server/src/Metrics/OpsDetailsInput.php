<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Http\Time;

/**
 * Prüft das Feld „ops.details“ des Heartbeats: Detail-Listen der Betriebsdaten eines Servers (docs/API.md
 * „Dashboard: Betriebsdetails eines Servers (Drill-down)“) – Zertifikate, ausstehende Updates, fehlgeschlagene
 * Units, HTTP-5xx-Übersicht, Einträge der Fehlerprotokolle, Datenbank-Last (dbLoad) und Verursacher der
 * Auslastung (processes). SQL-Texte normalisiert der Agent; der Server ersetzt zur Sicherheit verbliebene
 * Zeichenketten und Zahlen nochmals durch „?“ (redactSql).
 *
 * Nachsichtig wie OpsInput: Unplausibles fällt weg (ganzer Eintrag, wenn ein Pflichtwert fehlt, sonst nur das
 * Feld), nie 422; unbekannte Felder werden ignoriert. Texte werden auf gültiges UTF-8 ohne Steuerzeichen und
 * feste Längen begrenzt, Listen auf feste Anzahlen. Ist das Ergebnis größer als MAX_BYTES, werden die größten
 * Listen gekürzt (truncated: true). Kein Objekt → null, der gespeicherte Stand bleibt dann unverändert.
 *
 * Die Werte erscheinen nur in GET /devices/{id}/ops (Eigentümer) – nie auf Displays, nie in Push/Mail.
 */
final class OpsDetailsInput
{
    public const MAX_BYTES = 262_144;
    public const MAX_CERTS = 500;
    public const MAX_UPDATES = 2000;
    public const MAX_FAILED_UNITS = 50;
    public const MAX_TOP = 100;
    public const MAX_RECENT = 200;
    public const MAX_ERROR_LOG = 100;
    public const MAX_NAMES = 100;
    public const MAX_FILES = 20;
    public const MAX_PACKAGES = 20;
    public const MAX_LOG_LINES = 30;
    public const MAX_LOG_LINE = 400;
    /** Nutzende Seiten (vhosts/server-Blöcke) je Zertifikat */
    public const MAX_USED_IN = 50;
    public const MAX_SERVER_NAMES = 20;
    public const MESSAGE_CHARS = 300;
    public const USED_BY = ['nginx', 'apache2'];
    public const HTTP_SOURCES = ['nginx', 'apache'];
    /** Statusgruppen der HTTP-Statistik (wie api.HTTPStatusKeys des Agents) */
    public const HTTP_STATUS_KEYS = ['2xx', '3xx', '404', '401_403', '429', '499', '4xx', '500', '502', '503', '504', '5xx'];
    public const MAX_HTTP_HOSTS = 50;
    public const MAX_HTTP_HOURS = 25;
    public const LOG_SOURCES = ['nginx', 'apache2', 'php-fpm'];
    /** Datenbank-Last */
    public const MAX_DB_INSTANCES = 20;
    public const MAX_DB_STATEMENTS = 20;
    public const SQL_CHARS = 300;
    public const DB_LABEL_CHARS = 64;
    public const DB_ENGINES = ['mysql', 'mariadb', 'postgresql'];
    public const DB_SOURCES = ['performance_schema', 'pg_stat_statements'];
    public const DB_STATUS = ['ok', 'off', 'no_digests', 'not_loaded', 'no_extension', 'no_access', 'error'];
    /** Verursacher der Auslastung */
    public const MAX_PROC_TOP = 30;
    public const MAX_PROC_GROUPS = 40;
    public const MAX_PROC_PEAKS = 40;
    public const MAX_PROC_HOURS = 25;
    public const MAX_PROC_HOUR_TOP = 5;
    public const MAX_COMMS = 3;
    public const PROC_KINDS = ['pool', 'container', 'unit', 'user', 'kernel', 'other'];
    /** SHA-256 als Hex (klein geschrieben gespeichert) */
    public const FINGERPRINT = '/^[0-9a-f]{64}$/D';
    /** Debian-Paketname, optional mit Architektur („libssl3:amd64“) */
    public const PACKAGE = '/^[a-z0-9][a-z0-9+.-]{0,127}(:[a-z0-9]{1,16})?$/D';

    /**
     * Normalisierte Details oder null (kein Objekt).
     *
     * @return array{tls: list<array<string, mixed>>, updates: list<array<string, mixed>>, failedUnits: list<array<string, mixed>>, http5xx: array<string, mixed>|null, errorLog: list<array<string, mixed>>, dbLoad: list<array<string, mixed>>, processes: array<string, mixed>|null, http: array<string, mixed>|null, system: array<string, mixed>|null, truncated: bool}|null
     */
    public static function normalize(mixed $raw): ?array
    {
        if (!self::isObject($raw)) {
            return null;
        }
        /** @var array<string, mixed> $raw */
        $truncated = ($raw['truncated'] ?? false) === true;
        $out = [
            'tls' => self::listOf($raw['tls'] ?? null, self::MAX_CERTS, self::cert(...), $truncated),
            'updates' => self::listOf($raw['updates'] ?? null, self::MAX_UPDATES, self::update(...), $truncated),
            'failedUnits' => self::listOf($raw['failedUnits'] ?? null, self::MAX_FAILED_UNITS, self::failedUnit(...), $truncated),
            'http5xx' => self::http5xx($raw['http5xx'] ?? null, $truncated),
            'errorLog' => self::listOf($raw['errorLog'] ?? null, self::MAX_ERROR_LOG, self::logEntry(...), $truncated),
            'dbLoad' => [],
            'processes' => self::processes($raw['processes'] ?? null, $truncated),
            'http' => self::http($raw['http'] ?? null, $truncated),
            'system' => SystemInput::normalize($raw['system'] ?? null, $truncated),
            'truncated' => false,
        ];
        // Instanzen je Name nur einmal
        $instances = [];
        $dbLoad = function (mixed $v) use (&$truncated): ?array {
            return self::dbLoad($v, $truncated);
        };
        foreach (self::listOf($raw['dbLoad'] ?? null, self::MAX_DB_INSTANCES, $dbLoad, $truncated) as $l) {
            if (!isset($instances[$l['instance']])) {
                $instances[$l['instance']] = true;
                $out['dbLoad'][] = $l;
            }
        }
        // Zertifikate je Fingerprint nur einmal, nach Ablauf sortiert; Sicherheitsupdates zuerst
        $seen = [];
        $out['tls'] = array_values(array_filter($out['tls'], function (array $c) use (&$seen): bool {
            if ($c['fingerprint'] === null) {
                return true;
            }
            if (isset($seen[$c['fingerprint']])) {
                return false;
            }
            return $seen[$c['fingerprint']] = true;
        }));
        usort($out['tls'], fn (array $a, array $b): int => strcmp($a['notAfter'], $b['notAfter']));
        usort($out['updates'], fn (array $a, array $b): int => (int) $b['security'] <=> (int) $a['security']);
        $out['truncated'] = self::fit($out) || $truncated;
        return $out;
    }

    /** Fingerprint eines Zertifikats (Hex, Groß-/Kleinschreibung egal) oder null. */
    public static function fingerprint(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = strtolower($v);
        return preg_match(self::FINGERPRINT, $v) ? $v : null;
    }

    /** @return array<string, mixed>|null */
    private static function cert(mixed $c): ?array
    {
        if (!self::isObject($c)) {
            return null;
        }
        $notAfter = self::time($c['notAfter'] ?? null);
        if ($notAfter === null) {
            return null;
        }
        $names = [];
        foreach (self::plainList($c['names'] ?? null) as $n) {
            $n = self::hostname($n);
            if ($n !== null && !in_array($n, $names, true) && count($names) < self::MAX_NAMES) {
                $names[] = $n;
            }
        }
        $files = [];
        foreach (self::plainList($c['files'] ?? null) as $f) {
            $f = self::path($f);
            if ($f !== null && !in_array($f, $files, true) && count($files) < self::MAX_FILES) {
                $files[] = $f;
            }
        }
        $usedBy = array_values(array_intersect(self::USED_BY, self::plainList($c['usedBy'] ?? null)));
        $usedIn = [];
        foreach (self::plainList($c['usedIn'] ?? null) as $u) {
            if (count($usedIn) >= self::MAX_USED_IN) {
                break;
            }
            if (!self::isObject($u)) {
                continue;
            }
            $config = self::path($u['config'] ?? null);
            if ($config === null) {
                continue;
            }
            $serverNames = [];
            foreach (self::plainList($u['serverNames'] ?? null) as $n) {
                $n = self::hostname($n);
                if ($n !== null && !in_array($n, $serverNames, true) && count($serverNames) < self::MAX_SERVER_NAMES) {
                    $serverNames[] = $n;
                }
            }
            $usedIn[] = [
                'server' => in_array($u['server'] ?? null, self::USED_BY, true) ? $u['server'] : null,
                'config' => $config,
                'serverNames' => $serverNames,
                // unbekannt gilt als aktiv: Lösch-Befehle bietet das Web nur ohne aktive Nutzung an
                'active' => ($u['active'] ?? true) !== false,
            ];
        }
        $certbot = $c['certbotName'] ?? null;
        return [
            'names' => $names,
            'notAfter' => $notAfter,
            'notBefore' => self::time($c['notBefore'] ?? null),
            'issuer' => self::text($c['issuer'] ?? null, 200),
            'selfSigned' => is_bool($c['selfSigned'] ?? null) ? $c['selfSigned'] : null,
            'files' => $files,
            'certbotName' => is_string($certbot) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/D', $certbot) ? $certbot : null,
            'usedBy' => $usedBy,
            'usedIn' => $usedIn,
            'fingerprint' => self::fingerprint($c['fingerprint'] ?? null),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function update(mixed $u): ?array
    {
        if (!self::isObject($u)) {
            return null;
        }
        $package = self::package($u['package'] ?? null);
        if ($package === null) {
            return null;
        }
        return [
            'package' => $package,
            'installed' => self::version($u['installed'] ?? null),
            'candidate' => self::version($u['candidate'] ?? null),
            'security' => ($u['security'] ?? false) === true,
            'origin' => self::text($u['origin'] ?? null, 100),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function failedUnit(mixed $u): ?array
    {
        if (!self::isObject($u)) {
            return null;
        }
        $unit = $u['unit'] ?? null;
        if (!is_string($unit) || strlen($unit) > 256
            || !preg_match('/^[A-Za-z0-9:_.@\\\\-]+\.(service|socket|timer|mount|automount|swap|target|path|slice|scope|device)$/D', $unit)) {
            return null;
        }
        $packages = [];
        foreach (self::plainList($u['packages'] ?? null) as $p) {
            $p = self::package($p);
            if ($p !== null && !in_array($p, $packages, true) && count($packages) < self::MAX_PACKAGES) {
                $packages[] = $p;
            }
        }
        $result = $u['result'] ?? null;
        // letzte Zeilen des Journals der Unit (vom Agent bereinigt), älteste zuerst
        $log = [];
        foreach (self::plainList($u['log'] ?? null) as $line) {
            $line = self::text($line, self::MAX_LOG_LINE);
            if ($line !== null && count($log) < self::MAX_LOG_LINES) {
                $log[] = $line;
            }
        }
        return [
            'unit' => $unit,
            'description' => self::text($u['description'] ?? null, 300),
            'result' => is_string($result) && preg_match('/^[a-z0-9-]{1,40}$/D', $result) ? $result : null,
            'since' => self::time($u['since'] ?? null),
            'execMainStatus' => self::int($u['execMainStatus'] ?? null, -2_147_483_648, 2_147_483_647),
            'packages' => $packages,
            'unitFile' => self::path($u['unitFile'] ?? null),
            'log' => $log,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function http5xx(mixed $v, bool &$truncated): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $source = $v['source'] ?? null;
        return [
            'source' => in_array($source, self::HTTP_SOURCES, true) ? $source : null,
            'windowHours' => self::int($v['windowHours'] ?? null, 1, 24 * 31),
            'top' => self::listOf($v['top'] ?? null, self::MAX_TOP, function (mixed $t): ?array {
                if (!self::isObject($t)) {
                    return null;
                }
                $path = self::requestPath($t['path'] ?? null);
                $status = self::int($t['status'] ?? null, 500, 599);
                $count = self::int($t['count'] ?? null, 1, PHP_INT_MAX);
                if ($path === null || $status === null || $count === null) {
                    return null;
                }
                return ['host' => self::hostname($t['host'] ?? null, true), 'method' => self::method($t['method'] ?? null), 'path' => $path,
                    'status' => $status, 'count' => $count, 'lastAt' => self::time($t['lastAt'] ?? null)];
            }, $truncated),
            'recent' => self::listOf($v['recent'] ?? null, self::MAX_RECENT, function (mixed $r): ?array {
                if (!self::isObject($r)) {
                    return null;
                }
                $at = self::time($r['at'] ?? null);
                $path = self::requestPath($r['path'] ?? null);
                $status = self::int($r['status'] ?? null, 500, 599);
                if ($at === null || $path === null || $status === null) {
                    return null;
                }
                $up = $r['upstreamSeconds'] ?? null;
                return ['at' => $at, 'host' => self::hostname($r['host'] ?? null, true), 'method' => self::method($r['method'] ?? null), 'path' => $path,
                    'status' => $status, 'upstreamSeconds' => (is_int($up) || is_float($up)) && $up >= 0 && $up <= 86400 ? round((float) $up, 3) : null];
            }, $truncated),
        ];
    }

    /**
     * HTTP-Statistik (24 h): Zähler je Statusgruppe, je Host und Stunde, häufigste und letzte 4xx (Pfade ohne
     * Query-String; 5xx stehen in http5xx).
     *
     * @return array<string, mixed>|null
     */
    private static function http(mixed $v, bool &$truncated): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $counts = function (mixed $c): array {
            $out = [];
            foreach (self::HTTP_STATUS_KEYS as $k) {
                $out[$k] = is_array($c) ? (self::int($c[$k] ?? null, 0, PHP_INT_MAX) ?? 0) : 0;
            }
            return $out;
        };
        $source = $v['source'] ?? null;
        $total = $counts($v['counts'] ?? null);
        $event = function (mixed $r, bool $top): ?array {
            if (!self::isObject($r)) {
                return null;
            }
            $path = self::requestPath($r['path'] ?? null);
            $status = self::int($r['status'] ?? null, 400, 499);
            if ($path === null || $status === null) {
                return null;
            }
            $e = ['host' => self::hostname($r['host'] ?? null, true), 'method' => self::method($r['method'] ?? null), 'path' => $path, 'status' => $status];
            if ($top) {
                $count = self::int($r['count'] ?? null, 1, PHP_INT_MAX);
                return $count === null ? null : $e + ['count' => $count, 'lastAt' => self::time($r['lastAt'] ?? null)];
            }
            $at = self::time($r['at'] ?? null);
            return $at === null ? null : ['at' => $at] + $e;
        };
        return [
            'source' => in_array($source, self::HTTP_SOURCES, true) ? $source : null,
            'windowHours' => self::int($v['windowHours'] ?? null, 1, 24 * 31),
            'total' => array_sum($total),
            'counts' => $total,
            'hosts' => self::listOf($v['hosts'] ?? null, self::MAX_HTTP_HOSTS, function (mixed $h) use ($counts): ?array {
                if (!self::isObject($h)) {
                    return null;
                }
                $c = $counts($h['counts'] ?? null);
                return ['host' => self::hostname($h['host'] ?? null, true), 'total' => array_sum($c), 'counts' => $c];
            }, $truncated),
            'hourly' => self::listOf($v['hourly'] ?? null, self::MAX_HTTP_HOURS, function (mixed $h): ?array {
                if (!self::isObject($h) || ($hour = self::time($h['hour'] ?? null)) === null) {
                    return null;
                }
                $n = fn (string $k): int => self::int($h[$k] ?? null, 0, PHP_INT_MAX) ?? 0;
                return ['hour' => $hour, 'total' => $n('total'), 'err4xx' => $n('err4xx'), 'err5xx' => $n('err5xx')];
            }, $truncated),
            'top' => self::listOf($v['top'] ?? null, self::MAX_TOP, fn (mixed $t): ?array => $event($t, true), $truncated),
            'recent' => self::listOf($v['recent'] ?? null, self::MAX_TOP, fn (mixed $r): ?array => $event($r, false), $truncated),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function logEntry(mixed $e): ?array
    {
        if (!self::isObject($e)) {
            return null;
        }
        $at = self::time($e['at'] ?? null);
        $message = self::text($e['message'] ?? null, self::MESSAGE_CHARS);
        if ($at === null || $message === null) {
            return null;
        }
        $source = $e['source'] ?? null;
        $level = $e['level'] ?? null;
        return [
            'at' => $at,
            'source' => in_array($source, self::LOG_SOURCES, true) ? $source : null,
            'level' => is_string($level) && preg_match('/^[a-z]{1,10}$/D', $level) ? $level : null,
            'message' => self::redact($message),
        ];
    }

    /** @return array<string, mixed>|null Last einer Datenbank-Instanz (braucht einen gültigen Namen) */
    private static function dbLoad(mixed $v, bool &$truncated): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $instance = $v['instance'] ?? null;
        if (!is_string($instance) || strlen($instance) > 100 || !preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $instance)) {
            return null;
        }
        $engine = $v['engine'] ?? null;
        $label = fn (mixed $s): ?string => self::text($s, self::DB_LABEL_CHARS);
        $secs = fn (mixed $s): ?float => self::num($s, 0, 1e12);
        $st = $v['statements'] ?? null;
        $statements = null;
        if (self::isObject($st)) {
            $source = $st['source'] ?? null;
            $status = $st['status'] ?? null;
            $statements = [
                'source' => in_array($source, self::DB_SOURCES, true) ? $source : null,
                'status' => in_array($status, self::DB_STATUS, true) ? $status : null,
                'since' => self::time($st['since'] ?? null),
                'checkedAt' => self::time($st['checkedAt'] ?? null),
                'top' => self::listOf($st['top'] ?? null, self::MAX_DB_STATEMENTS, function (mixed $e) use ($label, $secs): ?array {
                    if (!self::isObject($e)) {
                        return null;
                    }
                    $text = self::sql($e['text'] ?? null);
                    $calls = self::int($e['calls'] ?? null, 0, PHP_INT_MAX);
                    $total = $secs($e['totalSeconds'] ?? null);
                    if ($text === null || $calls === null || $total === null) {
                        return null;
                    }
                    return ['text' => $text, 'db' => $label($e['db'] ?? null), 'user' => $label($e['user'] ?? null), 'calls' => $calls,
                        'totalSeconds' => $total, 'meanSeconds' => $secs($e['meanSeconds'] ?? null), 'maxSeconds' => $secs($e['maxSeconds'] ?? null),
                        'rows' => self::int($e['rows'] ?? null, 0, PHP_INT_MAX)];
                }, $truncated),
            ];
        }
        $r = $v['running'] ?? null;
        $running = null;
        if (self::isObject($r)) {
            $running = [
                'intervalSeconds' => self::int($r['intervalSeconds'] ?? null, 1, 3600),
                'thresholdSeconds' => self::int($r['thresholdSeconds'] ?? null, 0, 3600),
                'windowHours' => self::int($r['windowHours'] ?? null, 1, 24 * 31),
                'samples' => self::int($r['samples'] ?? null, 0, 10_000_000),
                'sampledAt' => self::time($r['sampledAt'] ?? null),
                'top' => self::listOf($r['top'] ?? null, self::MAX_DB_STATEMENTS, function (mixed $e) use ($label, $secs): ?array {
                    if (!self::isObject($e)) {
                        return null;
                    }
                    $text = self::sql($e['text'] ?? null);
                    $count = self::int($e['count'] ?? null, 0, PHP_INT_MAX);
                    $total = $secs($e['totalSeconds'] ?? null);
                    if ($text === null || $count === null || $total === null) {
                        return null;
                    }
                    return ['text' => $text, 'db' => $label($e['db'] ?? null), 'user' => $label($e['user'] ?? null), 'state' => $label($e['state'] ?? null),
                        'count' => $count, 'totalSeconds' => $total, 'maxSeconds' => $secs($e['maxSeconds'] ?? null),
                        'lastAt' => self::time($e['lastAt'] ?? null), 'runningNow' => ($e['runningNow'] ?? false) === true];
                }, $truncated),
            ];
        }
        return [
            'instance' => $instance,
            'engine' => in_array($engine, self::DB_ENGINES, true) ? $engine : null,
            'statements' => $statements,
            'running' => $running,
        ];
    }

    /** @return array<string, mixed>|null Verursacher der Auslastung (braucht sampledAt) */
    private static function processes(mixed $v, bool &$truncated): ?array
    {
        if (!self::isObject($v)) {
            return null;
        }
        $sampledAt = self::time($v['sampledAt'] ?? null);
        if ($sampledAt === null) {
            return null;
        }
        $kind = fn (mixed $k): string => is_string($k) && in_array($k, self::PROC_KINDS, true) ? $k : 'other';
        $name = fn (mixed $n): ?string => self::text($n, 128);
        $user = fn (mixed $u): ?string => self::text($u, self::DB_LABEL_CHARS);
        $cpu = fn (mixed $c): float => self::num($c, 0, 1_000_000) ?? 0.0;
        $bytes = fn (mixed $b): int => self::int($b, 0, PHP_INT_MAX) ?? 0;
        return [
            'sampledAt' => $sampledAt,
            'intervalSeconds' => self::int($v['intervalSeconds'] ?? null, 1, 86400),
            'cores' => self::int($v['cores'] ?? null, 1, 65536),
            'windowHours' => self::int($v['windowHours'] ?? null, 1, 24 * 31),
            'top' => self::listOf($v['top'] ?? null, self::MAX_PROC_TOP, function (mixed $p) use ($kind, $name, $user, $cpu, $bytes): ?array {
                if (!self::isObject($p) || ($comm = self::text($p['comm'] ?? null, 32)) === null) {
                    return null;
                }
                return ['pid' => self::int($p['pid'] ?? null, 1, 2_147_483_647), 'comm' => $comm, 'user' => $user($p['user'] ?? null),
                    'kind' => $kind($p['kind'] ?? null), 'group' => $name($p['group'] ?? null),
                    'cpuPercent' => $cpu($p['cpuPercent'] ?? null), 'rssBytes' => $bytes($p['rssBytes'] ?? null)];
            }, $truncated),
            'groups' => self::listOf($v['groups'] ?? null, self::MAX_PROC_GROUPS, function (mixed $g) use ($kind, $name, $user, $cpu, $bytes): ?array {
                if (!self::isObject($g) || ($n = $name($g['name'] ?? null)) === null) {
                    return null;
                }
                $comms = [];
                foreach (self::plainList($g['comms'] ?? null) as $c) {
                    $c = self::text($c, 32);
                    if ($c !== null && !in_array($c, $comms, true) && count($comms) < self::MAX_COMMS) {
                        $comms[] = $c;
                    }
                }
                return ['kind' => $kind($g['kind'] ?? null), 'name' => $n, 'user' => $user($g['user'] ?? null),
                    'processes' => self::int($g['processes'] ?? null, 0, 10_000_000) ?? 0, 'cpuPercent' => $cpu($g['cpuPercent'] ?? null),
                    'rssBytes' => $bytes($g['rssBytes'] ?? null), 'comms' => $comms];
            }, $truncated),
            'peaks' => self::listOf($v['peaks'] ?? null, self::MAX_PROC_PEAKS, function (mixed $p) use ($kind, $name, $cpu, $bytes): ?array {
                if (!self::isObject($p) || ($n = $name($p['name'] ?? null)) === null) {
                    return null;
                }
                return ['kind' => $kind($p['kind'] ?? null), 'name' => $n,
                    'maxCpuPercent' => $cpu($p['maxCpuPercent'] ?? null), 'maxCpuAt' => self::time($p['maxCpuAt'] ?? null),
                    'avgCpuPercent' => $cpu($p['avgCpuPercent'] ?? null),
                    'maxRssBytes' => $bytes($p['maxRssBytes'] ?? null), 'maxRssAt' => self::time($p['maxRssAt'] ?? null)];
            }, $truncated),
            'hourly' => self::listOf($v['hourly'] ?? null, self::MAX_PROC_HOURS, function (mixed $h) use ($kind, $name, $cpu, &$truncated): ?array {
                if (!self::isObject($h) || ($hour = self::time($h['hour'] ?? null)) === null) {
                    return null;
                }
                return ['hour' => $hour, 'top' => self::listOf($h['top'] ?? null, self::MAX_PROC_HOUR_TOP, function (mixed $t) use ($kind, $name, $cpu): ?array {
                    if (!self::isObject($t) || ($n = $name($t['name'] ?? null)) === null) {
                        return null;
                    }
                    return ['kind' => $kind($t['kind'] ?? null), 'name' => $n, 'maxCpuPercent' => $cpu($t['maxCpuPercent'] ?? null)];
                }, $truncated)];
            }, $truncated),
        ];
    }

    /** SQL-Text (≤ 300 Zeichen, eine Zeile), zusätzlich ohne verbliebene Werte (redactSql). */
    private static function sql(mixed $v): ?string
    {
        $t = self::text($v, self::SQL_CHARS);
        return $t === null ? null : self::redactSql($t);
    }

    /**
     * Zusätzliche Absicherung zum Agent, der alle Werte schon ersetzt: verbliebene Zeichenketten in einfachen
     * Anführungszeichen (auch offen am Ende), PostgreSQL-$…$-Zeichenketten und alleinstehende Zahlen werden zu „?“.
     */
    public static function redactSql(string $sql): string
    {
        $sql = (string) preg_replace("~'(?:[^'\\\\]|\\\\.|'')*(?:'|$)~su", '?', $sql);
        $sql = (string) preg_replace('~(?<![\w$])\$([A-Za-z_][A-Za-z0-9_]*|)\$.*?(?:\$\1\$|$)~su', '?', $sql);
        return (string) preg_replace('~(?<![\w$.])(?:0x[0-9A-Fa-f]+|\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|\.\d+)(?![\w$])~u', '?', $sql);
    }

    /**
     * Zusätzliche Absicherung zum Agent: Client-IPs, Zugangsdaten in URLs und „password=…“/„token=…“ entfernen.
     */
    public static function redact(string $message): string
    {
        $message = (string) preg_replace('~(client:\s*)[0-9A-Fa-f.:\[\]]+~', '$1•••', $message);
        $message = (string) preg_replace('~(://)[^/\s:@]+:[^/\s@]*@~', '$1•••@', $message);
        $message = (string) preg_replace('~(?<![A-Za-z])(password|passwd|pwd|token|secret|api[_-]?key|access[_-]?key)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;"\']+)~i', '$1$2•••', $message);
        return (string) preg_replace('~\b(Authorization\s*:\s*)(\S+\s+)?\S+~i', '$1•••', $message);
    }

    /**
     * Liste prüfen: nur Listen, höchstens $max gültige Einträge (darüber hinaus → $truncated).
     *
     * @param callable(mixed): (array<string, mixed>|null) $item
     * @return list<array<string, mixed>>
     */
    public static function listOf(mixed $v, int $max, callable $item, bool &$truncated): array
    {
        $out = [];
        foreach (self::plainList($v) as $raw) {
            $e = $item($raw);
            if ($e === null) {
                continue;
            }
            if (count($out) >= $max) {
                $truncated = true;
                break;
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * Auf MAX_BYTES kürzen: die jeweils größte Liste halbieren, bis das Ergebnis passt. true, wenn gekürzt wurde.
     *
     * @param array<string, mixed> $d
     */
    private static function fit(array &$d): bool
    {
        $cut = false;
        while (strlen(self::encode($d)) > self::MAX_BYTES) {
            $sizes = [];
            foreach (['tls', 'updates', 'failedUnits', 'errorLog'] as $k) {
                $sizes[$k] = $d[$k] === [] ? 0 : strlen(self::encode($d[$k]));
            }
            foreach (['top', 'recent'] as $k) {
                $sizes["http5xx.$k"] = ($d['http5xx'][$k] ?? []) === [] ? 0 : strlen(self::encode($d['http5xx'][$k]));
            }
            foreach (['top', 'recent', 'hosts'] as $k) {
                $sizes["http.$k"] = ($d['http'][$k] ?? []) === [] ? 0 : strlen(self::encode($d['http'][$k]));
            }
            $sizes['system.cron'] = ($d['system']['cron'] ?? []) === [] ? 0 : strlen(self::encode($d['system']['cron']));
            foreach (['top', 'groups', 'peaks', 'hourly'] as $k) {
                $sizes["processes.$k"] = ($d['processes'][$k] ?? []) === [] ? 0 : strlen(self::encode($d['processes'][$k]));
            }
            foreach ($d['dbLoad'] as $i => $l) {
                foreach (['statements', 'running'] as $k) {
                    $sizes["dbLoad.$i.$k"] = ($l[$k]['top'] ?? []) === [] ? 0 : strlen(self::encode($l[$k]['top']));
                }
            }
            arsort($sizes);
            $key = (string) array_key_first($sizes);
            if ($sizes[$key] === 0) {
                break;
            }
            $half = fn (array $list): array => array_slice($list, 0, intdiv(count($list), 2));
            $path = explode('.', $key);
            if ($path[0] === 'http5xx' || $path[0] === 'processes' || $path[0] === 'http' || $path[0] === 'system') {
                $d[$path[0]][$path[1]] = $half($d[$path[0]][$path[1]]);
            } elseif ($path[0] === 'dbLoad') {
                $d['dbLoad'][(int) $path[1]][$path[2]]['top'] = $half($d['dbLoad'][(int) $path[1]][$path[2]]['top']);
            } else {
                $d[$key] = $half($d[$key]);
            }
            $cut = true;
        }
        return $cut;
    }

    private static function encode(mixed $v): string
    {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<mixed> */
    public static function plainList(mixed $v): array
    {
        return is_array($v) && array_is_list($v) ? $v : [];
    }

    public static function time(mixed $v): ?string
    {
        $t = Time::parse($v);
        return $t === null ? null : Time::iso($t->format(DATE_ATOM));
    }

    /** Text als gültiges UTF-8, Steuerzeichen durch Leerzeichen ersetzt, getrimmt und gekürzt; leer → null. */
    public static function text(mixed $v, int $maxChars): ?string
    {
        if (!is_string($v) || strlen($v) > 64 * $maxChars || !mb_check_encoding($v, 'UTF-8')) {
            return null;
        }
        $v = trim((string) preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', $v));
        if (mb_strlen($v) > $maxChars) {
            $v = rtrim(mb_substr($v, 0, $maxChars - 1)) . '…';
        }
        return $v === '' ? null : $v;
    }

    /** Hostname (auch mit Platzhalter „*.“), klein geschrieben; mit $port optional „:Port“. */
    public static function hostname(mixed $v, bool $port = false): ?string
    {
        if (!is_string($v) || strlen($v) > 260) {
            return null;
        }
        $host = $port && preg_match('/^(.+):\d{1,5}$/D', $v, $m) ? $m[1] : $v;
        return strlen($host) <= 253 && preg_match('/^(\*\.)?[A-Za-z0-9_](?:[A-Za-z0-9_.-]*[A-Za-z0-9])?$/D', $host) ? strtolower($v) : null;
    }

    /** Absoluter Pfad ohne Steuerzeichen (≤ 1024 Byte). */
    public static function path(mixed $v): ?string
    {
        return is_string($v) && $v !== '' && $v[0] === '/' && strlen($v) <= 1024 && mb_check_encoding($v, 'UTF-8')
            && !preg_match('/[\p{Cc}]/u', $v) ? $v : null;
    }

    /** Pfad einer Anfrage ohne Query-String (der Agent schickt keinen; zur Sicherheit abgeschnitten). */
    public static function requestPath(mixed $v): ?string
    {
        if (!is_string($v) || $v === '' || strlen($v) > 4096 || !mb_check_encoding($v, 'UTF-8') || preg_match('/[\p{Cc}]/u', $v)) {
            return null;
        }
        $v = explode('?', explode('#', $v, 2)[0], 2)[0];
        if ($v === '' || ($v[0] !== '/' && $v !== '*')) {
            return null;
        }
        return strlen($v) > 1024 ? mb_strcut($v, 0, 1024) : $v;
    }

    public static function method(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Z]{1,16}$/D', $v) ? $v : null;
    }

    public static function package(mixed $v): ?string
    {
        return is_string($v) && preg_match(self::PACKAGE, $v) ? $v : null;
    }

    public static function version(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9.+:~_-]{1,100}$/D', $v) ? $v : null;
    }

    public static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** Zahl (auch ganzzahlig) im Bereich, auf 3 Nachkommastellen gerundet, sonst null. */
    public static function num(mixed $v, float $min, float $max): ?float
    {
        if (!is_int($v) && !is_float($v)) {
            return null;
        }
        $f = (float) $v;
        return is_finite($f) && $f >= $min && $f <= $max ? round($f, 3) : null;
    }

    public static function int(mixed $v, int $min, int $max): ?int
    {
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e15) {
            $v = (int) $v;
        }
        return is_int($v) && $v >= $min && $v <= $max ? $v : null;
    }
}
