<?php

declare(strict_types=1);

namespace Polder\Auth;

use Polder\I18n\Translator;

/**
 * Passwörter lokaler Konten: Argon2id (falls PHP es kann, sonst bcrypt), Mindestlänge, Prüfung mit
 * konstanter Laufzeit auch für unbekannte Konten.
 */
final class Passwords
{
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 1024;

    /** Fehlermeldung für ein ungeeignetes Passwort, sonst null. */
    public static function problem(string $password): ?string
    {
        $len = mb_strlen($password);
        if ($len < self::MIN_LENGTH) {
            return Translator::m('err.min_characters', ['min' => self::MIN_LENGTH]);
        }
        if (strlen($password) > self::MAX_LENGTH) {
            return Translator::m('err.max_bytes', ['max' => self::MAX_LENGTH]);
        }
        if (preg_match('/\p{Cc}/u', $password) === 1 || !mb_check_encoding($password, 'UTF-8')) {
            return 'err.no_control_characters';
        }
        return null;
    }

    public static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    /** Prüft ein Passwort; ohne Hash (unbekanntes Konto) gegen einen Platzhalter, damit die Laufzeit gleich bleibt. */
    public static function verify(string $password, ?string $hash): bool
    {
        static $dummy = null;
        if ($hash === null || $hash === '') {
            $dummy ??= self::hash(bin2hex(random_bytes(16)));
            password_verify($password, $dummy);
            return false;
        }
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }
}
