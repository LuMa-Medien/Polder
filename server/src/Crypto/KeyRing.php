<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Hauptschlüssel (KEK) in KEY_DIR/kek-<version>, je eine Zeile Base64 (32 Byte).
 * Der Hauptschlüssel verschlüsselt nur die Datenschlüssel (DEK) der einzelnen Dateien.
 */
final class KeyRing
{
    public const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
    public const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    public const WRAPPED_DEK_BYTES = self::NONCE_BYTES + self::KEY_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

    /** @var array<int, string> */
    private array $keys = [];

    public function __construct(private readonly string $dir, private readonly int $currentVersion)
    {
    }

    public function currentVersion(): int
    {
        return $this->currentVersion;
    }

    public function kek(int $version): string
    {
        if (!isset($this->keys[$version])) {
            $file = $this->dir . '/kek-' . $version;
            $content = is_readable($file) ? @file_get_contents($file) : false;
            if ($content === false) {
                throw new KeyUnavailableException("Hauptschlüssel Version $version nicht lesbar ($file)");
            }
            $raw = base64_decode(trim($content), true);
            if ($raw === false || strlen($raw) !== self::KEY_BYTES) {
                throw new CryptoException("Hauptschlüssel Version $version ist ungültig");
            }
            $this->keys[$version] = $raw;
        }
        return $this->keys[$version];
    }

    public function hasVersion(int $version): bool
    {
        return is_readable($this->dir . '/kek-' . $version);
    }

    /** Datenschlüssel mit dem Hauptschlüssel verschlüsseln. $ad bindet ihn an den Dateikopf. */
    public function wrap(string $dek, string $ad, int $version): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($dek, $ad, $nonce, $this->kek($version));
    }

    public function unwrap(string $wrapped, string $ad, int $version): string
    {
        if (strlen($wrapped) !== self::WRAPPED_DEK_BYTES) {
            throw new CryptoException('Verschlüsselter Datenschlüssel hat falsche Länge');
        }
        $nonce = substr($wrapped, 0, self::NONCE_BYTES);
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($wrapped, self::NONCE_BYTES),
            $ad,
            $nonce,
            $this->kek($version),
        );
        if ($dek === false) {
            throw new CryptoException('Datenschlüssel lässt sich nicht entschlüsseln (falscher Hauptschlüssel oder Datei beschädigt)');
        }
        return $dek;
    }

    /** Neuen Hauptschlüssel erzeugen; überschreibt nie einen vorhandenen. */
    public static function generate(string $dir, int $version): string
    {
        $file = $dir . '/kek-' . $version;
        if (file_exists($file)) {
            throw new CryptoException("Hauptschlüssel Version $version existiert bereits");
        }
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new CryptoException("Schlüsselverzeichnis $dir kann nicht angelegt werden");
        }
        $b64 = base64_encode(random_bytes(self::KEY_BYTES));
        $old = umask(0027);
        try {
            $fh = fopen($file, 'x');
            if ($fh === false) {
                throw new CryptoException("Schlüsseldatei $file kann nicht angelegt werden");
            }
            fwrite($fh, $b64 . "\n");
            fflush($fh);
            fsync($fh);
            fclose($fh);
            chmod($file, 0640);
        } finally {
            umask($old);
        }
        return $b64;
    }
}
