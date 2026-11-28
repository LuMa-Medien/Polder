<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Storage\Spool;

/**
 * Liest technische Metadaten mit exiftool (-json -n) und für Videos zusätzlich ffprobe.
 *
 * Ergebnis (alle Felder optional):
 *   width, height          bereits um die Orientierung gedreht
 *   duration_ms
 *   exif_local             Ortszeit der Aufnahme „Y-m-d H:i:s“ (Bilder)
 *   exif_offset_min        Zeitzonen-Offset dazu, falls in EXIF vorhanden
 *   utc                    Aufnahmezeitpunkt in UTC (ISO), falls eindeutig bestimmbar
 *   latitude, longitude, altitude
 *   video_codec            Codec der ersten Videospur (ffprobe codec_name, z. B. h264, hevc)
 *   video_streams          alle Videospuren [{width, height, codec}] (ungedreht; Insta360 X4/X5: eine je Linse)
 *   spherical_projection   ffprobe „Spherical Mapping“ (Spherical Video V1/V2), stereo: „Stereo 3D“
 *   spherical              Panorama-/360°-Tags von exiftool (GPano, GSpherical, sv3d, Make/Model)
 *   insta360               Kamera-Anhang (Insta360Trailer::read) oder fehlt
 */
final class MetadataExtractor
{
    public function __construct(private readonly Spool $spool)
    {
    }

    /**
     * @return array<string, mixed>
     * @throws SandboxUnavailableException
     */
    public function extract(string $path, string $mediaType): array
    {
        // Eingabe in ein eigenes Arbeitsverzeichnis (Sandbox sieht nicht das ganze Spool-Verzeichnis)
        $out = ToolWorkdir::with($this->spool->root() . '/tmp', $path, '', fn (string $dir, string $src): array => $this->extractFrom($src, $mediaType));
        // Kamera-Anhang liest PHP selbst (eigener, begrenzter Parser – kein externes Werkzeug nötig)
        $insta = Insta360Trailer::read($path);
        if ($insta !== null) {
            $out['insta360'] = $insta;
        }
        return $out;
    }

    /** Tags, die für die 360°-Erkennung (Projection::detect) gebraucht werden */
    private const SPHERICAL_TAGS = [
        'ProjectionType', 'UsePanoramaViewer', 'StereoMode', 'Stereoscopic3D', 'Spherical', 'Stitched',
        'FullPanoWidthPixels', 'FullPanoHeightPixels', 'CroppedAreaLeftPixels', 'CroppedAreaTopPixels',
        'CroppedAreaImageWidthPixels', 'CroppedAreaImageHeightPixels', 'PoseHeadingDegrees',
        'InitialViewHeadingDegrees', 'ProjectionBoundsTop', 'ProjectionBoundsBottom', 'ProjectionBoundsLeft',
        'ProjectionBoundsRight', 'Make', 'Model',
    ];

