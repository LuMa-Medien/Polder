<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Freischaltung „Backups durchsuchen“: nach Eingabe des Backup-Passworts gibt es ein Token „lbu_…“
 * (256 Bit, in der DB nur SHA-256), an die Sitzung gebunden, 15 min gültig, bei Nutzung verlängert.
 * Snapshots, ls und Download verlangen es im Header X-Backup-Unlock.
 */
final class BackupUnlocks
{
    public const PREFIX = 'lbu_';
    public const HEADER = 'X-Backup-Unlock';
    public const TTL_SECONDS = 900;
    /** Fehlversuche je Nutzer und Minute (zusätzlich zum nginx-Limit je IP) */
    public const MAX_FAILURES_PER_MINUTE = 5;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{token: string, expires_at: string} */
    public function create(int $userId, string $sessionId): array
    {
        $token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->exec('DELETE FROM backup_unlocks WHERE expires_at < now()');
        $expires = $this->db->value(
            'INSERT INTO backup_unlocks (user_id, session_id, token_hash, expires_at)
             VALUES (?, ?, ?, now() + make_interval(secs => ?)) RETURNING expires_at',
            [$userId, $sessionId, Database::bytes(hash('sha256', $token, true)), self::TTL_SECONDS],
        );
        return ['token' => $token, 'expires_at' => (string) $expires];
    }

    /** Prüft das Token der Anfrage (gleicher Nutzer, gleiche Sitzung, nicht abgelaufen) und verlängert es. */
    public function isValid(int $userId, string $sessionId, string $token): bool
    {
        if (!preg_match('/^lbu_[A-Za-z0-9_-]{43}$/', $token)) {
            return false;
        }
        return $this->db->exec(
            'UPDATE backup_unlocks SET expires_at = now() + make_interval(secs => ?)
             WHERE token_hash = ? AND user_id = ? AND session_id = ? AND expires_at > now()',
            [self::TTL_SECONDS, Database::bytes(hash('sha256', $token, true)), $userId, $sessionId],
        ) > 0;
    }

    /** @throws ApiException 403 backup_locked */
    public function require(int $userId, string $sessionId, string $headerValue): void
    {
        if (!$this->isValid($userId, $sessionId, trim($headerValue))) {
            throw new ApiException(403, 'backup_locked', 'err.backups_locked_enter_the_backup_password_first');
        }
    }

    /** Alle Freischaltungen eines Nutzers beenden (z. B. nach Passwortwechsel). */
    public function revokeAll(int $userId): void
    {
        $this->db->exec('DELETE FROM backup_unlocks WHERE user_id = ?', [$userId]);
    }

    /** Zu viele Fehlversuche in der letzten Minute? (gezählt im audit_log) */
    public function tooManyFailures(int $userId): bool
    {
        return (int) $this->db->value(
            "SELECT count(*) FROM audit_log WHERE user_id = ? AND event = 'backup_unlock_failed' AND created_at > now() - interval '1 minute'",
            [$userId],
        ) >= self::MAX_FAILURES_PER_MINUTE;
    }
}
