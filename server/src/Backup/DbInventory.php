<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;
use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Datenbank-Bestand der Geräte (DbInventory, docs/API.md „Datenbanken“), Zeitpunkte der letzten Dumps mit Inhalt
 * je Tabelle (aus summary.databases der Läufe) und die Liste der Dumps aus den Snapshots (Tag luma-db).
 *
 * Namen in Snapshot-Pfaden und Tags (/luma-db/<instance>/<database>.sql, db:<instance>/<database>) sind kodiert:
 * „%“, „/“, „\“, „,“, Steuerzeichen und ein führendes „_“ bzw. „.“ als %XX (decodeName()).
 */
final class DbInventory
{
    public const ENGINES = ['mysql', 'mariadb', 'postgresql'];
    public const CREDENTIAL_SOURCES = ['socket', 'debian.cnf', 'plesk', 'my.cnf', 'peer', 'manual', 'none'];
    public const MAX_BODY_BYTES = 16 * 1048576;
    public const TAG = 'luma-db';
    public const GLOBALS = '_globals';
    private const MAX_INSTANCES = 50;
    private const MAX_DATABASES = 10000;
    private const MAX_TABLES = 50000;
    private const MAX_TABLES_TOTAL = 200000;
    private const MAX_ERRORS = 100;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Gemeldeten Bestand streng prüfen (keine unbekannten Felder) und normalisieren.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, string>}
     */
    public static function validate(mixed $raw): array
    {
        $errors = [];
        $err = static function (string $k, string $m) use (&$errors): void {
            if (count($errors) < self::MAX_ERRORS) {
                $errors[$k] = $m;
            }
        };
        if (!self::isObject($raw)) {
            return [null, ['' => 'err.object_expected']];
        }
        self::unknown($raw, ['scannedAt', 'instances'], '', $err);
        $scannedAt = null;
        if (!is_string($raw['scannedAt'] ?? null) || strtotime($raw['scannedAt']) === false) {
            $err('scannedAt', 'err.timestamp_iso_8601_expected');
        } else {
            $scannedAt = Time::fromUnix((int) strtotime($raw['scannedAt']));
        }
        $instances = $raw['instances'] ?? null;
        if (!is_array($instances) || !array_is_list($instances)) {
            $err('instances', 'err.list_expected');
            $instances = [];
        } elseif (count($instances) > self::MAX_INSTANCES) {
            $err('instances', Translator::m('err.max_instances', ['max' => self::MAX_INSTANCES]));
            $instances = [];
        }
        $out = [];
        $ids = [];
        $total = 0;
        foreach ($instances as $i => $inst) {
            $k = "instances.$i";
            if (!self::isObject($inst)) {
                $err($k, 'err.object_expected');
                continue;
            }
            self::unknown($inst, ['id', 'engine', 'version', 'endpoint', 'credentialSource', 'error', 'databases'], $k, $err);
            $id = $inst['id'] ?? null;
            if (!DatabaseSettings::validInstanceId($id)) {
                $err("$k.id", 'err.instance_id_expected');
            } elseif (isset($ids[$id])) {
                $err("$k.id", 'err.duplicate_id');
            } else {
                $ids[$id] = true;
            }
            $engine = $inst['engine'] ?? null;
            if (!is_string($engine) || !in_array($engine, self::ENGINES, true)) {
                $err("$k.engine", Translator::m('err.allowed', ['values' => implode(', ', self::ENGINES)]));
            }
            $source = $inst['credentialSource'] ?? null;
            if (!is_string($source) || !in_array($source, self::CREDENTIAL_SOURCES, true)) {
                $err("$k.credentialSource", Translator::m('err.allowed', ['values' => implode(', ', self::CREDENTIAL_SOURCES)]));
            }
            $databases = $inst['databases'] ?? [];
            if (!is_array($databases) || !array_is_list($databases)) {
                $err("$k.databases", 'err.list_expected');
                $databases = [];
            } elseif (count($databases) > self::MAX_DATABASES) {
                $err("$k.databases", Translator::m('err.max_databases', ['max' => self::MAX_DATABASES]));
                $databases = [];
            }
            $dbs = [];
            $names = [];
            foreach ($databases as $j => $d) {
                $dk = "$k.databases.$j";
                if (!self::isObject($d)) {
                    $err($dk, 'err.object_expected');
                    continue;
                }
                self::unknown($d, ['name', 'sizeBytes', 'system', 'tablesTruncated', 'tables'], $dk, $err);
                if (!DatabaseSettings::validName($d['name'] ?? null)) {
                    $err("$dk.name", 'err.name_expected');
                } elseif (isset($names[$d['name']])) {
                    $err("$dk.name", 'err.duplicate_name');
                } else {
                    $names[$d['name']] = true;
                }
                $tables = $d['tables'] ?? [];
                if (!is_array($tables) || !array_is_list($tables)) {
                    $err("$dk.tables", 'err.list_expected');
                    $tables = [];
                } elseif (count($tables) > self::MAX_TABLES || ($total += count($tables)) > self::MAX_TABLES_TOTAL) {
                    $err("$dk.tables", 'err.too_many_tables');
                    $tables = [];
                }
                $tbl = [];
                foreach ($tables as $t => $tab) {
                    $tk = "$dk.tables.$t";
                    if (!self::isObject($tab)) {
                        $err($tk, 'err.object_expected');
                        continue;
                    }
                    self::unknown($tab, ['name', 'kind', 'engine', 'rows', 'sizeBytes'], $tk, $err);
                    if (!DatabaseSettings::validName($tab['name'] ?? null)) {
                        $err("$tk.name", 'err.name_expected');
                    }
                    if (!in_array($tab['kind'] ?? null, ['table', 'view'], true)) {
                        $err("$tk.kind", 'err.allowed_table_view');
                    }
                    $tbl[] = [
                        'name' => $tab['name'] ?? null,
                        'kind' => $tab['kind'] ?? null,
                        'engine' => self::optString($tab, 'engine', 64, "$tk.engine", $err),
                        'rows' => self::optCount($tab, 'rows', "$tk.rows", $err),
                        'sizeBytes' => self::optCount($tab, 'sizeBytes', "$tk.sizeBytes", $err),
                    ];
                }
                foreach (['system', 'tablesTruncated'] as $flag) {
                    if (array_key_exists($flag, $d) && !is_bool($d[$flag])) {
                        $err("$dk.$flag", 'err.true_false_expected');
                    }
                }
                $entry = [
                    'name' => $d['name'] ?? null,
                    'sizeBytes' => self::optCount($d, 'sizeBytes', "$dk.sizeBytes", $err),
                    'system' => ($d['system'] ?? false) === true,
                ];
                if (($d['tablesTruncated'] ?? false) === true) {
                    $entry['tablesTruncated'] = true;
                }
                $entry['tables'] = $tbl;
                $dbs[] = $entry;
            }
            $out[] = [
                'id' => $id,
                'engine' => $engine,
                'version' => self::optString($inst, 'version', 100, "$k.version", $err),
                'endpoint' => self::optString($inst, 'endpoint', 500, "$k.endpoint", $err),
                'credentialSource' => $source,
                'error' => self::optString($inst, 'error', 1000, "$k.error", $err),
                'databases' => $dbs,
            ];
        }
        if ($errors !== []) {
            return [null, $errors];
        }
        return [['scannedAt' => $scannedAt, 'instances' => $out], []];
    }

    /** @param array<string, mixed> $inventory geprüfter Bestand */
    public function store(string $deviceId, array $inventory): void
    {
        $this->db->exec(
            'INSERT INTO device_db_inventory (device_id, inventory, scanned_at) VALUES (?, ?::jsonb, ?::timestamptz)
             ON CONFLICT (device_id) DO UPDATE SET inventory = EXCLUDED.inventory, scanned_at = EXCLUDED.scanned_at, updated_at = now()',
            [$deviceId, $inventory, $inventory['scannedAt']],
        );
    }

    /** @return array<string, mixed>|null */
    public function load(string $deviceId): ?array
    {
        $raw = $this->db->value('SELECT inventory FROM device_db_inventory WHERE device_id = ?', [$deviceId]);
        $inv = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($inv)) {
            return null;
        }
        // jsonb sortiert Schlüssel um: wieder in die dokumentierte Reihenfolge bringen
        $order = static function (array $row, array $keys): array {
            $o = [];
            foreach ($keys as $k) {
                if (array_key_exists($k, $row)) {
                    $o[$k] = $row[$k];
                }
            }
            return $o;
        };
        $instances = [];
        foreach ((array) ($inv['instances'] ?? []) as $i) {
            if (!is_array($i)) {
                continue;
            }
            $i = $order($i, ['id', 'engine', 'version', 'endpoint', 'credentialSource', 'error', 'databases']);
            $i['databases'] = array_map(static function (mixed $d) use ($order): mixed {
                if (!is_array($d)) {
                    return $d;
                }
                $d = $order($d, ['name', 'sizeBytes', 'system', 'tablesTruncated', 'tables']);
                $d['tables'] = array_map(fn (mixed $t): mixed => is_array($t) ? $order($t, ['name', 'kind', 'engine', 'rows', 'sizeBytes']) : $t, (array) ($d['tables'] ?? []));
                return $d;
            }, (array) ($i['databases'] ?? []));
            $instances[] = $i;
        }
        return ['scannedAt' => Time::iso($inv['scannedAt'] ?? null), 'instances' => $instances];
    }

    /**
     * Letzte Dumps mit Inhalt: { "<instance>/<db>/<table>": "…" }. Leer als stdClass (JSON-Objekt).
     *
     * @return array<string, string>|\stdClass
     */
    public function lastContentDump(string $deviceId): array|\stdClass
    {
        $out = [];
        foreach ($this->db->all(
            'SELECT instance, database, table_name, dumped_at FROM device_db_content_dumps WHERE device_id = ? ORDER BY instance, database, table_name',
            [$deviceId],
        ) as $r) {
            $out[$r['instance'] . '/' . $r['database'] . '/' . $r['table_name']] = (string) Time::iso($r['dumped_at']);
        }
        return $out === [] ? new \stdClass() : $out;
    }

    /**
     * Aus summary.databases eines erfolgreichen Laufs die Tabellen mit Inhalt übernehmen (Zeitpunkt = Beginn des
     * Laufs). Einträge mit Fehler zählen nicht. Liefert die Anzahl übernommener Tabellen.
     *
     * @param array<string, mixed> $summary
     */
    public function recordContentDumps(string $deviceId, array $summary, string $startedAt): int
    {
        $entries = $summary['databases'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            return 0;
        }
        $rows = [];
        foreach ($entries as $e) {
            if (!is_array($e) || !DatabaseSettings::validInstanceId($e['instance'] ?? null) || !DatabaseSettings::validName($e['database'] ?? null)) {
                continue;
            }
            if (is_string($e['error'] ?? null) && $e['error'] !== '') {
                continue;
            }
            $full = $e['tablesFull'] ?? null;
            if (!is_array($full)) {
                continue;
            }
            foreach ($full as $t) {
                if (DatabaseSettings::validName($t)) {
                    $rows[(string) $e['instance'] . "\0" . (string) $e['database'] . "\0" . (string) $t] = [$e['instance'], $e['database'], $t];
                }
            }
        }
        if ($rows === []) {
            return 0;
        }
        $this->db->transaction(function (Database $db) use ($deviceId, $rows, $startedAt): void {
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                $values = [];
                $params = [];
                foreach ($chunk as [$instance, $database, $table]) {
                    $values[] = '(?::uuid, ?, ?, ?, ?::timestamptz)';
                    array_push($params, $deviceId, $instance, $database, $table, $startedAt);
                }
                $db->exec(
                    'INSERT INTO device_db_content_dumps (device_id, instance, database, table_name, dumped_at) VALUES ' . implode(', ', $values) . '
                     ON CONFLICT (device_id, instance, database, table_name)
                     DO UPDATE SET dumped_at = greatest(device_db_content_dumps.dumped_at, EXCLUDED.dumped_at)',
                    $params,
                );
            }
        });
        return count($rows);
    }

    /**
     * Datenbank-Dumps aus den Snapshots (Tag luma-db), neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function dumps(int $userId, string $repoId): array
    {
        $rows = $this->db->all(
            "SELECT s.snapshot_id, s.time, s.paths, s.tags, s.summary FROM backup_snapshots s JOIN backup_repos r ON r.id = s.repo_id
             WHERE r.user_id = ? AND s.repo_id = ? AND s.tags @> '[\"luma-db\"]'::jsonb ORDER BY s.time DESC, s.snapshot_id",
            [$userId, $repoId],
        );
        $out = [];
        foreach ($rows as $r) {
            $tags = json_decode((string) $r['tags'], true);
            $paths = json_decode((string) $r['paths'], true);
            $summary = is_string($r['summary']) ? json_decode($r['summary'], true) : null;
            $target = self::dumpTarget(is_array($tags) ? $tags : []);
            if ($target === null) {
                continue;
            }
            $path = is_array($paths) && count($paths) === 1 && is_string($paths[0]) ? $paths[0] : $target['path'];
            $out[] = [
                'instance' => $target['instance'],
                'database' => $target['database'],
                'kind' => $target['globals'] ? 'globals' : 'database',
                'snapshotId' => (string) $r['snapshot_id'],
                'time' => Time::iso($r['time']),
                'bytes' => is_array($summary) && is_numeric($summary['total_bytes_processed'] ?? null) ? (int) $summary['total_bytes_processed'] : null,
                'path' => $path,
            ];
        }
        return $out;
    }

    /**
     * Instanz, Datenbank und dokumentierter Pfad aus den Tags eines Datenbank-Snapshots (null = keiner).
     *
     * @param list<mixed> $tags
     * @return array{instance: string, database: string, globals: bool, path: string}|null
     */
    public static function dumpTarget(array $tags): ?array
    {
        if (!in_array(self::TAG, $tags, true)) {
            return null;
        }
        foreach ($tags as $t) {
            if (is_string($t) && preg_match('#^db:([a-z0-9][a-z0-9._-]{0,99})/(.+)$#', $t, $m)) {
                // „_globals“ (Rollen/Benutzer der Instanz) ist unkodiert; eine Datenbank dieses Namens hieße „%5Fglobals“
                return ['instance' => $m[1], 'database' => self::decodeName($m[2]), 'globals' => $m[2] === self::GLOBALS,
                        'path' => '/luma-db/' . $m[1] . '/' . $m[2] . '.sql'];
            }
        }
        return null;
    }

    /** Kodierten Namen aus Pfad/Tag lesen (%XX → Zeichen). */
    public static function decodeName(string $encoded): string
    {
        return rawurldecode($encoded);
    }

    /**
     * @param array<string, mixed> $row
     * @param callable(string, string): void $err
     */
    private static function optString(array $row, string $key, int $max, string $errKey, callable $err): ?string
    {
        $v = $row[$key] ?? null;
        if ($v === null) {
            return null;
        }
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8') || mb_strlen($v) > $max) {
            $err($errKey, Translator::m('err.null_or_text_max_expected', ['max' => $max]));
            return null;
        }
        return $v;
    }

    /**
     * Zähler/Größe: Ganzzahl ≥ 0 oder null (negative Schätzwerte, z. B. reltuples = -1, werden zu null).
     *
     * @param array<string, mixed> $row
     * @param callable(string, string): void $err
     */
    private static function optCount(array $row, string $key, string $errKey, callable $err): ?int
    {
        $v = $row[$key] ?? null;
        if (is_float($v) && floor($v) === $v && abs($v) < 9.0e18) {
            $v = (int) $v;
        }
        if ($v === null) {
            return null;
        }
        if (!is_int($v)) {
            $err($errKey, 'err.null_or_integer_expected');
            return null;
        }
        return $v < 0 ? null : $v;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $allowed
     * @param callable(string, string): void $err
     */
    private static function unknown(array $row, array $allowed, string $prefix, callable $err): void
    {
        foreach (array_keys($row) as $k) {
            if (!in_array($k, $allowed, true)) {
                $err($prefix === '' ? (string) $k : "$prefix.$k", 'err.unknown_field');
            }
        }
    }

    /** @phpstan-assert-if-true array<string, mixed> $v */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }
}
