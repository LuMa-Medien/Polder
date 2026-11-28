<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Crypto\CryptoException;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;

/**
 * Backup-Passwort je Konto (ein Passwort für alle Geräte, Konzept 5 / Entscheidung 2).
 *
 * Gespeichert wie ein LMC1-Datenschlüssel („Envelope“): je Passwort ein zufälliger Datenschlüssel (DEK),
 * mit dem Hauptschlüssel verschlüsselt (KeyRing::wrap, AD = „LBS1“ ‖ Nutzer-ID ‖ KEK-Version); das Passwort
 * selbst ist mit dem DEK verschlüsselt (XChaCha20-Poly1305, AD = „LBS1“ ‖ Nutzer-ID).
 *
 *   sealed = verschl. DEK (72) ‖ Nonce (24) ‖ Chiffrat (Passwort + 16 Byte Tag)
 *
 * Ein Schlüsselwechsel (key:rotate) verschlüsselt nur den DEK neu (rotate()).
 */
final class BackupSecrets
{
    public const MIN_LENGTH = 12;
    public const MAX_LENGTH = 1024;
    private const MAGIC = 'LBS1';
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    public function __construct(private readonly Database $db, private readonly KeyRing $keys)
    {
    }

    /**
     * Passwortregeln: 12 … 1024 Zeichen, keine Steuerzeichen, kein Leerraum am Anfang/Ende
     * (restic kürzt Passwortdateien, so bleiben Umgebung und Datei gleichwertig). Fehlertext oder null.
     */
    public static function validate(string $password): ?string
    {
        if (!mb_check_encoding($password, 'UTF-8')) {
            return 'Gültiges UTF-8 erwartet';
        }
        $len = mb_strlen($password);
        if ($len < self::MIN_LENGTH) {
            return 'Mindestens ' . self::MIN_LENGTH . ' Zeichen';
        }
        if ($len > self::MAX_LENGTH) {
            return 'Höchstens ' . self::MAX_LENGTH . ' Zeichen';
        }
        if (preg_match('/\p{Cc}/u', $password)) {
            return 'Keine Steuerzeichen';
        }
        if (trim($password) !== $password) {
            return 'Kein Leerzeichen am Anfang oder Ende';
        }
        return null;
    }

    /**
     * Stand ohne Entschlüsselung: festgelegt?, Version des aktiven Passworts, läuft ein Wechsel?
     *
     * @return array{set: bool, updated_at: ?string, version: int, pending: bool}
     */
    public function status(int $userId): array
    {
        $row = $this->db->one(
            'SELECT updated_at, version, pending_sealed IS NOT NULL AS pending FROM user_backup_secrets WHERE user_id = ?',
            [$userId],
        );
        return [
            'set' => $row !== null,
            'updated_at' => $row === null ? null : (string) $row['updated_at'],
            'version' => $row === null ? 0 : (int) $row['version'],
            'pending' => $row !== null && $row['pending'] === true,
        ];
    }

    /**
     * Welches Passwort ein Agent verwenden soll (secretVersion für Heartbeat und /agent/config):
     * normalerweise das aktive; während eines Wechsels schon das neue, sobald das Repository des Geräts
     * umgestellt ist – oder wenn es noch keins hat bzw. es noch nicht initialisiert ist (neue Repositories
     * entstehen gleich mit dem neuen Passwort).
     *
     * @param array{set: bool, updated_at: ?string, version: int, pending: bool} $status aus status()
     * @param array<string, mixed>|null $repo aktives Repository des Geräts
     */
    public static function agentVersion(array $status, ?array $repo): int
    {
        if (!$status['set']) {
            return 0;
        }
        $next = $status['version'] + 1;
        if ($status['pending'] && ($repo === null || $repo['initialized_at'] === null || (int) ($repo['password_version'] ?? 0) === $next)) {
            return $next;
        }
        return $status['version'];
    }

