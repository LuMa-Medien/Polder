<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;

/**
 * Lese- und Schreibzugriffe auf Geräte (Agents) und – für die Geräteliste – App-/Browser-Sitzungen.
 * Jede Abfrage ist an die user_id gebunden; fremde Geräte gibt es nicht (404).
 *
 * Gelistet werden aktive Agents und entfernte Agents, deren Repository noch besteht (Backups bleiben
 * durchsuchbar und können von einem neuen Gerät übernommen werden).
 */
final class DeviceRepository
{
    public const ONLINE_SECONDS = 180;

    private const SELECT = "SELECT d.*, (d.last_seen_at > now() - make_interval(secs => " . self::ONLINE_SECONDS . ")) AS online,
            r.id AS repo_id, r.box_id, r.initialized_at AS repo_initialized_at, r.size_bytes AS repo_size_bytes,
            r.snapshot_count AS repo_snapshot_count, r.created_at AS repo_created_at,
            (SELECT min(s.time) FROM backup_snapshots s WHERE s.repo_id = r.id AND NOT s.tags @> '[\"luma-db\"]'::jsonb) AS oldest_snapshot_at,
            greatest(ls.last_success_at, r.last_snapshot_at) AS last_success_at, lr.status AS last_run_status
        FROM devices d
        LEFT JOIN backup_repos r ON r.device_id = d.id AND r.state = 'active'
        LEFT JOIN LATERAL (SELECT max(finished_at) AS last_success_at FROM backup_runs
                           WHERE device_id = d.id AND status IN ('success', 'warning')) ls ON true
        LEFT JOIN LATERAL (SELECT status FROM backup_runs WHERE device_id = d.id ORDER BY started_at DESC LIMIT 1) lr ON true";
    private const VISIBLE = '(d.revoked_at IS NULL OR r.id IS NOT NULL)';

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function listAgents(int $userId): array
    {
        return $this->db->all(self::SELECT . ' WHERE d.user_id = ? AND ' . self::VISIBLE . ' ORDER BY d.created_at', [$userId]);
    }

    private const ORG_VISIBLE = "d.org_id IN (SELECT m.org_id FROM org_members m WHERE m.user_id = ? AND m.role IN ('owner', 'admin', 'viewer'))";

    /**
     * Geräte anderer Konten in Organisationen, in denen das Konto Eigentümer, Administrator oder Betrachter ist
     * (Mitglieder sehen nur ihre eigenen). Jede Zeile trägt org_role (Rolle des Kontos in der Organisation).
     *
     * @return list<array<string, mixed>>
     */
    public function listOrgAgents(int $userId): array
    {
        return $this->db->all(
            str_replace('SELECT d.*,', 'SELECT d.*, (SELECT m.role FROM org_members m WHERE m.org_id = d.org_id AND m.user_id = ' . (int) $userId . ') AS org_role,', self::SELECT)
            . ' WHERE d.user_id <> ? AND ' . self::ORG_VISIBLE . ' AND ' . self::VISIBLE . ' ORDER BY d.created_at',
            [$userId, $userId],
        );
    }

