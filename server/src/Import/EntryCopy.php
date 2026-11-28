<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Import\Source\ImportSource;
use Polder\Storage\DirectBlob;
use Polder\Storage\DirectStore;
use Polder\I18n\Translator;

/**
 * Liest einen Eintrag einer Importquelle als Stream (nie ganz in den Speicher) und prüft dabei
 * Größe (Schutz vor Zip-Bomben) und CRC-32 gegen die ZIP-Angabe; nebenbei entsteht der SHA-256.
 */
final class EntryCopy
{
    public const CHUNK = 1_048_576;

    /**
     * Eintrag nach $tmp kopieren (Datei wird neu angelegt, mit fsync). Bei Fehler wird $tmp entfernt.
     *
     * @return string SHA-256 binär
     */
    public static function toFile(ImportSource $src, string $entryName, string $tmp, int $expectedSize, ?string $writeError = null): string
    {
        $writeError ??= Translator::t('import.io.write_spool');
        $out = @fopen($tmp, 'xb');
        if ($out === false) {
            throw new \RuntimeException(Translator::t('import.io.spool_create', ['path' => $tmp]));
        }
        try {
            $sha = self::stream($src, $entryName, $out, $expectedSize, $writeError);
            fflush($out);
            fsync($out);
        } catch (\Throwable $e) {
            fclose($out);
            @unlink($tmp);
            throw $e;
        }
        fclose($out);
        return $sha;
    }

    /**
     * Direktmodus (sehr große Einträge): Eintrag beim Lesen verschlüsseln und als Segmente direkt auf die Storage Box
     * schreiben – ohne Spool-Kopie. Prüfungen wie toFile() (Größe, CRC-32). Bei einem Fehler wird die Übertragung
     * verworfen (Segmente werden gelöscht) und die Ausnahme weitergereicht; ein späterer Versuch beginnt von vorn.
     *
     * @param (callable(): void)|null $tick nach jedem Segment (Heartbeat des Laufs)
     * @return array{direct: DirectBlob, sha: string} sha = SHA-256 binär
     */
    public static function toDirect(ImportSource $src, string $entryName, int $expectedSize, DirectStore $direct, int $userId, ?callable $tick = null): array
    {
        $row = $direct->begin($userId, $expectedSize);
        $blobId = (string) $row['blob_id'];
        $segBytes = $direct->segmentBytes((int) $row['segment_exp']);
        $writer = null;
        try {
            $writer = $direct->writer($row, 0);
            $segments = 0;
            $sha = self::stream($src, $entryName, function (string $buf) use ($writer, $direct, $blobId, $segBytes, $expectedSize, $tick, &$segments): void {
                $writer->push($buf);
                $done = count($writer->committed());
                if ($done > $segments) {
                    $segments = $done;
                    // Fortschritt vermerken: Reservierung auf der Box, Erkennen liegengebliebener Übertragungen
                    if (!$direct->recordFlush($blobId, min($expectedSize, $done * $segBytes), null)) {
                        throw new \RuntimeException(Translator::t('import.io.direct_discarded'));
                    }
                    if ($tick !== null) {
                        $tick();
                    }
                }
            }, $expectedSize, Translator::t('import.io.write_box'));
            if ($writer->hasOpenSegment() || $writer->offset() !== $expectedSize) {
                throw new \RuntimeException(Translator::t('import.io.direct_incomplete'));
            }
        } catch (\Throwable $e) {
            $writer?->abort();
            $direct->discard([$blobId]);
            throw $e;
        }
        $fresh = $direct->row($blobId) ?? throw new \RuntimeException(Translator::t('import.io.direct_vanished'));
        return ['direct' => DirectBlob::fromRow($fresh), 'sha' => $sha];
    }

    /** Nur den SHA-256 eines Eintrags bestimmen (mit denselben Prüfungen). */
    public static function hash(ImportSource $src, string $entryName, int $expectedSize): string
    {
        return self::stream($src, $entryName, null, $expectedSize, '');
    }

    /**
     * Eintrag in den offenen Handle $out schreiben (null = nur lesen, callable = Stücke weiterreichen). Bei einem
     * Fehler ist $out unvollständig beschrieben – aufräumen muss der Aufrufer.
     *
     * @param resource|(callable(string): void)|null $out
     * @return string SHA-256 binär
     */
    public static function stream(ImportSource $src, string $entryName, $out, int $expectedSize, string $writeError): string
    {
        $in = $src->open($entryName);
        $sha = hash_init('sha256');
        $crc = hash_init('crc32b');
        $n = 0;
        try {
            while (true) {
                error_clear_last();
                // höchstens 1 Byte über die erwartete Größe lesen: Überschreitung sofort erkennen (Zip-Bombe)
                $buf = @fread($in, (int) max(1, min(self::CHUNK, $expectedSize - $n + 1)));
                if ($buf === false) {
                    $why = error_get_last()['message'] ?? '';
                    throw new \RuntimeException(Translator::t('import.io.read_error', ['why' => $why !== '' ? " ($why)" : '']));
                }
                if ($buf === '') {
                    break;
                }
                $len = strlen($buf);
                if ($n + $len > $expectedSize) {
                    throw new \RuntimeException(Translator::t('import.io.too_big', ['size' => $expectedSize]));
                }
                hash_update($sha, $buf);
                hash_update($crc, $buf);
                if (is_callable($out)) {
                    $out($buf);
                } elseif ($out !== null) {
                    self::writeAll($out, $buf, $writeError);
                }
                $n += $len;
            }
        } finally {
            fclose($in);
        }
        $info = $src->stat($entryName);
        if ($n !== $expectedSize) {
            throw new \RuntimeException(Translator::t('import.io.incomplete', ['n' => $n, 'size' => $expectedSize]));
        }
        if ($info !== null && $info->crc !== null && hash_final($crc) !== sprintf('%08x', $info->crc & 0xFFFFFFFF)) {
            throw new \RuntimeException(Translator::t('import.io.crc'));
        }
        return hash_final($sha, true);
    }

    /** @param resource $out */
    public static function writeAll($out, string $data, string $error): void
    {
        $off = 0;
        $len = strlen($data);
        while ($off < $len) {
            $w = @fwrite($out, $off === 0 ? $data : substr($data, $off));
            if ($w === false || $w === 0) {
                throw new WriteFailed($error);
            }
            $off += $w;
        }
    }
}
