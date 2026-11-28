<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Db\Database;
use Polder\Modules\Modules;

/**
 * Zentrale Stelle für Rechte und Limits: baut aus Konto-Zeile (Rolle + Überschreibungen) einen Access.
 *
 * Auflösung der Rechte: Rolle ∪ erlaubte Überschreibungen ∖ verbotene Überschreibungen, danach die Hierarchie.
 * Auflösung der Limits: Überschreibung des Kontos (Zahl oder null = unbegrenzt), sonst Limit der Rolle, sonst unbegrenzt.
 * Konten ohne Rolle (role_id NULL) bekommen die Rolle „standard“; fehlt auch deren Zeile (frische Tabellen in
 * Tests, Notfall), gelten die mitgelieferten Werte aus dem Katalog (Policy::builtinRoles).
 */
final class Policy
{
    public const DEFAULT_ROLE = 'standard';

    /** SELECT-Teil für Konto + Rolle in einer Abfrage (Alias u = users). */
    public const USER_COLUMNS = "u.role_id, u.permission_overrides, u.limit_overrides, ro.key AS role_key, ro.permissions AS role_permissions, ro.limits AS role_limits";
    /** JOIN-Teil dazu. */
    public const ROLE_JOIN = "LEFT JOIN roles ro ON ro.id = COALESCE(u.role_id, (SELECT id FROM roles WHERE key = 'standard'))";

    public function __construct(private readonly Database $db, private readonly Modules $modules)
    {
    }

    /**
     * Mitgelieferte Rollen: Schlüssel => [Name, Beschreibung, Rechte, Limits].
     *
     * @return array<string, array{name: string, description: string, permissions: list<string>, limits: array<string, int|null>}>
     */
    public static function builtinRoles(): array
    {
        return [
            'standard' => ['name' => 'Standard', 'description' => 'Normales Konto: Geräte, Backups, Dashboard, Fotos und Dateien – ohne Verwaltung.', 'permissions' => Permissions::standardSet(), 'limits' => []],
            'betrachter' => ['name' => 'Betrachter', 'description' => 'Sieht Geräte, Backups, Dashboard, Fotos und Dateien, ändert aber nichts an Geräten und Backups.', 'permissions' => Permissions::viewerSet(), 'limits' => []],
            'administrator' => ['name' => 'Administrator', 'description' => 'Alle Rechte, auch die Verwaltung.', 'permissions' => Permissions::everything(), 'limits' => []],
        ];
    }

    /**
     * Access aus einer Zeile mit den Spalten von USER_COLUMNS (plus id, is_admin).
     *
     * @param array<string, mixed> $row
     */
    public function forRow(array $row): Access
    {
        $permissions = self::decodeList($row['role_permissions'] ?? null);
        $limits = self::decodeMap($row['role_limits'] ?? null);
        $roleKey = isset($row['role_key']) && is_string($row['role_key']) ? $row['role_key'] : null;
        if ($roleKey === null) {
            $b = self::builtinRoles()[self::DEFAULT_ROLE];
            $permissions = $b['permissions'];
            $limits = $b['limits'];
            $roleKey = self::DEFAULT_ROLE;
        }
        if (($row['role_id'] ?? null) === null && (bool) ($row['is_admin'] ?? false)) {
            $roleKey = 'administrator'; // Anzeige: Administratoren ohne eigene Rolle (z. B. aus der Einrichtung)
        }
        $granted = array_flip($permissions);
        foreach (self::decodeMap($row['permission_overrides'] ?? null) as $key => $allow) {
            if (!is_string($key) || !Permissions::exists($key)) {
                continue;
            }
            if ($allow === true) {
                $granted[$key] = true;
            } elseif ($allow === false) {
                unset($granted[$key]);
            }
        }
        foreach (self::decodeMap($row['limit_overrides'] ?? null) as $name => $value) {
            if (is_string($name) && Limits::exists($name) && ($value === null || is_int($value))) {
                $limits[$name] = $value;
            }
        }
        $effective = [];
        foreach ($limits as $name => $value) {
            if (Limits::exists((string) $name) && ($value === null || (is_int($value) && $value >= 0))) {
                $effective[(string) $name] = $value;
            }
        }
        return new Access(
            (int) ($row['id'] ?? $row['user_id'] ?? 0),
            (bool) ($row['is_admin'] ?? false),
            array_map('strval', array_keys($granted)),
            $effective,
            $this->modules,
            $roleKey,
            isset($row['role_id']) ? (int) $row['role_id'] : null,
        );
    }

    /** Access eines Kontos nach ID (frisch aus der Datenbank); null = Konto unbekannt. */
    public function forUserId(int $userId): ?Access
    {
        $row = $this->db->one(
            'SELECT u.id, u.is_admin, ' . self::USER_COLUMNS . ' FROM users u ' . self::ROLE_JOIN . ' WHERE u.id = ?',
            [$userId],
        );
        return $row === null ? null : $this->forRow($row);
    }

    /** @return list<string> */
    private static function decodeList(mixed $v): array
    {
        $a = is_string($v) ? json_decode($v, true) : $v;
        return is_array($a) ? array_values(array_filter($a, 'is_string')) : [];
    }

    /** @return array<string|int, mixed> */
    private static function decodeMap(mixed $v): array
    {
        $a = is_string($v) ? json_decode($v, true) : $v;
        return is_array($a) ? $a : [];
    }
}
