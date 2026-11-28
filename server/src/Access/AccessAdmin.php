<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Verwaltung von Rollen, Organisationen und den Rechten/Limits je Konto (docs/API.md „Rechte, Rollen und Limits“).
 * Jede Änderung steht im audit_log (wer, was).
 */
final class AccessAdmin
{
    public const ORG_ROLES = ['owner', 'admin', 'member', 'viewer'];

    public function __construct(private readonly Database $db, private readonly Policy $policy)
    {
    }

    // --- Rollen -----------------------------------------------------------------------------------------

    /** Fehlende mitgelieferte Rollen anlegen (nach Notfall/leerer Tabelle). */
    public function ensureBuiltin(): void
    {
        foreach (Policy::builtinRoles() as $key => $r) {
            $this->db->exec(
                'INSERT INTO roles (key, name, description, builtin, permissions, limits) VALUES (?, ?, ?, true, ?::jsonb, ?::jsonb) ON CONFLICT (key) DO NOTHING',
                [$key, $r['name'], $r['description'], json_encode($r['permissions']), json_encode((object) $r['limits'])],
            );
        }
    }

    /** @return list<array<string, mixed>> */
    public function roles(): array
    {
        $this->ensureBuiltin();
        $rows = $this->db->all(
            'SELECT r.*, (SELECT count(*) FROM users u WHERE u.role_id = r.id) AS users FROM roles r ORDER BY r.builtin DESC, r.id',
        );
        return array_map(self::presentRole(...), $rows);
    }

    /** @return array<string, mixed> */
    public function role(int $id): array
    {
        $r = $this->db->one('SELECT r.*, (SELECT count(*) FROM users u WHERE u.role_id = r.id) AS users FROM roles r WHERE r.id = ?', [$id]);
        return self::presentRole($r ?? throw ApiException::notFound('err.role_not_found'));
    }

    /**
     * @param array<mixed> $permissions
     * @param array<string, int|null> $limits
     * @return array<string, mixed>
     */
    public function createRole(string $name, ?string $description, array $permissions, array $limits, ?int $by): array
    {
        $name = trim($name);
        if ($name === '') {
            throw ApiException::validation(['name' => 'err.required']);
        }
        $perms = Permissions::effective(Permissions::normalize($permissions));
        $key = self::slug($name);
        $id = $this->db->transaction(function (Database $db) use ($name, $description, $perms, $limits, $key, $by): int {
            $base = $key;
            for ($i = 2; $db->value('SELECT 1 FROM roles WHERE key = ?', [$key]) !== null; $i++) {
                $key = substr($base, 0, 36) . '-' . $i;
            }
            $id = (int) $db->value(
                'INSERT INTO roles (key, name, description, permissions, limits) VALUES (?, ?, ?, ?::jsonb, ?::jsonb) RETURNING id',
                [$key, $name, $description, json_encode($perms), json_encode((object) $limits)],
            );
            $this->audit($db, $by, 'role_created', ['role' => $id, 'name' => $name, 'permissions' => $perms, 'limits' => $limits]);
            return $id;
        });
        return $this->role($id);
    }

