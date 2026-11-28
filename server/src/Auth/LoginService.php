<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\I18n\Translator;
use Polder\Auth\Ldap\LdapAccounts;
use Polder\Auth\Ldap\LdapAuthenticator;
use Polder\Auth\Ldap\LdapException;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Anmeldung mit Google: Konto über die stabile „sub“ finden bzw. als „pending“ anlegen,
 * bei aktivem Konto ein Sitzungs-Token ausstellen.
 */
final class LoginService
{
    public function __construct(
        private readonly Database $db,
        private readonly GoogleTokenVerifier $verifier,
        private readonly SessionService $sessions,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly Config $config,
        private readonly LdapAuthenticator $ldap,
        private readonly LdapAccounts $ldapAccounts,
    ) {
    }

    /** approval (Standard): neue Konten warten auf Freischaltung, open: sofort aktiv, closed: keine neuen Konten. */
    public function registrationMode(): string
    {
        $m = $this->config->get('REGISTRATION_MODE', 'approval') ?? 'approval';
        return in_array($m, ['approval', 'open', 'closed'], true) ? $m : 'approval';
    }

    /**
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    public function login(
        string $idToken,
        ?string $deviceName,
        ?string $deviceModel,
        ?string $appVersion,
        ?string $ip,
        ?string $installationId = null,
    ): array
    {
        try {
            $identity = $this->verifier->verify($idToken);
        } catch (InvalidGoogleTokenException $e) {
            $this->log->notice('Google-Token abgelehnt', ['reason' => $e->getMessage()]);
            throw new ApiException(401, 'invalid_google_token', 'err.google_sign_in_invalid');
        }

        $mode = $this->registrationMode();
        if ($mode === 'closed' && $this->db->value('SELECT 1 FROM users WHERE google_sub = ?', [$identity->sub]) === null) {
            throw new ApiException(403, 'registration_closed', 'err.only_an_administrator_can_create_new_accounts');
        }
        $user = $this->db->one(
            'INSERT INTO users (google_sub, email, display_name, avatar_url, status)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (google_sub) DO UPDATE
                SET email = EXCLUDED.email,
                    display_name = coalesce(EXCLUDED.display_name, users.display_name),
                    avatar_url = EXCLUDED.avatar_url
             RETURNING *, (xmax = 0) AS inserted',
            [$identity->sub, $identity->email, $identity->name, $identity->picture, $mode === 'open' ? 'active' : 'pending'],
        );
        if ($user === null) {
            throw new \RuntimeException('Konto konnte nicht gespeichert werden');
        }
        $userId = (int) $user['id'];

        if ($user['inserted'] === true) {
            $this->audit($userId, null, 'account_created', [], $ip);
            $this->log->info('Neues Konto angelegt (wartet)', ['user' => $userId]);
        }
        if ($user['status'] === 'pending') {
            // Pro Nutzer höchstens einmal am Tag erinnern; keine E-Mail-Adresse im Push-Text
            $this->notifier->send(Notifier::INFO, Translator::m('notify.account_pending.title'), Translator::m('notify.account_pending.body'), 'account-pending:' . $userId, 86400);
            throw new ApiException(403, 'account_pending', 'err.account_is_waiting_for_approval');
        }
        if ($user['status'] !== 'active') {
            $this->audit($userId, null, 'login_blocked', [], $ip);
            throw new ApiException(403, 'account_blocked', 'err.account_blocked');
        }

        $session = $this->sessions->create($userId, $deviceName, $deviceModel, $appVersion, $installationId);
        $this->db->exec('UPDATE users SET last_login_at = now() WHERE id = ?', [$userId]);
        $this->audit($userId, $session['id'], 'login', ['device' => $deviceName], $ip);
        $this->log->info('Anmeldung', ['user' => $userId, 'session' => $session['id']]);
        return ['token' => $session['token'], 'expires_at' => $session['expires_at'], 'user' => $user];
    }

    /** Fehlversuche je E-Mail-Adresse bzw. IP in 15 Minuten, ab denen 429 kommt. */
    public const MAX_FAILURES_PER_EMAIL = 10;
    public const MAX_FAILURES_PER_IP = 30;

