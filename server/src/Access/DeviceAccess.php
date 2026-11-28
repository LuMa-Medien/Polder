<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Backup\DeviceRepository;
use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Zugriff auf Geräte: eigene Geräte immer (je nach Recht), Geräte anderer Konten nur über eine gemeinsame
 * Organisation und das Recht devices.view_org: Eigentümer und Administratoren der Organisation verwalten, Betrachter
 * sehen nur, Mitglieder sehen nur ihre eigenen Geräte. Die Backups selbst (Sicherungen, Durchsuchen,
 * Wiederherstellen) bleiben beim Eigentümer des Geräts: sie sind mit seinem Backup-Passwort verschlüsselt.
 */
final class DeviceAccess
{
    public function __construct(private readonly DeviceRepository $devices, private readonly Database $db)
    {
    }

    /**
     * Gerät zum Ansehen oder Verwalten; null = nicht sichtbar (→ 404). Fremde Geräte tragen org_role.
     *
     * @return array<string, mixed>|null
     * @throws ApiException 403 permission_denied (org_role), wenn die Organisationsrolle das Verwalten nicht erlaubt
     */
    public function find(Access $access, string $deviceId, bool $manage = false): ?array
    {
        $own = $this->devices->findAgent($access->userId, $deviceId);
        if ($own !== null) {
            return $own;
        }
        if (!$access->can(Permissions::DEVICES_VIEW_ORG)) {
            return null;
        }
        $org = $this->devices->findOrgAgent($access->userId, $deviceId);
        if ($org === null) {
            return null;
        }
        if ($manage && !in_array($org['org_role'], ['owner', 'admin'], true)) {
            throw new ApiException(403, 'permission_denied', 'err.with_your_role_in_the_organization_you_can_only', ['permission' => 'org.manage']);
        }
        return $org;
    }

    /**
     * Sichtbare Geräte der Organisationen (leer ohne das Recht devices.view_org).
     *
     * @return list<array<string, mixed>>
     */
    public function orgDevices(Access $access): array
    {
        return $access->can(Permissions::DEVICES_VIEW_ORG) ? $this->devices->listOrgAgents($access->userId) : [];
    }

    /** Rolle des Kontos in der Organisation (null = kein Mitglied). */
    public function orgRole(int $userId, int $orgId): ?string
    {
        $r = $this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$orgId, $userId]);
        return is_string($r) ? $r : null;
    }
}
