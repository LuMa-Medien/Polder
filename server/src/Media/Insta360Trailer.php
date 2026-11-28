<?php

declare(strict_types=1);

namespace Polder\Media;

/**
 * Liest den Kamera-Anhang am Ende von Insta360-Dateien (.insv, .insp, auch .lrv/.mp4 mancher Modelle).
 *
 * Aufbau (wie exiftool QuickTimeStream.pl ProcessInsta360 und telemetry-parser): die letzten 78 Byte sind
 *   [Kennung u16 LE][Länge u32 LE] des letzten Eintrags ‖ 32 Byte Füllung ‖ Anhanglänge u32 LE ‖ Version u32 LE
 *   ‖ Magic „8db42d694ccc418790edff439fe026bf“ (32 Byte ASCII).
 * Davor liegen die Einträge rückwärts: Daten (Länge) direkt vor ihrem 6-Byte-Kopf [Kennung][Länge], davor der
 * Kopf des vorherigen Eintrags. Gelesen wird nur Eintrag 0x101 (Protobuf „ExtraMetadata“: Feld 2 Kameramodell,
 * 3 Firmware, 5 „offset“ = Linsenkalibrierung, 44 Auflösung); Bewegungsdaten (0x300), GPS (0x700) u. a. bleiben
 * unberührt.
 *
 * Robust gegen manipulierte Dateien: alle Längen werden gegen Datei- und Anhanggröße geprüft, höchstens
 * MAX_RECORDS Einträge, der Metadateneintrag höchstens MAX_META_BYTES, Zeichenketten gekürzt; jeder Fehler
 * ergibt null (kein Abbruch der Metadaten-Erkennung).
 */
final class Insta360Trailer
{
    public const MAGIC = '8db42d694ccc418790edff439fe026bf';
    private const TAIL = 78;
    private const MAX_RECORDS = 256;
    private const MAX_META_BYTES = 1_048_576;
    private const MAX_STRING = 1024;
    private const RECORD_META = 0x101;

    /**
     * @return array{camera: ?string, firmware: ?string, offset: ?string, resolution: ?array{0: int, 1: int}}|null
     *         null = kein (gültiger) Insta360-Anhang
     */
    public static function read(string $path): ?array
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            return self::readFrom($fh);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @param resource $fh
     * @return array{camera: ?string, firmware: ?string, offset: ?string, resolution: ?array{0: int, 1: int}}|null
     */
    public static function readFrom($fh): ?array
    {
        $stat = fstat($fh);
        $fileSize = is_array($stat) ? (int) $stat['size'] : 0;
        return self::readWith(self::streamReader($fh), $fileSize);
    }

    /**
     * Wie readFrom(), aber über eine Lesefunktion – liest nur die Fußzeile, die Köpfe der Einträge (je 6 Byte, vom
     * Ende her) und den Metadateneintrag; große Einträge (Bewegungsdaten) werden übersprungen, nie gelesen.
     *
     * @param callable(int, int): ?string $read genau $length Bytes ab $offset oder null
     * @return array{camera: ?string, firmware: ?string, offset: ?string, resolution: ?array{0: int, 1: int}}|null
     */
    public static function readWith(callable $read, int $fileSize): ?array
    {
        $trailerLen = self::length($read, $fileSize);
        if ($trailerLen === null) {
            return null;
        }
        $tail = $read($fileSize - self::TAIL, self::TAIL);
        if ($tail === null) {
            return null;
        }
        $trailerStart = $fileSize - $trailerLen;
        // Position des aktuellen Eintragskopfs (6 Byte) relativ zum Dateianfang
        $headPos = $fileSize - self::TAIL;
        $head = substr($tail, 0, 6);
        for ($i = 0; $i < self::MAX_RECORDS; $i++) {
            $id = self::u16(substr($head, 0, 2));
            $len = self::u32(substr($head, 2, 4));
            $dataPos = $headPos - $len;
            if ($len > $trailerLen || $dataPos < $trailerStart) {
                return null;
            }
            if ($id === self::RECORD_META) {
                if ($len > self::MAX_META_BYTES) {
                    return null;
                }
                $data = $len === 0 ? '' : $read($dataPos, $len);
                return $data === null ? null : self::parseMeta($data);
            }
            if ($id === 0 && $len === 0) {
                break;
            }
            $headPos = $dataPos - 6;
            if ($headPos < $trailerStart) {
                break;
            }
            $head = $read($headPos, 6);
            if ($head === null) {
                break;
            }
        }
        // Anhang vorhanden, aber ohne lesbaren Metadateneintrag: trotzdem eine Insta360-Datei
        return ['camera' => null, 'firmware' => null, 'offset' => null, 'resolution' => null];
    }