    /**
     * Anmeldung eines lokalen Kontos mit E-Mail und Passwort (docs/API.md „POST /auth/password“).
     * Unbekannte Adresse und falsches Passwort sind von außen nicht zu unterscheiden (401 invalid_credentials).
     *
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    public function loginWithPassword(
        string $email,
        string $password,
        ?string $deviceName,
        ?string $deviceModel,
        ?string $appVersion,
        ?string $ip,
        ?string $installationId = null,
    ): array {
        $identifier = trim($email);
        $email = mb_strtolower($identifier);
        $emailKey = hash('sha256', $email);
        $ipValid = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $failures = $this->db->one(
            "SELECT count(*) FILTER (WHERE details->>'email' = ?) AS by_email,
                    count(*) FILTER (WHERE ip = ?::inet) AS by_ip
             FROM audit_log WHERE event = 'password_login_failed' AND created_at > now() - interval '15 minutes'",
            [$emailKey, $ipValid],
        );
        if ((int) ($failures['by_email'] ?? 0) >= self::MAX_FAILURES_PER_EMAIL || (int) ($failures['by_ip'] ?? 0) >= self::MAX_FAILURES_PER_IP) {
            throw new ApiException(429, 'rate_limited', 'err.too_many_sign_in_attempts_please_try_again_later', [], ['Retry-After' => '900']);
        }

        $ldap = $this->ldap->settings();
        $user = $this->db->one('SELECT * FROM users WHERE lower(email) = ? AND password_hash IS NOT NULL', [$email]);
        $hash = $user === null ? null : (string) $user['password_hash'];
        $passwordOk = Passwords::verify($password, $hash) && $user !== null;
        // Option „lokale Anmeldung für LDAP-Konten sperren“: das Passwort in Polder gilt dann nicht
        if ($passwordOk && $ldap->blockLocal && ($user['auth_source'] ?? 'local') === 'ldap') {
            $passwordOk = false;
        }
        if (!$passwordOk) {
            if ($ldap->enabled && LdapAuthenticator::plausibleUsername($identifier)) {
                return $this->loginWithLdap($identifier, $password, $emailKey, $deviceName, $deviceModel, $appVersion, $ip, $installationId);
            }
            $this->audit($user === null ? null : (int) $user['id'], null, 'password_login_failed', ['email' => $emailKey], $ip);
            throw new ApiException(401, 'invalid_credentials', 'err.wrong_email_address_or_password');
        }
        $userId = (int) $user['id'];
        $this->assertActive($user, $ip);
        if (Passwords::needsRehash((string) $hash)) {
            $this->db->exec('UPDATE users SET password_hash = ? WHERE id = ?', [Passwords::hash($password), $userId]);
        }
        return $this->startSession($user, 'password', $deviceName, $deviceModel, $appVersion, $ip, $installationId);
    }

    /**
     * Anmeldung gegen den Verzeichnisdienst (LDAP): Konto per stabiler Kennung finden bzw. nach Einstellung anlegen,
     * Gruppen/Rolle/Organisationen angleichen. Falsches Passwort und unbekannter Nutzer sehen gleich aus (401).
     * Ist der Verzeichnisdienst nicht erreichbar: 503 ldap_unavailable (kein Fehlversuch).
     *
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    private function loginWithLdap(string $identifier, string $password, string $emailKey, ?string $deviceName, ?string $deviceModel, ?string $appVersion, ?string $ip, ?string $installationId): array
    {
        try {
            $identity = $this->ldap->authenticate($identifier, $password);
        } catch (LdapException $e) {
            // Meldung ohne Zugangsdaten (siehe LdapAuthenticator); das Passwort der Person kommt darin nie vor
            $this->log->warning('LDAP-Anmeldung nicht möglich', ['reason' => $e->getMessage()]);
            throw new ApiException(503, 'ldap_unavailable', 'err.the_sign_in_service_ldap_is_currently_unreachabl', [], ['Retry-After' => '30']);
        }
        if ($identity === null) {
            $this->audit(null, null, 'password_login_failed', ['email' => $emailKey], $ip);
            throw new ApiException(401, 'invalid_credentials', 'err.wrong_email_address_or_password');
        }
        $settings = $this->ldap->settings();
        $user = $this->ldapAccounts->resolve($identity, $settings, $ip);
        $this->assertActive($user, $ip);
        $user = $this->ldapAccounts->sync($user, $identity, $settings, $ip);
        return $this->startSession($user, 'ldap', $deviceName, $deviceModel, $appVersion, $ip, $installationId);
    }

    /** @param array<string, mixed> $user */
    private function assertActive(array $user, ?string $ip): void
    {
        if ($user['status'] === 'pending') {
            throw new ApiException(403, 'account_pending', 'err.account_is_waiting_for_approval');
        }
        if ($user['status'] !== 'active') {
            $this->audit((int) $user['id'], null, 'login_blocked', [], $ip);
            throw new ApiException(403, 'account_blocked', 'err.account_blocked');
        }
    }

