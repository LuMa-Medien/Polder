<?php

declare(strict_types=1);

namespace Polder\Http;

/** HTTP-Range (ein Bereich). Mehrere Bereiche oder ungültige Angaben → ganze Datei. */
final class Range
{
    /**
     * @return array{0: int, 1: int}|null|false [start, end] inklusive; null = ganze Datei; false = nicht erfüllbar (416)
     */
    public static function parse(string $header, int $size): array|null|false
    {
        $header = trim($header);
        if ($header === '' || !preg_match('/^bytes\s*=\s*(\d*)\s*-\s*(\d*)$/i', $header, $m)) {
            return null; // fehlt, mehrere Bereiche oder anderes Format
        }
        [$all, $a, $b] = $m;
        if ($a === '' && $b === '') {
            return null;
        }
        if ($size <= 0) {
            return false;
        }
        if ($a === '') {
            $len = (int) $b;
            if ($len <= 0) {
                return false;
            }
            return [max(0, $size - $len), $size - 1];
        }
        $start = (int) $a;
        $end = $b === '' ? $size - 1 : min((int) $b, $size - 1);
        if ($start >= $size) {
            return false;
        }
        if ($end < $start) {
            return null;
        }
        return [$start, $end];
    }
}
