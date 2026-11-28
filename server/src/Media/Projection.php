<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Config\Config;

/**
 * Erkennung der 360°-Projektion eines Mediums (docs/KONZEPT-360.md) aus den Werten von MetadataExtractor.
 *
 *   dual_fisheye     Insta360-Originale (.insv/.insp/.lrv): zwei Fisheye-Bilder nebeneinander in einem Bild
 *                    (layout side_by_side) oder je Linse eine eigene Videospur (two_tracks, X4/X5 ab 5,7K).
 *   equirectangular  nur mit ausdrücklichen Metadaten: GPano:ProjectionType (Fotos), Spherical Video V1
 *                    (GSpherical-XML) bzw. V2 (sv3d/equi) – zusätzlich muss das Seitenverhältnis passen
 *                    (2:1, Stereo oben/unten 1:1, nebeneinander 4:1, oder ein gültiger GPano-Ausschnitt).
 * Ein 2:1-Panorama ohne Metadaten bleibt ein normales Bild (keine Fehlalarme); umschalten per PATCH /media/{id}.
 *
 * Parameter (projection_params, camelCase wie in der API) folgen den Konventionen von ffmpeg v360, damit die
 * Server-Vorschau (v360) und die Viewer dasselbe Bild zeigen:
 *   fovDeg                Sichtfeld je Fisheye-Kreis (ffmpeg ih_fov = iv_fov)
 *   yawDeg/pitchDeg/rollDeg  Drehung der Blickrichtung (ffmpeg yaw/pitch/roll, Reihenfolge ypr)
 *   layout                side_by_side | two_tracks (nur dual_fisheye)
 *   stereo                top_bottom | left_right (nur equirectangular, angezeigt wird das obere/linke Bild)
 *   crop                  GPano-Ausschnitt {fullWidth, fullHeight, left, top, width, height}
 */
final class Projection
{
    public const EQUIRECT = 'equirectangular';
    public const DUAL_FISHEYE = 'dual_fisheye';
    public const TYPES = [self::EQUIRECT, self::DUAL_FISHEYE];

    /** Sichtfeld je Linse, ermittelt an Beispielen (KONZEPT-360.md „Sichtfeld“); per PATCH je Medium änderbar */
    public const INSTA360_PHOTO_FOV = 204.0;
    public const INSTA360_VIDEO_FOV = 190.0;