    /**
     * Länge des Anhangs (inklusive Fußzeile) laut Fußzeile, null ohne gültigen Anhang. Die MP4-Boxen enden davor.
     *
     * @param callable(int, int): ?string $read genau $length Bytes ab $offset oder null
     */
    public static function length(callable $read, int $fileSize): ?int
    {
        if ($fileSize < self::TAIL) {
            return null;
        }
        $tail = $read($fileSize - self::TAIL, self::TAIL);
        if ($tail === null || strlen($tail) !== self::TAIL || substr($tail, -32) !== self::MAGIC) {
            return null;
        }
        $trailerLen = self::u32(substr($tail, 38, 4));
        // Der Anhang umfasst die Fußzeile selbst; mehr als die Datei kann er nicht sein
        return $trailerLen < self::TAIL || $trailerLen > $fileSize ? null : $trailerLen;
    }

    /**
     * @param resource $fh
     * @return callable(int, int): ?string
     */
    private static function streamReader($fh): callable
    {
        return static fn (int $offset, int $length): ?string => fseek($fh, $offset) === 0 ? self::readExact($fh, $length) : null;
    }

    /**
     * Protobuf (nur die benötigten Felder, unbekannte werden übersprungen).
     *
     * @return array{camera: ?string, firmware: ?string, offset: ?string, resolution: ?array{0: int, 1: int}}
     */
    public static function parseMeta(string $data): array
    {
        $out = ['camera' => null, 'firmware' => null, 'offset' => null, 'resolution' => null];
        $pos = 0;
        $n = strlen($data);
        $guard = 0;
        while ($pos < $n && $guard++ < 10_000) {
            $key = self::varint($data, $pos);
            if ($key === null) {
                break;
            }
            $field = $key >> 3;
            $wire = $key & 7;
            if ($wire === 0) {
                if (self::varint($data, $pos) === null) {
                    break;
                }
            } elseif ($wire === 1) {
                $pos += 8;
            } elseif ($wire === 5) {
                $pos += 4;
            } elseif ($wire === 2) {
                $len = self::varint($data, $pos);
                if ($len === null || $len < 0 || $pos + $len > $n) {
                    break;
                }
                $value = substr($data, $pos, $len);
                $pos += $len;
                match ($field) {
                    2 => $out['camera'] = self::text($value),
                    3 => $out['firmware'] = self::text($value),
                    5 => $out['offset'] = self::text($value),
                    44 => $out['resolution'] = self::vector2($value),
                    default => null,
                };
            } else {
                break; // Gruppen (3/4) und Unbekanntes: Rest nicht mehr deutbar
            }
        }
        return $out;
    }