    /** @return array<string, mixed> */
    private function extractFrom(string $path, string $mediaType): array
    {
        $tags = $this->exiftool($path);
        $out = [];
        $spherical = [];
        foreach (self::SPHERICAL_TAGS as $k) {
            $v = $tags[$k] ?? null;
            if (is_scalar($v)) {
                $spherical[$k] = is_string($v) ? mb_substr($v, 0, 200) : $v;
            }
        }
        if ($spherical !== []) {
            $out['spherical'] = $spherical;
        }

        if ($mediaType === 'video') {
            $out += $this->ffprobe($path);
            // QuickTime speichert UTC; mit QuickTimeUTC liefert exiftool „+00:00“
            foreach (['CreationDate', 'CreateDate', 'MediaCreateDate', 'TrackCreateDate'] as $k) {
                $d = self::parseExifDate($tags[$k] ?? null);
                if ($d !== null) {
                    if ($d['offset'] !== null && $k === 'CreationDate') {
                        // Apple: CreationDate enthält die Ortszeit samt Offset
                        $out['exif_local'] = $d['local'];
                        $out['exif_offset_min'] = $d['offset'];
                    }
                    $out['utc'] = self::toUtc($d['local'], $d['offset'] ?? 0);
                    break;
                }
            }
        } else {
            [$w, $h] = self::imageSize($tags);
            if ($w !== null && $h !== null) {
                $orientation = (int) ($tags['Orientation'] ?? 1);
                if ($orientation >= 5 && $orientation <= 8) {
                    [$w, $h] = [$h, $w];
                }
                $out['width'] = $w;
                $out['height'] = $h;
            }
            $date = self::parseExifDate($tags['SubSecDateTimeOriginal'] ?? null)
                ?? self::parseExifDate($tags['DateTimeOriginal'] ?? null)
                ?? self::parseExifDate($tags['CreateDate'] ?? null);
            if ($date !== null) {
                $offset = $date['offset'] ?? self::parseOffset($tags['OffsetTimeOriginal'] ?? null) ?? self::parseOffset($tags['OffsetTime'] ?? null);
                $out['exif_local'] = $date['local'];
                $out['exif_offset_min'] = $offset;
                if ($offset !== null) {
                    $out['utc'] = self::toUtc($date['local'], $offset);
                }
            }
        }

        $lat = $tags['GPSLatitude'] ?? null;
        $lon = $tags['GPSLongitude'] ?? null;
        if (is_numeric($lat) && is_numeric($lon) && !((float) $lat === 0.0 && (float) $lon === 0.0)) {
            $lat = (float) $lat;
            $lon = (float) $lon;
            // Bei manchen Dateien liefert exiftool die Beträge ohne Vorzeichen
            if ($lat > 0 && strtoupper((string) ($tags['GPSLatitudeRef'] ?? '')) === 'S') {
                $lat = -$lat;
            }
            if ($lon > 0 && strtoupper((string) ($tags['GPSLongitudeRef'] ?? '')) === 'W') {
                $lon = -$lon;
            }
            if (abs($lat) <= 90 && abs($lon) <= 180) {
                $out['latitude'] = $lat;
                $out['longitude'] = $lon;
                if (is_numeric($tags['GPSAltitude'] ?? null)) {
                    $alt = (float) $tags['GPSAltitude'];
                    if ((string) ($tags['GPSAltitudeRef'] ?? '0') === '1' && $alt > 0) {
                        $alt = -$alt;
                    }
                    $out['altitude'] = $alt;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function exiftool(string $path): array
    {
        $r = ExternalTool::run(['exiftool', '-json', '-n', '-api', 'QuickTimeUTC', '-api', 'LargeFileSupport=1', $path], 120, null, [$path]);
        $data = json_decode($r['stdout'], true);
        if (!is_array($data) || !isset($data[0]) || !is_array($data[0])) {
            if ($r['exit'] !== 0) {
                throw new \RuntimeException('exiftool fehlgeschlagen: ' . mb_substr(trim($r['stderr']), 0, 200));
            }
            return [];
        }
        return $data[0];
    }

    /** @return array<string, mixed> */
    private function ffprobe(string $path): array
    {
        $r = ExternalTool::run(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path], 60, null, [$path]);
        $data = json_decode($r['stdout'], true);
        return is_array($data) ? self::parseFfprobe($data) : [];
    }

    /**
     * @param array<string, mixed> $data JSON von ffprobe -show_format -show_streams
     * @return array<string, mixed>
     */
    public static function parseFfprobe(array $data): array
    {
        $out = [];
        $videoStreams = [];
        foreach ((array) ($data['streams'] ?? []) as $s) {
            if (!is_array($s) || ($s['codec_type'] ?? '') !== 'video' || !isset($s['width'], $s['height'])) {
                continue;
            }
            // Eingebettete Titelbilder (MJPEG-Cover) sind keine Videospur
            if (is_array($s['disposition'] ?? null) && (int) ($s['disposition']['attached_pic'] ?? 0) === 1) {
                continue;
            }
            $codec = is_string($s['codec_name'] ?? null) && preg_match('/^[a-z0-9_]{1,32}$/', $s['codec_name']) ? $s['codec_name'] : null;
            if (count($videoStreams) < 8) {
                $videoStreams[] = ['width' => (int) $s['width'], 'height' => (int) $s['height'], 'codec' => $codec];
            }
            if (count($videoStreams) > 1) {
                continue; // Maße, Dauer und Seitendaten nur aus der ersten Videospur
            }
            $out['video_codec'] = $codec;
            $w = (int) $s['width'];
            $h = (int) $s['height'];
            $rotation = 0;
            if (isset($s['tags']['rotate']) && is_numeric($s['tags']['rotate'])) {
                $rotation = (int) $s['tags']['rotate'];
            }
            foreach ((array) ($s['side_data_list'] ?? []) as $sd) {
                if (!is_array($sd)) {
                    continue;
                }
                if (isset($sd['rotation']) && is_numeric($sd['rotation'])) {
                    $rotation = (int) $sd['rotation'];
                }
                $type = (string) ($sd['side_data_type'] ?? '');
                if ($type === 'Spherical Mapping' && is_string($sd['projection'] ?? null)) {
                    $out['spherical_projection'] = mb_substr($sd['projection'], 0, 40);
                }
                if ($type === 'Stereo 3D' && is_string($sd['type'] ?? null)) {
                    $out['stereo'] = mb_substr($sd['type'], 0, 40);
                }
            }
            if (abs($rotation) % 180 === 90) {
                [$w, $h] = [$h, $w];
            }
            if ($w > 0 && $h > 0) {
                $out['width'] = $w;
                $out['height'] = $h;
            }
            if (isset($s['duration']) && is_numeric($s['duration'])) {
                $out['duration_ms'] = (int) round((float) $s['duration'] * 1000);
            }
        }
        if ($videoStreams !== []) {
            $out['video_streams'] = $videoStreams;
            // Insta360 X4/X5 ab 5,7K: je Linse eine quadratische Spur gleicher Größe → Gesamtbild = beide nebeneinander
            if (count($videoStreams) === 2 && $videoStreams[0]['width'] === $videoStreams[1]['width']
                && $videoStreams[0]['height'] === $videoStreams[1]['height'] && $videoStreams[0]['width'] === $videoStreams[0]['height']
                && isset($out['width'], $out['height'])) {
                $out['width'] = $videoStreams[0]['width'] * 2;
                $out['height'] = $videoStreams[0]['height'];
            }
        }
        $fd = $data['format']['duration'] ?? null;
        if (is_numeric($fd) && (float) $fd > 0) {
            $out['duration_ms'] = (int) round((float) $fd * 1000);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $tags
     * @return array{0: ?int, 1: ?int}
     */
    private static function imageSize(array $tags): array
    {
        $size = $tags['ImageSize'] ?? null;
        if (is_string($size) && preg_match('/^(\d+)[ x](\d+)$/', trim($size), $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        $w = $tags['ImageWidth'] ?? $tags['ExifImageWidth'] ?? null;
        $h = $tags['ImageHeight'] ?? $tags['ExifImageHeight'] ?? null;
        return is_numeric($w) && is_numeric($h) && (int) $w > 0 && (int) $h > 0 ? [(int) $w, (int) $h] : [null, null];
    }

    /** @return array{local: string, offset: ?int}|null */
    public static function parseExifDate(mixed $v): ?array
    {
        if (!is_string($v)) {
            return null;
        }
        if (!preg_match('/^(\d{4})[:-](\d{2})[:-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?\s*(Z|[+-]\d{2}:?\d{2})?$/', trim($v), $m)) {
            return null;
        }
        $year = (int) $m[1];
        if ($year < 1900 || $year > 2200 || (int) $m[2] < 1 || (int) $m[2] > 12 || (int) $m[3] < 1 || (int) $m[3] > 31) {
            return null;
        }
        $local = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        return ['local' => $local, 'offset' => isset($m[7]) ? self::parseOffset($m[7]) : null];
    }

    public static function parseOffset(mixed $v): ?int
    {
        if (!is_string($v)) {
            return null;
        }
        $v = trim($v);
        if ($v === 'Z') {
            return 0;
        }
        if (!preg_match('/^([+-])(\d{2}):?(\d{2})$/', $v, $m)) {
            return null;
        }
        $min = (int) $m[2] * 60 + (int) $m[3];
        if ($min > 14 * 60) {
            return null;
        }
        return $m[1] === '-' ? -$min : $min;
    }

    /** Ortszeit ohne bekannten Offset in einer angenommenen Zeitzone deuten → UTC (ISO 8601 mit Z). */
    public static function localToUtcIn(string $local, string $timezone): string
    {
        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }
        return (new \DateTimeImmutable($local, $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** Ortszeit + Offset → UTC (ISO 8601 mit Z). */
    public static function toUtc(string $local, int $offsetMin): string
    {
        $dt = new \DateTimeImmutable($local, new \DateTimeZone('UTC'));
        return $dt->modify(($offsetMin >= 0 ? '-' : '+') . abs($offsetMin) . ' minutes')->format('Y-m-d\TH:i:s\Z');
    }
}
