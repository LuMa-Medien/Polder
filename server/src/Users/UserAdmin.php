<?php

declare(strict_types=1);

namespace Polder\Users;

use Polder\Auth\Passwords;
use Polder\Db\Database;
use Polder\Http\ApiException;

/**
 * Kontenverwaltung für Administratoren (Weboberfläche: docs/API.md „Verwaltung: Konten“, CLI user:*).
 * Status: pending (wartet auf Freischaltung), active, blocked (gesperrt). Jede Änderung steht im audit_log
 * (wer, was – ohne Passwörter).
 *
 * Schutzregeln: Es bleibt immer mindestens ein aktiver Administrator; man kann sich nicht selbst sperren oder
 * das eigene Administrator-Recht entziehen. Feinere Rechte/Organisationen folgen später (das Feld is_admin
 * bleibt dann die Rolle „Instanz-Administrator“).
 */
final class UserAdmin
{
    public const STATUSES = ['pending', 'active', 'blocked'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $status = null): array
    {
        return $this->db->all(
            'SELECT u.id, u.role_id, u.email, u.display_name, u.status, u.is_admin, u.created_at, u.activated_at, u.last_login_at,
                    u.google_sub IS NOT NULL AS has_google, u.password_hash IS NOT NULL AS has_password,
                    u.auth_source, u.ldap_login, u.ldap_id IS NOT NULL AS ldap_linked
             FROM users u' . ($status !== null ? ' WHERE u.status = ?' : '') . '
             ORDER BY (u.status = \'pending\') DESC, lower(u.email), u.id',
            $status !== null ? [$status] : [],
        );
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        foreach ($this->db->all(
            'SELECT u.id, u.role_id, u.email, u.display_name, u.status, u.is_admin, u.created_at, u.activated_at, u.last_login_at,
                    u.google_sub IS NOT NULL AS has_google, u.password_hash IS NOT NULL AS has_password,
                    u.auth_source, u.ldap_login, u.ldap_id IS NOT NULL AS ldap_linked
             FROM users u WHERE u.id = ?',
            [$id],
        ) as $r) {
            return $r;
        }
        return null;
    }

    /** Neues lokales Konto (Passwort) anlegen. */
    public function create(string $email, ?string $name, string $password, string $status, bool $admin, ?int $byUser): int
    {
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['email' => 'err.valid_email_address_expected']]);
        }
        if (($p = Passwords::problem($password)) !== null) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['password' => $p]]);
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['status' => 'err.pending_active_or_blocked']]);
        }
        return $this->db->transaction(function (Database $db) use ($email, $name, $password, $status, $admin, $byUser): int {
            if ($db->value('SELECT 1 FROM users WHERE lower(email) = lower(?) AND password_hash IS NOT NULL', [$email]) !== null) {
                throw new ApiException(409, 'email_taken', 'err.an_account_with_a_password_already_exists_for_th');
            }
            $id = (int) $db->value(
                'INSERT INTO users (email, display_name, status, is_admin, password_hash, password_changed_at, role_id)
                 VALUES (?, ?, ?, ?, ?, now(), (SELECT id FROM roles WHERE key = ?)) RETURNING id',
                [$email, $name !== null && trim($name) !== '' ? trim($name) : null, $status, $admin, Passwords::hash($password), $admin ? 'administrator' : 'standard'],
            );
            $this->audit($db, $byUser, $id, 'account_created_by_admin', ['status' => $status, 'admin' => $admin]);
            return $id;
        });
    }

    /**
     * LDAP-Konto vorbereiten: wird bei der ersten Anmeldung des Verzeichnis-Nutzers mit diesem Anmeldenamen mit
     * dessen stabiler Kennung verknüpft. Kein Passwort in Polder.
     */
    public function createLdap(string $email, ?string $name, string $ldapLogin, string $status, ?int $byUser): int
    {
        $email = trim($email);
        $ldapLogin = trim($ldapLogin);
        $fields = [];
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $fields['email'] = 'err.valid_email_address_expected';
        }
        if (!\Polder\Auth\Ldap\LdapAuthenticator::plausibleUsername($ldapLogin)) {
            $fields['ldapLogin'] = 'err.directory_login_name_expected';
        }
        if (!in_array($status, self::STATUSES, true)) {
            $fields['status'] = 'err.pending_active_or_blocked';
        }
        if ($fields !== []) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => $fields]);
        }
        return $this->db->transaction(function (Database $db) use ($email, $name, $ldapLogin, $status, $byUser): int {
            if ($db->value('SELECT 1 FROM users WHERE lower(email) = lower(?)', [$email]) !== null) {
                throw new ApiException(409, 'email_taken', 'err.an_account_already_exists_for_this_email_address');
            }
            if ($db->value('SELECT 1 FROM users WHERE lower(ldap_login) = lower(?)', [$ldapLogin]) !== null) {
                throw new ApiException(409, 'ldap_login_taken', 'err.this_ldap_login_name_is_already_assigned_to_an_a');
            }
            $id = (int) $db->value(
                "INSERT INTO users (email, display_name, status, auth_source, ldap_login, role_id)
                 VALUES (?, ?, ?, 'ldap', ?, (SELECT id FROM roles WHERE key = 'standard')) RETURNING id",
                [$email, $name !== null && trim($name) !== '' ? trim($name) : null, $status, $ldapLogin],
            );
            $this->audit($db, $byUser, $id, 'account_created_by_admin', ['status' => $status, 'source' => 'ldap']);
            return $id;
        });
    }

    /**
     * Status, Administrator-Recht oder Anzeigename ändern (null = unverändert).
     *
     * @return array<string, mixed> neuer Stand
     */
    public function update(int $id, ?string $status, ?bool $admin, ?string $displayName, ?int $byUser): array
    {
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['status' => 'err.pending_active_or_blocked']]);
        }
        $this->db->transaction(function (Database $db) use ($id, $status, $admin, $displayName, $byUser): void {
            // Reihenfolge der Sperren: alle Admin-Änderungen nacheinander (Schutz „letzter Administrator“)
            $db->exec('SELECT pg_advisory_xact_lock(1431323469)');
            $u = $db->one('SELECT id, status, is_admin, display_name FROM users WHERE id = ? FOR UPDATE', [$id]);
            if ($u === null) {
                throw ApiException::notFound('err.account_not_found');
            }
            if ($byUser === $id && (($status !== null && $status !== 'active') || $admin === false)) {
                throw new ApiException(409, 'self_change_forbidden', 'err.you_cannot_block_or_demote_your_own_account');
            }
            $newStatus = $status ?? (string) $u['status'];
            $newAdmin = $admin ?? (bool) $u['is_admin'];
            if ((bool) $u['is_admin'] && $u['status'] === 'active' && (!$newAdmin || $newStatus !== 'active')) {
                $others = (int) $db->value("SELECT count(*) FROM users WHERE is_admin AND status = 'active' AND id <> ?", [$id]);
                if ($others === 0) {
                    throw new ApiException(409, 'last_admin', 'err.at_least_one_active_administrator_must_remain');
                }
            }
            $changes = [];
            if ($newStatus !== $u['status']) {
                $changes['status'] = [$u['status'], $newStatus];
            }
            if ($newAdmin !== (bool) $u['is_admin']) {
                $changes['admin'] = [(bool) $u['is_admin'], $newAdmin];
            }
            $name = $displayName === null ? $u['display_name'] : (trim($displayName) === '' ? null : trim($displayName));
            if ($name !== $u['display_name']) {
                $changes['displayName'] = true;
            }
            if ($changes === []) {
                return;
            }
            $db->exec('UPDATE users SET status = ?, is_admin = ?, display_name = ? WHERE id = ?', [$newStatus, $newAdmin, $name, $id]);
            if ($newAdmin !== (bool) $u['is_admin']) {
                // Die mitgelieferten Rollen folgen dem Administrator-Recht (eine eigene Rolle bleibt)
                $db->exec(
                    "UPDATE users SET role_id = (SELECT id FROM roles WHERE key = ?)
                     WHERE id = ? AND (role_id IS NULL OR role_id IN (SELECT id FROM roles WHERE key IN ('standard', 'administrator')))",
                    [$newAdmin ? 'administrator' : 'standard', $id],
                );
            }
            if ($newStatus === 'blocked') {
                // Gesperrt: alle Sitzungen (auch Agent-Geräte) sofort ungültig
                $db->exec('UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE user_id = ? AND revoked_at IS NULL', [$id]);
            }
            $this->audit($db, $byUser, $id, 'account_changed', $changes);
        });
        return $this->get($id) ?? [];
    }

    /** Passwort setzen (Admin bzw. CLI); beendet alle Sitzungen des Kontos. */
    public function setPassword(int $id, string $password, ?int $byUser): void
    {
        if (($p = Passwords::problem($password)) !== null) {
            throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['password' => $p]]);
        }
        $this->db->transaction(function (Database $db) use ($id, $password, $byUser): void {
            if ($db->exec('UPDATE users SET password_hash = ?, password_changed_at = now() WHERE id = ?', [Passwords::hash($password), $id]) === 0) {
                throw ApiException::notFound('err.account_not_found');
            }
            if ($byUser !== $id) {
                $db->exec('UPDATE sessions SET revoked_at = now(), fcm_token = NULL WHERE user_id = ? AND revoked_at IS NULL', [$id]);
            }
            $this->audit($db, $byUser, $id, 'password_set', []);
        });
    }

    /** @param array<string, mixed> $details */
    private function audit(Database $db, ?int $byUser, int $target, string $event, array $details): void
    {
        $db->exec(
            'INSERT INTO audit_log (user_id, event, details) VALUES (?, ?, ?::jsonb)',
            [$byUser, $event, ['target' => $target] + $details],
        );
    }

    /**
     * @param array<string, mixed> $r Zeile aus list()/get()
     * @return array<string, mixed>
     */
    public static function present(array $r): array
    {
        $t = static fn (mixed $v): ?string => $v === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $v));
        return [
            'id' => (int) $r['id'],
            'email' => (string) $r['email'],
            'displayName' => $r['display_name'] ?? null,
            'status' => (string) $r['status'],
            'isAdmin' => (bool) $r['is_admin'],
            'roleId' => isset($r['role_id']) ? (int) $r['role_id'] : null,
            'source' => (string) ($r['auth_source'] ?? 'local'),
            'login' => ['google' => (bool) $r['has_google'], 'password' => (bool) $r['has_password'], 'ldap' => ($r['auth_source'] ?? 'local') === 'ldap'],
            'ldapLogin' => ($r['auth_source'] ?? 'local') === 'ldap' ? ($r['ldap_login'] ?? null) : null,
            'ldapLinked' => ($r['auth_source'] ?? 'local') === 'ldap' ? (bool) ($r['ldap_linked'] ?? false) : null,
            'createdAt' => $t($r['created_at']),
            'activatedAt' => $t($r['activated_at']),
            'lastLoginAt' => $t($r['last_login_at']),
        ];
    }
}
