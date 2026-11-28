<?php

declare(strict_types=1);

namespace Polder\Files;

/**
 * Kleiner ZIP-Schreiber zum Streamen (Ordner-Download), ohne Zwischendatei:
 * - Methode „stored“ (Dateien sind meist schon komprimiert; der Server spart CPU),
 * - Datendeskriptor (Bit 3): CRC-32 wird beim Streamen berechnet und nach den Daten geschrieben,
 * - UTF-8-Namen (Bit 11),
 * - ZIP64 je Eintrag, sobald eine Größe oder ein Offset 4 GiB erreicht, und ZIP64-Ende bei mehr als
 *   65535 Einträgen bzw. großem Verzeichnis.
 *
 * Die Größen aller Einträge sind vorher bekannt (Datenbank). Damit steht die Gesamtgröße schon vor dem
 * ersten Byte fest (Content-Length). Liefert eine Quelle eine andere Länge als angekündigt, bricht der
 * Stream mit einer Ausnahme ab (lieber ein abgebrochener Download als ein still kaputtes Archiv).
 */
final class ZipStream
{
    private const MAX32 = 0xFFFFFFFF;
    private const MAX16 = 0xFFFF;
    private const FLAG_DESCRIPTOR = 0x0008;
    private const FLAG_UTF8 = 0x0800;
    private const MADE_BY = (3 << 8) | 45; // Unix, ZIP 4.5

    /** Größe der Stücke, in denen das zentrale Verzeichnis ausgegeben wird */
    private const CENTRAL_CHUNK = 1_048_576;

    /**
     * Einträge kompakt (große Ordner: Hunderttausende Einträge bei memory_limit 256M):
     * pack('JJCn', Größe, mtime, Ordner?, Länge des Verweises) . Verweis . Name.
     *
     * @var list<string>
     */
    private array $entries = [];
    /** @var array<int, \Closure> Inhaltsquellen, die als Closure übergeben wurden (Index → Closure) */
    private array $closures = [];

    /**
     * @param \Closure(string, int): iterable<string>|null $source öffnet einen Verweis aus addFile() (z. B. Blob-ID)
     *        mit der angekündigten Größe; erst beim Streamen aufgerufen
     */
    public function __construct(private readonly \DateTimeZone $timezone, private readonly ?\Closure $source = null)
    {
    }

    public function addDirectory(string $path, int $mtime): void
    {
        $this->entries[] = pack('JJCn', 0, $mtime, 1, 0) . rtrim($path, '/') . '/';
    }

    /**
     * @param \Closure(): iterable<string>|string $open liefert den Inhalt in Stücken (erst beim Streamen aufgerufen) –
     *        oder ein Verweis, den die Quelle aus dem Konstruktor öffnet (spart Speicher je Eintrag)
     */
    public function addFile(string $path, int $size, int $mtime, \Closure|string $open): void
    {
        if (is_string($open) && ($this->source === null || strlen($open) > 0xFFFF)) {
            throw new \LogicException('ZIP: Verweis ohne Quelle bzw. zu lang');
        }
        $ref = is_string($open) ? $open : '';
        if ($open instanceof \Closure) {
            $this->closures[count($this->entries)] = $open;
        }
        $this->entries[] = pack('JJCn', $size, $mtime, 0, strlen($ref)) . $ref . $path;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** Genaue Größe des Archivs in Byte. */
    public function size(): int
    {
        $offset = 0;
        $central = 0;
        foreach ($this->entries as $raw) {
            $e = self::decode($raw);
            $zip64 = !$e['dir'] && $e['size'] >= self::MAX32;
            $offset64 = $offset >= self::MAX32;
            $nameLen = strlen($e['name']);
            $offset += 30 + $nameLen + ($zip64 ? 20 : 0) + $e['size'] + ($e['dir'] ? 0 : ($zip64 ? 24 : 16));
            $central += 46 + $nameLen + self::centralExtraLength($zip64, $offset64);
        }
        return $offset + $central + $this->endLength(count($this->entries), $offset, $central);
    }

    /** @return \Generator<int, string> */
    public function stream(): \Generator
    {
        $offset = 0;
        /** @var list<int> $crcs */
        $crcs = [];
        /** @var list<int> $offsets */
        $offsets = [];
        foreach ($this->entries as $i => $raw) {
            $e = self::decode($raw);
            $zip64 = !$e['dir'] && $e['size'] >= self::MAX32;
            [$time, $date] = $this->dosTime($e['mtime']);
            $flags = self::FLAG_UTF8 | ($e['dir'] ? 0 : self::FLAG_DESCRIPTOR);
            $version = $zip64 ? 45 : 20;
            $extra = $zip64 ? pack('vvPP', 0x0001, 16, 0, 0) : '';
            $sizeField = $zip64 ? self::MAX32 : 0;
            $local = pack('VvvvvvVVVvv', 0x04034b50, $version, $flags, 0, $time, $date, 0, $sizeField, $sizeField, strlen($e['name']), strlen($extra))
                . $e['name'] . $extra;
            $offsets[] = $offset;
            yield $local;
            $offset += strlen($local);

            $crc = 0;
            if (!$e['dir']) {
                $ctx = hash_init('crc32b');
                $written = 0;
                if ($e['size'] > 0) {
                    $chunks = isset($this->closures[$i]) ? ($this->closures[$i])() : ($this->source === null ? [] : ($this->source)($e['ref'], $e['size']));
                    foreach ($chunks as $chunk) {
                        if ($chunk === '') {
                            continue;
                        }
                        $written += strlen($chunk);
                        if ($written > $e['size']) {
                            throw new \RuntimeException('ZIP: Inhalt länger als angekündigt');
                        }
                        hash_update($ctx, $chunk);
                        yield $chunk;
                    }
                }
                if ($written !== $e['size']) {
                    throw new \RuntimeException('ZIP: Inhalt kürzer als angekündigt');
                }
                $offset += $written;
                $crc = (int) unpack('N', hash_final($ctx, true))[1];
                $descriptor = $zip64
                    ? pack('VVPP', 0x08074b50, $crc, $e['size'], $e['size'])
                    : pack('VVVV', 0x08074b50, $crc, $e['size'], $e['size']);
                yield $descriptor;
                $offset += strlen($descriptor);
            }
            $crcs[] = $crc;
        }

        // Zentrales Verzeichnis stückweise (nicht als ein großer String im Speicher)
        $cdOffset = $offset;
        $cdSize = 0;
        $buffer = '';
        foreach ($this->entries as $i => $raw) {
            $e = self::decode($raw);
            $zip64 = !$e['dir'] && $e['size'] >= self::MAX32;
            [$time, $date] = $this->dosTime($e['mtime']);
            $flags = self::FLAG_UTF8 | ($e['dir'] ? 0 : self::FLAG_DESCRIPTOR);
            $version = $zip64 ? 45 : 20;
            $entryOffset = $offsets[$i];
            $offset64 = $entryOffset >= self::MAX32;
            $cExtra = '';
            if ($zip64 || $offset64) {
                $data = ($zip64 ? pack('PP', $e['size'], $e['size']) : '') . ($offset64 ? pack('P', $entryOffset) : '');
                $cExtra = pack('vv', 0x0001, strlen($data)) . $data;
            }
            $attr = $e['dir'] ? ((0o40755 << 16) | 0x10) : (0o100644 << 16);
            $buffer .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                self::MADE_BY,
                ($zip64 || $offset64) ? 45 : $version,
                $flags,
                0,
                $time,
                $date,
                $crcs[$i],
                $zip64 ? self::MAX32 : $e['size'],
                $zip64 ? self::MAX32 : $e['size'],
                strlen($e['name']),
                strlen($cExtra),
                0,
                0,
                0,
                $attr,
                $offset64 ? self::MAX32 : $entryOffset,
            ) . $e['name'] . $cExtra;
            if (strlen($buffer) >= self::CENTRAL_CHUNK) {
                $cdSize += strlen($buffer);
                yield $buffer;
                $buffer = '';
            }
        }
        $cdSize += strlen($buffer);
        if ($buffer !== '') {
            yield $buffer;
        }
        yield $this->end(count($this->entries), $cdOffset, $cdSize);
    }

