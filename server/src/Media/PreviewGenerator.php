<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Storage\Spool;

/**
 * Erzeugt Vorschauen auf dem Server (WebP), im gleichen Format wie das Handy:
 *   thumb: längste Seite 320 px, Qualität 75 (alle Medien)
 *   large: längste Seite 2048 px, Qualität 82 (RAW/HEIC)
 * Bilder/HEIC über libvips (Auto-Rotate), RAW über die eingebettete Vorschau (exiftool)
 * bzw. dcraw_emu, Videos über ein ffmpeg-Standbild.
 * Dual-Fisheye-Aufnahmen (360°, Projection::DUAL_FISHEYE) werden für die Vorschau mit ffmpeg v360 in ein
 * equirektangulares Bild (2:1) umgerechnet – nur ein Einzelbild, nie das ganze Video.
 */
final class PreviewGenerator
{
    public const SIZES = ['thumb' => [320, 75], 'large' => [2048, 82]];
    /**
     * Standbild von Videos: Sprung auf diese Sekunde (ab 2 s Dauer, sonst 0), ffmpeg „-ss“ vor „-i“ – beginnt beim
     * vorangehenden Schlüsselbild. Die Teil-Entschlüsselung sehr großer Videos (Mp4PartialCopy) richtet sich danach.
     */
    public const VIDEO_SEEK_SECONDS = 1;

    /** @var list<string> Eingaben, die in der Sandbox nur lesbar eingebunden werden (laufende Erzeugung) */
    private array $readOnly = [];

    public function __construct(private readonly Spool $spool)
    {
    }

    /**
     * @param array{projection: ?string, params: array<string, mixed>}|null $projection 360°-Projektion des Mediums
     * @return array{width: int, height: int, size: int}
     */
    public function generate(string $sourcePath, string $ext, string $mime, string $variant, string $targetPath, ?array $projection = null): array
    {
        if (!isset(self::SIZES[$variant])) {
            throw new \InvalidArgumentException("Unbekannte Variante $variant");
        }
        if (!is_file($sourcePath)) {
            throw new PreviewException('Quelldatei fehlt');
        }
        $ext = strtolower($ext);
        $work = $this->spool->path('tmp', 'pv-' . bin2hex(random_bytes(8)));
        if (!mkdir($work, 0770)) {
            throw new PreviewException('Arbeitsverzeichnis nicht anlegbar');
        }
        try {
            // Sicherer Name mit Endung (Hinweis für Decoder, keine Sonderzeichen für vips-Optionen)
            $src = $work . '/src' . (preg_match('/^[a-z0-9]{1,8}$/', $ext) ? '.' . $ext : '');
            // Hardlink (sonst Kopie) statt Symlink: in der Sandbox ist nur das Arbeitsverzeichnis sichtbar,
            // die Quelle zusätzlich schreibgeschützt – nicht das ganze Spool-Verzeichnis mit fremden Originalen
            if (!@link($sourcePath, $src) && !@copy($sourcePath, $src)) {
                throw new PreviewException('Quelle nicht verknüpfbar');
            }
            $this->readOnly = [$src];
            $isVideo = MediaTypes::typeForExt($ext) === 'video' || str_starts_with($mime, 'video/');
            $isHeic = in_array($ext, ['heic', 'heif'], true) || in_array($mime, ['image/heic', 'image/heif'], true);
            if (($projection['projection'] ?? null) === Projection::DUAL_FISHEYE) {
                $input = $this->sphereFrame($src, $work, $isVideo, $projection['params'], $variant);
            } elseif ($isVideo) {
                $input = $this->videoFrame($src, $work);
            } elseif (MediaTypes::isRaw($ext)) {
                $input = $this->rawImage($src, $work, $variant);
            } else {
                $input = $src;
            }
            $out = $work . '/out.webp';
            if (!$this->thumbnail($input, $out, $variant)) {
                $fallback = $isHeic ? $this->heicFallback($src, $work) : null;
                if ($fallback === null || !$this->thumbnail($fallback, $out, $variant)) {
                    throw new PreviewException('Vorschau konnte nicht erzeugt werden');
                }
            }
            $info = @getimagesize($out);
            $size = (int) filesize($out);
            if (!is_array($info) || $size === 0) {
                throw new PreviewException('Erzeugte Vorschau ist ungültig');
            }
            if (!@rename($out, $targetPath) && !(@copy($out, $targetPath))) {
                throw new PreviewException('Vorschau nicht speicherbar');
            }
            return ['width' => (int) $info[0], 'height' => (int) $info[1], 'size' => $size];
        } finally {
            $this->readOnly = [];
            self::removeDir($work);
        }
    }

    private function thumbnail(string $input, string $out, string $variant): bool
    {
        [$px, $q] = self::SIZES[$variant];
        $r = ExternalTool::run(['vipsthumbnail', $input, '--size', "{$px}x{$px}>", '-o', $out . "[Q=$q,strip]"], 180, null, $this->readOnly);
        clearstatcache(true, $out);
        return $r['exit'] === 0 && is_file($out) && filesize($out) > 0;
    }

    private function videoFrame(string $src, string $work): string
    {
        $probe = ExternalTool::run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', $src], 60, null, $this->readOnly);
        $duration = is_numeric(trim($probe['stdout'])) ? (float) trim($probe['stdout']) : 0.0;
        $frame = $work . '/frame.png';
        foreach ($duration >= 2.0 ? [(string) self::VIDEO_SEEK_SECONDS, '0'] : ['0'] as $ss) {
            ExternalTool::run(['ffmpeg', '-v', 'error', '-nostdin', '-threads', '1', '-ss', $ss, '-i', $src, '-frames:v', '1', '-y', $frame], 180, null, $this->readOnly);
            clearstatcache(true, $frame);
            if (is_file($frame) && filesize($frame) > 0) {
                return $frame;
            }
        }
        throw new PreviewException('Kein Standbild aus dem Video');
    }

