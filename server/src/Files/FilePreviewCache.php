<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Crypto\KeyRing;
use Polder\Crypto\Uuid;

/**
 * Lokaler Zwischenspeicher für Vorschau-Blobs von Dateien (FilePreviews::read): ohne ihn käme jedes Vorschaubild
 * einzeln von der Storage Box (SMB/SFTP, hohe Latenz je Datei, LMC1-Entschlüsselung) – eine Ordneransicht mit
 * hundert Bildern dauert dann Sekunden bis Minuten.
 *
 * - Schlüssel ist die ID des Vorschau-Blobs: eine Vorschau ändert sich nie (neuer Inhalt → neuer Blob). Ob eine
 *   ID ausgeliefert werden darf (Zugriff, Blob nicht gelöscht), entscheidet immer zuerst die Datenbank; gelöschte
 *   Blobs entfernt dropBlob sofort, übrig gebliebene verdrängt die Größengrenze.
 * - Ablage CACHE_DIR/file-previews/<thumb|large>/<2 Zeichen>/<Blob-ID>, verschlüsselt mit XChaCha20-Poly1305:
 *   Schlüssel aus dem aktuellen Hauptschlüssel abgeleitet (sodium_crypto_kdf, wie WorkspaceTokens – kein weiteres
 *   Geheimnis), AD = „LPC1“ ‖ Blob-ID ‖ Variante ‖ KEK-Version. Nach einem Schlüsselwechsel (key:rotate) gelten alte
 *   Einträge als Fehlschlag und werden beim nächsten Lesen ersetzt.
 * - Atomar geschrieben (temporäre Datei + rename), Größengrenze je Variante: FILE_PREVIEW_CACHE_MB (thumb, Standard
 *   512) und FILE_PREVIEW_CACHE_LARGE_MB (large, Standard 1024; 0 = aus). Aufgeräumt werden die am längsten nicht
 *   benutzten Einträge (mtime, bei Treffern höchstens stündlich aufgefrischt) – beim Schreiben höchstens alle
 *   PRUNE_INTERVAL Sekunden und stündlich in maintenance.cleanup.
 *
 * Fehler (Platte voll, Rechte, Schlüssel nicht lesbar) sind nie ein Fehler der Anfrage: der Cache ist nur eine Abkürzung.
 */
final class FilePreviewCache
{
    public const DEFAULT_MB = 512;
    public const DEFAULT_LARGE_MB = 1024;
    /** Aufräumen beim Schreiben höchstens so oft (Sekunden) */
    public const PRUNE_INTERVAL = 600;
    /** Nach dem Aufräumen höchstens dieser Anteil der Grenze belegt */
    private const PRUNE_TO = 0.9;
    /** mtime eines Treffers höchstens so oft auffrischen (Sekunden) */
    private const TOUCH_AFTER = 3600;
    /** Liegengebliebene temporäre Dateien (abgebrochener Schreibvorgang) nach dieser Zeit löschen */
    private const TMP_MAX_AGE = 3600;
    private const MAGIC = 'LPC1';
    /** Kontext der Schlüsselableitung (genau 8 Byte) */
    private const KDF_CONTEXT = 'LumaPrvC';
    private const KDF_ID = 1;
    private const NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    /** Kopf: Magic (4) ‖ KEK-Version (2) ‖ Nonce (24) */
    private const HEAD_BYTES = 4 + 2 + self::NONCE_BYTES;

    /** @var array<int, string> abgeleitete Schlüssel je KEK-Version */
    private array $subkeys = [];

    public function __construct(
        private readonly KeyRing $keys,
        private readonly string $dir,
        private readonly int $thumbMaxBytes,
        private readonly int $largeMaxBytes,
    ) {
    }

    /** Grenze einer Variante in Byte (0 = Variante wird nicht zwischengespeichert). */
    public function limit(string $variant): int
    {
        return match ($variant) {
            'thumb' => max(0, $this->thumbMaxBytes),
            'large' => max(0, $this->largeMaxBytes),
            default => 0,
        };
    }

    /**
     * Klartext eines Vorschau-Blobs oder null (kein Eintrag, beschädigt, alter Schlüssel). $size = size_plain aus der
     * Datenbank; passt die Länge nicht, gilt der Eintrag als beschädigt.
     */
    public function get(string $blobId, string $variant, int $size): ?string
    {
        $path = $this->path($blobId, $variant);
        if ($path === null || $this->limit($variant) === 0) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        try {
            $plain = $this->open($raw, $blobId, $variant);
        } catch (\Throwable) {
            $plain = null;
        }
        if ($plain === null || strlen($plain) !== $size) {
            @unlink($path);
            return null;
        }
        $mtime = @filemtime($path);
        if ($mtime !== false && $mtime < time() - self::TOUCH_AFTER) {
            @touch($path);
        }
        return $plain;
    }

