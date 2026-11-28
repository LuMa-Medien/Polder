<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Auth\SessionService;
use Polder\Db\Database;
use Polder\Db\Sql;
use Polder\Http\ApiException;
use Polder\Metrics\ServerOrder;

/**
 * Kopplung eines Agents (Konzept 5.5):
 *   1. Agent: start() → Code „ABCD-2345“ (15 min) + pairingId + pollToken (in der DB nur als Hash).
 *   2. Nutzer bestätigt den Code im Web/in der App: approve() legt das Gerät an (oder übernimmt ein altes).
 *   3. Agent fragt nach: poll() liefert nach der Bestätigung genau einmal ein eigenes Sitzungs-Token.
 */
final class PairingService
{
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const TTL_SECONDS = 900;

    public function __construct(private readonly Database $db, private readonly SessionService $sessions)
    {
    }

    /**
     * @param array{name: string, platform: string, kind: string, hostname: ?string, os_version: ?string, agent_version: ?string, installation_id: ?string} $agent
     * @return array{id: string, code: string, poll_token: string, expires_at: string}
     */
    public function start(array $agent): array
    {
        $pollToken = 'lmp_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        // Abgelaufene Codes aufräumen (Codes bleiben 1 Tag zur Nachvollziehbarkeit, danach frei)
        $this->db->exec("DELETE FROM device_pairings WHERE expires_at < now() - interval '1 day'");
        for ($attempt = 0; ; $attempt++) {
            $code = self::randomCode();
            try {
                $row = $this->db->one(
                    'INSERT INTO device_pairings (code, poll_token_hash, name, platform, kind, hostname, os_version, agent_version, installation_id, expires_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::uuid, now() + make_interval(secs => ?)) RETURNING id, expires_at',
                    [$code, Database::bytes(hash('sha256', $pollToken, true)), $agent['name'], $agent['platform'], $agent['kind'],
                     $agent['hostname'], $agent['os_version'], $agent['agent_version'], $agent['installation_id'], self::TTL_SECONDS],
                );
            } catch (\PDOException $e) {
                if (Sql::isUniqueViolation($e) && $attempt < 5) {
                    continue;
                }
                throw $e;
            }
            if ($row === null) {
                throw new \RuntimeException('Kopplung konnte nicht angelegt werden');
            }
            return ['id' => (string) $row['id'], 'code' => self::format($code), 'poll_token' => $pollToken, 'expires_at' => (string) $row['expires_at']];
        }
    }

    /**
     * @return array{state: string, token?: string, device_id?: string, user?: array<string, mixed>}
     * @throws ApiException 404, wenn pairingId/pollToken nicht passen
     */
    public function poll(string $pairingId, string $pollToken): array
    {
        return $this->db->transaction(function (Database $db) use ($pairingId, $pollToken): array {
            $p = $db->one('SELECT * FROM device_pairings WHERE id = ? FOR UPDATE', [$pairingId]);
            if ($p === null || !hash_equals((string) $p['poll_token_hash'], hash('sha256', $pollToken, true))) {
                throw ApiException::notFound();
            }
            if ($p['delivered_at'] !== null) {
                return ['state' => 'expired'];
            }
            $expired = (bool) $db->value('SELECT ?::timestamptz < now()', [$p['expires_at']]);
            if ($p['approved_at'] === null) {
                return ['state' => $expired ? 'expired' : 'pending'];
            }
            $device = $db->one(
                "SELECT d.*, u.status AS user_status FROM devices d JOIN users u ON u.id = d.user_id
                 WHERE d.id = ? AND d.revoked_at IS NULL FOR UPDATE OF d",
                [$p['device_id']],
            );
            if ($expired || $device === null || $device['user_status'] !== 'active') {
                return ['state' => 'expired'];
            }
            $userId = (int) $device['user_id'];
            $session = $this->sessions->create(
                $userId,
                (string) $device['name'],
                'polder-agent (' . $device['platform'] . ')',
                $device['agent_version'] === null ? null : 'agent-' . $device['agent_version'],
                $device['installation_id'] === null ? null : (string) $device['installation_id'],
            );
            if ($device['session_id'] !== null) {
                // Neu gekoppeltes, wiederverwendetes Gerät: alte Agent-Sitzung endet
                $db->exec('UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE id = ? AND revoked_at IS NULL', [$device['session_id']]);
            }
            $db->exec('UPDATE devices SET session_id = ?, updated_at = now() WHERE id = ?', [$session['id'], $device['id']]);
            $db->exec('UPDATE device_pairings SET delivered_at = now() WHERE id = ?', [$pairingId]);
            $user = $db->one('SELECT * FROM users WHERE id = ?', [$userId]) ?? [];
            return ['state' => 'approved', 'token' => $session['token'], 'device_id' => (string) $device['id'], 'user' => $user];
        });
    }