    /**
     * @param array<string, mixed> $user
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    private function startSession(array $user, string $method, ?string $deviceName, ?string $deviceModel, ?string $appVersion, ?string $ip, ?string $installationId): array
    {
        $userId = (int) $user['id'];
        $session = $this->sessions->create($userId, $deviceName, $deviceModel, $appVersion, $installationId);
        $this->db->exec('UPDATE users SET last_login_at = now() WHERE id = ?', [$userId]);
        $this->audit($userId, $session['id'], 'login', ['device' => $deviceName, 'method' => $method], $ip);
        $this->log->info('Anmeldung (' . $method . ')', ['user' => $userId, 'session' => $session['id']]);
        return ['token' => $session['token'], 'expires_at' => $session['expires_at'], 'user' => $user];
    }

    /**
     * Selbstregistrierung mit E-Mail und Passwort (POST /auth/register). approval: Konto wartet (403
     * account_pending, Administratoren werden benachrichtigt), open: sofort aktiv mit Sitzung, closed: 403.
     *
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    public function register(string $email, ?string $name, string $password, ?string $deviceName, ?string $deviceModel, ?string $appVersion, ?string $ip, ?string $installationId): array
    {
        $mode = $this->registrationMode();
        if ($mode === 'closed') {
            throw new ApiException(403, 'registration_closed', 'err.only_an_administrator_can_create_new_accounts');
        }
        $email = trim($email);
        $id = $this->db->transaction(function (Database $db) use ($email, $name, $password, $mode): int {
            if ($db->value('SELECT 1 FROM users WHERE lower(email) = lower(?) AND password_hash IS NOT NULL', [$email]) !== null) {
                throw new ApiException(409, 'email_taken', 'err.an_account_already_exists_for_this_email_address');
            }
            return (int) $db->value(
                'INSERT INTO users (email, display_name, status, password_hash, password_changed_at) VALUES (?, ?, ?, ?, now()) RETURNING id',
                [$email, $name, $mode === 'open' ? 'active' : 'pending', Passwords::hash($password)],
            );
        });
        $this->audit($id, null, 'account_created', ['method' => 'password'], $ip);
        if ($mode !== 'open') {
            $this->notifier->send(Notifier::INFO, Translator::m('notify.account_pending.title'), Translator::m('notify.account_pending.body'), 'account-pending:' . $id, 86400);
            throw new ApiException(403, 'account_pending', 'err.account_is_waiting_for_approval');
        }
        return $this->loginWithPassword($email, $password, $deviceName, $deviceModel, $appVersion, $ip, $installationId);
    }

    /** @param array<string, mixed> $details */
    public function audit(?int $userId, ?string $sessionId, string $event, array $details, ?string $ip): void
    {
        $ip = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $this->db->exec(
            'INSERT INTO audit_log (user_id, session_id, event, details, ip) VALUES (?, ?, ?, ?::jsonb, ?::inet)',
            [$userId, $sessionId, $event, $details === [] ? new \stdClass() : $details, $ip],
        );
    }
}
