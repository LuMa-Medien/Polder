<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Dateiformat „LMC1“ für Originale (Spezifikation: docs/FORMATE.md).
 *
 *   0   "LMC1"            4
 *   4   Version (1)       u8
 *   5   Flags (0)         u8
 *   6   KEK-Version       u16 BE
 *   8   Datei-ID          16 (UUID binär)
 *   24  Chunkgröße        u32 BE
 *   28  Klartextgröße     u64 BE
 *   36  verschl. DEK      72  (AD = Bytes 0..36)
 *   108 Nonce-Präfix      16
 *   124 Metadatenlänge    u32 BE
 *   128 Metadaten (AEAD, Nonce = Präfix ‖ FFFFFFFFFFFFFFFF, AD = Bytes 0..6 ‖ 8..36 ‖ 108..128;
 *       KEK-Version und verschl. DEK sind ausgenommen, damit eine Schlüsselrotation nur den Kopf tauscht)
 *   …   Chunks: AEAD(DEK, Präfix ‖ u64 BE i, AD = Datei-ID ‖ u64 BE i ‖ u8 letzter)
 *
 * Version 2 („geteilte Ablage“, Direktmodus für sehr große Dateien): gleicher Kopf, aber Byte 5 ist der
 * Segment-Exponent e (0..MAX_SEGMENT_EXP) statt der Flags, und die Kopfdatei endet nach den Metadaten. Die Chunks
 * liegen in Segmentdateien <name>.s<k> (k = 0, 1, …): Segment k enthält die Chunks k·2^e … (k+1)·2^e − 1,
 * aneinandergereiht wie in Version 1. Chunk-Verschlüsselung, Nonce und AD sind identisch. Dateien der Version 1
 * bleiben unverändert gültig und lesbar.
 */
final class LmcFormat
{
    public const MAGIC = 'LMC1';
    public const VERSION = 1;
    /** Geteilte Ablage: Kopfdatei + Segmentdateien (Direktmodus, docs/FORMATE.md). */
    public const VERSION_SEGMENTED = 2;
    /** Größter Segment-Exponent: höchstens 2^10 Chunks (1 GiB bei 1-MiB-Chunks) je Segmentdatei. */
    public const MAX_SEGMENT_EXP = 10;
    public const DEFAULT_CHUNK = 1048576;
    public const FIXED_HEADER = 128;
    /** Kopf ohne Metadatenlänge (Bytes 0..124): steht bis zum Schreiben der Kopfdatei in der Datenbank. */
    public const PRE_HEADER = 124;
    public const TAG = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
    private const WRAP_OFFSET = 36;
    private const META_NONCE_SUFFIX = "\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF";

    /**
     * Verschlüsselt $src (Klartext-Datei) nach $dst (offener Stream).
     *
     * @param array<string, mixed> $meta wird verschlüsselt im Kopf abgelegt (Wiederherstellung ohne DB)
     * @return array{size_enc: int, sha256: string} sha256 = Klartext-Hash (binär)
     * @param resource $dst
     */
    public static function encrypt(
        string $src,
        $dst,
        string $fileId,
        array $meta,
        KeyRing $keys,
        int $chunkSize = self::DEFAULT_CHUNK,
    ): array {
        $in = fopen($src, 'rb');
        if ($in === false) {
            throw new CryptoException("Quelldatei nicht lesbar: $src");
        }
        try {
            $plainSize = (int) fstat($in)['size'];
            ['pre' => $pre, 'dek' => $dek] = self::newHead($keys, $fileId, $plainSize, null, $chunkSize);
            $fid = Uuid::toBytes($fileId);
            $prefix = substr($pre, 108, 16);
            $written = self::writeHead($dst, $pre, $dek, $meta);

            $hash = hash_init('sha256');
            $chunks = self::chunkCount($plainSize, $chunkSize);
            for ($i = 0; $i < $chunks; $i++) {
                $plain = $plainSize === 0 ? '' : self::readExact($in, min($chunkSize, $plainSize - $i * $chunkSize));
                hash_update($hash, $plain);
                $ct = self::encryptChunk($dek, $fid, $prefix, $i, $i === $chunks - 1, $plain);
                self::write($dst, $ct);
                $written += strlen($ct);
            }
            if (fread($in, 1) !== '') {
                throw new CryptoException('Quelldatei hat sich während der Verschlüsselung verändert');
            }
            sodium_memzero($dek);
            return ['size_enc' => $written, 'sha256' => hash_final($hash, true)];
        } finally {
            fclose($in);
        }
    }

