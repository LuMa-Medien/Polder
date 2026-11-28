<?php

declare(strict_types=1);

namespace Polder\Import;

/**
 * Köpfe für TAR-Archive im POSIX-Format (ustar + pax-Erweiterung, wie `tar --format=pax`).
 *
 * pax-Köpfe tragen Namen, die nicht in den ustar-Kopf passen (länger als 100 Byte oder nicht ASCII,
 * UTF-8), Größen ab 8 GiB und Zeitstempel außerhalb des Oktalbereichs. Eigentümer/Gruppe sind 0, Rechte
 * 0644 bzw. 0755 – das Archiv ist damit für gleichen Inhalt bytegleich (Wiederaufnahme, Deduplizierung).
 * Die Daten selbst schreibt der Aufrufer (Stream), danach padding().
 */
final class TarWriter
{
    public const BLOCK = 512;
    /** größter Wert eines 11-stelligen Oktalfelds (8 GiB − 1 bzw. Jahr 2242) */
    private const MAX_OCTAL = 0o77777777777;

    /** Köpfe eines Eintrags (ggf. pax-Erweiterung + ustar-Kopf); Verzeichnisse enden auf „/“. */
    public static function header(string $name, int $size, int $mtime, bool $dir): string
    {
        $name = ltrim($name, '/');
        if ($dir) {
            $name = rtrim($name, '/') . '/';
            $size = 0;
        }
        $pax = [];
        if (strlen($name) > 100 || preg_match('/[^\x20-\x7E]/', $name) === 1) {
            $pax['path'] = $name;
        }
        if ($size > self::MAX_OCTAL) {
            $pax['size'] = (string) $size;
        }
        if ($mtime < 0 || $mtime > self::MAX_OCTAL) {
            $pax['mtime'] = (string) $mtime;
        }
        $out = '';
        if ($pax !== []) {
            $records = '';
            foreach ($pax as $k => $v) {
                $records .= self::paxRecord($k, $v);
            }
            $paxName = 'PaxHeader/' . self::asciiName(basename(rtrim($name, '/')));
            $out .= self::block(substr($paxName, 0, 100), strlen($records), $mtime, 'x', 0644) . $records . self::padding(strlen($records));
        }
        $short = isset($pax['path']) ? self::asciiName($name) : $name;
        if (strlen($short) > 100) {
            $short = $dir ? substr(rtrim($short, '/'), 0, 99) . '/' : substr($short, 0, 100);
        }
        return $out . self::block($short, $size > self::MAX_OCTAL ? 0 : $size, $mtime, $dir ? '5' : '0', $dir ? 0755 : 0644);
    }

    /** Länge eines vollständigen Eintrags (Köpfe + Daten + Auffüllung) im Archiv. */
    public static function entryBytes(string $name, int $size, int $mtime, bool $dir): int
    {
        return strlen(self::header($name, $size, $mtime, $dir)) + ($dir ? 0 : $size + strlen(self::padding($size)));
    }

    /** Nullbytes bis zur nächsten 512-Byte-Grenze. */
    public static function padding(int $size): string
    {
        $rest = $size % self::BLOCK;
        return $rest === 0 ? '' : str_repeat("\0", self::BLOCK - $rest);
    }

    /** Archivende: zwei leere Blöcke. */
    public static function end(): string
    {
        return str_repeat("\0", 2 * self::BLOCK);
    }

    private static function paxRecord(string $key, string $value): string
    {
        $body = ' ' . $key . '=' . $value . "\n";
        $len = strlen($body) + 1;
        while (strlen((string) $len) + strlen($body) !== $len) {
            $len = strlen((string) $len) + strlen($body);
        }
        return $len . $body;
    }

    /** Ersatzname für das ustar-Feld (nur druckbares ASCII); maßgeblich ist der pax-Name. */
    private static function asciiName(string $name): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/', '_', $name);
    }

    private static function block(string $name, int $size, int $mtime, string $type, int $mode): string
    {
        $mtime = max(0, min(self::MAX_OCTAL, $mtime));
        $h = str_pad($name, 100, "\0")
            . sprintf('%07o', $mode) . "\0"
            . "0000000\0" . "0000000\0"
            . sprintf('%011o', $size) . "\0"
            . sprintf('%011o', $mtime) . "\0"
            . '        '
            . $type
            . str_repeat("\0", 100)
            . "ustar\0" . '00'
            . str_repeat("\0", 32) . str_repeat("\0", 32)
            . "0000000\0" . "0000000\0"
            . str_repeat("\0", 155)
            . str_repeat("\0", 12);
        $sum = 0;
        for ($i = 0; $i < self::BLOCK; $i++) {
            $sum += ord($h[$i]);
        }
        return substr_replace($h, sprintf('%06o', $sum) . "\0 ", 148, 8);
    }
}
