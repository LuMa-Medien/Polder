<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\I18n\Translator;

/**
 * Aktuelle Nutzung eines Kontos je Limit und Durchsetzung der Limits (docs/API.md „Limits“). Überschreitung →
 * 409 limit_reached mit limit (Name), value (Limit) und used (Nutzung). Bestehende Daten über einem neuen Limit
 * bleiben; blockiert wird nur Neues (check prüft „Nutzung + Neues > Limit“).
 */
final class Usage
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Nutzung zu einem Limit (retentionDays/uploadKbps sind Einstellungen, keine Nutzung: null). */
    public function of(int $userId, string $limit): ?int
    {
        $v = match ($limit) {
            Limits::BACKUP_SERVERS => $this->db->value("SELECT count(*) FROM devices WHERE user_id = ? AND kind = 'server' AND revoked_at IS NULL", [$userId]),
            Limits::BACKUP_DESKTOPS => $this->db->value("SELECT count(*) FROM devices WHERE user_id = ? AND kind = 'desktop' AND revoked_at IS NULL", [$userId]),
            Limits::STORAGE_BACKUP => $this->db->value("SELECT coalesce(sum(size_bytes), 0) FROM backup_repos WHERE user_id = ? AND state = 'active'", [$userId]),
            Limits::STORAGE_PHOTOS => $this->db->value('SELECT coalesce(sum(size), 0) FROM media WHERE user_id = ?', [$userId]),
            Limits::STORAGE_DRIVE => $this->db->value(
                "SELECT coalesce((SELECT sum(size) FROM file_nodes WHERE owner_id = ? AND kind = 'file'), 0)
                      + coalesce((SELECT sum(v.size) FROM file_versions v JOIN file_nodes n ON n.id = v.node_id
                                  WHERE n.owner_id = ? AND v.id <> n.current_version_id), 0)",
                [$userId, $userId],
            ),
            Limits::DISPLAY_LINKS => $this->db->value('SELECT count(*) FROM dashboard_displays WHERE user_id = ? AND revoked_at IS NULL', [$userId]),
            Limits::SHARES => $this->db->value(
                "SELECT count(*) FROM share_members m JOIN shares s ON s.id = m.share_id
                 WHERE s.owner_id = ? AND m.state IN ('invited', 'accepted')",
                [$userId],
            ),
            default => null,
        };
        return $v === null ? null : (int) $v;
    }

    /**
     * Alle Limits mit Wert und Nutzung, für /me und die Verwaltung.
     *
     * @return array<string, array{limit: int|null, used: int|null}>
     */
    public function overview(int $userId, Access $access): array
    {
        $out = [];
        foreach (Limits::all() as $name) {
            $out[$name] = ['limit' => $access->limit($name), 'used' => $this->of($userId, $name)];
        }
        return $out;
    }

    /**
     * @param int $adding was neu dazukommt (1 Gerät, n Bytes …)
     * @throws ApiException 409 limit_reached
     */
    public function check(Access $access, string $limit, int $adding = 1): void
    {
        $max = $access->limit($limit);
        if ($max === null) {
            return;
        }
        $used = $this->of($access->userId, $limit) ?? 0;
        if ($used + $adding > $max) {
            throw self::reached($limit, $max, $used);
        }
    }

    /** Wert einer Einstellung gegen ein Höchstmaß (retentionDays) prüfen. @throws ApiException 409 limit_reached */
    public static function checkValue(Access $access, string $limit, int $value): void
    {
        $max = $access->limit($limit);
        if ($max !== null && $value > $max) {
            throw self::reached($limit, $max, $value);
        }
    }

    public static function reached(string $limit, int $max, int $used): ApiException
    {
        $label = Limits::describe()[array_search($limit, Limits::all(), true)]['label'] ?? $limit;
        return new ApiException(409, 'limit_reached', Translator::m('err.limit_reached', ['label' => $label]), ['limit' => $limit, 'value' => $max, 'used' => $used]);
    }
}