    /** @return array{size: int, mtime: int, dir: bool, ref: string, name: string} */
    private static function decode(string $raw): array
    {
        $h = unpack('Jsize/Jmtime/Cdir/nref', $raw);
        if ($h === false) {
            throw new \LogicException('ZIP: Eintrag beschädigt');
        }
        $ref = (int) $h['ref'];
        return [
            'size' => (int) $h['size'],
            'mtime' => (int) $h['mtime'],
            'dir' => $h['dir'] === 1,
            'ref' => (string) substr($raw, 19, $ref),
            'name' => (string) substr($raw, 19 + $ref),
        ];
    }

    private static function centralExtraLength(bool $zip64, bool $offset64): int
    {
        $n = ($zip64 ? 16 : 0) + ($offset64 ? 8 : 0);
        return $n === 0 ? 0 : 4 + $n;
    }

    private function endLength(int $count, int $cdOffset, int $cdSize): int
    {
        return (self::needsZip64End($count, $cdOffset, $cdSize) ? 56 + 20 : 0) + 22;
    }

    private static function needsZip64End(int $count, int $cdOffset, int $cdSize): bool
    {
        return $count >= self::MAX16 || $cdOffset >= self::MAX32 || $cdSize >= self::MAX32;
    }

    private function end(int $count, int $cdOffset, int $cdSize): string
    {
        $out = '';
        if (self::needsZip64End($count, $cdOffset, $cdSize)) {
            $zip64EndOffset = $cdOffset + $cdSize;
            $out .= pack('VPvvVVPPPP', 0x06064b50, 44, self::MADE_BY, 45, 0, 0, $count, $count, $cdSize, $cdOffset);
            $out .= pack('VVPV', 0x07064b50, 0, $zip64EndOffset, 1);
            // Nur übergelaufene Felder auf den Platzhalter setzen, der Rest bleibt lesbar für alte Programme
            $n = min($count, self::MAX16);
            return $out . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, min($cdSize, self::MAX32), min($cdOffset, self::MAX32), 0);
        }
        return pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cdSize, $cdOffset, 0);
    }

    /** @return array{0: int, 1: int} [DOS-Zeit, DOS-Datum] in der eingestellten Zeitzone */
    private function dosTime(int $unix): array
    {
        $t = (new \DateTimeImmutable('@' . $unix))->setTimezone($this->timezone);
        $year = (int) $t->format('Y');
        if ($year < 1980) {
            return [0, (0 << 9) | (1 << 5) | 1];
        }
        if ($year > 2107) {
            return [(23 << 11) | (59 << 5) | 29, (127 << 9) | (12 << 5) | 31];
        }
        $time = ((int) $t->format('G') << 11) | ((int) $t->format('i') << 5) | intdiv((int) $t->format('s'), 2);
        $date = (($year - 1980) << 9) | ((int) $t->format('n') << 5) | (int) $t->format('j');
        return [$time, $date];
    }
}