    /**
     * Passwort für einen Agent (siehe agentVersion()).
     *
     * @param array<string, mixed>|null $repo
     * @return array{password: ?string, version: int}
     */
    public function forAgent(int $userId, ?array $repo): array
    {
        $status = $this->status($userId);
        $version = self::agentVersion($status, $repo);
        if ($version === 0) {
            return ['password' => null, 'version' => 0];
        }
        // Wechsel gerade abgeschlossen: dann ist das neue Passwort schon das aktive
        $password = $version > $status['version'] ? ($this->pending($userId) ?? $this->password($userId)) : $this->password($userId);
        return ['password' => $password, 'version' => $version];
    }

    /**
     * Passwort, mit dem der Server ein initialisiertes Repository öffnet (prune, check, refresh, Durchsuchen):
     * während eines Passwortwechsels schon das neue, sobald das Repository umgestellt ist – dort ist der alte
     * Schlüssel danach entfernt. Bleibt der Wechsel an einem anderen Repository hängen (Box weg, Sperre), laufen
     * die umgestellten so weiter. null = kein Passwort festgelegt.
     *
     * @param array<string, mixed> $repo
     */
    public function forRepo(int $userId, array $repo): ?string
    {
        $status = $this->status($userId);
        if ($status['pending'] && (int) ($repo['password_version'] ?? 0) === $status['version'] + 1) {
            return $this->pending($userId) ?? $this->password($userId);
        }
        return $this->password($userId);
    }

    /** Erstes Passwort festlegen. false = es gibt schon eins. */
    public function setInitial(int $userId, string $password): bool
    {
        $version = $this->keys->currentVersion();
        return $this->db->exec(
            'INSERT INTO user_backup_secrets (user_id, sealed, kek_version) VALUES (?, ?, ?) ON CONFLICT (user_id) DO NOTHING',
            [$userId, Database::bytes($this->seal($userId, $password, $version)), $version],
        ) > 0;
    }

    /** Aktuelles Passwort (null = keins festgelegt). */
    public function password(int $userId): ?string
    {
        $row = $this->db->one('SELECT sealed, kek_version FROM user_backup_secrets WHERE user_id = ?', [$userId]);
        return $row === null ? null : $this->open($userId, (string) $row['sealed'], (int) $row['kek_version']);
    }

    /** Neues Passwort während eines laufenden Wechsels (sonst null). */
    public function pending(int $userId): ?string
    {
        $row = $this->db->one(
            'SELECT pending_sealed, pending_kek_version FROM user_backup_secrets WHERE user_id = ? AND pending_sealed IS NOT NULL',
            [$userId],
        );
        return $row === null ? null : $this->open($userId, (string) $row['pending_sealed'], (int) $row['pending_kek_version']);
    }

    /**
     * Vergleich mit dem gespeicherten Passwort in konstanter Zeit (über SHA-256, damit auch die Länge nichts
     * verrät). false auch, wenn keins festgelegt ist. Mit $orPending gilt während eines Wechsels auch das neue.
     */
    public function verify(int $userId, string $candidate, bool $orPending = false): bool
    {
        $given = hash('sha256', $candidate);
        $stored = $this->password($userId);
        $ok = hash_equals(hash('sha256', $stored ?? random_bytes(32)), $given) && $stored !== null;
        if ($orPending) {
            $pending = $this->pending($userId);
            $ok = (hash_equals(hash('sha256', $pending ?? random_bytes(32)), $given) && $pending !== null) || $ok;
        }
        return $ok;
    }

    /** Wechsel vormerken (das neue Passwort gilt erst, wenn alle Repositories den neuen Schlüssel haben). */
    public function beginChange(int $userId, string $newPassword): bool
    {
        $version = $this->keys->currentVersion();
        return $this->db->exec(
            'UPDATE user_backup_secrets SET pending_sealed = ?, pending_kek_version = ?, pending_since = now(), updated_at = now()
             WHERE user_id = ? AND pending_sealed IS NULL',
            [Database::bytes($this->seal($userId, $newPassword, $version)), $version, $userId],
        ) > 0;
    }

