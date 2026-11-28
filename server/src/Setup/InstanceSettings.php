<?php

declare(strict_types=1);

namespace Polder\Setup;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;

/**
 * Einstellungen der Instanz in der Datenbank (Tabelle instance_settings): Instanzname, Hash des
 * Einrichtungs-Keys und die in der Weboberfläche änderbaren Konfigurationswerte (Polder\Settings).
 *
 * Geheime Werte werden wie die Datenbank-Zugangsdaten der Geräte verschlüsselt: zufälliger Datenschlüssel
 * (XChaCha20-Poly1305, Zusatzdaten = Schlüsselname), verpackt mit dem Hauptschlüssel (KeyRing::wrap,
 * Zusatzdaten „setting:<key>:<kek>“). sealed = verpackter Datenschlüssel ‖ Nonce ‖ Chiffrat.
 */
final class InstanceSettings
{
    public const INSTANCE_NAME = 'instance_name';
    public const SETUP_KEY_HASH = 'setup_key_hash';
    public const DEFAULT_NAME = 'Polder';
    public const NAME_MAX = 60;
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    public function __construct(private readonly Database $db, private readonly KeyRing $keys)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $v = $this->db->value('SELECT value FROM instance_settings WHERE key = ?', [$key]);
        return is_string($v) ? $v : $default;
    }

    public function instanceName(): string
    {
        return $this->get(self::INSTANCE_NAME) ?? self::DEFAULT_NAME;
    }

    public function set(string $key, string $value, ?int $byUser = null): void
    {
        $this->setIn($this->db, $key, $value, $byUser);
    }

    public function setIn(Database $db, string $key, string $value, ?int $byUser = null): void
    {
        $db->exec(
            'INSERT INTO instance_settings (key, value, updated_by) VALUES (?, ?, ?)
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, sealed = NULL, kek_version = NULL,
                 updated_at = now(), updated_by = EXCLUDED.updated_by',
            [$key, $value, $byUser],
        );
    }

    public function setSecret(string $key, string $plain, ?int $byUser = null): void
    {
        $keys = $this->keyRing();
        $version = $keys->currentVersion();
        $this->db->exec(
            'INSERT INTO instance_settings (key, sealed, kek_version, updated_by) VALUES (?, ?, ?, ?)
             ON CONFLICT (key) DO UPDATE SET value = NULL, sealed = EXCLUDED.sealed, kek_version = EXCLUDED.kek_version,
                 updated_at = now(), updated_by = EXCLUDED.updated_by',
            [$key, Database::bytes($this->seal($key, $plain, $version)), $version, $byUser],
        );
    }

    public function delete(string $key): bool
    {
        return $this->db->exec('DELETE FROM instance_settings WHERE key = ?', [$key]) > 0;
    }

    /**
     * Alle Werte, geheime entschlüsselt (für die Konfiguration des Servers, nie für die API).
     *
     * @param list<string> $only nur diese Schlüssel
     * @return array<string, string>
     */
    public function all(array $only): array
    {
        if ($only === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->all(
            'SELECT key, value, sealed, kek_version FROM instance_settings WHERE key = ANY(?::text[])',
            ['{' . implode(',', array_map(fn (string $k): string => '"' . $k . '"', $only)) . '}'],
        );
        foreach ($rows as $r) {
            $key = (string) $r['key'];
            if ($r['value'] !== null) {
                $out[$key] = (string) $r['value'];
            } else {
                try {
                    $out[$key] = $this->open($key, (string) $r['sealed'], (int) $r['kek_version']);
                } catch (\Throwable) {
                    // Schlüssel nicht verfügbar (z. B. falsche KEK-Version): Wert aus polder.env bleibt
                }
            }
        }
        return $out;
    }

    /** @return array<string, array{set: bool, secret: bool, value: ?string, updatedAt: ?string, updatedBy: ?int}> */
    public function meta(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT key, value, sealed IS NOT NULL AS secret, updated_at, updated_by FROM instance_settings') as $r) {
            $out[(string) $r['key']] = [
                'set' => true,
                'secret' => (bool) $r['secret'],
                'value' => $r['value'] === null ? null : (string) $r['value'],
                'updatedAt' => $r['updated_at'] === null ? null : (string) $r['updated_at'],
                'updatedBy' => $r['updated_by'] === null ? null : (int) $r['updated_by'],
            ];
        }
        return $out;
    }

    /** Schlüsselwechsel: geheime Werte mit KEK-Version $to neu verschlüsseln. */
    public function rotate(int $to): int
    {
        $n = 0;
        foreach ($this->db->all('SELECT key, sealed, kek_version FROM instance_settings WHERE sealed IS NOT NULL AND kek_version <> ?', [$to]) as $r) {
            $key = (string) $r['key'];
            $plain = $this->open($key, (string) $r['sealed'], (int) $r['kek_version']);
            $n += $this->db->exec(
                'UPDATE instance_settings SET sealed = ?, kek_version = ? WHERE key = ? AND kek_version = ?',
                [Database::bytes($this->seal($key, $plain, $to)), $to, $key, $r['kek_version']],
            );
        }
        return $n;
    }

    private function keyRing(): KeyRing
    {
        return $this->keys;
    }

    private function seal(string $key, string $plain, int $version): string
    {
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(self::NONCE_BYTES);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, 'setting:' . $key, $nonce, $dek);
        $wrapped = $this->keyRing()->wrap($dek, 'setting:' . $key . ':' . $version, $version);
        sodium_memzero($dek);
        return $wrapped . $nonce . $ct;
    }

    private function open(string $key, string $sealed, int $version): string
    {
        $min = KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        if (strlen($sealed) < $min) {
            throw new CryptoException("Einstellung $key: gespeicherter Wert zu kurz");
        }
        $dek = $this->keyRing()->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), 'setting:' . $key . ':' . $version, $version);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES),
            'setting:' . $key,
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES, self::NONCE_BYTES),
            $dek,
        );
        sodium_memzero($dek);
        if ($plain === false) {
            throw new CryptoException("Einstellung $key lässt sich nicht entschlüsseln");
        }
        return $plain;
    }
}
