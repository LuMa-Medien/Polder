<?php

declare(strict_types=1);

namespace Polder\Workspace;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;
use Polder\Db\Database;

/**
 * Geheimnisse der Workspace-Links (docs/API.md „Workspaces“).
 *
 * Link-Token „lws_“ + base64url(32 Byte) = 256 Bit, Sitzungs-Token „lwss_“ + base64url(32 Byte). In der DB stehen
 * SHA-256(Token) für die Suche und – nur beim Link – das Token verschlüsselt wie das Backup-Passwort (BackupSecrets):
 * zufälliger Datenschlüssel (DEK), mit dem Hauptschlüssel verschlüsselt (KeyRing::wrap, AD = „LWT1“ ‖ Link-ID ‖
 * KEK-Version); das Token mit dem DEK (XChaCha20-Poly1305, AD = „LWT1“ ‖ Link-ID). Ein Schlüsselwechsel
 * (key:rotate) verschlüsselt nur den DEK neu (rotate()).
 *
 * Signierte Download-URLs und die Schlüssel für Fehlversuche je IP verwenden HMAC-SHA-256 mit Schlüsseln, die aus
 * dem aktuellen Hauptschlüssel abgeleitet werden (sodium_crypto_kdf) – es gibt kein zusätzliches Geheimnis.
 */
final class WorkspaceTokens
{
    public const LINK_PREFIX = 'lws_';
    public const SESSION_PREFIX = 'lwss_';
    private const LINK_PATTERN = '/^lws_[A-Za-z0-9_-]{43}$/';
    private const SESSION_PATTERN = '/^lwss_[A-Za-z0-9_-]{43}$/';
    private const MAGIC = 'LWT1';
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    /** Kontext der Schlüsselableitung (genau 8 Byte) */
    private const KDF_CONTEXT = 'LumaWksp';
    private const KDF_DOWNLOAD = 1;
    private const KDF_IP = 2;
    /** signierte URL: Link-ID (16) ‖ Knoten-ID (16) ‖ Ablauf (8) ‖ Passwortstand (4) ‖ KEK-Version (2) */
    private const SIGNED_BYTES = 46;
    /** signierte URL einer Abspielversion: wie oben ‖ Abspiel-ID (16) */
    private const SIGNED_PLAYBACK_BYTES = 62;
    private const MAC_BYTES = 32;

    public function __construct(private readonly KeyRing $keys)
    {
    }

    public static function newLinkToken(): string
    {
        return self::LINK_PREFIX . self::b64(random_bytes(32));
    }

    public static function newSessionToken(): string
    {
        return self::SESSION_PREFIX . self::b64(random_bytes(32));
    }

    public static function isLinkToken(string $token): bool
    {
        return (bool) preg_match(self::LINK_PATTERN, $token);
    }