    /** Neues Passwort wird zum aktuellen (Version +1). */
    public function completeChange(int $userId): void
    {
        $this->db->exec(
            'UPDATE user_backup_secrets SET sealed = pending_sealed, kek_version = pending_kek_version, version = version + 1,
                    pending_sealed = NULL, pending_kek_version = NULL, pending_since = NULL, updated_at = now()
             WHERE user_id = ? AND pending_sealed IS NOT NULL',
            [$userId],
        );
    }

    /**
     * Schlüsselwechsel: verschlüsselt die Datenschlüssel aller Passwörter (auch vorgemerkter) mit KEK-Version $to.
     * Idempotent; liefert die Anzahl umgeschlüsselter Einträge.
     */
    public function rotate(int $to): int
    {
        $n = 0;
        $rows = $this->db->all(
            'SELECT user_id, sealed, kek_version, pending_sealed, pending_kek_version FROM user_backup_secrets
             WHERE kek_version <> ? OR (pending_sealed IS NOT NULL AND pending_kek_version <> ?)',
            [$to, $to],
        );
        foreach ($rows as $r) {
            $userId = (int) $r['user_id'];
            $this->db->transaction(function (Database $db) use ($userId, $r, $to, &$n): void {
                if ((int) $r['kek_version'] !== $to) {
                    $db->exec(
                        'UPDATE user_backup_secrets SET sealed = ?, kek_version = ? WHERE user_id = ? AND kek_version = ?',
                        [Database::bytes($this->rewrap($userId, (string) $r['sealed'], (int) $r['kek_version'], $to)), $to, $userId, $r['kek_version']],
                    );
                    $n++;
                }
                if ($r['pending_sealed'] !== null && (int) $r['pending_kek_version'] !== $to) {
                    $db->exec(
                        'UPDATE user_backup_secrets SET pending_sealed = ?, pending_kek_version = ? WHERE user_id = ? AND pending_kek_version = ?',
                        [Database::bytes($this->rewrap($userId, (string) $r['pending_sealed'], (int) $r['pending_kek_version'], $to)), $to, $userId, $r['pending_kek_version']],
                    );
                    $n++;
                }
            });
        }
        return $n;
    }

    private function seal(int $userId, string $password, int $version): string
    {
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $nonce = random_bytes(self::NONCE_BYTES);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, self::dataAd($userId), $nonce, $dek);
        $wrapped = $this->keys->wrap($dek, self::wrapAd($userId, $version), $version);
        sodium_memzero($dek);
        return $wrapped . $nonce . $ct;
    }

    private function open(int $userId, string $sealed, int $version): string
    {
        if (strlen($sealed) < KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new CryptoException('Backup-Passwort: gespeicherter Wert zu kurz');
        }
        $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($userId, $version), $version);
        $nonce = substr($sealed, KeyRing::WRAPPED_DEK_BYTES, self::NONCE_BYTES);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($sealed, KeyRing::WRAPPED_DEK_BYTES + self::NONCE_BYTES),
            self::dataAd($userId),
            $nonce,
            $dek,
        );
        sodium_memzero($dek);
        if ($plain === false) {
            throw new CryptoException('Backup-Passwort lässt sich nicht entschlüsseln');
        }
        return $plain;
    }

    /** Nur den Datenschlüssel neu verschlüsseln (Passwort-Chiffrat bleibt). */
    private function rewrap(int $userId, string $sealed, int $from, int $to): string
    {
        $dek = $this->keys->unwrap(substr($sealed, 0, KeyRing::WRAPPED_DEK_BYTES), self::wrapAd($userId, $from), $from);
        $wrapped = $this->keys->wrap($dek, self::wrapAd($userId, $to), $to);
        sodium_memzero($dek);
        return $wrapped . substr($sealed, KeyRing::WRAPPED_DEK_BYTES);
    }

    private static function wrapAd(int $userId, int $version): string
    {
        return self::MAGIC . pack('J', $userId) . pack('n', $version);
    }

    private static function dataAd(int $userId): string
    {
        return self::MAGIC . pack('J', $userId);
    }
}
