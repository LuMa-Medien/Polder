<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;
use Polder\Http\Time;

/**
 * Manuell eingegebene Zugangsdaten für Datenbank-Instanzen eines Geräts (docs/API.md „Datenbanken“).
 *
 * Verschlüsselt wie das Backup-Passwort (BackupSecrets): je Eintrag ein zufälliger Datenschlüssel (DEK), mit dem
 * Hauptschlüssel verschlüsselt (KeyRing::wrap, AD = „LDC1“ ‖ Geräte-ID ‖ KEK-Version); das Passwort selbst ist mit
 * dem DEK verschlüsselt (XChaCha20-Poly1305, AD = „LDC1“ ‖ Geräte-ID ‖ Instanz ‖ Benutzer) – ein Eintrag lässt sich
 * so weder einem anderen Gerät noch einer anderen Instanz oder einem anderen Benutzer unterschieben.
 *
 *   sealed = verschl. DEK (72) ‖ Nonce (24) ‖ Chiffrat (Passwort + 16 Byte Tag)
 *
 * Ein Schlüsselwechsel (key:rotate) verschlüsselt nur den DEK neu (rotate()). Das Passwort verlässt den Server nur
 * über /agent/config an das eigene Gerät (nie an Nutzer-Endpunkte).
 */
final class DbCredentials
{
    public const MAX_USER_LENGTH = 255;
    public const MAX_PASSWORD_LENGTH = 1024;
    private const MAGIC = 'LDC1';
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    public function __construct(private readonly Database $db, private readonly KeyRing $keys)
    {
    }

    /** Benutzername prüfen: 1…255 Zeichen, gültiges UTF-8, ohne Steuerzeichen. Fehlertext oder null. */
    public static function validateUser(string $user): ?string
    {
        if ($user === '' || !mb_check_encoding($user, 'UTF-8') || mb_strlen($user) > self::MAX_USER_LENGTH || preg_match('/\p{Cc}/u', $user)) {
            return '1…' . self::MAX_USER_LENGTH . ' Zeichen ohne Steuerzeichen';
        }
        return null;
    }

    /** Passwort prüfen: 1…1024 Zeichen, gültiges UTF-8, ohne Steuerzeichen. Fehlertext oder null. */
    public static function validatePassword(string $password): ?string
    {
        if ($password === '' || !mb_check_encoding($password, 'UTF-8') || mb_strlen($password) > self::MAX_PASSWORD_LENGTH || preg_match('/\p{Cc}/u', $password)) {
            return '1…' . self::MAX_PASSWORD_LENGTH . ' Zeichen ohne Steuerzeichen';
        }
        return null;
    }

    /** Zugangsdaten einer Instanz speichern (ersetzt vorhandene). */
    public function put(string $deviceId, string $instance, string $user, string $password): void
    {
        $version = $this->keys->currentVersion();
        $this->db->exec(
            'INSERT INTO device_db_credentials (device_id, instance, user_name, sealed, kek_version) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (device_id, instance) DO UPDATE SET user_name = EXCLUDED.user_name, sealed = EXCLUDED.sealed,
                 kek_version = EXCLUDED.kek_version, updated_at = now()',
            [$deviceId, $instance, $user, Database::bytes($this->seal($deviceId, $instance, $user, $password, $version)), $version],
        );
    }

    /** Zugangsdaten einer Instanz entfernen; false = es gab keine. */
    public function delete(string $deviceId, string $instance): bool
    {
        return $this->db->exec('DELETE FROM device_db_credentials WHERE device_id = ? AND instance = ?', [$deviceId, $instance]) > 0;
    }

    /**
     * Instanzen mit gespeicherten Zugangsdaten (ohne Passwort) – für die Anzeige im Web.
     *
     * @return list<array{instance: string, user: string, updatedAt: string}>
     */
    public function listInstances(string $deviceId): array
    {
        $rows = $this->db->all('SELECT instance, user_name, updated_at FROM device_db_credentials WHERE device_id = ? ORDER BY instance', [$deviceId]);
        return array_map(fn (array $r): array => [
            'instance' => (string) $r['instance'],
            'user' => (string) $r['user_name'],
            'updatedAt' => (string) Time::iso($r['updated_at']),
        ], $rows);
    }

