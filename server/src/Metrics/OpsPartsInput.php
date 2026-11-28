<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Metrics\OpsDetailsInput as I;

/**
 * Prüft die Teile „ops.software“ (installierte Software) und „ops.runtime“ (Dienste, Timer, Ports, Container) des
 * Heartbeats (docs/API.md „Dashboard: Software, Dienste und HTTP-Statistik“). Nachsichtig wie OpsDetailsInput:
 * Unplausibles fällt weg, nie 422, unbekannte Felder werden ignoriert, Texte und Listen sind begrenzt; zu groß →
 * die größten Listen werden gekürzt (truncated: true). Kein Objekt → null (der gespeicherte Stand bleibt).
 *
 * Gemeldet werden nur Namen, Versionen, Zustände und Zeiten – keine Konfigurationsinhalte, keine Befehlszeilen,
 * keine Umgebungen, keine Gegenstellen von Verbindungen. Abrufbar nur für den Eigentümer.
 */
final class OpsPartsInput
{
    /** Größengrenzen (wie der Agent): Software 384 KB, Runtime 192 KB */
    public const MAX_SOFTWARE_BYTES = 393_216;
    public const MAX_RUNTIME_BYTES = 196_608;
    public const MAX_PACKAGES = 5000;
    public const MAX_KEY_PACKAGES = 500;
    public const MAX_MODULES = 300;
    public const MAX_PHP = 40;
    public const MAX_SAPIS = 10;
    public const MAX_EXTENSIONS = 200;
    public const MAX_DB = 20;
    public const MAX_PLUGINS = 200;
    public const MAX_DB_EXTENSIONS = 2000;
    public const MAX_SERVICES = 300;
    public const MAX_TIMERS = 100;
    public const MAX_PORTS = 200;
    public const MAX_CONTAINERS = 200;
    public const WEB_SERVERS = ['apache2', 'nginx'];
    public const MODULE_SOURCES = ['enabled', 'builtin', 'dynamic'];
    public const PHP_FLAVORS = ['debian', 'plesk', 'alt'];
    public const RUNTIMES = ['node', 'python3', 'java', 'go'];
    public const CONTAINER_STATES = ['running', 'paused', 'restarting', 'exited', 'dead', 'created', 'stopped'];
    public const CONTAINER_ENGINES = ['docker', 'podman', 'lxc'];
    public const MAX_CONTAINER_PORTS = 20;
    public const MAX_APPS = 150;
    public const MAX_APP_EXTENSIONS = 300;
    public const APP_CATEGORIES = ['mail', 'cache', 'proxy', 'security', 'tls', 'dns', 'files', 'backup', 'panel', 'search', 'runtime', 'monitoring'];
    private const NAME = '/^[A-Za-z0-9_][A-Za-z0-9_.+-]{0,99}$/D';
    private const UNIT = '/^[A-Za-z0-9:_.@\\\\-]{1,250}\.(service|socket|timer|mount|automount|swap|target|path|slice|scope|device)$/D';