    /**
     * Neuer Kopf ohne Metadaten (Bytes 0..124) mit frischem DEK. $segmentExp = null: Version 1 (eine Datei),
     * sonst Version 2 (geteilte Ablage, Segmentdateien zu 2^$segmentExp Chunks).
     *
     * @return array{pre: string, dek: string} dek im Klartext (nach Gebrauch sodium_memzero)
     */
    public static function newHead(KeyRing $keys, string $fileId, int $plainSize, ?int $segmentExp, int $chunkSize = self::DEFAULT_CHUNK): array
    {
        if ($segmentExp !== null && ($segmentExp < 0 || $segmentExp > self::MAX_SEGMENT_EXP)) {
            throw new CryptoException('Ungültiger Segment-Exponent');
        }
        if ($plainSize < 0 || $chunkSize < 1024 || $chunkSize > 64 * 1048576) {
            throw new CryptoException('Ungültige Größe oder Chunkgröße');
        }
        $kekVersion = $keys->currentVersion();
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $head = self::MAGIC
            . pack('CCn', $segmentExp === null ? self::VERSION : self::VERSION_SEGMENTED, $segmentExp ?? 0, $kekVersion)
            . Uuid::toBytes($fileId) . pack('N', $chunkSize) . pack('J', $plainSize);
        $wrapped = $keys->wrap($dek, $head, $kekVersion);
        return ['pre' => $head . $wrapped . random_bytes(16), 'dek' => $dek];
    }

    /**
     * Felder eines Kopfes (mindestens PRE_HEADER Bytes) und entschlüsselter DEK.
     *
     * @return array{version: int, segment_exp: int|null, kek_version: int, fid: string, chunk_size: int, plain_size: int, prefix: string, dek: string}
     */
    public static function openHead(string $pre, KeyRing $keys): array
    {
        if (strlen($pre) < self::PRE_HEADER || substr($pre, 0, 4) !== self::MAGIC) {
            throw new CryptoException('Keine LMC1-Datei');
        }
        ['v' => $version, 'f' => $flags, 'k' => $kek] = unpack('Cv/Cf/nk', substr($pre, 4, 4));
        if ($version !== self::VERSION && $version !== self::VERSION_SEGMENTED) {
            throw new CryptoException("Nicht unterstützte Formatversion $version");
        }
        if ($version === self::VERSION_SEGMENTED && $flags > self::MAX_SEGMENT_EXP) {
            throw new CryptoException('Ungültiger Segment-Exponent');
        }
        $chunkSize = unpack('N', substr($pre, 24, 4))[1];
        if ($chunkSize < 1024 || $chunkSize > 64 * 1048576) {
            throw new CryptoException('Ungültige Chunkgröße');
        }
        return [
            'version' => $version,
            'segment_exp' => $version === self::VERSION_SEGMENTED ? $flags : null,
            'kek_version' => $kek,
            'fid' => substr($pre, 8, 16),
            'chunk_size' => $chunkSize,
            'plain_size' => unpack('J', substr($pre, 28, 8))[1],
            'prefix' => substr($pre, 108, 16),
            'dek' => $keys->unwrap(substr($pre, self::WRAP_OFFSET, KeyRing::WRAPPED_DEK_BYTES), substr($pre, 0, self::WRAP_OFFSET), $kek),
        ];
    }