    public static function isSessionToken(string $token): bool
    {
        return (bool) preg_match(self::SESSION_PATTERN, $token);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token, true);
    }

    public function currentVersion(): int
    {
        return $this->keys->currentVersion();
    }

    /** Link-Token verschlüsseln (an die Link-ID gebunden). */
    public function seal(string $linkId, string $token, int $version): string
    {
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(self::NONCE_BYTES);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($token, self::dataAd($linkId), $nonce, $dek);
        $wrapped = $this->keys->wrap($dek, self::wrapAd($linkId, $version), $version);
        sodium_memzero($dek);
        return $wrapped . $nonce . $ct;
    }

    public function open(string $linkId, string $sealed, int $version): string
    {
        if (strlen($sealed) < KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new CryptoException('Workspace-Link: gespeichertes Token zu kurz');
        }
        $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($linkId, $version), $version);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES),
            self::dataAd($linkId),
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES, self::NONCE_BYTES),
            $dek,
        );
        sodium_memzero($dek);
        if ($plain === false) {
            throw new CryptoException('Workspace-Link: Token lässt sich nicht entschlüsseln');
        }
        return $plain;
    }

    /**
     * Schlüsselwechsel: Datenschlüssel aller Link-Tokens mit KEK-Version $to neu verschlüsseln. Idempotent;
     * liefert die Anzahl umgeschlüsselter Links.
     */
    public function rotate(Database $db, int $to): int
    {
        $n = 0;
        foreach ($db->all('SELECT id, token_sealed, kek_version FROM workspace_links WHERE kek_version <> ?', [$to]) as $r) {
            $linkId = (string) $r['id'];
            $from = (int) $r['kek_version'];
            $sealed = (string) $r['token_sealed'];
            $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($linkId, $from), $from);
            $wrapped = $this->keys->wrap($dek, self::wrapAd($linkId, $to), $to);
            sodium_memzero($dek);
            $n += $db->exec(
                'UPDATE workspace_links SET token_sealed = ?, kek_version = ? WHERE id = ? AND kek_version = ?',
                [Database::bytes($wrapped . substr($sealed, KeyRing::WRAPPED_DEK_BYTES)), $to, $linkId, $from],
            );
        }
        return $n;
    }

    /**
     * Signierte Download-URL (Pfadteil nach „/dl/“): gebunden an Link, Knoten, Ablauf und Passwortstand.
     */
    public function signDownload(string $linkId, string $nodeId, int $expiresAt, int $passwordVersion, ?string $playbackId = null): string
    {
        $version = $this->keys->currentVersion();
        $data = Uuid::toBytes($linkId) . Uuid::toBytes($nodeId) . pack('J', $expiresAt) . pack('N', $passwordVersion) . pack('n', $version);
        if ($playbackId !== null) {
            // 360°-Abspielversion des Knotens (LRV bzw. vom PC erzeugt): eigene, längere Signatur
            $data .= Uuid::toBytes($playbackId);
        }
        return self::b64($data . hash_hmac('sha256', self::MAGIC . $data, $this->subkey(self::KDF_DOWNLOAD, $version), true));
    }

    /**
     * Signierte Download-URL prüfen (HMAC in konstanter Zeit, Ablauf). null = ungültig oder abgelaufen.
     *
     * @return array{link_id: string, node_id: string, expires_at: int, password_version: int, playback_id: ?string}|null
     */
    public function verifyDownload(string $signed): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{100,130}$/', $signed)) {
            return null;
        }
        $raw = base64_decode(strtr($signed, '-_', '+/'), true);
        $len = $raw === false ? 0 : strlen($raw) - self::MAC_BYTES;
        if ($raw === false || ($len !== self::SIGNED_BYTES && $len !== self::SIGNED_PLAYBACK_BYTES)) {
            return null;
        }
        $data = substr($raw, 0, $len);
        $version = (int) unpack('n', substr($data, 44, 2))[1];
        if (!$this->keys->hasVersion($version)) {
            return null;
        }
        try {
            $mac = hash_hmac('sha256', self::MAGIC . $data, $this->subkey(self::KDF_DOWNLOAD, $version), true);
        } catch (CryptoException) {
            return null;
        }
        if (!hash_equals($mac, substr($raw, $len))) {
            return null;
        }
        $expires = (int) unpack('J', substr($data, 32, 8))[1];
        if ($expires < time()) {
            return null;
        }
        return [
            'link_id' => Uuid::fromBytes(substr($data, 0, 16)),
            'node_id' => Uuid::fromBytes(substr($data, 16, 16)),
            'expires_at' => $expires,
            'password_version' => (int) unpack('N', substr($data, 40, 4))[1],
            'playback_id' => $len === self::SIGNED_PLAYBACK_BYTES ? Uuid::fromBytes(substr($data, self::SIGNED_BYTES, 16)) : null,
        ];
    }

    /** Schlüssel für Fehlversuche je IP: HMAC der IP-Adresse (die IP selbst wird nie gespeichert). */
    public function ipKey(string $ip): string
    {
        return hash_hmac('sha256', 'ip:' . $ip, $this->subkey(self::KDF_IP, $this->keys->currentVersion()), true);
    }

    private function subkey(int $id, int $version): string
    {
        return sodium_crypto_kdf_derive_from_key(32, $id, self::KDF_CONTEXT, $this->keys->kek($version));
    }

    private static function wrapAd(string $linkId, int $version): string
    {
        return self::MAGIC . Uuid::toBytes($linkId) . pack('n', $version);
    }

    private static function dataAd(string $linkId): string
    {
        return self::MAGIC . Uuid::toBytes($linkId);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