    /**
     * Betriebsvorgaben für detect() aus der Konfiguration (INSTA360_PHOTO_FOV_DEG, INSTA360_VIDEO_FOV_DEG, INSTA360_ROLL_DEG).
     *
     * @return array{photoFov: float, videoFov: float, roll: float}
     */
    public static function defaults(Config $config): array
    {
        return [
            'photoFov' => (float) ($config->get('INSTA360_PHOTO_FOV_DEG') ?? self::INSTA360_PHOTO_FOV),
            'videoFov' => (float) ($config->get('INSTA360_VIDEO_FOV_DEG') ?? self::INSTA360_VIDEO_FOV),
            'roll' => (float) ($config->get('INSTA360_ROLL_DEG') ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $found Ergebnis von MetadataExtractor::extract
     * @param array{photoFov?: float, videoFov?: float, roll?: float} $defaults Betriebsvorgaben (Konfiguration)
     * @return array{projection: string, source: string, params: array<string, mixed>}|null
     */
    public static function detect(string $ext, string $mediaType, array $found, array $defaults = []): ?array
    {
        $ext = strtolower($ext);
        $tags = is_array($found['spherical'] ?? null) ? $found['spherical'] : [];
        [$w, $h] = self::frameSize($found);

        $equi = self::fromMetadata($tags, $found, $w, $h);
        if ($equi !== null) {
            return ['projection' => self::EQUIRECT, 'source' => 'metadata', 'params' => $equi];
        }

        $insta = is_array($found['insta360'] ?? null) ? $found['insta360'] : null;
        if (!MediaTypes::isCamera360($ext) && !self::isInsta360Camera($insta, $tags)) {
            return null;
        }
        $layout = null;
        $streams = is_array($found['video_streams'] ?? null) ? $found['video_streams'] : [];
        if ($mediaType === 'video' && count($streams) >= 2 && self::twoLensTracks($streams[0], $streams[1])) {
            $layout = 'two_tracks';
        } elseif ($w !== null && $h !== null && self::ratio($w, $h, 2.0, 0.06)) {
            $layout = 'side_by_side';
        }
        if ($layout === null) {
            // Einzelne Linse (z. B. „_10_“-Datei älterer Modelle, 150°-Modus): kein 360°-Bild
            return null;
        }
        $fov = $mediaType === 'video' ? ($defaults['videoFov'] ?? self::INSTA360_VIDEO_FOV) : ($defaults['photoFov'] ?? self::INSTA360_PHOTO_FOV);
        $params = [
            'layout' => $layout,
            'fovDeg' => self::clampFov($fov),
            'yawDeg' => 0.0,
            'pitchDeg' => 0.0,
            'rollDeg' => self::normAngle((float) ($defaults['roll'] ?? 0.0)),
        ];
        $camera = $insta['camera'] ?? (is_string($tags['Model'] ?? null) ? $tags['Model'] : null);
        if (is_string($camera) && $camera !== '') {
            $params['camera'] = mb_substr($camera, 0, 64);
        }
        $calibration = Insta360Trailer::parseOffset(is_string($insta['offset'] ?? null) ? $insta['offset'] : null);
        if ($calibration !== null) {
            // Rohwerte der Kamera (Sensor-Koordinaten); die Viewer nutzen sie (noch) nicht – für spätere Feinjustierung
            $params['calibration'] = $calibration;
        }
        return ['projection' => self::DUAL_FISHEYE, 'source' => 'camera', 'params' => $params];
    }

    /**
     * Parameter für eine manuell gesetzte Projektion (PATCH) – bisherige Werte bleiben, soweit sie passen.
     *
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    public static function manualParams(string $projection, ?array $current, string $mediaType): array
    {
        $current ??= [];
        $params = [
            'yawDeg' => self::normAngle((float) ($current['yawDeg'] ?? 0.0)),
            'pitchDeg' => self::normAngle((float) ($current['pitchDeg'] ?? 0.0)),
            'rollDeg' => self::normAngle((float) ($current['rollDeg'] ?? 0.0)),
        ];
        if ($projection === self::DUAL_FISHEYE) {
            $params['layout'] = in_array($current['layout'] ?? null, ['side_by_side', 'two_tracks'], true) ? $current['layout'] : 'side_by_side';
            $params['fovDeg'] = self::clampFov((float) ($current['fovDeg'] ?? ($mediaType === 'video' ? self::INSTA360_VIDEO_FOV : self::INSTA360_PHOTO_FOV)));
            foreach (['camera', 'calibration'] as $k) {
                if (isset($current[$k])) {
                    $params[$k] = $current[$k];
                }
            }
        } else {
            foreach (['stereo', 'crop'] as $k) {
                if (isset($current[$k])) {
                    $params[$k] = $current[$k];
                }
            }
        }
        return $params;
    }

    /**
     * Ausdrückliche Metadaten (GPano, GSpherical, sv3d) → Parameter für equirectangular, sonst null.
     *
     * @param array<string, mixed> $tags
     * @param array<string, mixed> $found
     * @return array<string, mixed>|null
     */
    private static function fromMetadata(array $tags, array $found, ?int $w, ?int $h): ?array
    {
        $type = strtolower(trim((string) ($tags['ProjectionType'] ?? '')));
        $ffType = strtolower(trim((string) ($found['spherical_projection'] ?? '')));
        $hasBounds = isset($tags['ProjectionBoundsTop']) || isset($tags['ProjectionBoundsLeft']);
        if ($type !== self::EQUIRECT && $ffType !== self::EQUIRECT && !$hasBounds) {
            return null;
        }
        $params = ['yawDeg' => 0.0, 'pitchDeg' => 0.0, 'rollDeg' => 0.0];
        $stereo = self::stereo($tags, $found);
        if ($stereo !== null) {
            $params['stereo'] = $stereo;
        }
        $crop = self::crop($tags);
        if ($crop !== null) {
            $params['crop'] = $crop;
            return $params;
        }
        if ($w === null || $h === null) {
            return null;
        }
        $expected = match ($stereo) {
            'top_bottom' => 1.0,
            'left_right' => 4.0,
            default => 2.0,
        };
        return self::ratio($w, $h, $expected, 0.03) ? $params : null;
    }

    /**
     * @param array<string, mixed> $tags
     * @param array<string, mixed> $found
     */
    private static function stereo(array $tags, array $found): ?string
    {
        $mode = strtolower((string) ($tags['StereoMode'] ?? $found['stereo'] ?? ''));
        $st3d = $tags['Stereoscopic3D'] ?? null;
        if ($mode === 'top-bottom' || $mode === 'topbottom' || $mode === 'top_bottom' || (is_numeric($st3d) && (int) $st3d === 1)) {
            return 'top_bottom';
        }
        if ($mode === 'left-right' || $mode === 'sidebyside' || $mode === 'side_by_side' || (is_numeric($st3d) && (int) $st3d === 2)) {
            return 'left_right';
        }
        return null;
    }

    /**
     * GPano-Ausschnitt (Teilpanorama), nur wenn in sich stimmig.
     *
     * @param array<string, mixed> $tags
     * @return array{fullWidth: int, fullHeight: int, left: int, top: int, width: int, height: int}|null
     */
    private static function crop(array $tags): ?array
    {
        $keys = ['FullPanoWidthPixels', 'FullPanoHeightPixels', 'CroppedAreaLeftPixels', 'CroppedAreaTopPixels', 'CroppedAreaImageWidthPixels', 'CroppedAreaImageHeightPixels'];
        $v = [];
        foreach ($keys as $k) {
            if (!is_numeric($tags[$k] ?? null)) {
                return null;
            }
            $v[] = (int) round((float) $tags[$k]);
        }
        [$fw, $fh, $l, $t, $cw, $ch] = $v;
        if ($fw <= 0 || $fh <= 0 || $fw > 200_000 || !self::ratio($fw, $fh, 2.0, 0.03) || $cw <= 0 || $ch <= 0 || $l < 0 || $t < 0 || $l + $cw > $fw || $t + $ch > $fh) {
            return null;
        }
        if ($cw === $fw && $ch === $fh) {
            return null; // vollständiges Panorama: kein Ausschnitt
        }
        return ['fullWidth' => $fw, 'fullHeight' => $fh, 'left' => $l, 'top' => $t, 'width' => $cw, 'height' => $ch];
    }

    /**
     * @param array<string, mixed>|null $insta
     * @param array<string, mixed> $tags
     */
    private static function isInsta360Camera(?array $insta, array $tags): bool
    {
        // Ein Insta360-Anhang allein reicht nicht (Ace Pro u. a. sind normale Kameras): nur 360°-Modelle (X/ONE X/ONE RS 1-Inch 360)
        $model = (string) ($insta['camera'] ?? $tags['Model'] ?? '');
        return $insta !== null && preg_match('/^insta360\s+(x\d|one\s*x|one\s*rs\s*1-inch\s*360)/i', $model) === 1;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function twoLensTracks(array $a, array $b): bool
    {
        $aw = (int) ($a['width'] ?? 0);
        $ah = (int) ($a['height'] ?? 0);
        return $aw > 0 && $ah > 0 && $aw === (int) ($b['width'] ?? 0) && $ah === (int) ($b['height'] ?? 0) && self::ratio($aw, $ah, 1.0, 0.06);
    }

    /**
     * Bildgröße des ersten Videobilds bzw. des Fotos (ohne Drehung, wie gespeichert).
     *
     * @param array<string, mixed> $found
     * @return array{0: ?int, 1: ?int}
     */
    private static function frameSize(array $found): array
    {
        $streams = is_array($found['video_streams'] ?? null) ? $found['video_streams'] : [];
        if ($streams !== [] && is_array($streams[0])) {
            return [(int) ($streams[0]['width'] ?? 0) ?: null, (int) ($streams[0]['height'] ?? 0) ?: null];
        }
        $w = isset($found['width']) ? (int) $found['width'] : 0;
        $h = isset($found['height']) ? (int) $found['height'] : 0;
        return [$w > 0 ? $w : null, $h > 0 ? $h : null];
    }

    public static function ratio(int $w, int $h, float $expected, float $tolerance): bool
    {
        return $w > 0 && $h > 0 && abs($w / $h - $expected) <= $expected * $tolerance;
    }

    public static function clampFov(float $fov): float
    {
        return round(max(150.0, min(240.0, $fov)), 2);
    }

    /** Winkel auf (−180, 180] */
    public static function normAngle(float $deg): float
    {
        if (!is_finite($deg)) {
            return 0.0;
        }
        $d = fmod($deg, 360.0);
        if ($d > 180.0) {
            $d -= 360.0;
        } elseif ($d <= -180.0) {
            $d += 360.0;
        }
        return round($d, 2);
    }

    /**
     * ffmpeg-Filter für eine equirektangulare Vorschau (ein Einzelbild) – feste, geprüfte Zahlen, keine Eingabe als Text.
     *
     * @param array<string, mixed> $params
     */
    public static function v360Filter(string $projection, array $params, int $outWidth): string
    {
        $outWidth = max(64, min(4096, $outWidth - $outWidth % 2));
        $num = static fn (mixed $v, float $def): string => sprintf('%.2F', is_numeric($v) ? (float) $v : $def);
        $rot = sprintf(':yaw=%s:pitch=%s:roll=%s', $num($params['yawDeg'] ?? 0, 0), $num($params['pitchDeg'] ?? 0, 0), $num($params['rollDeg'] ?? 0, 0));
        $size = sprintf(':w=%d:h=%d', $outWidth, intdiv($outWidth, 2));
        if ($projection === self::DUAL_FISHEYE) {
            $fov = $num(self::clampFov(is_numeric($params['fovDeg'] ?? null) ? (float) $params['fovDeg'] : self::INSTA360_VIDEO_FOV), 190);
            return 'v360=input=dfisheye:output=e:ih_fov=' . $fov . ':iv_fov=' . $fov . $rot . $size;
        }
        return 'v360=input=e:output=e' . $rot . $size;
    }
}
