<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;

/**
 * Schlüssel und Bindung eines Ordnerbaum-Zwischenspeichers (SnapshotTreeCache) – je Snapshot eigene Schlüssel.
 *
 *   Bindung  = Formatversion (1) ‖ KEK-Version (2) ‖ Nutzer-ID (8) ‖ Repo-ID (16) ‖ volle Snapshot-ID (32)
 *              ‖ Passwortversion des Repositorys (4)
 *   Basis    = sodium_crypto_kdf(Hauptschlüssel der KEK-Version, Kontext „LumaBtrC“) – kein weiteres Geheimnis
 *   AEAD     = BLAKE2b(„aead“ ‖ Bindung, Basis)   XChaCha20-Poly1305, AD = „LBT1“ ‖ Bindung ‖ Art ‖ Zusatz
 *   Pfad-Hash= BLAKE2b-128(Pfad, BLAKE2b(„hash“ ‖ Bindung, Basis))   Schlüssel der Ordner im Index
 *   Datei    = hex(BLAKE2b-256(„name“ ‖ Bindung, Basis))             Dateiname auf der Platte
 *
 * Ein Eintrag passt also nur zu genau dieser Bindung: anderer Nutzer, anderes Repository, anderer Snapshot, neues
 * Backup-Passwort oder neuer Hauptschlüssel → anderer Dateiname und anderer Schlüssel, Entschlüsseln scheitert.
 */
final class SnapshotTreeKey
{
    public const FORMAT = 1;
    public const MAGIC = 'LBT1';
    private const KDF_CONTEXT = 'LumaBtrC';
    private const KDF_ID = 1;
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    private function __construct(
        private readonly string $aeadKey,
        private readonly string $hashKey,
        private readonly string $binding,
        public readonly string $fileName,
        public readonly int $kekVersion,
    ) {
    }

    public static function derive(KeyRing $keys, int $userId, string $repoId, string $snapshotId, int $passwordVersion): self
    {
        if (!Uuid::isValid($repoId) || !preg_match('/^[0-9a-f]{64}$/', $snapshotId) || $userId <= 0) {
            throw new \InvalidArgumentException('Ungültige Bindung des Ordnerbaums');
        }
        $version = $keys->currentVersion();
        $binding = pack('Cn', self::FORMAT, $version) . pack('J', $userId) . Uuid::toBytes($repoId) . hex2bin($snapshotId)
            . pack('N', max(0, $passwordVersion));
        $base = sodium_crypto_kdf_derive_from_key(32, self::KDF_ID, self::KDF_CONTEXT, $keys->kek($version));
        return new self(
            sodium_crypto_generichash('aead' . $binding, $base, 32),
            sodium_crypto_generichash('hash' . $binding, $base, 32),
            $binding,
            bin2hex(sodium_crypto_generichash('name' . $binding, $base, 32)),
            $version,
        );
    }

    /** Schlüssel eines Ordners im Index (16 Byte). */
    public function dirHash(string $path): string
    {
        return sodium_crypto_generichash($path, $this->hashKey, 16);
    }

    /** Verschlüsseln: Nonce (24) ‖ Chiffrat. $kind/$extra binden das Stück an seine Stelle (Ordner, Indexblock, Kopf). */
    public function seal(string $plain, string $kind, string $extra = ''): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $this->ad($kind, $extra), $nonce, $this->aeadKey);
    }

    /** Entschlüsseln; null = beschädigt oder fremde Bindung. */
    public function open(string $sealed, string $kind, string $extra = ''): ?string
    {
        if (strlen($sealed) < self::NONCE_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            return null;
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($sealed, self::NONCE_BYTES),
            $this->ad($kind, $extra),
            substr($sealed, 0, self::NONCE_BYTES),
            $this->aeadKey,
        );
        return $plain === false ? null : $plain;
    }

    /** Kopf der Datei (Klartext, 8 Byte): Magic ‖ Format ‖ KEK-Version ‖ 0. */
    public function header(): string
    {
        return self::MAGIC . pack('CnC', self::FORMAT, $this->kekVersion, 0);
    }

    private function ad(string $kind, string $extra): string
    {
        return self::MAGIC . $this->binding . $kind . $extra;
    }
}
