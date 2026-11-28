<?php

declare(strict_types=1);

namespace Polder\Media;

/**
 * Kleiner, begrenzter Leser für den Aufbau von MP4/MOV-Dateien (ISO BMFF / QuickTime), nur so weit, wie die gezielte
 * Teil-Entschlüsselung sehr großer Videos (Mp4PartialCopy) ihn braucht:
 *   - Top-Level-Boxen (ftyp, mdat, moov, free, uuid …) über eine Lesefunktion ablaufen – je Box nur der Kopf
 *     (8 bzw. 16 Byte bei 64-Bit-Größe; Größe 0 = bis zum Ende),
 *   - aus dem moov je Spur die Byte-Bereiche der Proben (Bilder, Ton) der ersten Sekunden bestimmen
 *     (stts, stss, stsc, stsz/stz2, stco/co64, Bearbeitungsliste elst).
 *
 * Robust gegen beschädigte oder manipulierte Dateien: jede Größe wird gegen die umgebende Box bzw. das Dateiende
 * geprüft, jede Schleife macht Fortschritt und ist begrenzt; Fehler ergeben eine Mp4Exception (nie eine
 * Endlosschleife oder einen Lesezugriff außerhalb der Daten).
 */
final class Mp4Boxes
{
    /** Boxen, mit denen eine MP4/MOV-Datei beginnen kann */
    public const FIRST_TYPES = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot', 'uuid'];
    private const MAX_TOP_LEVEL = 4096;
    private const MAX_CHILDREN = 100_000;
    private const MAX_TRACKS = 64;
    /** höchstens so viele Proben je Spur und Fenster (8K mit 120 Bildern/s: 360 in 3 s) */
    private const MAX_SAMPLES = 50_000;

    /** Beginnt $head (die ersten Bytes einer Datei) wie eine MP4/MOV-Datei? */
    public static function looksLikeMp4(string $head): bool
    {
        if (strlen($head) < 8) {
            return false;
        }
        $size = self::u32($head, 0);
        return in_array(substr($head, 4, 4), self::FIRST_TYPES, true) && ($size === 0 || $size === 1 || $size >= 8);
    }

    /**
     * Top-Level-Boxen bis $end ablaufen. Hinter der letzten gültigen Box darf Fremdes stehen (z. B. Kamera-Anhang
     * ohne Boxaufbau): Dort endet die Liste. Eine Box mit gültigem Typ, die über $end hinausreicht, ist vor dem moov
     * ein Fehler – außer mdat (abgebrochene Aufnahme), die wird gekürzt; hinter dem moov endet dort die Liste. Nach dem ersten moof hinter einem moov (fragmentiertes
     * MP4: alles Nötige steht vorn) wird nicht weiter gelesen.
     *
     * @param callable(int, int): string $read liest $length Bytes ab $offset (am Dateiende kürzer)
     * @return list<array{type: string, offset: int, header: int, size: int}>
     */
    public static function topLevel(callable $read, int $end): array
    {
        $boxes = [];
        $pos = 0;
        $moov = false;
        while ($end - $pos >= 8) {
            if (count($boxes) >= self::MAX_TOP_LEVEL) {
                throw new Mp4Exception('Zu viele Boxen auf oberster Ebene');
            }
            $h = $read($pos, (int) min(16, $end - $pos));
            if (strlen($h) < 8) {
                throw new Mp4Exception("Boxkopf bei $pos nicht lesbar");
            }
            $size = self::u32($h, 0);
            $type = substr($h, 4, 4);
            $header = 8;
            if (!self::validType($type)) {
                if ($boxes === []) {
                    throw new Mp4Exception('Kein MP4/MOV-Aufbau');
                }
                break;
            }
            if ($size === 1) {
                if (strlen($h) < 16) {
                    throw new Mp4Exception("Box $type: 64-Bit-Größe abgeschnitten");
                }
                $size = self::u64($h, 8);
                $header = 16;
            } elseif ($size === 0) {
                $size = $end - $pos;
            }
            if ($size < $header) {
                if ($boxes === []) {
                    throw new Mp4Exception("Box $type mit ungültiger Größe $size");
                }
                break;
            }
            if ($size > $end - $pos) {
                if ($moov && $type !== 'mdat') {
                    // Hinter dem moov: Kamera-Anhang, dessen Anfang nur wie ein Boxkopf aussieht (z. B. „inst“ bei
                    // Insta360 X5, wenn die Fußzeile nicht erkannt wird) – dort endet die Liste
                    break;
                }
                if ($type !== 'mdat') {
                    throw new Mp4Exception("Box $type reicht über das Dateiende");
                }
                $size = $end - $pos;
            }
            $boxes[] = ['type' => $type, 'offset' => $pos, 'header' => $header, 'size' => $size];
            $pos += $size;
            if ($type === 'moov') {
                $moov = true;
            } elseif ($type === 'moof' && $moov) {
                break;
            }
        }
        if ($boxes === []) {
            throw new Mp4Exception('Kein MP4/MOV-Aufbau');
        }
        return $boxes;
    }

