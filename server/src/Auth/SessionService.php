<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\Access\Policy;
use Polder\Config\Config;
use Polder\Db\Database;

/**
 * Sitzungs-Tokens: „lmc_“ + base64url(32 Byte Zufall). In der DB steht nur SHA-256(Token).
 * Laufzeit SESSION_TTL_DAYS, gleitend verlängert (höchstens einmal pro Stunde geschrieben).
 */
final class SessionService
{
    public const PREFIX = 'lmc_';
    private const TOKEN_PATTERN = '/^lmc_[A-Za-z0-9_-]{43}$/';

    private readonly int $ttlDays;

    public function __construct(private readonly Database $db, Config $config)
    {
        $this->ttlDays = max(1, $config->int('SESSION_TTL_DAYS', 180));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token, true);
    }

    public static function isWellFormed(string $token): bool
    {
        return (bool) preg_match(self::TOKEN_PATTERN, $token);
    }

    /**
     * Neue Sitzung. Mit [installationId] (App-Installation) werden ältere aktive Sitzungen derselben
     * Installation widerrufen – sowie ältere Sitzungen ohne Installations-ID mit gleichem Gerätenamen und
     * -modell (App-Versionen vor dieser Kennung) –, damit ein Gerät nur einmal in der Geräteliste steht.
     *
     * @return array{token: string, id: string, expires_at: string}
     */
    public function create(
        int $userId,
        ?string $deviceName,
        ?string $deviceModel,
        ?string $appVersion,
        ?string $installationId = null,
    ): array {
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        /** @var array{id: mixed, expires_at: mixed}|null $row */
        $row = $this->db->transaction(function (Database $db) use ($userId, $token, $deviceName, $deviceModel, $appVersion, $installationId): ?array {
            if ($installationId !== null) {
                $db->exec(
                    'UPDATE sessions SET revoked_at = now(), fcm_token = NULL
                      WHERE user_id = ? AND revoked_at IS NULL
                        AND (installation_id = ?::uuid
                             OR (installation_id IS NULL AND device_name IS NOT DISTINCT FROM ?
                                 AND device_model IS NOT DISTINCT FROM ?))',
                    [$userId, $installationId, $deviceName, $deviceModel],
                );
            }
            return $db->one(
                'INSERT INTO sessions (user_id, token_hash, device_name, device_model, app_version, installation_id, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?::uuid, now() + make_interval(days => ?))
                 RETURNING id, expires_at',
                [$userId, Database::bytes(self::hash($token)), $deviceName, $deviceModel, $appVersion, $installationId, $this->ttlDays],
            );
        });
        if ($row === null) {
            throw new \RuntimeException('Sitzung konnte nicht angelegt werden');
        }
        return ['token' => $token, 'id' => (string) $row['id'], 'expires_at' => (string) $row['expires_at']];
    }

    /**
     * Eine indizierte Abfrage: gültige Sitzung + Nutzer (is_agent: Sitzung eines – auch entfernten – Agent-Geräts).
     * Liefert null für unbekannte, abgelaufene oder widerrufene Tokens.
     *
     * @return array<string, mixed>|null
     */
    public function lookup(string $token): ?array
    {
        if (!self::isWellFormed($token)) {
            return null;
        }
        return $this->db->one(
            "SELECT s.id AS session_id, s.user_id, s.expires_at, s.device_name AS session_device_name,
                    (s.last_used_at < now() - interval '1 hour') AS needs_touch,
                    EXISTS (SELECT 1 FROM devices d WHERE d.session_id = s.id) AS is_agent,
                    u.id, u.google_sub, u.email, u.display_name, u.avatar_url, u.status, u.is_admin, u.locale, " . Policy::USER_COLUMNS . "
             FROM sessions s JOIN users u ON u.id = s.user_id " . Policy::ROLE_JOIN . "
             WHERE s.token_hash = ? AND s.revoked_at IS NULL AND s.expires_at > now()",
            [Database::bytes(self::hash($token))],
        );
    }

    /** Gleitende Verlängerung. */
    public function touch(string $sessionId): void
    {
        $this->db->exec(
            "UPDATE sessions SET last_used_at = now(), expires_at = now() + make_interval(days => ?)
             WHERE id = ? AND revoked_at IS NULL",
            [$this->ttlDays, $sessionId],
        );
    }

    public function revoke(int $userId, string $sessionId): bool
    {
        return $this->db->exec(
            'UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE id = ? AND user_id = ? AND revoked_at IS NULL',
            [$sessionId, $userId],
        ) > 0;
    }

    /** @return list<array<string, mixed>> */
    public function listActive(int $userId): array
    {
        return $this->db->all(
            'SELECT id, device_name, device_model, app_version, created_at, last_used_at, expires_at
             FROM sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > now()
             ORDER BY last_used_at DESC',
            [$userId],
        );
    }

    public function setFcmToken(int $userId, string $sessionId, ?string $fcmToken): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $sessionId, $fcmToken): void {
            if ($fcmToken !== null) {
                // Dasselbe Gerät hat sich ggf. neu angemeldet: alten Eintrag nicht doppelt beschicken
                $db->exec('UPDATE sessions SET fcm_token = NULL WHERE user_id = ? AND fcm_token = ? AND id <> ?', [$userId, $fcmToken, $sessionId]);
            }
            $db->exec('UPDATE sessions SET fcm_token = ? WHERE id = ? AND user_id = ?', [$fcmToken, $sessionId, $userId]);
        });
    }
}