    /** @return array<string, mixed>|null */
    public static function software(mixed $v): ?array
    {
        if (!I::isObject($v)) {
            return null;
        }
        $t = ($v['truncated'] ?? false) === true;
        $text = fn (mixed $s, int $n = 100): ?string => I::text($s, $n);
        $os = I::isObject($v['os'] ?? null) ? [
            'name' => $text($v['os']['name'] ?? null), 'id' => $text($v['os']['id'] ?? null, 40),
            'versionId' => $text($v['os']['versionId'] ?? null, 40), 'codename' => $text($v['os']['codename'] ?? null, 40),
        ] : null;
        $pkg = fn (mixed $p): ?array => I::isObject($p) && ($n = I::package($p['name'] ?? null)) !== null
            ? ['name' => $n, 'version' => I::version($p['version'] ?? null)] : null;
        $ct = $v['containers'] ?? null;
        $out = [
            'collectedAt' => I::time($v['collectedAt'] ?? null),
            'os' => $os,
            'kernel' => $text($v['kernel'] ?? null),
            'rebootRequired' => is_bool($v['rebootRequired'] ?? null) ? $v['rebootRequired'] : null,
            'rebootPackages' => self::names($v['rebootPackages'] ?? null, 100, fn (mixed $p): ?string => I::package($p)),
            'plesk' => $text($v['plesk'] ?? null),
            'webServers' => I::listOf($v['webServers'] ?? null, 5, function (mixed $w) use (&$t): ?array {
                if (!I::isObject($w) || !in_array($w['name'] ?? null, self::WEB_SERVERS, true)) {
                    return null;
                }
                return [
                    'name' => $w['name'], 'version' => I::version($w['version'] ?? null), 'package' => I::package($w['package'] ?? null),
                    'running' => ($w['running'] ?? false) === true,
                    'modules' => I::listOf($w['modules'] ?? null, self::MAX_MODULES, fn (mixed $m): ?array => I::isObject($m) && ($n = self::name($m['name'] ?? null)) !== null
                        ? ['name' => $n, 'source' => in_array($m['source'] ?? null, self::MODULE_SOURCES, true) ? $m['source'] : null] : null, $t),
                ];
            }, $t),
            'php' => I::listOf($v['php'] ?? null, self::MAX_PHP, function (mixed $p) use (&$t): ?array {
                $ver = is_array($p) ? ($p['version'] ?? null) : null;
                if (!I::isObject($p) || !is_string($ver) || !preg_match('/^\d\.\d{1,2}$/D', $ver)) {
                    return null;
                }
                return [
                    'version' => $ver, 'flavor' => in_array($p['flavor'] ?? null, self::PHP_FLAVORS, true) ? $p['flavor'] : null,
                    'path' => I::path($p['path'] ?? null), 'package' => I::package($p['package'] ?? null), 'packageVersion' => I::version($p['packageVersion'] ?? null),
                    'sapis' => I::listOf($p['sapis'] ?? null, self::MAX_SAPIS, function (mixed $s): ?array {
                        $n = is_array($s) ? ($s['name'] ?? null) : null;
                        if (!I::isObject($s) || !is_string($n) || !preg_match('~^[A-Za-z0-9_./-]{1,20}$~D', $n)) {
                            return null;
                        }
                        return ['name' => $n, 'extensions' => self::names($s['extensions'] ?? null, self::MAX_EXTENSIONS, fn (mixed $e): ?string => self::name($e))];
                    }, $t),
                ];
            }, $t),
            'databases' => I::listOf($v['databases'] ?? null, self::MAX_DB, function (mixed $d) use (&$t, $text): ?array {
                $inst = is_array($d) ? ($d['instance'] ?? null) : null;
                if (!I::isObject($d) || !is_string($inst) || strlen($inst) > 100 || !preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $inst)) {
                    return null;
                }
                $label = fn (mixed $s): ?string => I::text($s, 64);
                return [
                    'instance' => $inst, 'engine' => in_array($d['engine'] ?? null, I::DB_ENGINES, true) ? $d['engine'] : null,
                    'version' => $label($d['version'] ?? null),
                    'plugins' => I::listOf($d['plugins'] ?? null, self::MAX_PLUGINS, fn (mixed $p): ?array => I::isObject($p) && ($n = $label($p['name'] ?? null)) !== null
                        ? ['name' => $n, 'version' => $label($p['version'] ?? null), 'type' => $label($p['type'] ?? null)] : null, $t),
                    'extensions' => I::listOf($d['extensions'] ?? null, self::MAX_DB_EXTENSIONS, fn (mixed $e): ?array => I::isObject($e) && ($n = $label($e['name'] ?? null)) !== null
                        ? ['database' => $label($e['database'] ?? null), 'name' => $n, 'version' => $label($e['version'] ?? null)] : null, $t),
                    'error' => $text($d['error'] ?? null, 200),
                ];
            }, $t),
            'containers' => I::isObject($ct) ? ['docker' => I::version($ct['docker'] ?? null), 'containerd' => I::version($ct['containerd'] ?? null),
                'podman' => I::version($ct['podman'] ?? null)] : null,
            'runtimes' => I::listOf($v['runtimes'] ?? null, 20, fn (mixed $r): ?array => I::isObject($r) && in_array($r['name'] ?? null, self::RUNTIMES, true)
                ? ['name' => $r['name'], 'version' => I::version($r['version'] ?? null), 'source' => I::package($r['source'] ?? null) ?? I::path($r['source'] ?? null)] : null, $t),
            'keyPackages' => I::listOf($v['keyPackages'] ?? null, self::MAX_KEY_PACKAGES, $pkg, $t),
            'apps' => I::listOf($v['apps'] ?? null, self::MAX_APPS, function (mixed $a) use (&$t, $text): ?array {
                if (!I::isObject($a) || !in_array($a['category'] ?? null, self::APP_CATEGORIES, true) || ($name = $text($a['name'] ?? null, 64)) === null) {
                    return null;
                }
                $exts = self::names($a['extensions'] ?? null, self::MAX_APP_EXTENSIONS,
                    fn (mixed $e): ?string => is_string($e) && preg_match('#^[@A-Za-z0-9_][A-Za-z0-9_.+/@~=: -]{0,159}$#D', $e) ? $e : null);
                $total = I::int($a['extensionsTotal'] ?? null, 0, 1_000_000) ?? 0;
                if ($total > count($exts)) {
                    $t = true;
                }
                return ['category' => $a['category'], 'name' => $name, 'version' => I::version($a['version'] ?? null) ?? $text($a['version'] ?? null, 40),
                    'source' => I::package($a['source'] ?? null) ?? I::path($a['source'] ?? null), 'extensions' => $exts,
                    'extensionsLabel' => $text($a['extensionsLabel'] ?? null, 60), 'extensionsTotal' => max($total, count($exts))];
            }, $t),
            'packages' => I::listOf($v['packages'] ?? null, self::MAX_PACKAGES, $pkg, $t),
            'packagesTotal' => 0,
            'truncated' => false,
        ];
        $out['packagesTotal'] = max(count($out['packages']), I::int($v['packagesTotal'] ?? null, 0, 1_000_000) ?? 0);
        $out['truncated'] = self::fit($out, self::MAX_SOFTWARE_BYTES, ['packages', 'keyPackages']) || $t;
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function runtime(mixed $v): ?array
    {
        if (!I::isObject($v)) {
            return null;
        }
        $t = ($v['truncated'] ?? false) === true;
        $unit = fn (mixed $u, string $suffix): ?string => is_string($u) && preg_match(self::UNIT, $u) && str_ends_with($u, $suffix) ? $u : null;
        $label = fn (mixed $s, int $n = 64): ?string => I::text($s, $n);
        $int = fn (mixed $n, int $min = 0, int $max = PHP_INT_MAX): ?int => I::int($n, $min, $max);
        $state = fn (mixed $s): ?string => is_string($s) && preg_match('/^[a-z][a-z-]{0,31}$/D', $s) ? $s : null;
        $out = [
            'collectedAt' => I::time($v['collectedAt'] ?? null),
            'services' => I::listOf($v['services'] ?? null, self::MAX_SERVICES, fn (mixed $s): ?array => I::isObject($s) && ($u = $unit($s['unit'] ?? null, '.service')) !== null ? [
                'unit' => $u, 'description' => $label($s['description'] ?? null, 200), 'sub' => $state($s['sub'] ?? null), 'since' => I::time($s['since'] ?? null),
                'mainPid' => $int($s['mainPid'] ?? null, 1, 2_147_483_647), 'memoryBytes' => $int($s['memoryBytes'] ?? null),
                'restarts' => $int($s['restarts'] ?? null, 0, 10_000_000), 'enabled' => $state($s['enabled'] ?? null),
            ] : null, $t),
            'timers' => I::listOf($v['timers'] ?? null, self::MAX_TIMERS, fn (mixed $s): ?array => I::isObject($s) && ($u = $unit($s['unit'] ?? null, '.timer')) !== null ? [
                'unit' => $u, 'description' => $label($s['description'] ?? null, 200), 'activates' => is_string($s['activates'] ?? null) && preg_match(self::UNIT, $s['activates']) ? $s['activates'] : null,
                'active' => ($s['active'] ?? false) === true, 'next' => I::time($s['next'] ?? null), 'last' => I::time($s['last'] ?? null),
            ] : null, $t),
            'ports' => I::listOf($v['ports'] ?? null, self::MAX_PORTS, function (mixed $p) use ($label, $int): ?array {
                $addr = is_array($p) ? ($p['address'] ?? null) : null;
                $port = $int(is_array($p) ? ($p['port'] ?? null) : null, 0, 65535);
                if (!I::isObject($p) || !in_array($p['proto'] ?? null, ['tcp', 'udp'], true) || !is_string($addr) || filter_var($addr, FILTER_VALIDATE_IP) === false || $port === null) {
                    return null;
                }
                $kind = $p['kind'] ?? null;
                return ['proto' => $p['proto'], 'address' => $addr, 'port' => $port, 'pid' => $int($p['pid'] ?? null, 1, 2_147_483_647),
                    'process' => $label($p['process'] ?? null, 32), 'user' => $label($p['user'] ?? null),
                    'kind' => is_string($kind) && in_array($kind, I::PROC_KINDS, true) ? $kind : null, 'group' => $label($p['group'] ?? null, 128)];
            }, $t),
            'containers' => I::listOf($v['containers'] ?? null, self::MAX_CONTAINERS, function (mixed $c) use ($int, $state): ?array {
                $name = is_array($c) ? ($c['name'] ?? null) : null;
                if (!I::isObject($c) || !is_string($name) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name)) {
                    return null;
                }
                $image = $c['image'] ?? null;
                $compose = fn (mixed $s): ?string => is_string($s) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $s) ? $s : null;
                $ports = [];
                foreach (I::plainList($c['ports'] ?? null) as $p) {
                    $cp = is_array($p) ? $int($p['containerPort'] ?? null, 1, 65535) : null;
                    $hp = is_array($p) ? $int($p['hostPort'] ?? null, 1, 65535) : null;
                    if ($cp !== null && $hp !== null && count($ports) < self::MAX_CONTAINER_PORTS) {
                        $ports[] = ['containerPort' => $cp, 'hostPort' => $hp, 'proto' => in_array($p['proto'] ?? null, ['tcp', 'udp', 'sctp'], true) ? $p['proto'] : 'tcp'];
                    }
                }
                return ['engine' => in_array($c['engine'] ?? null, self::CONTAINER_ENGINES, true) ? $c['engine'] : 'docker',
                    'composeProject' => $compose($c['composeProject'] ?? null), 'composeService' => $compose($c['composeService'] ?? null), 'ports' => $ports,
                    'name' => $name, 'image' => is_string($image) && preg_match('~^[A-Za-z0-9][A-Za-z0-9._/:@+-]{0,254}$~D', $image) ? $image : null,
                    'state' => in_array($c['state'] ?? null, self::CONTAINER_STATES, true) ? $c['state'] : null, 'health' => $state($c['health'] ?? null),
                    'startedAt' => I::time($c['startedAt'] ?? null), 'finishedAt' => I::time($c['finishedAt'] ?? null),
                    'exitCode' => $int($c['exitCode'] ?? null, -2_147_483_648, 2_147_483_647), 'restartCount' => $int($c['restartCount'] ?? null, 0, 10_000_000) ?? 0];
            }, $t),
            'truncated' => false,
        ];
        $out['truncated'] = self::fit($out, self::MAX_RUNTIME_BYTES, ['services', 'timers', 'ports', 'containers']) || $t;
        return $out;
    }

    /** Name eines Moduls bzw. einer Erweiterung oder null. */
    private static function name(mixed $v): ?string
    {
        return is_string($v) && preg_match(self::NAME, $v) ? $v : null;
    }

    /**
     * Liste von Namen (gültig, ohne Doppelte, höchstens $max).
     *
     * @param callable(mixed): ?string $check
     * @return list<string>
     */
    private static function names(mixed $v, int $max, callable $check): array
    {
        $out = [];
        foreach (I::plainList($v) as $n) {
            $n = $check($n);
            if ($n !== null && !in_array($n, $out, true) && count($out) < $max) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /**
     * Auf $limit Bytes kürzen: die größte der Listen $keys halbieren, bis es passt. true, wenn gekürzt wurde.
     *
     * @param array<string, mixed> $d
     * @param list<string> $keys
     */
    private static function fit(array &$d, int $limit, array $keys): bool
    {
        $cut = false;
        $enc = fn (mixed $x): string => json_encode($x, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        while (strlen($enc($d)) > $limit) {
            $best = null;
            $size = 0;
            foreach ($keys as $k) {
                $s = $d[$k] === [] ? 0 : strlen($enc($d[$k]));
                if ($s > $size) {
                    [$best, $size] = [$k, $s];
                }
            }
            if ($best === null) {
                break;
            }
            $d[$best] = array_slice($d[$best], 0, intdiv(count($d[$best]), 2));
            $cut = true;
        }
        return $cut;
    }
}