    /**
     * Schreibt Kopf (erste PRE_HEADER Bytes von $pre) + Metadatenlänge + verschlüsselte Metadaten nach $dst.
     *
     * @param resource $dst
     * @param array<string, mixed> $meta
     * @return int geschriebene Bytes
     */
    public static function writeHead($dst, string $pre, string $dek, array $meta): int
    {
        $metaJson = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $fixed = substr($pre, 0, self::PRE_HEADER) . pack('N', strlen($metaJson) + self::TAG);
        $metaCt = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $metaJson,
            self::metaAd($fixed),
            substr($pre, 108, 16) . self::META_NONCE_SUFFIX,
            $dek,
        );
        self::write($dst, $fixed . $metaCt);
        return strlen($fixed) + strlen($metaCt);
    }

    /** Chiffrat von Chunk $i (Länge = Klartext + TAG). */
    public static function encryptChunk(string $dek, string $fid, string $prefix, int $i, bool $last, string $plain): string
    {
        return sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plain,
            $fid . pack('J', $i) . ($last ? "\x01" : "\x00"),
            $prefix . pack('J', $i),
            $dek,
        );
    }

    /** Version 2: Anzahl der Segmentdateien. */
    public static function segmentCount(int $plainSize, int $chunkSize, int $segmentExp): int
    {
        $per = 1 << $segmentExp;
        return intdiv(self::chunkCount($plainSize, $chunkSize) + $per - 1, $per);
    }

    /** Version 2: erwartete Länge (Chiffrat) von Segmentdatei $k. */
    public static function segmentSize(int $plainSize, int $chunkSize, int $segmentExp, int $k): int
    {
        $chunks = self::chunkCount($plainSize, $chunkSize);
        $first = $k << $segmentExp;
        $n = min(1 << $segmentExp, $chunks - $first);
        if ($k < 0 || $n <= 0) {
            throw new CryptoException("Segment $k außerhalb des Bereichs");
        }
        $plain = max(0, min($plainSize - $first * $chunkSize, $n * $chunkSize));
        return $plain + $n * self::TAG;
    }

    /** Version 2: Namensanhang der Segmentdatei $k („.s0“, „.s1“, …). */
    public static function segmentSuffix(int $k): string
    {
        if ($k < 0) {
            throw new CryptoException('Ungültiger Segmentindex');
        }
        return '.s' . $k;
    }

    /** Kopf ohne Metadaten (PRE_HEADER Bytes) auf einen anderen Hauptschlüssel umschlüsseln (Schlüsselrotation). */
    public static function rewrapPre(string $pre, KeyRing $keys, int $newVersion): string
    {
        $oldVersion = unpack('n', substr($pre, 6, 2))[1];
        if ($oldVersion === $newVersion) {
            return $pre;
        }
        $oldAd = substr($pre, 0, self::WRAP_OFFSET);
        $dek = $keys->unwrap(substr($pre, self::WRAP_OFFSET, KeyRing::WRAPPED_DEK_BYTES), $oldAd, $oldVersion);
        $newAd = substr($oldAd, 0, 6) . pack('n', $newVersion) . substr($oldAd, 8);
        $wrapped = $keys->wrap($dek, $newAd, $newVersion);
        sodium_memzero($dek);
        return $newAd . $wrapped . substr($pre, self::WRAP_OFFSET + KeyRing::WRAPPED_DEK_BYTES);
    }

    /** Associated Data der Metadaten: fester Kopf ohne KEK-Version und verschlüsselten DEK. */
    public static function metaAd(string $fixed): string
    {
        return substr($fixed, 0, 6) . substr($fixed, 8, 28) . substr($fixed, 108, 20);
    }

    /** Erwartete Dateigröße nach Verschlüsselung (ohne Metadaten-Kopf variabler Länge). */
    public static function chunkCount(int $plainSize, int $chunkSize): int
    {
        return $plainSize === 0 ? 1 : intdiv($plainSize + $chunkSize - 1, $chunkSize);
    }

    /** KEK-Version aus dem Dateikopf (Bytes 6..8). */
    public static function kekVersion(string $path): int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new ReadFailedException('Datei nicht lesbar');
        }
        try {
            $head = self::readExact($fh, 8);
        } finally {
            fclose($fh);
        }
        if (substr($head, 0, 4) !== self::MAGIC) {
            throw new CryptoException('Keine LMC1-Datei');
        }
        return (int) unpack('n', substr($head, 6, 2))[1];
    }

    /**
     * Ersetzt den Hauptschlüssel eines LMC1-Kopfes (Schlüsselrotation) direkt in der Datei.
     * Bei Version 2 betrifft das nur die (kleine) Kopfdatei, nie die Segmente.
     */
    public static function rewrap(string $path, KeyRing $keys, int $newVersion): void
    {
        $fh = fopen($path, 'r+b');
        if ($fh === false) {
            throw new CryptoException("Datei nicht beschreibbar: $path");
        }
        try {
            $head = self::readExact($fh, self::WRAP_OFFSET + KeyRing::WRAPPED_DEK_BYTES);
            if (substr($head, 0, 4) !== self::MAGIC) {
                throw new CryptoException('Keine LMC1-Datei');
            }
            $oldVersion = unpack('n', substr($head, 6, 2))[1];
            if ($oldVersion === $newVersion) {
                return;
            }
            $oldAd = substr($head, 0, self::WRAP_OFFSET);
            $dek = $keys->unwrap(substr($head, self::WRAP_OFFSET), $oldAd, $oldVersion);
            $newAd = substr($oldAd, 0, 6) . pack('n', $newVersion) . substr($oldAd, 8);
            $wrapped = $keys->wrap($dek, $newAd, $newVersion);
            sodium_memzero($dek);
            fseek($fh, 0);
            self::write($fh, $newAd . $wrapped);
            fflush($fh);
            fsync($fh);
        } finally {
            fclose($fh);
        }
    }

    /** @param resource $fh */
    public static function readExact($fh, int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $part = fread($fh, $len - strlen($buf));
            if ($part === false || $part === '') {
                throw new ReadFailedException('Unerwartetes Dateiende');
            }
            $buf .= $part;
        }
        return $buf;
    }

    /** @param resource $fh */
    public static function write($fh, string $data): void
    {
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $n = fwrite($fh, $off === 0 ? $data : substr($data, $off));
            if ($n === false || $n === 0) {
                throw new CryptoException('Schreiben fehlgeschlagen');
            }
            $off += $n;
        }
    }
}
