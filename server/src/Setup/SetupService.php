<?php

declare(strict_types=1);

namespace Polder\Setup;

use Polder\Auth\LoginService;
use Polder\Auth\Passwords;
use Polder\Auth\SessionService;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Modules\Modules;
use Psr\Log\LoggerInterface;

/**
 * Einrichtung über die Weboberfläche (docs/API.md „Einrichtung“), genau einmal je Instanz.
 *
 * - Neue Instanz (kein Administrator): erstes Konto anlegen (aktiv, Administrator, Passwort) + Grundeinstellungen.
 * - Übernahme (es gibt schon Administratoren, z. B. nach einer Migration): einen vorhandenen Administrator
 *   wählen und mit seinem Passwort bestätigen – hat er noch keins (nur Google), setzt die Einrichtung es –
 *   und die Grundeinstellungen prüfen.
 *
 * Abgesichert durch den Einrichtungs-Key: „polder setup:key“ (install.sh ruft es am Ende auf) erzeugt einen
 * zufälligen Key (25 Zeichen in Fünfergruppen, 125 Bit) und speichert nur seinen SHA-256 in instance_settings.
 * Der Assistent fragt ihn ab (nie per URL). Fehlversuche sind je IP und insgesamt begrenzt. Ohne Key keine
 * Einrichtung. Nach Abschluss ist der Key gelöscht und setup_completed_at gesetzt: GET /setup 404, POST 409.
 *
 * Offen ist die Einrichtung, solange sie nicht abgeschlossen ist UND (es keinen Administrator gibt ODER ein
 * Key erzeugt wurde) – eine laufende Instanz mit Administratoren zeigt den Assistenten also erst, wenn auf dem
 * Server ausdrücklich ein Key erzeugt wurde.
 */
