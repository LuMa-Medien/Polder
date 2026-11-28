<?php

declare(strict_types=1);

namespace Polder\Crypto;

/**
 * Vorschau-Paket „LMP1“ (Spezifikation: docs/FORMATE.md).
 *
 *   0   "LMP1"            4
 *   4   Version (1)       u8
 *   5   Flags (0)         u8
 *   6   KEK-Version       u16 BE
 *   8   Paket-ID          16
 *   24  verschl. DEK      72  (AD = Bytes 0..24)
 *   96  Nonce-Präfix      16
 *   112 Einträge: u32 BE Länge ‖ AEAD(DEK, Präfix ‖ u64 BE i, AD = Paket-ID ‖ u64 BE i)
 *       Klartext eines Eintrags: Medien-ID (16) ‖ Variante (u8: 0 thumb, 1 large) ‖ Bilddaten
 *   …   Index: AEAD(DEK, Präfix ‖ FF…FF, AD = Paket-ID ‖ "index"), Klartext JSON
 *   Ende: u64 BE Index-Offset ‖ u32 BE Index-Länge ‖ "LMPE"
 */
final class PackFormat
{
    public const MAGIC = 'LMP1';
    public const END_MAGIC = 'LMPE';
    public const HEADER = 112;
    public const VARIANTS = ['thumb' => 0, 'large' => 1];
    private const WRAP_OFFSET = 24;

    /** KEK-Version aus dem Paketkopf (Bytes 6..8). */
    public static function kekVersion(string $path): int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new ReadFailedException("Paket nicht lesbar: $path");
        }
        try {
            $head = LmcFormat::readExact($fh, 8);
        } finally {
            fclose($fh);
        }
        if (substr($head, 0, 4) !== self::MAGIC) {
            throw new CryptoException('Kein LMP1-Paket');
        }
        return (int) unpack('n', substr($head, 6, 2))[1];
    }

    /**
     * Ersetzt den Hauptschlüssel eines LMP1-Kopfes (Schlüsselrotation) direkt in der Datei:
     * tauscht Bytes 6..8 (KEK-Version) und 24..96 (verschlüsselter DEK, AD = Bytes 0..24 mit neuer Version).
     * Einträge und Index bleiben unverändert (ihre AD enthält nur Paket-ID und Index).
     */
    public static function rewrap(string $path, KeyRing $keys, int $newVersion): void
    {
        $fh = fopen($path, 'r+b');
        if ($fh === false) {
            throw new CryptoException("Paket nicht beschreibbar: $path");
        }
        try {
            $head = LmcFormat::readExact($fh, self::WRAP_OFFSET + KeyRing::WRAPPED_DEK_BYTES);
            if (substr($head, 0, 4) !== self::MAGIC) {
                throw new CryptoException('Kein LMP1-Paket');
            }
            $oldVersion = (int) unpack('n', substr($head, 6, 2))[1];
            if ($oldVersion === $newVersion) {
                return;
            }
            $oldAd = substr($head, 0, self::WRAP_OFFSET);
            $dek = $keys->unwrap(substr($head, self::WRAP_OFFSET), $oldAd, $oldVersion);
            $newAd = substr($oldAd, 0, 6) . pack('n', $newVersion) . substr($oldAd, 8);
            $wrapped = $keys->wrap($dek, $newAd, $newVersion);
            sodium_memzero($dek);
            fseek($fh, 0);
            LmcFormat::write($fh, $newAd . $wrapped);
            fflush($fh);
            fsync($fh);
        } finally {
            fclose($fh);
        }
    }
}