    /** @return array<string, mixed>|null Zeile wie listOrgAgents (mit org_role) */
    public function findOrgAgent(int $userId, string $deviceId): ?array
    {
        return $this->db->one(
            str_replace('SELECT d.*,', 'SELECT d.*, (SELECT m.role FROM org_members m WHERE m.org_id = d.org_id AND m.user_id = ' . (int) $userId . ') AS org_role,', self::SELECT)
            . ' WHERE d.user_id <> ? AND d.id = ? AND ' . self::ORG_VISIBLE . ' AND ' . self::VISIBLE,
            [$userId, $deviceId, $userId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findAgent(int $userId, string $deviceId): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE d.user_id = ? AND d.id = ? AND ' . self::VISIBLE, [$userId, $deviceId]);
    }

    /**
     * Aktives Gerät der Agent-Sitzung (null = keine Agent-Sitzung).
     *
     * @return array<string, mixed>|null
     */
    public function agentForSession(int $userId, string $sessionId): ?array
    {
        return $this->db->one(self::SELECT . ' WHERE d.user_id = ? AND d.session_id = ? AND d.revoked_at IS NULL', [$userId, $sessionId]);
    }

    /**
     * App-/Browser-Sitzungen (alle aktiven Sitzungen außer denen von Agents).
     *
     * @return list<array<string, mixed>>
     */
    public function listAppSessions(int $userId): array
    {
        return $this->db->all(
            'SELECT s.id, s.device_name, s.device_model, s.app_version, s.created_at, s.last_used_at,
                    (s.last_used_at > now() - make_interval(secs => ' . self::ONLINE_SECONDS . ')) AS online
             FROM sessions s
             WHERE s.user_id = ? AND s.revoked_at IS NULL AND s.expires_at > now()
               AND NOT EXISTS (SELECT 1 FROM devices d WHERE d.session_id = s.id)
             ORDER BY s.created_at',
            [$userId],
        );
    }

    /** @return array<string, mixed>|null */
    public function findAppSession(int $userId, string $sessionId): ?array
    {
        return $this->db->one(
            'SELECT s.id, s.device_name, s.device_model, s.app_version, s.created_at, s.last_used_at,
                    (s.last_used_at > now() - make_interval(secs => ' . self::ONLINE_SECONDS . ')) AS online
             FROM sessions s
             WHERE s.user_id = ? AND s.id = ? AND s.revoked_at IS NULL AND s.expires_at > now()
               AND NOT EXISTS (SELECT 1 FROM devices d WHERE d.session_id = s.id)',
            [$userId, $sessionId],
        );
    }

    /**
     * Name und/oder Einstellungen speichern. $confirm: das Speichern der Einstellungen bestätigt sie zugleich für die
     * Backups (backup_confirmed_at, siehe confirmBackup) – ohne Einstellungen ändert sich daran nichts.
     *
     * @param array<string, mixed> $settings
     */
    public function updateSettings(int $userId, string $deviceId, ?string $name, ?array $settings, bool $confirm = false): void
    {
        $this->db->exec(
            'UPDATE devices SET name = coalesce(?, name),
                    settings = CASE WHEN ?::jsonb IS NULL THEN settings ELSE ?::jsonb END,
                    settings_version = settings_version + CASE WHEN ?::jsonb IS NULL THEN 0 ELSE 1 END,
                    backup_confirmed_at = CASE WHEN ?::jsonb IS NOT NULL AND ?::boolean THEN coalesce(backup_confirmed_at, now()) ELSE backup_confirmed_at END,
                    updated_at = now()
             WHERE user_id = ? AND id = ?',
            [$name, $settings, $settings, $settings, $settings, $confirm, $userId, $deviceId],
        );
    }

    /**
     * Backup-Einstellungen bestätigen („Sicherung aktivieren“, „Jetzt sichern“): erst danach startet der Agent geplante
     * Backups (neue Server). settingsVersion steigt, damit der Agent /agent/config neu lädt. Liefert true, wenn das Gerät
     * bisher unbestätigt war.
     */
    public function confirmBackup(int $userId, string $deviceId): bool
    {
        return $this->db->exec(
            'UPDATE devices SET backup_confirmed_at = now(), settings_version = settings_version + 1, updated_at = now()
             WHERE user_id = ? AND id = ? AND revoked_at IS NULL AND backup_confirmed_at IS NULL',
            [$userId, $deviceId],
        ) > 0;
    }

    /**
     * Nur settings.syncFolders ersetzen (Agent-Token).
     *
     * @param list<array<string, mixed>> $folders
     */
    public function updateSyncFolders(int $userId, string $deviceId, array $folders): void
    {
        $this->db->exec(
            "UPDATE devices SET settings = jsonb_set(settings, '{syncFolders}', ?::jsonb, true),
                    settings_version = settings_version + 1, updated_at = now()
             WHERE user_id = ? AND id = ? AND revoked_at IS NULL",
            [$folders, $userId, $deviceId],
        );
    }

    /**
     * Gerät entfernen: Sitzung widerrufen, offene Befehle schließen. Liefert false, wenn es das Gerät nicht gibt.
     */
    public function revoke(int $userId, string $deviceId): bool
    {
        return $this->db->transaction(function (Database $db) use ($userId, $deviceId): bool {
            $d = $db->one('SELECT id, session_id FROM devices WHERE user_id = ? AND id = ? FOR UPDATE', [$userId, $deviceId]);
            if ($d === null) {
                return false;
            }
            $db->exec('UPDATE devices SET revoked_at = coalesce(revoked_at, now()), updated_at = now() WHERE id = ?', [$deviceId]);
            if ($d['session_id'] !== null) {
                $db->exec('UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$d['session_id'], $userId]);
            }
            $db->exec('UPDATE device_commands SET done_at = now() WHERE device_id = ? AND done_at IS NULL', [$deviceId]);
            return true;
        });
    }

    /**
     * Der Agent meldet „server“ als lokal festgelegte Geräteart: ein PC wird zum Server (die einschränkende Richtung –
     * keine Sync-Ordner, kein Lesen der Backups anderer PCs). Die bisher wirksamen Einstellungen werden dabei
     * gespeichert, damit sich keine Voreinstellung mit der Geräteart ändert (z. B. Datenbank-Dumps), nur die
     * Sync-Ordner entfallen. Server → PC geht nicht über das Agent-Token (würde das Lesen der Backups anderer PCs
     * freischalten), nur durch erneutes Koppeln. Liefert true, wenn umgestellt wurde.
     */
    public function downgradeToServer(string $deviceId): bool
    {
        return $this->db->transaction(function (Database $db) use ($deviceId): bool {
            $d = $db->one("SELECT settings FROM devices WHERE id = ? AND kind = 'desktop' AND revoked_at IS NULL FOR UPDATE", [$deviceId]);
            if ($d === null) {
                return false;
            }
            $settings = DeviceSettings::fromStored($d['settings'], 'desktop');
            $settings['syncFolders'] = [];
            $db->exec(
                "UPDATE devices SET kind = 'server', settings = ?::jsonb, settings_version = settings_version + 1, updated_at = now()
                 WHERE id = ?",
                [$settings, $deviceId],
            );
            return true;
        });
    }

    /**
     * Heartbeat vermerken (last_seen_at, Zustand, Versionen, Startzeiten und Verbindungsfehler laut Agent). Liefert
     * die Einstellungsversion und – für die Erkennung von Ausfällen (Connectivity) – den vorigen Kontakt und die
     * vorigen Startzeiten, alles in Unix-Sekunden der Datenbank-Uhr; null = Gerät unbekannt/widerrufen.
     * Die Zeile wird dabei gesperrt (FOR UPDATE), zwei gleichzeitige Heartbeats sehen also nicht denselben Vorgänger.
     *
     * @param array<string, mixed> $status
     * @param array{bootTime: string|null, agentStartedAt: string|null, failures: array<string, mixed>|null}|null $conn ConnectivityInput
     * @return array{settingsVersion: int, prevSeen: int|null, now: int, prevBoot: int|null, boot: int|null, prevAgent: int|null, agent: int|null, kind: string}|null
     */
    public function heartbeat(string $deviceId, array $status, ?string $agentVersion, ?string $osVersion, ?array $conn = null): ?array
    {
        $r = $this->db->one(
            'UPDATE devices d SET last_seen_at = now(), status = ?::jsonb,
                    agent_version = coalesce(?, d.agent_version), os_version = coalesce(?, d.os_version),
                    boot_time = coalesce(?::timestamptz, d.boot_time), agent_started_at = coalesce(?::timestamptz, d.agent_started_at),
                    agent_failures = CASE WHEN ?::boolean THEN ?::jsonb ELSE d.agent_failures END,
                    connectivity_since = coalesce(d.connectivity_since, p.last_seen_at, now())
             FROM (SELECT id, last_seen_at, boot_time, agent_started_at FROM devices WHERE id = ? AND revoked_at IS NULL FOR UPDATE) p
             WHERE d.id = p.id
             RETURNING d.settings_version, d.kind, extract(epoch FROM now())::bigint AS now,
                       extract(epoch FROM p.last_seen_at)::bigint AS prev_seen, extract(epoch FROM p.boot_time)::bigint AS prev_boot,
                       extract(epoch FROM p.agent_started_at)::bigint AS prev_agent,
                       extract(epoch FROM d.boot_time)::bigint AS boot, extract(epoch FROM d.agent_started_at)::bigint AS agent',
            [$status, $agentVersion, $osVersion, $conn['bootTime'] ?? null, $conn['agentStartedAt'] ?? null,
                $conn !== null ? 'true' : 'false', $conn['failures'] ?? null, $deviceId],
        );
        if ($r === null) {
            return null;
        }
        $int = fn (mixed $v): ?int => $v === null ? null : (int) $v;
        return [
            'settingsVersion' => (int) $r['settings_version'],
            'prevSeen' => $int($r['prev_seen']),
            'now' => (int) $r['now'],
            'prevBoot' => $int($r['prev_boot']),
            // nur die in diesem Heartbeat gemeldeten Startzeiten zählen für die Ursache
            'boot' => ($conn['bootTime'] ?? null) === null ? null : $int($r['boot']),
            'prevAgent' => $int($r['prev_agent']),
            'agent' => ($conn['agentStartedAt'] ?? null) === null ? null : $int($r['agent']),
            'kind' => (string) $r['kind'],
        ];
    }

    /**
     * Offene Befehle für den Agent (älter als 24 h verfallen) und als zugestellt markieren.
     *
     * @return list<array{id: string, type: string}>
     */
    public function takeCommands(string $deviceId): array
    {
        return $this->db->transaction(function (Database $db) use ($deviceId): array {
            $db->exec(
                "UPDATE device_commands SET done_at = now() WHERE device_id = ? AND done_at IS NULL AND created_at < now() - interval '1 day'",
                [$deviceId],
            );
            $rows = $db->all(
                'UPDATE device_commands SET delivered_at = coalesce(delivered_at, now())
                 WHERE device_id = ? AND done_at IS NULL RETURNING id, type, created_at',
                [$deviceId],
            );
            usort($rows, fn (array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));
            return array_map(fn (array $r): array => ['id' => (string) $r['id'], 'type' => (string) $r['type']], $rows);
        });
    }

    /** Befehl anlegen; ein gleicher, noch offener Befehl wird nicht verdoppelt. */
    public function addCommand(int $userId, string $deviceId, string $type): string
    {
        return $this->db->transaction(function (Database $db) use ($userId, $deviceId, $type): string {
            $db->one('SELECT id FROM devices WHERE id = ? FOR UPDATE', [$deviceId]);
            $existing = $db->value(
                "SELECT id FROM device_commands WHERE device_id = ? AND type = ? AND done_at IS NULL AND created_at > now() - interval '1 day'",
                [$deviceId, $type],
            );
            if ($existing !== null) {
                return (string) $existing;
            }
            if ($type === 'cancel') {
                // „Abbrechen“ erledigt noch nicht zugestellte Aufträge gleich mit
                $db->exec("UPDATE device_commands SET done_at = now() WHERE device_id = ? AND done_at IS NULL AND delivered_at IS NULL AND type IN ('backup_now', 'sync_now')", [$deviceId]);
            }
            return (string) $db->value(
                'INSERT INTO device_commands (device_id, type, created_by) VALUES (?, ?, ?) RETURNING id',
                [$deviceId, $type, $userId],
            );
        });
    }

    public function completeCommand(string $deviceId, string $commandId): bool
    {
        return $this->db->exec(
            'UPDATE device_commands SET done_at = coalesce(done_at, now()), delivered_at = coalesce(delivered_at, now()) WHERE id = ? AND device_id = ?',
            [$commandId, $deviceId],
        ) > 0;
    }
}
