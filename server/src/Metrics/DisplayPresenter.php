<?php

declare(strict_types=1);

namespace Polder\Metrics;

/**
 * Dashboard für Display-Links (GET /display/dashboard): baut die Antwort ausschließlich aus einer
 * **Positivliste** von Feldern des normalen Dashboards. Was hier nicht ausdrücklich steht, geht nicht hinaus –
 * neue Felder im normalen Dashboard tauchen auf einem Display also nie versehentlich auf.
 *
 * Nicht enthalten: Geräte-, Sitzungs- und Repo-IDs, Einstellungen, Hostnamen, Betriebssystem/Agent-Version,
 * Kennungen und Hosts der Storage Boxen (account = Login-Name), Quellen, Dateisystem-Typen und -Quellen. Von den
 * Betriebsdaten nur Zähler und Ampel: keine Dienst-/Unit-Namen, keine Domains der TLS-Zertifikate, keine
 * Datenbank-Instanzen. Steht in einem angezeigten Namen (Box-Name, Mountpunkt) dennoch eine Box-Kennung, ein
 * Storage-Box-Host oder eine IP-Adresse, wird sie maskiert (mask()).
 * Server und Boxen tragen statt ihrer ID eine undurchsichtige Referenz `ref` (HMAC mit dem Schlüssel des
 * Displays), die nur für dieses Display gilt und für GET /display/series dient.
 */
final class DisplayPresenter
{
    /** Länge der Referenz (base64url von 16 Byte HMAC = 128 Bit) */
    private const REF_BYTES = 16;
    /** Warnungen der Betriebsdaten (Dashboard::ops) */
    private const ALERTS = ['service_down', 'tls_expiring', 'security_updates', 'reboot_required'];

    /**
     * @param array<string, mixed> $dash Ergebnis von Dashboard::build()
     * @return array<string, mixed>
     */
    public static function dashboard(array $dash, DisplayContext $ctx, string $label): array
    {
        return [
            'generatedAt' => $dash['generatedAt'] ?? null,
            'label' => $label,
            'locale' => $ctx->locale ?? \Polder\I18n\Translator::defaultLocale(),
            'servers' => array_map(fn (array $s): array => self::server($s, $ctx), $dash['servers'] ?? []),
            'storageBoxes' => array_map(fn (array $b): array => self::box($b, $ctx), $dash['storageBoxes'] ?? []),
            // Seiten und Wechsel (Einstellung des Displays): perPage null = alles auf einer Seite
            'rotation' => ['perPage' => $ctx->perPage, 'seconds' => $ctx->rotateSeconds],
        ];
    }

