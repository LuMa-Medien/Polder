<?php

declare(strict_types=1);

namespace Polder\Media;

/** Dateitypen: erlaubte Formate, RAW-Erkennung, MIME-Zuordnung. */
final class MediaTypes
{
    public const RAW_EXT = [
        'dng' => 'image/x-adobe-dng', 'cr2' => 'image/x-canon-cr2', 'cr3' => 'image/x-canon-cr3', 'crw' => 'image/x-canon-crw',
        'nef' => 'image/x-nikon-nef', 'nrw' => 'image/x-nikon-nrw', 'arw' => 'image/x-sony-arw', 'srf' => 'image/x-sony-srf',
        'sr2' => 'image/x-sony-sr2', 'orf' => 'image/x-olympus-orf', 'rw2' => 'image/x-panasonic-rw2', 'raf' => 'image/x-fuji-raf',
        'pef' => 'image/x-pentax-pef', 'srw' => 'image/x-samsung-srw', 'raw' => 'image/x-panasonic-raw', '3fr' => 'image/x-hasselblad-3fr',
        'erf' => 'image/x-epson-erf', 'kdc' => 'image/x-kodak-kdc', 'mrw' => 'image/x-minolta-mrw', 'x3f' => 'image/x-sigma-x3f',
        'iiq' => 'image/x-phaseone-iiq', 'rwl' => 'image/x-leica-rwl',
    ];

    public const IMAGE_EXT = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'heic' => 'image/heic', 'heif' => 'image/heif', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        // Insta360-Foto: JPEG mit beiden Fisheye-Bildern nebeneinander (+ Kamera-Anhang am Dateiende)
        'insp' => 'image/jpeg',
    ];

    public const VIDEO_EXT = [
        'mp4' => 'video/mp4', 'm4v' => 'video/x-m4v', 'mov' => 'video/quicktime', '3gp' => 'video/3gpp', '3g2' => 'video/3gpp2',
        'mkv' => 'video/x-matroska', 'webm' => 'video/webm', 'avi' => 'video/x-msvideo', 'mts' => 'video/mp2t', 'm2ts' => 'video/mp2t',
        'mpg' => 'video/mpeg', 'mpeg' => 'video/mpeg', 'wmv' => 'video/x-ms-wmv', 'mp' => 'video/mp4',
        // Insta360-Video (MP4-Container mit ein oder zwei Fisheye-Spuren) und dessen Proxy der Kamera (MP4, H.264)
        'insv' => 'video/mp4', 'lrv' => 'video/mp4',
    ];

    /** Originalformate der Insta360-Kameras (Dual-Fisheye, ungestitcht); lrv = Proxy-Video der Kamera */
    public const CAMERA_360_EXT = ['insv', 'insp', 'lrv'];

    public static function ext(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    }

    public static function isRaw(string $ext): bool
    {
        return isset(self::RAW_EXT[strtolower($ext)]);
    }

    public static function isSupported(string $ext): bool
    {
        $e = strtolower($ext);
        return isset(self::RAW_EXT[$e]) || isset(self::IMAGE_EXT[$e]) || isset(self::VIDEO_EXT[$e]);
    }

    /** @return 'image'|'video'|null */
    public static function typeForExt(string $ext): ?string
    {
        $e = strtolower($ext);
        if (isset(self::VIDEO_EXT[$e])) {
            return 'video';
        }
        if (isset(self::IMAGE_EXT[$e]) || isset(self::RAW_EXT[$e])) {
            return 'image';
        }
        return null;
    }

    public static function mimeForExt(string $ext): string
    {
        $e = strtolower($ext);
        return self::IMAGE_EXT[$e] ?? self::RAW_EXT[$e] ?? self::VIDEO_EXT[$e] ?? 'application/octet-stream';
    }

    /** Dual-Fisheye-Rohformat einer 360°-Kamera (Insta360)? */
    public static function isCamera360(string $ext): bool
    {
        return in_array(strtolower($ext), self::CAMERA_360_EXT, true);
    }

    /** Proxy-Video der Kamera (LRV): niedrig aufgelöst, gehört zu einem Original */
    public static function isProxyVideo(string $ext): bool
    {
        return strtolower($ext) === 'lrv';
    }

    /** RAW und HEIC bekommen zusätzlich die große Vorschau (2048 px). */
    public static function needsLargePreview(string $ext, string $mime): bool
    {
        $e = strtolower($ext);
        return self::isRaw($e) || in_array($e, ['heic', 'heif'], true) || in_array($mime, ['image/heic', 'image/heif'], true);
    }

    /** @return list<string> Vorschau-Varianten, die der Server für ein Medium vorhält */
    public static function neededPreviewVariants(string $ext, string $mime): array
    {
        return self::needsLargePreview($ext, $mime) ? ['thumb', 'large'] : ['thumb'];
    }

    /** Monat (YYYY-MM) in Ortszeit der Aufnahme; ohne Offset UTC. */
    public static function period(string $takenAtIso, ?int $offsetMin): string
    {
        $dt = new \DateTimeImmutable($takenAtIso);
        $dt = $dt->setTimezone(new \DateTimeZone('UTC'));
        if ($offsetMin !== null) {
            $dt = $dt->modify(($offsetMin >= 0 ? '+' : '') . $offsetMin . ' minutes');
        }
        return $dt->format('Y-m');
    }
}
