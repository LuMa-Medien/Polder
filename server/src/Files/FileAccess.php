<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Zugriffsschicht für Dateien: (Nutzer, Knoten) → Rolle owner | editor | viewer | null über die
 * SQL-Funktion file_role() (rekursiver CTE über die Vorfahren bis zur nächsten aktiven Freigabe,
 * Migration 0008). Jeder Datei-Endpunkt holt Knoten ausschließlich hierüber bzw. über FileRepository,
 * dessen Abfragen dieselbe Funktion verwenden.
 *
 * Regeln (docs/API.md „Dateien“):
 * - kein Zugriff (fremd, nicht angenommen, abgelehnt, entzogen) → 404 not_found
 * - Papierkorb-Inhalte sieht nur der Eigentümer; für Mitglieder → 404
 * - sichtbar, aber Rolle reicht nicht (Viewer schreibt, Mitglied verwaltet Freigaben) → 403 forbidden
 */
final class FileAccess
{
    public const ROLES = ['viewer' => 1, 'editor' => 2, 'owner' => 3];

    public function __construct(private readonly Database $db)
    {
    }

    /** Rolle des Nutzers für den Knoten oder null (kein Zugriff bzw. Knoten gibt es nicht). */
    public function role(int $userId, string $nodeId): ?string
    {
        $role = $this->db->value('SELECT file_role(?, ?::uuid)', [$userId, $nodeId]);
        return is_string($role) ? $role : null;
    }

    /**
     * Knoten mit Rollenprüfung.
     *
     * @param string $need viewer | editor | owner
     * @param bool $allowTrashed Eigentümer darf Papierkorb-Inhalte sehen (sonst 409 conflict)
     * @return array<string, mixed> Zeile aus file_nodes + role
     */
    public function node(int $userId, string $nodeId, string $need = 'viewer', bool $allowTrashed = false): array
    {
        $row = $this->db->one(
            'SELECT n.*, file_role(?, n.id) AS role FROM file_nodes n WHERE n.id = ?',
            [$userId, $nodeId],
        );
        if ($row === null || $row['role'] === null) {
            throw ApiException::notFound();
        }
        if ($row['trashed_at'] !== null) {
            if ($row['role'] !== 'owner') {
                throw ApiException::notFound();
            }
            if (!$allowTrashed) {
                throw ApiException::conflict('err.is_in_the_trash');
            }
        }
        self::assertRole((string) $row['role'], $need);
        return $row;
    }

    /**
     * Zielordner (null = eigene Wurzel) mit Rollenprüfung; nie im Papierkorb.
     *
     * @return array<string, mixed> Ordnerzeile + role; Wurzel: ['id' => null, 'owner_id' => Nutzer, 'role' => 'owner', …]
     */
    public function folder(int $userId, ?string $folderId, string $need = 'viewer'): array
    {
        if ($folderId === null) {
            return ['id' => null, 'owner_id' => $userId, 'role' => 'owner', 'kind' => 'folder', 'name' => '', 'parent_id' => null, 'trashed_at' => null];
        }
        $row = $this->node($userId, $folderId, $need);
        if ($row['kind'] !== 'folder') {
            throw ApiException::conflict('err.not_a_folder');
        }
        return $row;
    }

    /** @param string $need viewer | editor | owner */
    public static function assertRole(string $role, string $need): void
    {
        if ((self::ROLES[$role] ?? 0) < (self::ROLES[$need] ?? 99)) {
            throw new ApiException(403, 'forbidden', $need === 'owner'
                ? 'Nur der Eigentümer darf das'
                : 'err.read_only_access_to_this_folder');
        }
    }

    /** Aktive Freigabe, in der der Knoten liegt (null = keine bzw. Wurzel). */
    public function shareOf(?string $nodeId): ?string
    {
        if ($nodeId === null) {
            return null;
        }
        $id = $this->db->value('SELECT file_share_of(?::uuid)', [$nodeId]);
        return is_string($id) ? $id : null;
    }

    /**
     * Struktur-Sperre je Eigentümer (Transaktion): Anlegen, Umbenennen, Verschieben, Papierkorb,
     * Wiederherstellen und Löschen eines Baums laufen nacheinander. So entstehen keine Namenskonflikte,
     * Zyklen oder Knoten in gleichzeitig gelöschten Ordnern. Reihenfolge: erst FileContentStore::lockSha,
     * dann diese Sperre (nie umgekehrt).
     */
    public static function lockTree(Database $db, int $ownerId): void
    {
        $db->exec('SELECT pg_advisory_xact_lock(?::bigint)', [(0x4C4D46 << 32) | ($ownerId & 0xFFFFFFFF)]);
    }
}