    /**
     * Nur übergebene Felder ändern (null = unverändert).
     *
     * @param array<mixed>|null $permissions
     * @param array<string, int|null>|null $limits
     * @return array<string, mixed>
     */
    public function updateRole(int $id, ?string $name, ?string $description, ?array $permissions, ?array $limits, ?int $by): array
    {
        $this->db->transaction(function (Database $db) use ($id, $name, $description, $permissions, $limits, $by): void {
            $r = $db->one('SELECT * FROM roles WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('err.role_not_found');
            $changes = [];
            $newName = $name !== null && trim($name) !== '' ? trim($name) : $r['name'];
            if ($newName !== $r['name']) {
                $changes['name'] = [$r['name'], $newName];
            }
            $newDesc = $description === null ? $r['description'] : (trim($description) === '' ? null : trim($description));
            $oldPerms = Permissions::normalize(self::decode($r['permissions']));
            $newPerms = $permissions === null ? $oldPerms : Permissions::effective(Permissions::normalize($permissions));
            if ($newPerms !== $oldPerms) {
                $changes['permissions'] = ['added' => array_values(array_diff($newPerms, $oldPerms)), 'removed' => array_values(array_diff($oldPerms, $newPerms))];
            }
            $oldLimits = self::decode($r['limits']);
            $newLimits = $limits ?? $oldLimits;
            if ($newLimits != $oldLimits) {
                $changes['limits'] = [$oldLimits, $newLimits];
            }
            if ($changes === [] && $newDesc === $r['description']) {
                return;
            }
            $db->exec(
                'UPDATE roles SET name = ?, description = ?, permissions = ?::jsonb, limits = ?::jsonb, updated_at = now() WHERE id = ?',
                [$newName, $newDesc, json_encode($newPerms), json_encode((object) $newLimits), $id],
            );
            $this->audit($db, $by, 'role_changed', ['role' => $id] + $changes);
        });
        return $this->role($id);
    }

    public function deleteRole(int $id, ?int $by): void
    {
        $this->db->transaction(function (Database $db) use ($id, $by): void {
            $r = $db->one('SELECT * FROM roles WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('err.role_not_found');
            if ($r['builtin'] === true) {
                throw new ApiException(409, 'builtin_role', 'err.built_in_roles_cannot_be_deleted');
            }
            if ((int) $db->value('SELECT count(*) FROM users WHERE role_id = ?', [$id]) > 0) {
                throw new ApiException(409, 'role_in_use', 'err.the_role_is_still_assigned_to_accounts');
            }
            $db->exec('DELETE FROM roles WHERE id = ?', [$id]);
            $this->audit($db, $by, 'role_deleted', ['role' => $id, 'name' => $r['name']]);
        });
    }

    // --- Konten -----------------------------------------------------------------------------------------

    /**
     * Rolle, Überschreibungen von Rechten und Limits eines Kontos ändern (nur übergebene Felder).
     * permissionOverrides: Schlüssel => true (erlauben) | false (verbieten) | null (erben).
     * limitOverrides: Name => Zahl | null (unbegrenzt) – zum Erben den Namen in $inheritLimits nennen.
     *
     * @param array<string, bool|null>|null $permissionOverrides
     * @param array<string, int|null>|null $limitOverrides
     * @param list<string> $inheritLimits
     */
    public function updateUserAccess(int $userId, ?int $roleId, ?array $permissionOverrides, ?array $limitOverrides, array $inheritLimits, ?int $by): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $roleId, $permissionOverrides, $limitOverrides, $inheritLimits, $by): void {
            $u = $db->one('SELECT id, role_id, permission_overrides, limit_overrides FROM users WHERE id = ? FOR UPDATE', [$userId])
                ?? throw ApiException::notFound('err.account_not_found');
            $changes = [];
            $newRole = $u['role_id'] === null ? null : (int) $u['role_id'];
            if ($roleId !== null && $roleId !== $newRole) {
                if ($db->value('SELECT 1 FROM roles WHERE id = ?', [$roleId]) === null) {
                    throw ApiException::validation(['roleId' => 'err.unknown_role']);
                }
                $changes['role'] = [$newRole, $roleId];
                $newRole = $roleId;
            }
            $perms = self::decode($u['permission_overrides']);
            if ($permissionOverrides !== null) {
                foreach ($permissionOverrides as $k => $v) {
                    if ($v === null) {
                        unset($perms[$k]);
                    } else {
                        $perms[$k] = $v;
                    }
                }
                $changes['permissionOverrides'] = $permissionOverrides;
            }
            $limits = self::decode($u['limit_overrides']);
            if ($limitOverrides !== null) {
                foreach ($limitOverrides as $k => $v) {
                    $limits[$k] = $v;
                }
                $changes['limitOverrides'] = $limitOverrides;
            }
            foreach ($inheritLimits as $k) {
                unset($limits[$k]);
                $changes['limitInherit'][] = $k;
            }
            if ($changes === []) {
                return;
            }
            $db->exec(
                'UPDATE users SET role_id = ?, permission_overrides = ?::jsonb, limit_overrides = ?::jsonb WHERE id = ?',
                [$newRole, json_encode((object) $perms), json_encode((object) $limits), $userId],
            );
            $this->audit($db, $by, 'user_access_changed', ['target' => $userId] + $changes);
        });
    }

    /**
     * Rechte-Zustand eines Kontos für die Verwaltung.
     *
     * @return array<string, mixed>
     */
    public function userAccess(int $userId, Usage $usage): array
    {
        $this->ensureBuiltin();
        $row = $this->db->one(
            'SELECT u.id, u.is_admin, u.role_id, u.permission_overrides, u.limit_overrides, ' . Policy::USER_COLUMNS . ' FROM users u ' . Policy::ROLE_JOIN . ' WHERE u.id = ?',
            [$userId],
        ) ?? throw ApiException::notFound('err.account_not_found');
        $access = $this->policy->forRow($row);
        return [
            'roleId' => $row['role_id'] === null ? null : (int) $row['role_id'],
            'roleKey' => $access->roleKey,
            'permissionOverrides' => (object) self::decode($row['permission_overrides']),
            'limitOverrides' => (object) self::decode($row['limit_overrides']),
            'permissions' => $access->permissions(),
            'limits' => $usage->overview($userId, $access),
            'orgs' => $this->userOrgs($userId),
        ];
    }

    public function isInstanceAdmin(int $userId): bool
    {
        return $this->db->value('SELECT is_admin FROM users WHERE id = ?', [$userId]) === true;
    }

    // --- Organisationen ---------------------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function orgs(): array
    {
        return array_map(static fn (array $o): array => [
            'id' => (int) $o['id'], 'name' => (string) $o['name'], 'members' => (int) $o['members'], 'devices' => (int) $o['devices'],
        ], $this->db->all(
            'SELECT o.id, o.name, (SELECT count(*) FROM org_members m WHERE m.org_id = o.id) AS members,
                    (SELECT count(*) FROM devices d WHERE d.org_id = o.id AND d.revoked_at IS NULL) AS devices
             FROM orgs o ORDER BY lower(o.name), o.id',
        ));
    }

    /** @return array<string, mixed> */
    public function createOrg(string $name, ?int $by): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ApiException::validation(['name' => 'err.name_with_1_to_100_characters_expected']);
        }
        $id = (int) $this->db->transaction(function (Database $db) use ($name, $by): int {
            $id = (int) $db->value('INSERT INTO orgs (name) VALUES (?) RETURNING id', [$name]);
            $this->audit($db, $by, 'org_created', ['org' => $id, 'name' => $name]);
            return $id;
        });
        return ['id' => $id, 'name' => $name, 'members' => 0, 'devices' => 0];
    }

    public function renameOrg(int $id, string $name, ?int $by): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ApiException::validation(['name' => 'err.name_with_1_to_100_characters_expected']);
        }
        $this->db->transaction(function (Database $db) use ($id, $name, $by): void {
            $old = $db->value('SELECT name FROM orgs WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('err.organization_not_found');
            $db->exec('UPDATE orgs SET name = ? WHERE id = ?', [$name, $id]);
            $this->audit($db, $by, 'org_renamed', ['org' => $id, 'from' => $old, 'to' => $name]);
        });
    }

    public function deleteOrg(int $id, ?int $by): void
    {
        $this->db->transaction(function (Database $db) use ($id, $by): void {
            $name = $db->value('SELECT name FROM orgs WHERE id = ? FOR UPDATE', [$id]) ?? throw ApiException::notFound('err.organization_not_found');
            // Geräte werden wieder persönlich (org_id SET NULL), Mitgliedschaften entfallen
            $db->exec('DELETE FROM orgs WHERE id = ?', [$id]);
            $this->audit($db, $by, 'org_deleted', ['org' => $id, 'name' => $name]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function members(int $orgId): array
    {
        $this->orgName($orgId);
        return array_map(static fn (array $m): array => [
            'userId' => (int) $m['id'], 'email' => (string) $m['email'], 'displayName' => $m['display_name'], 'role' => (string) $m['role'],
        ], $this->db->all(
            'SELECT u.id, u.email, u.display_name, m.role FROM org_members m JOIN users u ON u.id = m.user_id WHERE m.org_id = ? ORDER BY lower(u.email)',
            [$orgId],
        ));
    }

    /** Mitglied hinzufügen oder Rolle ändern. */
    public function setMember(int $orgId, int $userId, string $role, ?int $by): void
    {
        if (!in_array($role, self::ORG_ROLES, true)) {
            throw ApiException::validation(['role' => 'err.owner_admin_member_or_viewer']);
        }
        $this->db->transaction(function (Database $db) use ($orgId, $userId, $role, $by): void {
            $db->value('SELECT id FROM orgs WHERE id = ? FOR UPDATE', [$orgId]) ?? throw ApiException::notFound('err.organization_not_found');
            $db->value('SELECT id FROM users WHERE id = ?', [$userId]) ?? throw ApiException::notFound('err.account_not_found');
            $old = $db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
            if ($old === 'owner' && $role !== 'owner' && (int) $db->value("SELECT count(*) FROM org_members WHERE org_id = ? AND role = 'owner' AND user_id <> ?", [$orgId, $userId]) === 0) {
                throw new ApiException(409, 'last_owner', 'err.an_organization_needs_at_least_one_owner');
            }
            $db->exec(
                'INSERT INTO org_members (org_id, user_id, role) VALUES (?, ?, ?) ON CONFLICT (org_id, user_id) DO UPDATE SET role = EXCLUDED.role',
                [$orgId, $userId, $role],
            );
            if ($old !== $role) {
                $this->audit($db, $by, 'org_member_set', ['org' => $orgId, 'target' => $userId, 'from' => $old, 'to' => $role]);
            }
        });
    }

    public function removeMember(int $orgId, int $userId, ?int $by): void
    {
        $this->db->transaction(function (Database $db) use ($orgId, $userId, $by): void {
            $db->value('SELECT id FROM orgs WHERE id = ? FOR UPDATE', [$orgId]) ?? throw ApiException::notFound('err.organization_not_found');
            $old = $db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]) ?? throw ApiException::notFound('err.not_a_member');
            if ($old === 'owner' && (int) $db->value("SELECT count(*) FROM org_members WHERE org_id = ? AND role = 'owner' AND user_id <> ?", [$orgId, $userId]) === 0) {
                throw new ApiException(409, 'last_owner', 'err.an_organization_needs_at_least_one_owner');
            }
            $db->exec('DELETE FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
            // Geräte des Mitglieds verlassen die Organisation
            $db->exec('UPDATE devices SET org_id = NULL, updated_at = now() WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
            $this->audit($db, $by, 'org_member_removed', ['org' => $orgId, 'target' => $userId, 'role' => $old]);
        });
    }

    /** @return list<array{orgId: int, name: string, role: string}> */
    public function userOrgs(int $userId): array
    {
        return array_map(static fn (array $o): array => ['orgId' => (int) $o['id'], 'name' => (string) $o['name'], 'role' => (string) $o['role']],
            $this->db->all('SELECT o.id, o.name, m.role FROM org_members m JOIN orgs o ON o.id = m.org_id WHERE m.user_id = ? ORDER BY lower(o.name)', [$userId]));
    }

    private function orgName(int $orgId): string
    {
        return (string) ($this->db->value('SELECT name FROM orgs WHERE id = ?', [$orgId]) ?? throw ApiException::notFound('err.organization_not_found'));
    }

    // --- Protokoll --------------------------------------------------------------------------------------

    /**
     * Verwaltungsprotokoll (audit_log), neueste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function auditLog(int $limit, ?string $event, ?int $before): array
    {
        $rows = $this->db->all(
            'SELECT a.id, a.user_id, u.email, a.event, a.details, a.created_at FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
             WHERE (?::text IS NULL OR a.event = ?::text) AND (?::bigint IS NULL OR a.id < ?::bigint) ORDER BY a.id DESC LIMIT ?',
            [$event, $event, $before, $before, $limit],
        );
        return array_map(static fn (array $a): array => [
            'id' => (int) $a['id'], 'userId' => $a['user_id'] === null ? null : (int) $a['user_id'], 'email' => $a['email'], 'event' => (string) $a['event'],
            'details' => self::decode($a['details']) ?: (object) [], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $a['created_at'])),
        ], $rows);
    }

    // --- intern -----------------------------------------------------------------------------------------

    /** @param array<string, mixed> $details */
    private function audit(Database $db, ?int $by, string $event, array $details): void
    {
        $db->exec('INSERT INTO audit_log (user_id, event, details) VALUES (?, ?, ?::jsonb)', [$by, $event, $details]);
    }

    /** @return array<string|int, mixed> */
    private static function decode(mixed $v): array
    {
        $a = is_string($v) ? json_decode($v, true) : $v;
        return is_array($a) ? $a : [];
    }

    private static function slug(string $name): string
    {
        $s = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss'])), '-'));
        return preg_match('/^[a-z]/', $s) === 1 ? substr($s, 0, 36) : 'rolle-' . substr($s, 0, 30);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function presentRole(array $r): array
    {
        $limits = self::decode($r['limits']);
        return [
            'id' => (int) $r['id'], 'key' => (string) $r['key'], 'name' => (string) $r['name'], 'description' => $r['description'],
            'builtin' => (bool) $r['builtin'], 'permissions' => Permissions::normalize(self::decode($r['permissions'])),
            'limits' => (object) $limits, 'users' => (int) ($r['users'] ?? 0),
        ];
    }
}