    /**
     * Dual-Fisheye → equirektangulares Einzelbild (ffmpeg v360, feste Argumente, Zeitlimit). Bei zwei Linsenspuren
     * (Insta360 X4/X5 ab 5,7K) werden beide Spuren nebeneinandergelegt: Spur 1 (hintere Linse) links, Spur 0 (vordere)
     * rechts – so wie ffmpeg „dfisheye“ die Hälften deutet (rechts = Blickrichtung).
     *
     * @param array<string, mixed> $params
     */
    private function sphereFrame(string $src, string $work, bool $isVideo, array $params, string $variant): string
    {
        $outWidth = $variant === 'large' ? 2048 : 1024;
        $v360 = Projection::v360Filter(Projection::DUAL_FISHEYE, $params, $outWidth);
        $twoTracks = ($params['layout'] ?? null) === 'two_tracks';
        // vor der Umrechnung verkleinern (8K-Bilder brauchen sonst viel Speicher und Zeit)
        $graph = $twoTracks
            ? '[0:v:1]scale=' . $outWidth . ':-2[b];[0:v:0]scale=' . $outWidth . ':-2[f];[b][f]hstack=inputs=2,' . $v360 . '[v]'
            : '[0:v:0]scale=' . (2 * $outWidth) . ':-2,' . $v360 . '[v]';
        $frame = $work . '/sphere.png';
        $seeks = $isVideo ? [(string) self::VIDEO_SEEK_SECONDS, '0'] : [null];
        foreach ($seeks as $ss) {
            $cmd = ['ffmpeg', '-v', 'error', '-nostdin', '-threads', '1'];
            if ($ss !== null) {
                array_push($cmd, '-ss', $ss);
            }
            array_push($cmd, '-i', $src, '-filter_complex', $graph, '-map', '[v]', '-frames:v', '1', '-y', $frame);
            ExternalTool::run($cmd, 180, null, $this->readOnly);
            clearstatcache(true, $frame);
            if (is_file($frame) && filesize($frame) > 0) {
                return $frame;
            }
        }
        throw new PreviewException('Keine 360°-Vorschau erzeugbar');
    }

    /** RAW: größte eingebettete JPEG-Vorschau, sonst dcraw_emu. */
    private function rawImage(string $src, string $work, string $variant): string
    {
        $best = null;
        $bestPixels = 0;
        foreach (['JpgFromRaw', 'PreviewImage', 'OtherImage'] as $i => $tag) {
            $file = "$work/embedded$i.jpg";
            ExternalTool::run(['exiftool', '-b', '-' . $tag, $src], 120, $file, $this->readOnly);
            clearstatcache(true, $file);
            if (!is_file($file) || filesize($file) < 1000) {
                continue;
            }
            $info = @getimagesize($file);
            if (!is_array($info) || $info[2] !== IMAGETYPE_JPEG) {
                continue;
            }
            $pixels = (int) $info[0] * (int) $info[1];
            if ($pixels > $bestPixels) {
                $best = $file;
                $bestPixels = $pixels;
            }
        }
        $minPixels = $variant === 'large' ? 1024 * 680 : 160 * 120;
        if ($best !== null && $bestPixels >= $minPixels) {
            // Ausrichtung der RAW-Datei übernehmen, damit vipsthumbnail richtig dreht
            ExternalTool::run(['exiftool', '-q', '-q', '-overwrite_original', '-TagsFromFile', $src, '-Orientation', $best], 60, null, $this->readOnly);
            return $best;
        }
        // eingebettetes Vorschaubild über libraw, sonst halbe Auflösung entwickeln
        if ($variant === 'thumb') {
            ExternalTool::run(['dcraw_emu', '-e', $src], 120, null, $this->readOnly);
            foreach (["$src.thumb.jpg", "$src.thumb.ppm"] as $f) {
                if (is_file($f) && filesize($f) > 0) {
                    return $f;
                }
            }
        }
        ExternalTool::run(['dcraw_emu', '-T', '-h', '-w', $src], 300, null, $this->readOnly);
        if (is_file("$src.tiff") && filesize("$src.tiff") > 0) {
            return "$src.tiff";
        }
        if ($best !== null) {
            return $best;
        }
        throw new PreviewException('RAW-Datei nicht lesbar');
    }

    /** HEIC ohne passenden vips-Decoder: eingebettete Vorschau oder ffmpeg-Standbild. */
    private function heicFallback(string $src, string $work): ?string
    {
        foreach (['PreviewImage', 'ThumbnailImage'] as $tag) {
            $file = "$work/heic-$tag.jpg";
            ExternalTool::run(['exiftool', '-b', '-' . $tag, $src], 60, $file, $this->readOnly);
            if (is_file($file) && filesize($file) > 1000) {
                return $file;
            }
        }
        $frame = "$work/heic.png";
        ExternalTool::run(['ffmpeg', '-v', 'error', '-nostdin', '-threads', '1', '-i', $src, '-frames:v', '1', '-y', $frame], 120, null, $this->readOnly);
        return is_file($frame) && filesize($frame) > 0 ? $frame : null;
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            $base = basename($f);
            if ($base !== '.' && $base !== '..') {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }
}
