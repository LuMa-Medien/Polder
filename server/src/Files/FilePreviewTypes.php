<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Media\MediaTypes;

/**
 * Welche Dateien eine Vorschau bekommen (docs/API.md „Vorschauen für Dateien“): dieselben Formate wie bei Medien
 * (MediaTypes: Bilder inkl. HEIC/AVIF/TIFF/BMP, RAW-Liste, Videos, Insta360 .insv/.insp/.lrv) nach Dateiendung; ohne
 * bekannte Endung nach MIME (image/*, video/*). SVG nie (Dokument, kein Rasterbild). Leere Dateien nie.
 */
final class FilePreviewTypes
{
    /**
     * @return array{ext: string, mime: string, media_type: string}|null Endung (Hinweis für die Decoder), MIME, image|video
     */
    public static function of(string $name, ?string $mime, int $size): ?array
    {
        if ($size <= 0) {
            return null;
        }
        $mime = strtolower(trim((string) $mime));
        $ext = MediaTypes::ext($name);
        $type = MediaTypes::typeForExt($ext);
        if ($type !== null) {
            if (!str_starts_with($mime, $type . '/') || MediaTypes::isCamera360($ext)) {
                $mime = MediaTypes::mimeForExt($ext);
            }
            return ['ext' => $ext, 'mime' => $mime, 'media_type' => $type];
        }
        if ($mime === 'image/svg+xml' || !preg_match('#^(image|video)/[a-z0-9.+-]+$#', $mime)) {
            return null;
        }
        // Ohne (bekannte) Endung: Endung aus dem MIME, falls MediaTypes sie kennt
        $byMime = array_search($mime, MediaTypes::IMAGE_EXT + MediaTypes::VIDEO_EXT + MediaTypes::RAW_EXT, true);
        return [
            'ext' => is_string($byMime) ? $byMime : '',
            'mime' => $mime,
            'media_type' => str_starts_with($mime, 'video/') ? 'video' : 'image',
        ];
    }
}
