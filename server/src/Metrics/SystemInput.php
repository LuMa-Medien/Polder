<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Metrics\OpsDetailsInput as I;

/**
 * Prüft „ops.details.system“ (docs/API.md „Dashboard: Systemzustand“): RAID, SMART, Kernel-Fehler, Zeitsync, Cron,
 * Mail-Warteschlange, SSH-Fehlversuche, fail2ban-Zähler. Nachsichtig wie OpsDetailsInput (Unplausibles fällt weg, nie
 * 422). Es kommen nur Namen, Zahlen, Zustände und Zeiten an – Meldungstexte, Befehle, Adressen nimmt der Server nicht an.
 */
final class SystemInput
{
    public const MAX_RAID = 32;
    public const MAX_DISKS = 32;
    public const MAX_KERNEL = 50;
    public const MAX_CRON = 300;
    public const MAX_JAILS = 50;
    public const MAX_BLOCKS = 64;
    public const MAX_FILESYSTEMS = 50;
    public const BLOCK_KINDS = ['nvme', 'scsi', 'virtio', 'mmc', 'raid', 'lvm', 'crypt', 'dm'];
    public const KERNEL_KINDS = ['oom', 'segfault', 'io', 'fs', 'ata'];
    public const SYNC_ACTIONS = ['resync', 'recovery', 'check', 'reshape', 'repair'];
    public const TIME_SOURCES = ['timesyncd', 'chrony', 'ntp', 'none'];

