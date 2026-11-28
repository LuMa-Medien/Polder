<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Änderungsverlauf eines Servers (docs/API.md „Dashboard: Systemzustand“, Reiter „Änderungen“): Unterschied des neu
 * gemeldeten Software- bzw. Runtime-Stands zum vorigen – Pakete neu/entfernt/Version geändert, Container neu/entfernt/
 * Abbild geändert, aktivierte Dienste gestartet/beendet. Die erste Meldung ist der Ausgangsstand (keine Einträge); bei
 * gekürzter Paketliste werden Pakete nicht verglichen. Höchstens MAX_PER_REPORT Einträge je Meldung, MAX_PER_DEVICE je
 * Gerät, Aufbewahrung RETENTION_DAYS. Nur für den Eigentümer.
 */
final class OpsChanges
{
    public const MAX_PER_REPORT = 500;
    public const MAX_PER_DEVICE = 2000;
    public const RETENTION_DAYS = 90;
    public const MAX_LIST = 300;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Unterschied zweier Software-Stände.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return list<array{kind: string, name: string, old: string|null, new: string|null}>
     */
    public static function diffSoftware(array $old, array $new): array
    {
        if (($old['truncated'] ?? false) === true || ($new['truncated'] ?? false) === true) {
            return [];
        }
        $map = function (mixed $list): array {
            $m = [];
            foreach (is_array($list) ? $list : [] as $p) {
                if (is_array($p) && is_string($p['name'] ?? null)) {
                    $m[$p['name']] = is_string($p['version'] ?? null) ? $p['version'] : '';
                }
            }
            return $m;
        };
        $a = $map($old['packages'] ?? null);
        $b = $map($new['packages'] ?? null);
        if ($a === [] || $b === []) {
            return [];
        }
        $out = [];
        foreach ($b as $name => $v) {
            if (!array_key_exists($name, $a)) {
                $out[] = ['kind' => 'package_added', 'name' => (string) $name, 'old' => null, 'new' => $v];
            } elseif ($a[$name] !== $v) {
                $out[] = ['kind' => 'package_changed', 'name' => (string) $name, 'old' => $a[$name], 'new' => $v];
            }
        }
        foreach ($a as $name => $v) {
            if (!array_key_exists($name, $b)) {
                $out[] = ['kind' => 'package_removed', 'name' => (string) $name, 'old' => $v, 'new' => null];
            }
        }
        return $out;
    }

    /**
     * Unterschied zweier Runtime-Stände: Container (Engine/Name, Abbild) und aktivierte Dienste (UnitFileState enabled –
     * per Timer kurz laufende Dienste sind „static“ und erscheinen nicht).
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return list<array{kind: string, name: string, old: string|null, new: string|null}>
     */
    public static function diffRuntime(array $old, array $new): array
    {
        $containers = function (mixed $list): array {
            $m = [];
            foreach (is_array($list) ? $list : [] as $c) {
                if (is_array($c) && is_string($c['name'] ?? null)) {
                    $engine = is_string($c['engine'] ?? null) ? $c['engine'] : 'docker';
                    $m[($engine === 'docker' ? '' : $engine . ':') . $c['name']] = is_string($c['image'] ?? null) ? $c['image'] : '';
                }
            }
            return $m;
        };
        $services = function (mixed $list): array {
            $m = [];
            foreach (is_array($list) ? $list : [] as $s) {
                if (is_array($s) && is_string($s['unit'] ?? null) && ($s['enabled'] ?? null) === 'enabled') {
                    $m[$s['unit']] = true;
                }
            }
            return $m;
        };
        $out = [];
        $a = $containers($old['containers'] ?? null);
        $b = $containers($new['containers'] ?? null);
        foreach ($b as $name => $img) {
            if (!array_key_exists($name, $a)) {
                $out[] = ['kind' => 'container_added', 'name' => (string) $name, 'old' => null, 'new' => $img];
            } elseif ($a[$name] !== $img) {
                $out[] = ['kind' => 'container_image', 'name' => (string) $name, 'old' => $a[$name], 'new' => $img];
            }
        }
        foreach ($a as $name => $img) {
            if (!array_key_exists($name, $b)) {
                $out[] = ['kind' => 'container_removed', 'name' => (string) $name, 'old' => $img, 'new' => null];
            }
        }
        $sa = $services($old['services'] ?? null);
        $sb = $services($new['services'] ?? null);
        // nur vergleichen, wenn beide Stände Dienste kennen (sonst z. B. systemd vorübergehend nicht lesbar)
        if ($sa !== [] && $sb !== []) {
            foreach (array_keys($sb) as $u) {
                if (!isset($sa[$u])) {
                    $out[] = ['kind' => 'service_added', 'name' => (string) $u, 'old' => null, 'new' => null];
                }
            }
            foreach (array_keys($sa) as $u) {
                if (!isset($sb[$u])) {
                    $out[] = ['kind' => 'service_removed', 'name' => (string) $u, 'old' => null, 'new' => null];
                }
            }
        }
        return $out;
    }

    /**
     * Einträge speichern (höchstens MAX_PER_REPORT) und auf MAX_PER_DEVICE begrenzen.
     *
     * @param list<array{kind: string, name: string, old: string|null, new: string|null}> $changes
     */
    public function record(string $deviceId, array $changes, int $at): void
    {
        if ($changes === []) {
            return;
        }
        foreach (array_chunk(array_slice($changes, 0, self::MAX_PER_REPORT), 100) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $c) {
                $values[] = '(?, to_timestamp(?), ?, ?, ?, ?)';
                array_push($params, $deviceId, $at, $c['kind'], mb_substr($c['name'], 0, 200), $c['old'] === null ? null : mb_substr($c['old'], 0, 300),
                    $c['new'] === null ? null : mb_substr($c['new'], 0, 300));
            }
            $this->db->exec('INSERT INTO device_ops_changes (device_id, at, kind, name, old_value, new_value) VALUES ' . implode(', ', $values), $params);
        }
        $this->db->exec(
            'DELETE FROM device_ops_changes WHERE device_id = ? AND id < (SELECT id FROM device_ops_changes WHERE device_id = ? ORDER BY id DESC OFFSET ? LIMIT 1)',
            [$deviceId, $deviceId, self::MAX_PER_DEVICE - 1],
        );
    }

    /**
     * Neueste Einträge eines Geräts.
     *
     * @return list<array{at: string, kind: string, name: string, old: string|null, new: string|null}>
     */
    public function list(string $deviceId): array
    {
        return array_map(fn (array $r): array => [
            'at' => Time::fromUnix((int) $r['at']), 'kind' => (string) $r['kind'], 'name' => (string) $r['name'],
            'old' => $r['old_value'] === null ? null : (string) $r['old_value'], 'new' => $r['new_value'] === null ? null : (string) $r['new_value'],
        ], $this->db->all(
            'SELECT extract(epoch FROM at)::bigint AS at, kind, name, old_value, new_value FROM device_ops_changes WHERE device_id = ?
             ORDER BY id DESC LIMIT ' . self::MAX_LIST,
            [$deviceId],
        ));
    }

    /** Einträge älter als die Aufbewahrung löschen; liefert die Anzahl. */
    public function purge(): int
    {
        return $this->db->exec('DELETE FROM device_ops_changes WHERE at < now() - make_interval(days => ?)', [self::RETENTION_DAYS]);
    }
}
