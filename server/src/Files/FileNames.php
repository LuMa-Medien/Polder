<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Http\ApiException;
use Polder\Media\MediaTypes;

/**
 * Namen von Dateien und Ordnern: Unicode-NFC, verbotene Namen (leer, „.“, „..“, „/“, „\“,
 * Steuerzeichen, mehr als 255 Byte UTF-8), freie Namen bei Konflikten („Name (2).pdf“), MIME-Typ
 * aus der Endung. Groß-/Kleinschreibung entscheidet die Datenbank (lower(name), eindeutiger Index).
 */
final class FileNames
{
    public const MAX_BYTES = 255;
    /**
     * Schrägstriche und Steuerzeichen – wie [[:cntrl:]] der Datenbank (file_nodes_name_check): auch die
     * C1-Steuerzeichen U+0080–U+009F (z. B. falsch dekodierte Windows-1252-Namen) und je nach Locale
     * U+2028/U+2029. Sonst lehnt erst die Datenbank ab (500 bzw. Abbruch des Takeout-Imports).
     */
    public const FORBIDDEN_CHARS = '#[/\\\\\x00-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}]#u';

    private const MIME = [
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv',
        'html' => 'text/html', 'htm' => 'text/html', 'xml' => 'application/xml', 'json' => 'application/json',
        'rtf' => 'application/rtf', 'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'odp' => 'application/vnd.oasis.opendocument.presentation',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip', 'gz' => 'application/gzip', 'tar' => 'application/x-tar', 'xz' => 'application/x-xz',
        'bz2' => 'application/x-bzip2', '7z' => 'application/x-7z-compressed', 'rar' => 'application/vnd.rar',
        'zst' => 'application/zstd', 'apk' => 'application/vnd.android.package-archive', 'iso' => 'application/x-iso9660-image',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac',
        'opus' => 'audio/opus', 'svg' => 'image/svg+xml', 'ics' => 'text/calendar', 'vcf' => 'text/vcard',
        'eml' => 'message/rfc822', 'epub' => 'application/epub+zip',
    ];

    /**
     * Name prüfen und normalisieren (NFC). Ungültig → 422 validation_failed für $field.
     */
    public static function normalize(mixed $name, string $field = 'name'): string
    {
        if (!is_string($name) || $name === '') {
            throw ApiException::validation([$field => 'err.required']);
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw ApiException::validation([$field => 'err.invalid_utf_8']);
        }
        $nfc = \Normalizer::normalize($name, \Normalizer::FORM_C);
        $name = is_string($nfc) ? $nfc : $name;
        $error = self::problem($name);
        if ($error !== null) {
            throw ApiException::validation([$field => $error]);
        }
        return $name;
    }

    /** Fehlermeldung für einen (bereits NFC-normalisierten) Namen oder null, wenn er gültig ist. */
    public static function problem(string $name): ?string
    {
        if ($name === '' || $name === '.' || $name === '..') {
            return 'Name nicht erlaubt';
        }
        if (strlen($name) > self::MAX_BYTES) {
            return 'Höchstens 255 Byte (UTF-8)';
        }
        if (preg_match(self::FORBIDDEN_CHARS, $name) !== 0) { // false = kein gültiges UTF-8
            return 'Keine Schrägstriche oder Steuerzeichen';
        }
        return null;
    }

    /**
     * Pfad („Geräte/Galaxy S24/Download“, „/Google Drive/Belege/“) in normalisierte Namen zerlegen.
     * Leere Teile (doppelte oder führende Schrägstriche) werden übersprungen.
     *
     * @return list<string>
     */
    public static function splitPath(string $path, string $field = 'path'): array
    {
        if (!mb_check_encoding($path, 'UTF-8') || strlen($path) > 4096) {
            throw ApiException::validation([$field => 'err.invalid_path']);
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '') {
                continue;
            }
            $parts[] = self::normalize($part, $field);
        }
        return $parts;
    }

    /**
     * n-ter Ausweichname: „Rechnung.pdf“ → „Rechnung (2).pdf“, Ordner „Belege“ → „Belege (2)“.
     * Bleibt unter 255 Byte (der Stamm wird bei Bedarf gekürzt).
     */
    public static function variant(string $name, int $n, bool $isFolder): string
    {
        $ext = '';
        $stem = $name;
        if (!$isFolder) {
            $dot = strrpos($name, '.');
            if ($dot !== false && $dot > 0 && strlen($name) - $dot <= 16) {
                $ext = substr($name, $dot);
                $stem = substr($name, 0, $dot);
            }
        }
        $suffix = " ($n)";
        $room = self::MAX_BYTES - strlen($suffix) - strlen($ext);
        if (strlen($stem) > $room) {
            $stem = mb_strcut($stem, 0, max(1, $room), 'UTF-8');
        }
        return $stem . $suffix . $ext;
    }

    /** MIME-Typ aus der Endung (Bilder/Videos wie bei Medien), sonst application/octet-stream. */
    public static function guessMime(string $name): string
    {
        $ext = MediaTypes::ext($name);
        return self::MIME[$ext] ?? MediaTypes::mimeForExt($ext);
    }

    /** Vom Client angegebener MIME-Typ, falls plausibel; sonst aus der Endung. */
    public static function mime(?string $given, string $name): string
    {
        if ($given !== null && preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $given) && strlen($given) <= 100) {
            return strtolower($given);
        }
        return self::guessMime($name);
    }
}
