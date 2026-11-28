<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\I18n\Translator;

/**
 * Einstellung settings.databases (docs/API.md „Datenbanken“): Datenbank-Dumps ein/aus, Standardmodus,
 * Instanzen ein/aus und Regeln je Datenbank bzw. Tabelle (full|structure|skip, contentEveryDays).
 *
 *   { "enabled": true, "defaultMode": "full", "instances": { "mysql-default": { "enabled": true } },
 *     "rules": [ { "instance", "database", "table": null, "mode", "contentEveryDays": null } ] }
 *
 * Ersetzt das frühere databaseDumps (bool), das als enabled weiter angenommen wird. instances ist ein
 * JSON-Objekt; leer wird es als stdClass geliefert, damit es nicht als [] kodiert wird.
 */
final class DatabaseSettings
{
    public const MODES = ['full', 'structure', 'skip'];
    public const KEYS = ['enabled', 'defaultMode', 'instances', 'rules'];
    public const RULE_KEYS = ['instance', 'database', 'table', 'mode', 'contentEveryDays'];
    public const INSTANCE_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,99}$/';
    public const MAX_RULES = 2000;
    public const MAX_INSTANCES = 100;
    public const MAX_NAME_LENGTH = 300;

    /** @return array<string, mixed> */
    public static function defaults(string $kind): array
    {
        return ['enabled' => $kind === 'server', 'defaultMode' => 'full', 'instances' => new \stdClass(), 'rules' => []];
    }

    /**
     * Standard mit enabled = früheres databaseDumps.
     *
     * @return array<string, mixed>
     */
    public static function fromLegacy(bool $enabled): array
    {
        return ['enabled' => $enabled, 'defaultMode' => 'full', 'instances' => new \stdClass(), 'rules' => []];
    }

    /**
     * Gespeicherten Stand lesen (aus settings.databases bzw. dem früheren settings.databaseDumps).
     *
     * @param array<string, mixed> $settings gespeicherte Einstellungen (roh)
     * @return array<string, mixed>
     */
    public static function fromStored(array $settings, string $kind): array
    {
        $raw = $settings['databases'] ?? null;
        if (!is_array($raw)) {
            return is_bool($settings['databaseDumps'] ?? null) ? self::fromLegacy($settings['databaseDumps']) : self::defaults($kind);
        }
        $errors = [];
        $v = self::validate($raw, 'databases', $errors);
        if ($v !== null) {
            return $v;
        }
        // Unlesbarer Altstand: nur das Ein/Aus übernehmen, Regeln verwerfen
        return self::fromLegacy(is_bool($raw['enabled'] ?? null) ? $raw['enabled'] : $kind === 'server');
    }

    /**
     * Prüfen und normalisieren. Fehler werden unter $key gesammelt ("settings.databases.rules.3.mode").
     * enabled und defaultMode sind Pflicht; instances/rules fehlen = leer, table/contentEveryDays fehlen = null.
     *
     * @param array<string, string> $errors
     * @return array<string, mixed>|null
     */
    public static function validate(mixed $raw, string $key, array &$errors): ?array
    {
        if (!self::isObject($raw)) {
            $errors[$key] = 'err.object_expected';
            return null;
        }
        $before = count($errors);
        foreach (array_keys($raw) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                $errors["$key.$k"] = 'err.unknown_field';
            }
        }
        $enabled = $raw['enabled'] ?? null;
        if (!is_bool($enabled)) {
            $errors["$key.enabled"] = array_key_exists('enabled', $raw) ? 'err.true_false_expected' : 'err.required';
        }
        $mode = $raw['defaultMode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            $errors["$key.defaultMode"] = array_key_exists('defaultMode', $raw) ? Translator::m('err.allowed', ['values' => implode(', ', self::MODES)]) : 'err.required';
        }
        $instances = self::instances($raw['instances'] ?? [], "$key.instances", $errors);
        $rules = self::rules($raw['rules'] ?? [], "$key.rules", $errors);
        if (count($errors) > $before) {
            return null;
        }
        return [
            'enabled' => $enabled,
            'defaultMode' => $mode,
            'instances' => $instances === [] ? new \stdClass() : $instances,
            'rules' => $rules,
        ];
    }

    public static function validInstanceId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::INSTANCE_PATTERN, $id) === 1;
    }

    /** Name einer Datenbank/Tabelle: 1…300 Zeichen, gültiges UTF-8, ohne Steuerzeichen. */
    public static function validName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && mb_check_encoding($name, 'UTF-8')
            && mb_strlen($name) <= self::MAX_NAME_LENGTH && !preg_match('/\p{Cc}/u', $name);
    }

    /**
     * @param array<string, string> $errors
     * @return array<string, array{enabled: bool}>
     */
    private static function instances(mixed $v, string $key, array &$errors): array
    {
        if ($v === [] || $v instanceof \stdClass) {
            $v = (array) $v;
        }
        if (!self::isObject($v)) {
            $errors[$key] = 'err.object_expected';
            return [];
        }
        if (count($v) > self::MAX_INSTANCES) {
            $errors[$key] = Translator::m('err.max_instances', ['max' => self::MAX_INSTANCES]);
            return [];
        }
        $out = [];
        foreach ($v as $id => $cfg) {
            $id = (string) $id;
            $k = "$key.$id";
            if (!self::validInstanceId($id)) {
                $errors[$k] = 'err.invalid_instance_id';
                continue;
            }
            if (!self::isObject($cfg) || array_diff(array_keys($cfg), ['enabled']) !== [] || !is_bool($cfg['enabled'] ?? null)) {
                $errors[$k] = 'err.enabled_true_false_expected';
                continue;
            }
            $out[$id] = ['enabled' => $cfg['enabled']];
        }
        ksort($out);
        return $out;
    }

    /**
     * @param array<string, string> $errors
     * @return list<array<string, mixed>>
     */
    private static function rules(mixed $v, string $key, array &$errors): array
    {
        if (!is_array($v) || !array_is_list($v)) {
            $errors[$key] = 'err.list_expected';
            return [];
        }
        if (count($v) > self::MAX_RULES) {
            $errors[$key] = Translator::m('err.max_rules', ['max' => self::MAX_RULES]);
            return [];
        }
        $out = [];
        $index = [];
        $seen = [];
        foreach ($v as $i => $r) {
            $k = "$key.$i";
            if (!self::isObject($r)) {
                $errors[$k] = 'err.object_expected';
                continue;
            }
            $ok = true;
            foreach (array_keys($r) as $extra) {
                if (!in_array($extra, self::RULE_KEYS, true)) {
                    $errors["$k.$extra"] = 'err.unknown_field';
                    $ok = false;
                }
            }
            $instance = $r['instance'] ?? null;
            $database = $r['database'] ?? null;
            $table = $r['table'] ?? null;
            $mode = $r['mode'] ?? null;
            $every = $r['contentEveryDays'] ?? null;
            if (!self::validInstanceId($instance)) {
                $errors["$k.instance"] = 'err.instance_id_expected';
                $ok = false;
            }
            if (!self::validName($database)) {
                $errors["$k.database"] = 'err.database_name_expected';
                $ok = false;
            }
            if ($table !== null && !self::validName($table)) {
                $errors["$k.table"] = 'err.null_or_table_name_expected';
                $ok = false;
            }
            if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
                $errors["$k.mode"] = Translator::m('err.allowed', ['values' => implode(', ', self::MODES)]);
                $ok = false;
            }
            if (is_float($every) && floor($every) === $every) {
                $every = (int) $every;
            }
            if ($every !== null && (!is_int($every) || $every < 1 || $every > 365)) {
                $errors["$k.contentEveryDays"] = 'err.null_or_1_365_expected';
                $ok = false;
            } elseif ($every !== null && $mode !== 'full') {
                $errors["$k.contentEveryDays"] = 'err.only_with_mode_full';
                $ok = false;
            }
            if (!$ok) {
                continue;
            }
            $sig = json_encode([$instance, $database, $table], JSON_THROW_ON_ERROR);
            if (isset($seen[$sig])) {
                $errors[$k] = 'err.duplicate_rule_same_instance_database_and_table';
                continue;
            }
            $seen[$sig] = true;
            $out[] = ['instance' => $instance, 'database' => $database, 'table' => $table, 'mode' => $mode, 'contentEveryDays' => $every];
            $index[] = $i;
        }
        // Intervall einer Tabelle: null oder ein Vielfaches des Datenbank-Intervalls D, größer D
        foreach ($out as $n => $r) {
            if ($r['table'] === null || $r['contentEveryDays'] === null) {
                continue;
            }
            $d = self::databaseInterval($out, (string) $r['instance'], (string) $r['database']);
            if ($r['contentEveryDays'] <= $d || $r['contentEveryDays'] % $d !== 0) {
                $errors["$key.{$index[$n]}.contentEveryDays"] = $d === 1
                    ? 'null oder 2…365 erwartet'
                    : "null oder ein Vielfaches von $d (Intervall der Datenbank) größer $d erwartet";
            }
        }
        return $out;
    }

    /**
     * Wirksames Inhalts-Intervall D einer Datenbank: contentEveryDays ihrer Datenbankregel mit mode=full,
     * sonst 1 (jedes Backup – auch, wenn die Datenbank nicht full ist).
     *
     * @param list<array<string, mixed>> $rules
     */
    public static function databaseInterval(array $rules, string $instance, string $database): int
    {
        foreach ($rules as $r) {
            if ($r['instance'] === $instance && $r['database'] === $database && $r['table'] === null) {
                return $r['mode'] === 'full' && is_int($r['contentEveryDays']) ? $r['contentEveryDays'] : 1;
            }
        }
        return 1;
    }

    /** @phpstan-assert-if-true array<string, mixed> $v */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }
}