final class SetupService
{
    public const COMPLETED_AT = 'setup_completed_at';
    /** Zeichenvorrat des Keys (Crockford-Base32: ohne I, L, O, U – gut abzutippen). */
    public const KEY_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const KEY_GROUPS = 5;
    public const KEY_GROUP_LEN = 5;
    public const MAX_FAILURES_PER_IP = 10;
    public const MAX_FAILURES_TOTAL = 100;
    /** Erster Schlüssel der Advisory-Lock während der Einrichtung („SETU“). */
    private const LOCK_KEY = 1397052501;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly SessionService $sessions,
        private readonly LoginService $login,
        private readonly InstanceSettings $settings,
        private readonly LoggerInterface $log,
        private readonly Modules $modules,
    ) {
    }

    public function completed(): bool
    {
        return $this->settings->get(self::COMPLETED_AT) !== null;
    }

    public function hasAdmin(): bool
    {
        return $this->db->value('SELECT 1 FROM users WHERE is_admin LIMIT 1') !== null;
    }

    /** Ist ein Einrichtungs-Key hinterlegt? */
    public function keyConfigured(): bool
    {
        return $this->settings->get(InstanceSettings::SETUP_KEY_HASH) !== null;
    }

    /** Einrichtung offen (Assistent anzeigen)? */
    public function required(): bool
    {
        return !$this->completed() && (!$this->hasAdmin() || $this->keyConfigured());
    }

    /** new = erstes Konto anlegen, adopt = vorhandenen Administrator übernehmen. */
    public function mode(): string
    {
        return $this->hasAdmin() ? 'adopt' : 'new';
    }

    /** Neuen Key erzeugen (ersetzt einen alten); nur solange die Einrichtung nicht abgeschlossen ist. */
    public function newKey(): string
    {
        if ($this->completed()) {
            throw new \RuntimeException('Die Einrichtung ist bereits abgeschlossen.');
        }
        $groups = [];
        for ($g = 0; $g < self::KEY_GROUPS; $g++) {
            $s = '';
            for ($i = 0; $i < self::KEY_GROUP_LEN; $i++) {
                $s .= self::KEY_ALPHABET[random_int(0, 31)];
            }
            $groups[] = $s;
        }
        $key = implode('-', $groups);
        $this->settings->set(InstanceSettings::SETUP_KEY_HASH, hash('sha256', self::normalizeKey($key)));
        return $key;
    }

    /** Eingabe vereinheitlichen: Großbuchstaben, ohne Leerzeichen/Bindestriche, O→0, I/L→1. */
    public static function normalizeKey(string $key): string
    {
        return strtr(preg_replace('/[\s-]+/', '', strtoupper($key)) ?? '', ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /** Key prüfen (mit Begrenzung der Fehlversuche); wirft 403/429. */
    public function checkKey(string $setupKey, ?string $ip): void
    {
        if ($this->completed()) {
            throw new ApiException(409, 'setup_completed', 'err.setup_has_already_been_completed');
        }
        $expected = $this->settings->get(InstanceSettings::SETUP_KEY_HASH);
        if ($expected === null) {
            throw new ApiException(403, 'setup_key_missing', 'err.no_setup_key_stored_generate_one_on_the_server_s');
        }
        $ipValid = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $f = $this->db->one(
            "SELECT count(*) AS total, count(*) FILTER (WHERE ip = ?::inet) AS by_ip FROM audit_log
             WHERE event = 'setup_key_invalid' AND created_at > now() - interval '15 minutes'",
            [$ipValid],
        );
        if ((int) ($f['by_ip'] ?? 0) >= self::MAX_FAILURES_PER_IP || (int) ($f['total'] ?? 0) >= self::MAX_FAILURES_TOTAL) {
            throw new ApiException(429, 'rate_limited', 'err.too_many_attempts_please_try_again_in_15_minutes', [], ['Retry-After' => '900']);
        }
        if (!hash_equals($expected, hash('sha256', self::normalizeKey($setupKey)))) {
            $this->login->audit(null, null, 'setup_key_invalid', [], $ip);
            throw new ApiException(403, 'setup_key_invalid', 'err.setup_key_invalid');
        }
    }

    /**
     * Was der Assistent nach gültigem Key zeigt: Modus, vorhandene Administratoren (nur bei Übernahme) und die
     * Grundeinstellungen mit den aktuellen Werten.
     *
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        $admins = [];
        foreach ($this->db->all("SELECT id, email, display_name, status, password_hash IS NOT NULL AS has_password, google_sub IS NOT NULL AS has_google
                                 FROM users WHERE is_admin ORDER BY (status = 'active') DESC, id") as $r) {
            $admins[] = ['id' => (int) $r['id'], 'email' => (string) $r['email'], 'displayName' => $r['display_name'],
                'status' => (string) $r['status'], 'hasPassword' => (bool) $r['has_password'], 'hasGoogle' => (bool) $r['has_google']];
        }
        return [
            'mode' => $this->mode(),
            'admins' => $admins,
            'settings' => [
                'instanceName' => $this->settings->instanceName(),
                'publicUrl' => $this->config->get('PUBLIC_URL'),
                'registrationMode' => $this->login->registrationMode(),
            ],
            // Module: bisherige bzw. vorgeschlagene Auswahl (Übernahme: die mit Daten), hasData je Modul
            'modules' => [
                'catalog' => $this->modules->describe()['modules'],
                'suggested' => $this->modules->suggested(),
            ],
            'passwordMinLength' => Passwords::MIN_LENGTH,
        ];
    }

    /**
     * Einrichtung abschließen. $account: neu {name, email, password} bzw. Übernahme {adminId, password}.
     *
     * @param array{name?: string, email?: string, password: string, adminId?: int} $account
     * @param array{instanceName: string, publicUrl: ?string, registrationMode: ?string, modules?: ?string} $basics
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    public function complete(string $setupKey, array $account, array $basics, ?string $deviceName, ?string $ip, ?string $installationId): array
    {
        $this->checkKey($setupKey, $ip);
        $userId = $this->db->transaction(function (Database $db) use ($account, $basics): int {
            $db->exec('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);
            if ($db->value('SELECT 1 FROM instance_settings WHERE key = ?', [self::COMPLETED_AT]) !== null) {
                throw new ApiException(409, 'setup_completed', 'err.setup_has_already_been_completed');
            }
            $hasAdmin = $db->value('SELECT 1 FROM users WHERE is_admin LIMIT 1') !== null;
            if (!$hasAdmin) {
                if (!isset($account['email'], $account['name'])) {
                    throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['email' => 'err.required_new_administrator_account']]);
                }
                if ($db->value('SELECT 1 FROM users WHERE lower(email) = lower(?) AND password_hash IS NOT NULL', [$account['email']]) !== null) {
                    throw new ApiException(409, 'email_taken', 'err.an_account_already_exists_for_this_email_address');
                }
                $id = (int) $db->value(
                    "INSERT INTO users (email, display_name, status, is_admin, password_hash, password_changed_at)
                     VALUES (?, ?, 'active', true, ?, now()) RETURNING id",
                    [$account['email'], $account['name'], Passwords::hash($account['password'])],
                );
            } else {
                $adminId = $account['adminId'] ?? null;
                if ($adminId === null) {
                    throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['adminId' => 'err.choose_an_existing_administrator']]);
                }
                $u = $db->one('SELECT id, password_hash FROM users WHERE id = ? AND is_admin FOR UPDATE', [$adminId]);
                if ($u === null) {
                    throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['adminId' => 'err.no_administrator_with_this_id']]);
                }
                $id = (int) $u['id'];
                if ($u['password_hash'] !== null) {
                    // Vorhandenes Passwort bestätigen
                    if (!Passwords::verify($account['password'], (string) $u['password_hash'])) {
                        throw new ApiException(401, 'invalid_credentials', 'err.administrator_password_wrong');
                    }
                } else {
                    // Bisher nur Google: Die Einrichtung (mit Key = Zugriff auf den Server) setzt das erste Passwort
                    $db->exec('UPDATE users SET password_hash = ?, password_changed_at = now() WHERE id = ?', [Passwords::hash($account['password']), $id]);
                }
                // Übernommener Administrator wird (wieder) aktiv
                $db->exec("UPDATE users SET status = 'active' WHERE id = ?", [$id]);
            }
            $this->settings->setIn($db, InstanceSettings::INSTANCE_NAME, $basics['instanceName'], $id);
            if ($basics['publicUrl'] !== null) {
                $this->settings->setIn($db, 'PUBLIC_URL', $basics['publicUrl'], $id);
            }
            if ($basics['registrationMode'] !== null) {
                $this->settings->setIn($db, 'REGISTRATION_MODE', $basics['registrationMode'], $id);
            }
            if (($basics['modules'] ?? null) !== null) {
                $this->settings->setIn($db, Modules::SETTING, $basics['modules'], $id);
            }
            $db->exec('DELETE FROM instance_settings WHERE key = ?', [InstanceSettings::SETUP_KEY_HASH]);
            $this->settings->setIn($db, self::COMPLETED_AT, gmdate('Y-m-d\TH:i:s\Z'), $id);
            return $id;
        });
        $this->login->audit($userId, null, 'setup_completed', ['mode' => isset($account['adminId']) ? 'adopt' : 'new'], $ip);
        $this->log->notice('Einrichtung abgeschlossen', ['user' => $userId]);
        $session = $this->sessions->create($userId, $deviceName, null, null, $installationId);
        $this->login->audit($userId, $session['id'], 'login', ['device' => $deviceName, 'method' => 'setup'], $ip);
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$userId]) ?? [];
        return ['token' => $session['token'], 'expires_at' => $session['expires_at'], 'user' => $user];
    }
}