    /**
     * Noch offene Kopplung zum Code (Anzeige vor dem Bestätigen).
     *
     * @return array<string, mixed>|null
     */
    public function pending(string $code): ?array
    {
        $code = self::normalize($code);
        if ($code === null) {
            return null;
        }
        return $this->db->one(
            'SELECT * FROM device_pairings WHERE code = ? AND approved_at IS NULL AND expires_at > now()',
            [$code],
        );
    }

    /**
     * Code bestätigen: neues Gerät anlegen bzw. ein vorhandenes übernehmen. Mit $replacesDeviceId bekommt das
     * neue Gerät das Repository des alten (Deduplizierung bleibt nutzbar); das alte Gerät wird widerrufen.
     * Ohne Angabe wird ein aktives Gerät derselben Installation (Neuinstallation/erneutes Koppeln)
     * weiterverwendet, damit es nicht doppelt erscheint.
     *
     * @return string Geräte-ID
     * @throws ApiException 404 (Code unbekannt/abgelaufen, altes Gerät nicht gefunden)
     */
    public function approve(int $userId, string $code, ?string $replacesDeviceId): string
    {
        $code = self::normalize($code) ?? throw ApiException::notFound('err.code_unknown_or_expired');
        return $this->db->transaction(function (Database $db) use ($userId, $code, $replacesDeviceId): string {
            $p = $db->one(
                'SELECT * FROM device_pairings WHERE code = ? AND approved_at IS NULL AND expires_at > now() FOR UPDATE',
                [$code],
            ) ?? throw ApiException::notFound('err.code_unknown_or_expired');

            $old = null;
            if ($replacesDeviceId !== null) {
                $old = $db->one(
                    "SELECT d.* FROM devices d WHERE d.user_id = ? AND d.id = ?
                       AND (d.revoked_at IS NULL OR EXISTS (SELECT 1 FROM backup_repos r WHERE r.device_id = d.id AND r.state = 'active'))
                     FOR UPDATE",
                    [$userId, $replacesDeviceId],
                ) ?? throw ApiException::notFound('err.old_device_not_found');
            }
            $reuse = null;
            if ($old === null && $p['installation_id'] !== null) {
                $reuse = $db->one(
                    'SELECT * FROM devices WHERE user_id = ? AND installation_id = ? AND revoked_at IS NULL ORDER BY created_at DESC LIMIT 1 FOR UPDATE',
                    [$userId, $p['installation_id']],
                );
            }

            if ($reuse !== null) {
                $deviceId = (string) $reuse['id'];
                // Bestätigung der Backup-Einstellungen bleibt (dasselbe Gerät); als PC gilt das Gerät ohnehin als bestätigt
                $db->exec(
                    "UPDATE devices SET name = ?, platform = ?, kind = ?, hostname = ?, os_version = ?, agent_version = ?,
                            backup_confirmed_at = CASE WHEN ?::text = 'desktop' THEN coalesce(backup_confirmed_at, now()) ELSE backup_confirmed_at END,
                            updated_at = now()
                     WHERE id = ?",
                    [$p['name'], $p['platform'], $p['kind'], $p['hostname'], $p['os_version'], $p['agent_version'], $p['kind'], $deviceId],
                );
            } else {
                $settings = DeviceSettings::defaults((string) $p['kind']);
                if ($old !== null) {
                    // Aufbewahrung, Takt, Bandbreite und Datenbank-Auswahl vom alten Gerät übernehmen (Pfade sind
                    // gerätespezifisch; Zugangsdaten sind an das alte Gerät gebunden und werden neu eingegeben)
                    $prev = DeviceSettings::fromStored($old['settings'], (string) $old['kind']);
                    foreach (['intervalHours', 'window', 'uploadLimitKBps', 'downloadLimitKBps', 'retention', 'excludePatterns', 'excludeLargerThanMB', 'databases'] as $k) {
                        $settings[$k] = $prev[$k];
                    }
                }
                // Erste Sicherung erst nach Bestätigung: neue Server warten, bis der Nutzer Zeitfenster, Auswahl,
                // Ausschlüsse und Datenbanken im Web bestätigt hat (auch als Ersatz eines alten Servers – dessen Pfade
                // werden nicht übernommen); PCs sichern wie bisher sofort
                $deviceId = (string) $db->value(
                    "INSERT INTO devices (user_id, name, platform, kind, hostname, os_version, agent_version, installation_id, settings, backup_confirmed_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?::uuid, ?::jsonb, CASE WHEN ?::text = 'desktop' THEN now() END) RETURNING id",
                    [$userId, $p['name'], $p['platform'], $p['kind'], $p['hostname'], $p['os_version'], $p['agent_version'], $p['installation_id'], $settings, $p['kind']],
                );
            }
            if ($old !== null) {
                $db->exec("UPDATE backup_repos SET device_id = ?, updated_at = now() WHERE device_id = ? AND state = 'active'", [$deviceId, $old['id']]);
                $db->exec('UPDATE devices SET revoked_at = coalesce(revoked_at, now()), updated_at = now() WHERE id = ?', [$old['id']]);
                if ($old['session_id'] !== null) {
                    $db->exec('UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE id = ? AND revoked_at IS NULL', [$old['session_id']]);
                }
                $db->exec('UPDATE device_commands SET done_at = now() WHERE device_id = ? AND done_at IS NULL', [$old['id']]);
                // Platz im Dashboard übernehmen (docs/API.md „Dashboard: Anordnung der Server“)
                ServerOrder::transfer($db, (string) $old['id'], $deviceId);
                // Die Dumps im übernommenen Repository zählen für contentEveryDays weiter
                $db->exec(
                    'INSERT INTO device_db_content_dumps (device_id, instance, database, table_name, dumped_at)
                     SELECT ?, instance, database, table_name, dumped_at FROM device_db_content_dumps WHERE device_id = ?
                     ON CONFLICT (device_id, instance, database, table_name) DO NOTHING',
                    [$deviceId, $old['id']],
                );
            }
            // Nach der Bestätigung hat der Agent noch 15 min Zeit, sein Token abzuholen
            $db->exec(
                'UPDATE device_pairings SET user_id = ?, device_id = ?, approved_at = now(), expires_at = now() + make_interval(secs => ?) WHERE id = ?',
                [$userId, $deviceId, self::TTL_SECONDS, $p['id']],
            );
            return $deviceId;
        });
    }

    /**
     * Art („desktop“/„server“) des Geräts, das approve() für diesen Code neu anlegen würde; null, wenn ein Gerät ersetzt
     * oder weiterverwendet wird (zählt für Limits nicht zusätzlich) oder der Code unbekannt ist.
     */
    public function newDeviceKind(int $userId, string $code, ?string $replacesDeviceId): ?string
    {
        $p = $this->pending($code);
        if ($p === null || $replacesDeviceId !== null) {
            return null;
        }
        if ($p['installation_id'] !== null && $this->db->value(
            'SELECT 1 FROM devices WHERE user_id = ? AND installation_id = ? AND revoked_at IS NULL',
            [$userId, $p['installation_id']],
        ) !== null) {
            return null;
        }
        return (string) $p['kind'];
    }

    /** „abcd-2345“, „ABCD 2345“ → „ABCD2345“; null bei ungültigem Format. */
    public static function normalize(string $code): ?string
    {
        $c = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        return preg_match('/^[' . self::ALPHABET . ']{8}$/', $c) ? $c : null;
    }

    public static function format(string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4, 4);
    }

    private static function randomCode(): string
    {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        return $c;
    }
}