    /** Undurchsichtige Referenz eines Servers (s_…) bzw. einer Storage Box (b_…) für dieses Display. */
    public static function ref(DisplayContext $ctx, string $type, string $id): string
    {
        $mac = substr(hash_hmac('sha256', $type . ':' . $id, $ctx->refKey, true), 0, self::REF_BYTES);
        return ($type === 'server' ? 's_' : 'b_') . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private static function server(array $s, DisplayContext $ctx): array
    {
        $d = is_array($s['device'] ?? null) ? $s['device'] : [];
        $backup = is_array($d['backup'] ?? null) ? $d['backup'] : null;
        $cur = is_array($s['current'] ?? null) ? $s['current'] : null;
        $peaks = is_array($s['peaks'] ?? null) ? $s['peaks'] : [];
        $fsPeaks = [];
        foreach ((array) ($peaks['filesystems'] ?? []) as $mount => $p) {
            $fsPeaks[self::mask((string) $mount)] = self::peaks($p);
        }
        $backupOut = $backup === null ? null : [
            'lastSuccessAt' => $backup['lastSuccessAt'] ?? null,
            'lastRunStatus' => $backup['lastRunStatus'] ?? null,
            'overdue' => (bool) ($backup['overdue'] ?? false),
        ];
        return [
            'ref' => self::ref($ctx, 'server', (string) ($d['id'] ?? '')),
            'device' => [
                'name' => self::mask((string) ($d['name'] ?? '')),
                'kind' => $d['kind'] ?? null,
                'platform' => $d['platform'] ?? null,
                'online' => (bool) ($d['online'] ?? false),
                'lastSeenAt' => $d['lastSeenAt'] ?? null,
                'backup' => $backupOut,
            ],
            'online' => (bool) ($s['online'] ?? false),
            'lastMetricsAt' => $s['lastMetricsAt'] ?? null,
            'current' => $cur === null ? null : [
                'cpuPercent' => $cur['cpuPercent'] ?? null,
                'load' => $cur['load'] ?? null,
                'cores' => $cur['cores'] ?? null,
                'memoryPercent' => $cur['memoryPercent'] ?? null,
                'memoryUsedBytes' => $cur['memoryUsedBytes'] ?? null,
                'memoryTotalBytes' => $cur['memoryTotalBytes'] ?? null,
                'swapPercent' => $cur['swapPercent'] ?? null,
                'rxBps' => $cur['rxBps'] ?? null,
                'txBps' => $cur['txBps'] ?? null,
                'uptimeSeconds' => $cur['uptimeSeconds'] ?? null,
                'filesystems' => array_map(fn (array $f): array => [
                    'mount' => self::mask((string) ($f['mount'] ?? '')),
                    'usedPercent' => $f['usedPercent'] ?? null,
                    'usedBytes' => $f['usedBytes'] ?? null,
                    'totalBytes' => $f['totalBytes'] ?? null,
                    'network' => ($f['network'] ?? false) === true,
                ], array_values(array_filter((array) ($cur['filesystems'] ?? []), 'is_array'))),
            ],
            'peaks' => [
                'cpuPercent' => self::peaks($peaks['cpuPercent'] ?? null),
                'memoryPercent' => self::peaks($peaks['memoryPercent'] ?? null),
                'load1' => self::peaks($peaks['load1'] ?? null),
                'rxBps' => self::peaks($peaks['rxBps'] ?? null),
                'txBps' => self::peaks($peaks['txBps'] ?? null),
                'webRps' => self::peaks($peaks['webRps'] ?? null),
                'dbConnections' => self::peaks($peaks['dbConnections'] ?? null),
                'dbQps' => self::peaks($peaks['dbQps'] ?? null),
                'filesystems' => (object) $fsPeaks,
            ],
            'backup' => $backupOut,
            'ops' => self::ops($s['ops'] ?? null),
        ];
    }

    /**
     * Betriebsdaten für Displays: nur Zähler und Ampel (keine Namen von Diensten/Units/Instanzen, keine Domains,
     * keine Zeitpunkte der Prüfungen).
     *
     * @return array<string, mixed>|null
     */
    private static function ops(mixed $o): ?array
    {
        if (!is_array($o)) {
            return null;
        }
        $num = fn (mixed $v): float|int|null => is_int($v) || is_float($v) ? $v : null;
        $sv = is_array($o['services'] ?? null) ? $o['services'] : null;
        $web = is_array($o['web'] ?? null) ? $o['web'] : null;
        $fpm = is_array($o['phpFpm'] ?? null) ? $o['phpFpm'] : null;
        $db = is_array($o['databases'] ?? null) ? $o['databases'] : null;
        $tls = is_array($o['tls'] ?? null) ? $o['tls'] : null;
        $up = is_array($o['updates'] ?? null) ? $o['updates'] : null;
        $alerts = array_values(array_filter((array) ($o['alerts'] ?? []), fn (mixed $a): bool => in_array($a, self::ALERTS, true)));
        return [
            'services' => $sv === null ? null : ['total' => $num($sv['total'] ?? null), 'down' => $num($sv['down'] ?? null), 'failedUnits' => $num($sv['failedUnits'] ?? null)],
            'web' => $web === null ? null : ['requestsPerSecond' => $num($web['requestsPerSecond'] ?? null), 'errorPercent5xx' => $num($web['errorPercent5xx'] ?? null)],
            'phpFpm' => $fpm === null ? null : ['pools' => $num($fpm['pools'] ?? null), 'processes' => $num($fpm['processes'] ?? null)],
            'databases' => $db === null ? null : [
                'instances' => $num($db['instances'] ?? null),
                'connections' => $num($db['connections'] ?? null),
                'queriesPerSecond' => $num($db['queriesPerSecond'] ?? null),
                'slowQueriesPerMinute' => $num($db['slowQueriesPerMinute'] ?? null),
            ],
            'tls' => $tls === null ? null : ['certificates' => $num($tls['certificates'] ?? null), 'daysLeft' => $num($tls['daysLeft'] ?? null)],
            'updates' => $up === null ? null : ['pending' => $num($up['pending'] ?? null), 'security' => $num($up['security'] ?? null)],
            'rebootRequired' => is_bool($o['rebootRequired'] ?? null) ? $o['rebootRequired'] : null,
            'alerts' => $alerts,
        ];
    }

    /**
     * Maskiert in angezeigten Namen, was ein Display nicht zeigen soll: Kennungen von Storage Boxen (u123456,
     * u123456-sub1 → u••••56), Storage-Box-Hosts (…your-storagebox.de) und IP-Adressen.
     */
    public static function mask(string $text): string
    {
        // Hosts zuerst (enthalten die Kennung): u123456-sub1.your-storagebox.de → u••••56
        $text = (string) preg_replace_callback(
            '/\b(?:(u\d+)(?:-sub\d+)?\.)?(?:[a-z0-9-]+\.)*your-storagebox\.de\b/i',
            fn (array $m): string => ($m[1] ?? '') !== '' ? self::maskAccount($m[1]) : '•••',
            $text,
        );
        $text = (string) preg_replace_callback('/\b(u\d{3,})(?:-sub\d+)?\b/i', fn (array $m): string => self::maskAccount($m[1]), $text);
        // IPv4 und IPv6 (mindestens drei Gruppen mit Doppelpunkt)
        $text = (string) preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '•.•.•.•', $text);
        return (string) preg_replace('/\b[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}\b/i', '•:•', $text);
    }

