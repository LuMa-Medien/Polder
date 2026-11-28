<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Http\Time;

/** Device-Objekt der API (docs/API.md „Geräte und Backups“). */
final class DevicePresenter
{
    /**
     * Agent (PC/Server mit polder-agent).
     *
     * @param array<string, mixed> $d Zeile aus DeviceRepository
     * @return array<string, mixed>
     */
    public static function agent(array $d, ?int $now = null): array
    {
        $now ??= time();
        $settings = DeviceSettings::fromStored($d['settings'], (string) $d['kind']);
        $status = is_string($d['status']) ? json_decode($d['status'], true) : $d['status'];
        $status = is_array($status) ? $status : [];
        $backup = null;
        // Einrichtung offen (neuer Server, Einstellungen noch nicht bestätigt): nie überfällig; danach zählt die Zeit
        // ab der Bestätigung (ein lange ungenutzter Server wäre sonst gleich überfällig)
        $confirmedAt = $d['backup_confirmed_at'] ?? null;
        if ($d['repo_id'] !== null) {
            $interval = max(1, (int) ($settings['intervalHours'] ?? 24)) * 3600;
            $lastSuccess = $d['last_success_at'] !== null ? strtotime((string) $d['last_success_at']) : null;
            $reference = $lastSuccess ?? (int) strtotime((string) ($confirmedAt ?? $d['created_at']));
            $backup = [
                'repoId' => (string) $d['repo_id'],
                'lastSuccessAt' => Time::iso($d['last_success_at']),
                'lastRunStatus' => $d['last_run_status'],
                'nextDueAt' => $lastSuccess === null ? null : Time::fromUnix($lastSuccess + $interval),
                'sizeBytes' => (int) $d['repo_size_bytes'],
                'snapshotCount' => (int) $d['repo_snapshot_count'],
                // ältester Datei-Snapshot (Anzeige „ältester wiederherstellbarer Stand“); null ohne Snapshot
                'oldestSnapshotAt' => Time::iso($d['oldest_snapshot_at'] ?? null),
                'overdue' => $confirmedAt !== null && self::overdue($settings, $reference, $d['revoked_at'] !== null, $now),
            ];
        }
        return [
            'id' => (string) $d['id'],
            'type' => 'agent',
            'name' => (string) $d['name'],
            'platform' => (string) $d['platform'],
            'kind' => (string) $d['kind'],
            'hostname' => $d['hostname'],
            'osVersion' => $d['os_version'],
            'agentVersion' => $d['agent_version'],
            'online' => $d['online'] === true && $d['revoked_at'] === null,
            'lastSeenAt' => Time::iso($d['last_seen_at']),
            'status' => [
                'state' => is_string($status['state'] ?? null) ? $status['state'] : 'idle',
                'progress' => is_array($status['progress'] ?? null) ? $status['progress'] : null,
                'message' => is_string($status['message'] ?? null) ? $status['message'] : null,
            ],
            'backup' => $backup,
            'settings' => $settings,
            'settingsVersion' => (int) $d['settings_version'],
            // null = Einrichtung offen: geplante Backups starten erst nach der Bestätigung im Web bzw. in der App
            'backupConfirmedAt' => Time::iso($confirmedAt),
            'sessionId' => $d['session_id'],
            // Organisation (null = persönlich) und Eigentümer; orgRole nur bei Geräten anderer Konten in der Organisation
            'orgId' => isset($d['org_id']) ? (int) $d['org_id'] : null,
            'ownerId' => isset($d['user_id']) ? (int) $d['user_id'] : null,
            'orgRole' => $d['org_role'] ?? null,
            'createdAt' => Time::iso($d['created_at']),
            'revokedAt' => Time::iso($d['revoked_at']),
        ];
    }

    /**
     * App- oder Browser-Sitzung als Gerät: Browser erkennt man an appVersion „web-…“.
     *
     * @param array<string, mixed> $s Zeile aus sessions
     * @return array<string, mixed>
     */
    public static function app(array $s): array
    {
        $web = str_starts_with((string) ($s['app_version'] ?? ''), 'web-');
        return [
            'id' => (string) $s['id'],
            'type' => 'app',
            'name' => (string) ($s['device_name'] ?? ($web ? 'Browser' : 'Handy')),
            'platform' => $web ? 'web' : 'android',
            'kind' => $web ? 'browser' : 'phone',
            'hostname' => null,
            'osVersion' => $s['device_model'] ?? null,
            'agentVersion' => $s['app_version'] ?? null,
            'online' => $s['online'] === true,
            'lastSeenAt' => Time::iso($s['last_used_at']),
            'status' => ['state' => 'idle', 'progress' => null, 'message' => null],
            'backup' => null,
            'settings' => null,
            'settingsVersion' => null,
            'sessionId' => (string) $s['id'],
            'createdAt' => Time::iso($s['created_at']),
            'revokedAt' => null,
        ];
    }

    /**
     * Überfällig: länger als 2 × intervalHours kein erfolgreiches Backup (pausierte/entfernte Geräte nie).
     *
     * @param array<string, mixed> $settings
     */
    public static function overdue(array $settings, int $reference, bool $revoked, int $now): bool
    {
        if ($revoked || ($settings['paused'] ?? false) === true) {
            return false;
        }
        $interval = max(1, (int) ($settings['intervalHours'] ?? 24)) * 3600;
        return $now - $reference > 2 * $interval;
    }
}