    /** @return array<string, mixed>|null */
    public static function normalize(mixed $v, bool &$truncated): ?array
    {
        if (!I::isObject($v)) {
            return null;
        }
        $name = fn (mixed $s, int $n = 64): ?string => is_string($s) && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./ ()-]{0,' . ($n - 1) . '}$~uD', $s) ? $s : null;
        $int = fn (mixed $x, int $min = 0, int $max = PHP_INT_MAX): ?int => I::int($x, $min, $max);
        $bool = fn (mixed $x): ?bool => is_bool($x) ? $x : null;
        $raid = I::listOf($v['raid'] ?? null, self::MAX_RAID, function (mixed $r) use ($name, $int): ?array {
            $n = is_array($r) ? ($r['name'] ?? null) : null;
            if (!I::isObject($r) || !is_string($n) || !preg_match('/^md[0-9a-z_]{1,30}$/D', $n)) {
                return null;
            }
            $devices = [];
            foreach (I::plainList($r['devices'] ?? null) as $d) {
                if (($d = $name($d, 48)) !== null && count($devices) < 32) {
                    $devices[] = $d;
                }
            }
            $status = $r['status'] ?? null;
            $pct = I::num($r['syncPercent'] ?? null, 0, 100);
            return ['name' => $n, 'level' => is_string($r['level'] ?? null) && preg_match('/^(raid\d+|linear|multipath|faulty)$/D', $r['level']) ? $r['level'] : null,
                'state' => in_array($r['state'] ?? null, ['active', 'inactive'], true) ? $r['state'] : null, 'devices' => $devices,
                'status' => is_string($status) && preg_match('/^[U_]{1,64}$/D', $status) ? $status : null, 'degraded' => ($r['degraded'] ?? false) === true,
                'syncAction' => in_array($r['syncAction'] ?? null, self::SYNC_ACTIONS, true) ? $r['syncAction'] : null, 'syncPercent' => $pct,
                'sizeBytes' => $int($r['sizeBytes'] ?? null, 1)];
        }, $truncated);
        $disks = I::listOf($v['disks'] ?? null, self::MAX_DISKS, function (mixed $d) use ($name, $int, $bool): ?array {
            $dev = is_array($d) ? ($d['device'] ?? null) : null;
            if (!I::isObject($d) || !is_string($dev) || !preg_match('~^/dev/[a-zA-Z0-9_/-]{1,40}$~D', $dev)) {
                return null;
            }
            return ['device' => $dev, 'type' => $name($d['type'] ?? null, 16), 'model' => I::text($d['model'] ?? null, 64), 'passed' => $bool($d['passed'] ?? null),
                'standby' => ($d['standby'] ?? false) === true, 'temperatureC' => $int($d['temperatureC'] ?? null, 0, 150),
                'reallocated' => $int($d['reallocated'] ?? null), 'pending' => $int($d['pending'] ?? null), 'uncorrectable' => $int($d['uncorrectable'] ?? null),
                'percentUsed' => $int($d['percentUsed'] ?? null, 0, 255), 'mediaErrors' => $int($d['mediaErrors'] ?? null),
                'powerOnHours' => $int($d['powerOnHours'] ?? null), 'sizeBytes' => $int($d['sizeBytes'] ?? null, 1)];
        }, $truncated);
        // Datenträger aus /sys/block: nur Name, Art, Modell, Größe, drehend – physisch sind nvme/scsi/virtio/mmc, der Rest RAID/LVM
        $blocks = I::listOf($v['blocks'] ?? null, self::MAX_BLOCKS, function (mixed $b) use ($int, $bool): ?array {
            $n = is_array($b) ? ($b['name'] ?? null) : null;
            $size = is_array($b) ? $int($b['sizeBytes'] ?? null, 1) : null;
            if (!I::isObject($b) || !is_string($n) || !preg_match('/^(nvme\d{1,3}n\d{1,3}|sd[a-z]{1,3}|vd[a-z]{1,3}|xvd[a-z]{1,3}|mmcblk\d{1,3}|md\d{1,5}|dm-\d{1,5})$/D', $n)
                || !in_array($b['kind'] ?? null, self::BLOCK_KINDS, true) || $size === null) {
                return null;
            }
            return ['name' => $n, 'kind' => $b['kind'], 'model' => I::text($b['model'] ?? null, 64),
                'sizeBytes' => $size, 'rotational' => $bool($b['rotational'] ?? null)];
        }, $truncated);
        // Eingehängte Dateisysteme: Netzlaufwerke nur als Typ „network“, Gerät nur als Name (nie Host oder Freigabe)
        $filesystems = I::listOf($v['filesystems'] ?? null, self::MAX_FILESYSTEMS, function (mixed $f) use ($int): ?array {
            $mount = is_array($f) ? I::path($f['mount'] ?? null) : null;
            $total = is_array($f) ? $int($f['totalBytes'] ?? null, 1) : null;
            $used = is_array($f) ? $int($f['usedBytes'] ?? null) : null;
            if (!I::isObject($f) || $mount === null || $total === null || $used === null || $used > $total) {
                return null;
            }
            $type = $f['fsType'] ?? null;
            $network = $type === 'network';
            $dev = $f['device'] ?? null;
            return ['mount' => $mount, 'fsType' => is_string($type) && preg_match('/^[a-z0-9][a-z0-9._+-]{0,23}$/D', $type) ? $type : null,
                'device' => !$network && is_string($dev) && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.+-]{0,63}(/[A-Za-z0-9_][A-Za-z0-9_.+-]{0,63}){0,3}$~D', $dev) ? $dev : null,
                'totalBytes' => $total, 'usedBytes' => $used];
        }, $truncated);
        $kernel = null;
        $k = $v['kernel'] ?? null;
        if (I::isObject($k)) {
            $counts = [];
            foreach (self::KERNEL_KINDS as $kind) {
                $counts[$kind] = $int($k['counts'][$kind] ?? null) ?? 0;
            }
            $kernel = ['windowHours' => $int($k['windowHours'] ?? null, 1, 24 * 31) ?? 24, 'counts' => $counts,
                'recent' => I::listOf($k['recent'] ?? null, self::MAX_KERNEL, function (mixed $e) use ($name): ?array {
                    $at = is_array($e) ? I::time($e['at'] ?? null) : null;
                    if ($at === null || !in_array($e['kind'] ?? null, self::KERNEL_KINDS, true)) {
                        return null;
                    }
                    return ['at' => $at, 'kind' => $e['kind'], 'subject' => $name($e['subject'] ?? null, 48)];
                }, $truncated)];
        }
        $t = $v['timeSync'] ?? null;
        $mq = $v['mailQueue'] ?? null;
        $ssh = $v['ssh'] ?? null;
        return [
            'checkedAt' => I::time($v['checkedAt'] ?? null),
            'raid' => $raid,
            'disks' => $disks,
            'blocks' => $blocks,
            'filesystems' => $filesystems,
            'disksAt' => I::time($v['disksAt'] ?? null),
            'kernel' => $kernel,
            'timeSync' => I::isObject($t) ? ['source' => in_array($t['source'] ?? null, self::TIME_SOURCES, true) ? $t['source'] : null,
                'synchronized' => $bool($t['synchronized'] ?? null), 'ntpEnabled' => $bool($t['ntpEnabled'] ?? null),
                'offsetSeconds' => is_int($t['offsetSeconds'] ?? null) || is_float($t['offsetSeconds'] ?? null) ? round(max(-1e6, min(1e6, (float) $t['offsetSeconds'])), 6) : null] : null,
            'cron' => I::listOf($v['cron'] ?? null, self::MAX_CRON, function (mixed $c): ?array {
                if (!I::isObject($c) || ($file = I::path($c['file'] ?? null)) === null || !is_string($c['schedule'] ?? null)
                    || !preg_match('~^(@[a-z]{1,10}|[0-9*/,A-Za-z-]{1,40}( [0-9*/,A-Za-z-]{1,40}){4})$~D', $c['schedule'])) {
                    return null;
                }
                $user = $c['user'] ?? null;
                return ['file' => $file, 'user' => is_string($user) && preg_match('/^[a-z_][a-z0-9_.-]{0,31}\$?$/D', $user) ? $user : null, 'schedule' => $c['schedule']];
            }, $truncated),
            'mailQueue' => I::isObject($mq) && in_array($mq['mta'] ?? null, ['postfix', 'exim'], true) ? ['mta' => $mq['mta'], 'total' => $int($mq['total'] ?? null) ?? 0,
                'active' => $int($mq['active'] ?? null), 'deferred' => $int($mq['deferred'] ?? null), 'hold' => $int($mq['hold'] ?? null)] : null,
            'ssh' => I::isObject($ssh) ? ['windowHours' => $int($ssh['windowHours'] ?? null, 1, 24 * 31) ?? 24, 'failed' => $int($ssh['failed'] ?? null) ?? 0,
                'invalidUsers' => $int($ssh['invalidUsers'] ?? null) ?? 0, 'accepted' => $int($ssh['accepted'] ?? null) ?? 0] : null,
            'fail2ban' => I::listOf($v['fail2ban'] ?? null, self::MAX_JAILS, function (mixed $j) use ($int): ?array {
                $jail = is_array($j) ? ($j['jail'] ?? null) : null;
                if (!I::isObject($j) || !is_string($jail) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $jail)) {
                    return null;
                }
                return ['jail' => $jail, 'currentlyBanned' => $int($j['currentlyBanned'] ?? null) ?? 0, 'totalBanned' => $int($j['totalBanned'] ?? null) ?? 0,
                    'currentlyFailed' => $int($j['currentlyFailed'] ?? null) ?? 0, 'totalFailed' => $int($j['totalFailed'] ?? null) ?? 0];
            }, $truncated),
            'truncated' => ($v['truncated'] ?? false) === true,
        ];
    }
}
