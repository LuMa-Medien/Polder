<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Aktivität eines Workspace (Hochladen, Herunterladen, ZIP, Fehlversuche beim Entsperren) – ohne IP-Adressen,
 * RETENTION_DAYS aufbewahrt (maintenance.cleanup). Gleiche Downloads über denselben Link werden innerhalb von
 * DOWNLOAD_DEDUPE_SECONDS nur einmal erfasst (Bildvorschau, erneutes Laden).
 */
final class WorkspaceActivity
{
    public const RETENTION_DAYS = 90;
    public const DOWNLOAD_DEDUPE_SECONDS = 600;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed>|null $attribution nur bei upload: Urhebernennung des Hochladenden */
    public function record(string $workspaceId, string $linkId, string $action, ?string $name = null, ?int $size = null, ?string $uploaderName = null,
                           ?array $attribution = null, ?bool $usageRightsAccepted = null): void
    {
        if (in_array($action, ['download', 'zip'], true)) {
            $recent = $this->db->value(
                'SELECT 1 FROM workspace_activity WHERE link_id = ? AND action = ? AND name IS NOT DISTINCT FROM ?
                   AND at > now() - make_interval(secs => ?) LIMIT 1',
                [$linkId, $action, $name, self::DOWNLOAD_DEDUPE_SECONDS],
            );
            if ($recent !== null) {
                return;
            }
        }
        $this->db->exec(
            'INSERT INTO workspace_activity (workspace_id, link_id, action, name, size, uploader_name, attribution, usage_rights_accepted)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$workspaceId, $linkId, $action, $name, $size, $uploaderName,
             $attribution === null ? null : json_encode($attribution, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
             $action === 'upload' ? ($usageRightsAccepted ?? false) : null],
        );
    }

    /**
     * Neueste zuerst (Workspace bereits als eigener geprüft).
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $workspaceId, int $limit): array
    {
        return array_map(fn (array $r): array => [
            'at' => Time::iso($r['at']),
            'linkId' => $r['link_id'] === null ? null : (string) $r['link_id'],
            'linkLabel' => $r['label'] === null ? null : (string) $r['label'],
            'action' => (string) $r['action'],
            'name' => $r['name'] === null ? null : (string) $r['name'],
            'size' => $r['size'] === null ? null : (int) $r['size'],
            'uploaderName' => $r['uploader_name'] === null ? null : (string) $r['uploader_name'],
        ] + self::uploadExtras($r), $this->db->all(
            'SELECT a.at, a.link_id, l.label, a.action, a.name, a.size, a.uploader_name, a.attribution, a.usage_rights_accepted
             FROM workspace_activity a LEFT JOIN workspace_links l ON l.id = a.link_id
             WHERE a.workspace_id = ? AND a.at > now() - make_interval(days => ?)
             ORDER BY a.at DESC, a.id DESC LIMIT ?',
            [$workspaceId, self::RETENTION_DAYS, $limit],
        ));
    }

    /**
     * Bei upload zusätzlich attribution und usageRightsAccepted (docs/API.md „Urhebernennung und Nutzungsrechte“).
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function uploadExtras(array $r): array
    {
        if ($r['action'] !== 'upload') {
            return [];
        }
        return ['attribution' => WorkspaceUploadRecords::attribution($r['attribution']), 'usageRightsAccepted' => $r['usage_rights_accepted'] === true];
    }

    /**
     * Uploads eines Links in den letzten 24 Stunden (Tagesgrenzen).
     *
     * @return array{count: int, bytes: int}
     */
    public function uploadsLastDay(string $linkId): array
    {
        $r = $this->db->one(
            "SELECT count(*) AS n, coalesce(sum(size), 0) AS bytes FROM workspace_activity
             WHERE link_id = ? AND action = 'upload' AND at > now() - interval '24 hours'",
            [$linkId],
        );
        return ['count' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['bytes'] ?? 0)];
    }

    /**
     * Wartung: alte Aktivität, abgelaufene Sitzungen und alte Fehlversuche löschen.
     *
     * @return int gelöschte Zeilen
     */
    public function prune(): int
    {
        return $this->db->exec('DELETE FROM workspace_activity WHERE at < now() - make_interval(days => ?)', [self::RETENTION_DAYS])
            + $this->db->exec('DELETE FROM workspace_sessions WHERE expires_at < now()')
            + $this->db->exec("DELETE FROM workspace_unlock_failures WHERE at < now() - interval '1 day'");
    }
}