    /**
     * Kind-Boxen im Bereich [$start, $end) von $data. Weniger als 8 Restbytes (QuickTime-Abschluss) werden ignoriert.
     *
     * @return list<array{type: string, start: int, end: int}> start = Beginn des Inhalts (nach dem Kopf), end exklusiv
     */
    public static function children(string $data, int $start, int $end): array
    {
        $end = min($end, strlen($data));
        $out = [];
        $pos = $start;
        while ($end - $pos >= 8) {
            if (count($out) >= self::MAX_CHILDREN) {
                throw new Mp4Exception('Zu viele Boxen');
            }
            $size = self::u32($data, $pos);
            $type = substr($data, $pos + 4, 4);
            $header = 8;
            if ($size === 1) {
                if ($end - $pos < 16) {
                    throw new Mp4Exception('64-Bit-Größe abgeschnitten');
                }
                $size = self::u64($data, $pos + 8);
                $header = 16;
            } elseif ($size === 0) {
                $size = $end - $pos;
            }
            if ($size < $header || $size > $end - $pos) {
                throw new Mp4Exception(sprintf('Box %s mit ungültiger Größe %d', self::printable($type), $size));
            }
            $out[] = ['type' => $type, 'start' => $pos + $header, 'end' => $pos + $size];
            $pos += $size;
        }
        return $out;
    }