    /** Vorschau ablegen (verschlüsselt, atomar). Zu groß für die Grenze oder Variante aus → nichts. */
    public function put(string $blobId, string $variant, string $data): void
    {
        $path = $this->path($blobId, $variant);
        $limit = $this->limit($variant);
        if ($path === null || $limit === 0 || strlen($data) > $limit / 10) {
            return;
        }
        // umask 0007: Ordner und Dateien bleiben für die Gruppe polder beschreibbar (PHP-FPM schreibt, der Worker räumt auf)
        $old = umask(0007);
        $tmp = null;
        try {
            $box = $this->seal($data, $blobId, $variant);
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                return;
            }
            $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
            if (@file_put_contents($tmp, $box) === strlen($box) && @rename($tmp, $path)) {
                $tmp = null;
            }
        } catch (\Throwable) {
            // Schlüssel nicht lesbar o. Ä.: ohne Cache weiter
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
            umask($old);
        }
        $this->maybePrune();
    }

    /** Einträge eines Vorschau-Blobs entfernen (Blob wird gelöscht). */
    public function forget(string $blobId): void
    {
        foreach (FilePreviews::VARIANTS as $variant) {
            $path = $this->path($blobId, $variant);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Auf die Grenzen zurückschneiden (am längsten nicht benutzte zuerst) und liegengebliebene temporäre Dateien
     * löschen.
     *
     * @return array{files: int, bytes: int, removed: int}
     */
    public function prune(): array
    {
        $out = ['files' => 0, 'bytes' => 0, 'removed' => 0];
        foreach (FilePreviews::VARIANTS as $variant) {
            $base = $this->dir . '/' . $variant;
            if (!is_dir($base)) {
                continue;
            }
            foreach (glob($base . '/*/.tmp-*') ?: [] as $tmp) {
                $m = @filemtime($tmp);
                if ($m !== false && $m < time() - self::TMP_MAX_AGE && @unlink($tmp)) {
                    $out['removed']++;
                }
            }
            $entries = [];
            $total = 0;
            foreach (glob($base . '/*/*') ?: [] as $file) {
                $st = @stat($file);
                if ($st === false) {
                    continue;
                }
                $entries[] = [$file, (int) $st['mtime'], (int) $st['size']];
                $total += (int) $st['size'];
            }
            $limit = $this->limit($variant);
            if ($total > $limit) {
                usort($entries, fn (array $a, array $b): int => $a[1] <=> $b[1]);
                $target = (int) ($limit * self::PRUNE_TO);
                foreach ($entries as $i => [$file, , $size]) {
                    if ($total <= $target) {
                        break;
                    }
                    if (@unlink($file) || !is_file($file)) {
                        $total -= $size;
                        $out['removed']++;
                        unset($entries[$i]);
                    }
                }
            }
            $out['files'] += count($entries);
            $out['bytes'] += $total;
        }
        return $out;
    }

    /** Beim Schreiben höchstens alle PRUNE_INTERVAL Sekunden aufräumen (Merker-Datei im Cache-Ordner). */
    private function maybePrune(): void
    {
        $marker = $this->dir . '/.pruned';
        $m = @filemtime($marker);
        if ($m !== false && $m > time() - self::PRUNE_INTERVAL) {
            return;
        }
        $old = umask(0007);
        try {
            @touch($marker);
        } finally {
            umask($old);
        }
        $this->prune();
    }

    /** Pfad eines Eintrags; null bei ungültiger ID oder Variante (nie ein Pfad aus fremden Zeichen). */
    private function path(string $blobId, string $variant): ?string
    {
        if (!Uuid::isValid($blobId) || !in_array($variant, FilePreviews::VARIANTS, true)) {
            return null;
        }
        $id = strtolower($blobId);
        return $this->dir . '/' . $variant . '/' . substr($id, 0, 2) . '/' . $id;
    }

    private function seal(string $data, string $blobId, string $variant): string
    {
        $version = $this->keys->currentVersion();
        $nonce = random_bytes(self::NONCE_BYTES);
        return self::MAGIC . pack('n', $version) . $nonce
            . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($data, self::ad($blobId, $variant, $version), $nonce, $this->subkey($version));
    }

    private function open(string $raw, string $blobId, string $variant): ?string
    {
        if (strlen($raw) < self::HEAD_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || !str_starts_with($raw, self::MAGIC)) {
            return null;
        }
        $version = (int) unpack('n', substr($raw, 4, 2))[1];
        if ($version !== $this->keys->currentVersion()) {
            return null;
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, self::HEAD_BYTES),
            self::ad($blobId, $variant, $version),
            substr($raw, 6, self::NONCE_BYTES),
            $this->subkey($version),
        );
        return $plain === false ? null : $plain;
    }

    private function subkey(int $version): string
    {
        return $this->subkeys[$version] ??= sodium_crypto_kdf_derive_from_key(32, self::KDF_ID, self::KDF_CONTEXT, $this->keys->kek($version));
    }

    private static function ad(string $blobId, string $variant, int $version): string
    {
        return self::MAGIC . Uuid::toBytes($blobId) . $variant . pack('n', $version);
    }
}