    private static function maskAccount(string $account): string
    {
        $digits = substr($account, 1);
        return $account[0] . str_repeat('•', max(1, strlen($digits) - 2)) . substr($digits, -2);
    }

    /**
     * @param array<string, mixed> $b
     * @return array<string, mixed>
     */
    private static function box(array $b, DisplayContext $ctx): array
    {
        return [
            'ref' => self::ref($ctx, 'box', (string) ($b['id'] ?? '')),
            'name' => self::mask((string) ($b['name'] ?? '')),
            'capacityBytes' => $b['capacityBytes'] ?? null,
            'usedBytes' => $b['usedBytes'] ?? null,
            'usedPercent' => $b['usedPercent'] ?? null,
            'online' => (bool) ($b['online'] ?? false),
            'measuredAt' => $b['measuredAt'] ?? null,
            'peaks' => ['usedPercent' => self::peaks($b['peaks']['usedPercent'] ?? null)],
            'growthBytesPerDay30d' => $b['growthBytesPerDay30d'] ?? null,
            'fullInDays' => $b['fullInDays'] ?? null,
        ];
    }

    /** @return array{h24: mixed, d7: mixed, d30: mixed, d365: mixed} */
    private static function peaks(mixed $p): array
    {
        $p = is_array($p) ? $p : [];
        $num = fn (mixed $v): float|int|null => is_int($v) || is_float($v) ? $v : null;
        return ['h24' => $num($p['h24'] ?? null), 'd7' => $num($p['d7'] ?? null), 'd30' => $num($p['d30'] ?? null), 'd365' => $num($p['d365'] ?? null)];
    }
}