    /**
     * Linsenkalibrierung „offset“: Anzahl Linsen, je Linse cx, cy, Radius, Gieren, Nicken, Rollen, danach
     * Rohbildbreite und -höhe (Bildkoordinaten des Sensors). null, wenn das Format nicht passt.
     *
     * @return array{lenses: list<array{cx: float, cy: float, r: float, yaw: float, pitch: float, roll: float}>, width: ?int, height: ?int}|null
     */
    public static function parseOffset(?string $offset): ?array
    {
        if ($offset === null || $offset === '' || strlen($offset) > self::MAX_STRING) {
            return null;
        }
        $parts = explode('_', $offset);
        $count = $parts[0];
        if (!ctype_digit($count) || (int) $count < 1 || (int) $count > 4 || count($parts) < 1 + 6 * (int) $count) {
            return null;
        }
        $lenses = [];
        for ($l = 0; $l < (int) $count; $l++) {
            $v = array_slice($parts, 1 + 6 * $l, 6);
            foreach ($v as $x) {
                if (!is_numeric($x) || !is_finite((float) $x) || abs((float) $x) > 1e6) {
                    return null;
                }
            }
            $lenses[] = ['cx' => (float) $v[0], 'cy' => (float) $v[1], 'r' => (float) $v[2], 'yaw' => (float) $v[3], 'pitch' => (float) $v[4], 'roll' => (float) $v[5]];
        }
        $rest = array_slice($parts, 1 + 6 * (int) $count);
        $w = isset($rest[0]) && ctype_digit($rest[0]) && (int) $rest[0] > 0 && (int) $rest[0] <= 100_000 ? (int) $rest[0] : null;
        $h = isset($rest[1]) && ctype_digit($rest[1]) && (int) $rest[1] > 0 && (int) $rest[1] <= 100_000 ? (int) $rest[1] : null;
        return ['lenses' => $lenses, 'width' => $w, 'height' => $h];
    }

    /** @param resource $fh */
    private static function readExact($fh, int $len): ?string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = fread($fh, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private static function varint(string $data, int &$pos): ?int
    {
        $result = 0;
        $shift = 0;
        $n = strlen($data);
        while ($pos < $n && $shift <= 56) {
            $b = ord($data[$pos++]);
            $result |= ($b & 0x7f) << $shift;
            if (($b & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
        }
        return null;
    }

    private static function text(string $value): ?string
    {
        $value = substr($value, 0, self::MAX_STRING);
        // nur druckbares ASCII (Modellnamen, Zahlenreihen); alles andere ist kein verwertbarer Text
        $value = (string) preg_replace('/[^\x20-\x7e]/', '', $value);
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /** @return array{0: int, 1: int}|null */
    private static function vector2(string $value): ?array
    {
        $x = null;
        $y = null;
        $pos = 0;
        $n = strlen($value);
        while ($pos < $n) {
            $key = self::varint($value, $pos);
            if ($key === null || ($key & 7) !== 0) {
                return null;
            }
            $v = self::varint($value, $pos);
            if ($v === null) {
                return null;
            }
            if ($key >> 3 === 1) {
                $x = $v;
            } elseif ($key >> 3 === 2) {
                $y = $v;
            }
        }
        return $x !== null && $y !== null && $x > 0 && $y > 0 && $x <= 100_000 && $y <= 100_000 ? [$x, $y] : null;
    }

    private static function u16(string $b): int
    {
        return strlen($b) === 2 ? (int) unpack('v', $b)[1] : 0;
    }

    private static function u32(string $b): int
    {
        return strlen($b) === 4 ? (int) unpack('V', $b)[1] : 0;
    }

    /**
     * Baut einen Anhang (für Tests und Werkzeuge): Einträge [Kennung => Daten] in Dateireihenfolge.
     *
     * @param array<int, string> $records
     */
    public static function build(array $records): string
    {
        $body = '';
        $lastHead = "\0\0\0\0\0\0";
        $i = 0;
        $count = count($records);
        foreach ($records as $id => $data) {
            $head = pack('vV', $id, strlen($data));
            if (++$i < $count) {
                $body .= $data . $head;
            } else {
                $body .= $data;
                $lastHead = $head;
            }
        }
        $footerLen = self::TAIL;
        $total = strlen($body) + $footerLen;
        return $body . $lastHead . str_repeat("\0", 32) . pack('VV', $total, 3) . self::MAGIC;
    }

    /** Protobuf-Feld (Länge begrenzt) – für Tests. */
    public static function protoString(int $field, string $value): string
    {
        return self::encodeVarint(($field << 3) | 2) . self::encodeVarint(strlen($value)) . $value;
    }

    public static function encodeVarint(int $v): string
    {
        $out = '';
        do {
            $b = $v & 0x7f;
            $v >>= 7;
            $out .= chr($v > 0 ? $b | 0x80 : $b);
        } while ($v > 0);
        return $out;
    }
}