    /**
     * Alle Zugangsdaten des Geräts entschlüsselt (nur für /agent/config des Geräts selbst).
     * Nicht entschlüsselbare Einträge (Hauptschlüssel fehlt) werden ausgelassen.
     *
     * @return list<array{instance: string, user: string, password: string}>
     */
    public function forAgent(string $deviceId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT instance, user_name, sealed, kek_version FROM device_db_credentials WHERE device_id = ? ORDER BY instance', [$deviceId]) as $r) {
            try {
                $password = $this->open($deviceId, (string) $r['instance'], (string) $r['user_name'], (string) $r['sealed'], (int) $r['kek_version']);
            } catch (\Throwable) {
                continue;
            }
            $out[] = ['instance' => (string) $r['instance'], 'user' => (string) $r['user_name'], 'password' => $password];
        }
        return $out;
    }

    /**
     * Schlüsselwechsel: Datenschlüssel aller Einträge mit KEK-Version $to neu verschlüsseln. Idempotent;
     * liefert die Anzahl umgeschlüsselter Einträge.
     */
    public function rotate(int $to): int
    {
        $n = 0;
        foreach ($this->db->all('SELECT device_id, instance, sealed, kek_version FROM device_db_credentials WHERE kek_version <> ?', [$to]) as $r) {
            $deviceId = (string) $r['device_id'];
            $n += $this->db->exec(
                'UPDATE device_db_credentials SET sealed = ?, kek_version = ? WHERE device_id = ? AND instance = ? AND kek_version = ?',
                [Database::bytes($this->rewrap($deviceId, (string) $r['sealed'], (int) $r['kek_version'], $to)), $to, $deviceId, $r['instance'], $r['kek_version']],
            );
        }
        return $n;
    }

    private function seal(string $deviceId, string $instance, string $user, string $password, int $version): string
    {
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(self::NONCE_BYTES);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, self::dataAd($deviceId, $instance, $user), $nonce, $dek);
        $wrapped = $this->keys->wrap($dek, self::wrapAd($deviceId, $version), $version);
        sodium_memzero($dek);
        return $wrapped . $nonce . $ct;
    }

    private function open(string $deviceId, string $instance, string $user, string $sealed, int $version): string
    {
        if (strlen($sealed) < KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new CryptoException('Datenbank-Zugangsdaten: gespeicherter Wert zu kurz');
        }
        $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($deviceId, $version), $version);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES),
            self::dataAd($deviceId, $instance, $user),
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES, self::NONCE_BYTES),
            $dek,
        );
        sodium_memzero($dek);
        if ($plain === false) {
            throw new CryptoException('Datenbank-Zugangsdaten lassen sich nicht entschlüsseln');
        }
        return $plain;
    }

    private function rewrap(string $deviceId, string $sealed, int $from, int $to): string
    {
        $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($deviceId, $from), $from);
        $wrapped = $this->keys->wrap($dek, self::wrapAd($deviceId, $to), $to);
        sodium_memzero($dek);
        return $wrapped . substr($sealed, KeyRing::WRAPPED_DEK_BYTES);
    }

    private static function wrapAd(string $deviceId, int $version): string
    {
        return self::MAGIC . self::uuidBytes($deviceId) . pack('n', $version);
    }

    private static function dataAd(string $deviceId, string $instance, string $user): string
    {
        // Längenpräfixe: „ab“+„c“ und „a“+„bc“ ergeben verschiedene AD
        return self::MAGIC . self::uuidBytes($deviceId) . pack('n', strlen($instance)) . $instance . pack('n', strlen($user)) . $user;
    }

    private static function uuidBytes(string $uuid): string
    {
        $bin = hex2bin(str_replace('-', '', strtolower($uuid)));
        if ($bin === false || strlen($bin) !== 16) {
            throw new CryptoException('Ungültige Geräte-ID');
        }
        return $bin;
    }
}