    /**
     * Erste Box entlang $path (z. B. 'mdia', 'minf', 'stbl') unterhalb von $box.
     *
     * @param array{start: int, end: int} $box
     * @return array{type: string, start: int, end: int}|null
     */
    public static function find(string $data, array $box, string ...$path): ?array
    {
        $cur = null;
        foreach ($path as $type) {
            $found = null;
            foreach (self::children($data, ($cur ?? $box)['start'], ($cur ?? $box)['end']) as $c) {
                if ($c['type'] === $type) {
                    $found = $c;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $cur = $found;
        }
        return $cur;
    }

    /**
     * Byte-Bereiche aller Proben der ersten $seconds Sekunden jeder Spur (ab Beginn der Bearbeitungsliste, beginnend
     * beim vorangehenden Schlüsselbild) – genug für ein Standbild bei einem Sprung bis knapp vor $seconds und für die
     * Spurerkennung von ffprobe. Je Spur höchstens $maxBytesPerTrack.
     *
     * @param string $moov vollständige moov-Box (inkl. Kopf)
     * @return list<array{0: int, 1: int}> [Beginn, Ende exklusiv], sortiert und zusammengefasst
     */
    public static function sampleRanges(string $moov, float $seconds, int $maxBytesPerTrack): array
    {
        $top = self::children($moov, 0, strlen($moov));
        if ($top === [] || $top[0]['type'] !== 'moov') {
            throw new Mp4Exception('Keine moov-Box');
        }
        $ranges = [];
        $tracks = 0;
        foreach (self::children($moov, $top[0]['start'], $top[0]['end']) as $trak) {
            if ($trak['type'] !== 'trak') {
                continue;
            }
            if (++$tracks > self::MAX_TRACKS) {
                break;
            }
            foreach (self::trackRanges($moov, $trak, $seconds, $maxBytesPerTrack) as $r) {
                $ranges[] = $r;
            }
        }
        return self::merge($ranges);
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     * @return list<array{0: int, 1: int}>
     */
    public static function merge(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $out = [];
        foreach ($ranges as $r) {
            if ($r[1] <= $r[0]) {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $r[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $r[1]);
            } else {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * @param array{start: int, end: int} $trak
     * @return list<array{0: int, 1: int}>
     */
    private static function trackRanges(string $d, array $trak, float $seconds, int $maxBytes): array
    {
        $mdhd = self::find($d, $trak, 'mdia', 'mdhd');
        $stbl = self::find($d, $trak, 'mdia', 'minf', 'stbl');
        if ($mdhd === null || $stbl === null) {
            return [];
        }
        $timescale = self::u8($d, $mdhd['start'], $mdhd['end']) === 1
            ? self::u32($d, $mdhd['start'] + 20, $mdhd['end'])
            : self::u32($d, $mdhd['start'] + 12, $mdhd['end']);
        $box = [];
        foreach (self::children($d, $stbl['start'], $stbl['end']) as $c) {
            $box[$c['type']] ??= $c;
        }
        $sizes = $box['stsz'] ?? $box['stz2'] ?? null;
        $offsets = $box['stco'] ?? $box['co64'] ?? null;
        if ($timescale <= 0 || !isset($box['stts'], $box['stsc']) || $sizes === null || $offsets === null) {
            return [];
        }
        $sizeOf = self::sampleSizes($d, $sizes);
        $sampleCount = $sizeOf['count'];
        if ($sampleCount === 0) {
            return [];
        }
        $startTs = self::editStart($d, $trak);
        $endTs = $startTs + (int) ceil($seconds * $timescale);
        // Proben [first, last): von der Probe, die zu Beginn gezeigt wird, bis zur ersten hinter dem Fenster
        $first = max(0, self::sampleAt($d, $box['stts'], $startTs + 1) - 1);
        $last = max($first + 1, self::sampleAt($d, $box['stts'], $endTs));
        if (isset($box['stss'])) {
            $first = self::syncBefore($d, $box['stss'], $first);
        }
        $last = min($last, $sampleCount, $first + self::MAX_SAMPLES);
        if ($first >= $last) {
            return [];
        }

        $co64 = $offsets['type'] === 'co64';
        $chunkCount = self::u32($d, $offsets['start'] + 4, $offsets['end']);
        self::needEntries($offsets, 8, $chunkCount, $co64 ? 8 : 4);
        $stsc = $box['stsc'];
        $entries = self::u32($d, $stsc['start'] + 4, $stsc['end']);
        self::needEntries($stsc, 8, $entries, 12);

        $ranges = [];
        $bytes = 0;
        $sample = 0; // Index der ersten Probe im aktuellen Chunk
        for ($e = 0; $e < $entries; $e++) {
            $p = $stsc['start'] + 8 + 12 * $e;
            $firstChunk = self::u32($d, $p, $stsc['end']);
            $perChunk = self::u32($d, $p + 4, $stsc['end']);
            $nextChunk = $e + 1 < $entries ? self::u32($d, $p + 12, $stsc['end']) : $chunkCount + 1;
            if ($firstChunk < 1 || $nextChunk < $firstChunk || $perChunk > $sampleCount) {
                throw new Mp4Exception('Ungültige Chunk-Tabelle (stsc)');
            }
            $nextChunk = min($nextChunk, $chunkCount + 1);
            if ($perChunk === 0 || $nextChunk <= $firstChunk) {
                continue;
            }
            $runSamples = ($nextChunk - $firstChunk) * $perChunk;
            if ($sample + $runSamples <= $first) {
                $sample += $runSamples;
                continue;
            }
            $skip = intdiv(max(0, $first - $sample), $perChunk);
            $sample += $skip * $perChunk;
            for ($c = $firstChunk - 1 + $skip; $c < $nextChunk - 1; $c++) {
                $pos = $co64
                    ? self::u64($d, $offsets['start'] + 8 + 8 * $c, $offsets['end'])
                    : self::u32($d, $offsets['start'] + 8 + 4 * $c, $offsets['end']);
                if ($pos > 1 << 60) {
                    throw new Mp4Exception('Chunk-Position außerhalb des Bereichs');
                }
                $from = null;
                $to = 0;
                for ($k = 0; $k < $perChunk && $sample < $sampleCount; $k++, $sample++) {
                    $size = $sizeOf['fixed'] ?? self::sampleSize($d, $sizeOf, $sample);
                    if ($sample >= $first && $sample < $last) {
                        $from ??= $pos;
                        $to = $pos + $size;
                    }
                    $pos += $size;
                }
                if ($from !== null) {
                    $ranges[] = [$from, $to];
                    $bytes += $to - $from;
                }
                if ($sample >= $last || $sample >= $sampleCount || $bytes >= $maxBytes) {
                    return $ranges;
                }
            }
        }
        return $ranges;
    }

    /**
     * Beginn der Bearbeitungsliste (erster nicht leerer Eintrag, Medienzeit), sonst 0.
     *
     * @param array{start: int, end: int} $trak
     */
    private static function editStart(string $d, array $trak): int
    {
        $elst = self::find($d, $trak, 'edts', 'elst');
        if ($elst === null) {
            return 0;
        }
        $v1 = self::u8($d, $elst['start'], $elst['end']) === 1;
        $n = min(self::u32($d, $elst['start'] + 4, $elst['end']), 64);
        $entry = $v1 ? 20 : 12;
        for ($i = 0; $i < $n; $i++) {
            $p = $elst['start'] + 8 + $i * $entry;
            if ($p + $entry > $elst['end']) {
                break;
            }
            $t = $v1 ? self::u64($d, $p + 8, $elst['end'], true) : self::s32($d, $p + 4, $elst['end']);
            if ($t >= 0) {
                return min($t, 1 << 60);
            }
        }
        return 0;
    }

    /**
     * Index der ersten Probe mit Dekodierzeit ≥ $ts (stts); Probenzahl laut stts, wenn keine.
     *
     * @param array{start: int, end: int} $stts
     */
    private static function sampleAt(string $d, array $stts, int $ts): int
    {
        $n = self::u32($d, $stts['start'] + 4, $stts['end']);
        self::needEntries($stts, 8, $n, 8);
        $idx = 0;
        $dts = 0;
        for ($i = 0; $i < $n; $i++) {
            $count = self::u32($d, $stts['start'] + 8 + 8 * $i, $stts['end']);
            $delta = self::u32($d, $stts['start'] + 12 + 8 * $i, $stts['end']);
            if ($dts >= $ts) {
                return $idx;
            }
            if ($delta > 0) {
                $k = intdiv($ts - $dts + $delta - 1, $delta);
                if ($k < $count) {
                    return $idx + $k;
                }
            }
            $idx += $count;
            $dts += $count * $delta;
        }
        return $idx;
    }

    /**
     * Letztes Schlüsselbild (stss, 1-basiert) mit Index ≤ $sample; ohne passendes das erste.
     *
     * @param array{start: int, end: int} $stss
     */
    private static function syncBefore(string $d, array $stss, int $sample): int
    {
        $n = self::u32($d, $stss['start'] + 4, $stss['end']);
        self::needEntries($stss, 8, $n, 4);
        if ($n === 0) {
            return $sample;
        }
        $lo = 0;
        $hi = $n - 1;
        $best = self::u32($d, $stss['start'] + 8, $stss['end']) - 1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $s = self::u32($d, $stss['start'] + 8 + 4 * $mid, $stss['end']) - 1;
            if ($s <= $sample) {
                $best = $s;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        return max(0, min($best, $sample));
    }

    /**
     * @param array{type: string, start: int, end: int} $box stsz oder stz2
     * @return array{count: int, fixed: ?int, bits: int, table: int, end: int}
     */
    private static function sampleSizes(string $d, array $box): array
    {
        if ($box['type'] === 'stsz') {
            $fixed = self::u32($d, $box['start'] + 4, $box['end']);
            $count = self::u32($d, $box['start'] + 8, $box['end']);
            if ($fixed === 0) {
                self::needEntries($box, 12, $count, 4);
            }
            return ['count' => $count, 'fixed' => $fixed === 0 ? null : $fixed, 'bits' => 32, 'table' => $box['start'] + 12, 'end' => $box['end']];
        }
        $bits = self::u8($d, $box['start'] + 7, $box['end']);
        if (!in_array($bits, [4, 8, 16], true)) {
            throw new Mp4Exception('Ungültige Feldgröße in stz2');
        }
        $count = self::u32($d, $box['start'] + 8, $box['end']);
        if ($box['start'] + 12 + intdiv($count * $bits + 7, 8) > $box['end']) {
            throw new Mp4Exception('Tabelle stz2 abgeschnitten');
        }
        return ['count' => $count, 'fixed' => null, 'bits' => $bits, 'table' => $box['start'] + 12, 'end' => $box['end']];
    }

    /** @param array{count: int, fixed: ?int, bits: int, table: int, end: int} $s */
    private static function sampleSize(string $d, array $s, int $i): int
    {
        return match ($s['bits']) {
            32 => self::u32($d, $s['table'] + 4 * $i, $s['end']),
            16 => self::u16($d, $s['table'] + 2 * $i, $s['end']),
            8 => self::u8($d, $s['table'] + $i, $s['end']),
            default => (self::u8($d, $s['table'] + intdiv($i, 2), $s['end']) >> ($i % 2 === 0 ? 4 : 0)) & 0x0f,
        };
    }

    /** @param array{type?: string, start: int, end: int} $box */
    private static function needEntries(array $box, int $headerBytes, int $count, int $entryBytes): void
    {
        if ($box['start'] + $headerBytes + $count * $entryBytes > $box['end']) {
            throw new Mp4Exception(sprintf('Tabelle %s abgeschnitten', self::printable($box['type'] ?? '?')));
        }
    }

    private static function validType(string $type): bool
    {
        return strlen($type) === 4 && preg_match('/^[a-zA-Z0-9 \xA9]{4}$/', $type) === 1;
    }

    private static function printable(string $type): string
    {
        return (string) preg_replace('/[^\x20-\x7e]/', '?', $type);
    }

    private static function u8(string $d, int $p, ?int $end = null): int
    {
        self::need($d, $p, 1, $end);
        return ord($d[$p]);
    }

    private static function u16(string $d, int $p, ?int $end = null): int
    {
        self::need($d, $p, 2, $end);
        return (int) unpack('n', $d, $p)[1];
    }

    private static function u32(string $d, int $p, ?int $end = null): int
    {
        self::need($d, $p, 4, $end);
        return (int) unpack('N', $d, $p)[1];
    }

    private static function s32(string $d, int $p, ?int $end = null): int
    {
        $v = self::u32($d, $p, $end);
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    /** 64 Bit; Werte ab 2^63 sind ungültig (außer $signed: dann negativ, z. B. leerer elst-Eintrag). */
    private static function u64(string $d, int $p, ?int $end = null, bool $signed = false): int
    {
        self::need($d, $p, 8, $end);
        $v = (int) unpack('J', $d, $p)[1];
        if ($v < 0 && !$signed) {
            throw new Mp4Exception('64-Bit-Wert außerhalb des Bereichs');
        }
        return $v;
    }

    private static function need(string $d, int $p, int $len, ?int $end): void
    {
        if ($p < 0 || $p + $len > min(strlen($d), $end ?? PHP_INT_MAX)) {
            throw new Mp4Exception('Box abgeschnitten');
        }
    }
}
