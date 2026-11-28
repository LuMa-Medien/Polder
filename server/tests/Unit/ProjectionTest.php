<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Media\MetadataExtractor;
use Polder\Media\Projection;
use PHPUnit\Framework\TestCase;

final class ProjectionTest extends TestCase
{
    public function testInsta360PhotoAndVideoLayouts(): void
    {
        $insta = ['camera' => 'Insta360 X5', 'firmware' => null, 'offset' => '2_1_2_3_0_0_90_4_5_6_0_0_-90_100_50', 'resolution' => null];
        $photo = Projection::detect('insp', 'image', ['width' => 11904, 'height' => 5952, 'insta360' => $insta]);
        self::assertNotNull($photo);
        self::assertSame('dual_fisheye', $photo['projection']);
        self::assertSame('camera', $photo['source']);
        self::assertSame('side_by_side', $photo['params']['layout']);
        self::assertSame(Projection::INSTA360_PHOTO_FOV, $photo['params']['fovDeg']);
        self::assertSame('Insta360 X5', $photo['params']['camera']);
        self::assertCount(2, $photo['params']['calibration']['lenses']);

        // X5 ab 5,7K: zwei quadratische HEVC-Spuren
        $two = Projection::detect('insv', 'video', ['video_streams' => [
            ['width' => 3840, 'height' => 3840, 'codec' => 'hevc'], ['width' => 3840, 'height' => 3840, 'codec' => 'hevc'],
        ]], ['videoFov' => 195.0, 'roll' => 180.0]);
        self::assertNotNull($two);
        self::assertSame('two_tracks', $two['params']['layout']);
        self::assertSame(195.0, $two['params']['fovDeg']);
        self::assertSame(180.0, $two['params']['rollDeg']);

        // LRV: beide Kreise in einem Bild
        $lrv = Projection::detect('lrv', 'video', ['video_streams' => [['width' => 1920, 'height' => 960, 'codec' => 'h264']]]);
        self::assertSame('side_by_side', $lrv['params']['layout'] ?? null);

        // Einzelne Linse (quadratisch, eine Spur) ist kein 360°-Bild
        self::assertNull(Projection::detect('insv', 'video', ['video_streams' => [['width' => 2880, 'height' => 2880, 'codec' => 'h264']]]));
        self::assertNull(Projection::detect('insp', 'image', ['width' => 4000, 'height' => 3000]));
    }

    public function testEquirectangularNeedsMetadata(): void
    {
        // 2:1-Panorama ohne Metadaten: kein Fehlalarm
        self::assertNull(Projection::detect('jpg', 'image', ['width' => 8000, 'height' => 4000]));
        self::assertNull(Projection::detect('jpg', 'image', ['width' => 8000, 'height' => 4000, 'spherical' => ['ProjectionType' => 'cylindrical']]));

        $gpano = Projection::detect('jpg', 'image', ['width' => 8000, 'height' => 4000, 'spherical' => ['ProjectionType' => 'equirectangular']]);
        self::assertNotNull($gpano);
        self::assertSame('equirectangular', $gpano['projection']);
        self::assertSame('metadata', $gpano['source']);

        // Metadaten, aber Seitenverhältnis passt nicht und kein Ausschnitt → nicht als 360° zeigen
        self::assertNull(Projection::detect('jpg', 'image', ['width' => 4000, 'height' => 3000, 'spherical' => ['ProjectionType' => 'equirectangular']]));

        // Teilpanorama mit gültigem GPano-Ausschnitt
        $crop = Projection::detect('jpg', 'image', ['width' => 6000, 'height' => 1500, 'spherical' => [
            'ProjectionType' => 'equirectangular', 'FullPanoWidthPixels' => 8000, 'FullPanoHeightPixels' => 4000,
            'CroppedAreaLeftPixels' => 1000, 'CroppedAreaTopPixels' => 1250, 'CroppedAreaImageWidthPixels' => 6000, 'CroppedAreaImageHeightPixels' => 1500,
        ]]);
        self::assertSame(['fullWidth' => 8000, 'fullHeight' => 4000, 'left' => 1000, 'top' => 1250, 'width' => 6000, 'height' => 1500], $crop['params']['crop'] ?? null);
        // unstimmiger Ausschnitt
        self::assertNull(Projection::detect('jpg', 'image', ['width' => 6000, 'height' => 1500, 'spherical' => [
            'ProjectionType' => 'equirectangular', 'FullPanoWidthPixels' => 8000, 'FullPanoHeightPixels' => 4000,
            'CroppedAreaLeftPixels' => 5000, 'CroppedAreaTopPixels' => 0, 'CroppedAreaImageWidthPixels' => 6000, 'CroppedAreaImageHeightPixels' => 1500,
        ]]));

        // Video: Spherical V2 laut ffprobe, Stereo oben/unten (1:1)
        $v = Projection::detect('mp4', 'video', ['spherical_projection' => 'equirectangular', 'stereo' => 'top-bottom',
            'video_streams' => [['width' => 4096, 'height' => 4096, 'codec' => 'hevc']]]);
        self::assertSame('top_bottom', $v['params']['stereo'] ?? null);
        // Spherical V1 (GSpherical-XML)
        $v1 = Projection::detect('mp4', 'video', ['spherical' => ['ProjectionType' => 'equirectangular', 'Spherical' => true],
            'video_streams' => [['width' => 5760, 'height' => 2880, 'codec' => 'h264']]]);
        self::assertSame('equirectangular', $v1['projection'] ?? null);
        // Insta360-Export mit Metadaten: equirectangular hat Vorrang vor dem Kameraformat
        $exp = Projection::detect('mp4', 'video', ['spherical_projection' => 'equirectangular', 'insta360' => ['camera' => 'Insta360 X5'],
            'video_streams' => [['width' => 7680, 'height' => 3840, 'codec' => 'hevc']]]);
        self::assertSame('equirectangular', $exp['projection'] ?? null);
        // Andere Insta360-Kameras (Ace Pro) mit Anhang sind keine 360°-Kameras
        self::assertNull(Projection::detect('mp4', 'video', ['insta360' => ['camera' => 'Insta360 Ace Pro 2'],
            'video_streams' => [['width' => 3840, 'height' => 2160, 'codec' => 'h264']]]));
        self::assertSame('dual_fisheye', Projection::detect('mp4', 'video', ['insta360' => ['camera' => 'Insta360 X4'],
            'video_streams' => [['width' => 5760, 'height' => 2880, 'codec' => 'h264']]])['projection'] ?? null);
    }

    public function testManualParamsAndHelpers(): void
    {
        $p = Projection::manualParams('dual_fisheye', ['rollDeg' => 540, 'fovDeg' => 400, 'stereo' => 'top_bottom'], 'video');
        self::assertSame(180.0, $p['rollDeg']);
        self::assertSame(240.0, $p['fovDeg']);
        self::assertSame('side_by_side', $p['layout']);
        self::assertArrayNotHasKey('stereo', $p);
        $e = Projection::manualParams('equirectangular', ['yawDeg' => -190, 'stereo' => 'top_bottom', 'layout' => 'two_tracks'], 'image');
        self::assertSame(170.0, $e['yawDeg']);
        self::assertSame('top_bottom', $e['stereo']);
        self::assertArrayNotHasKey('layout', $e);
        self::assertSame(0.0, Projection::normAngle(NAN));

        self::assertSame(
            'v360=input=dfisheye:output=e:ih_fov=200.00:iv_fov=200.00:yaw=0.00:pitch=0.00:roll=180.00:w=1024:h=512',
            Projection::v360Filter('dual_fisheye', ['fovDeg' => 200, 'rollDeg' => 180, 'yawDeg' => 'kaputt;rm'], 1024),
        );
    }

    public function testFfprobeParsing(): void
    {
        $r = MetadataExtractor::parseFfprobe([
            'streams' => [
                ['codec_type' => 'video', 'codec_name' => 'hevc', 'width' => 3840, 'height' => 3840, 'duration' => '10.0'],
                ['codec_type' => 'video', 'codec_name' => 'hevc', 'width' => 3840, 'height' => 3840],
                ['codec_type' => 'audio', 'codec_name' => 'aac'],
                ['codec_type' => 'video', 'codec_name' => 'mjpeg', 'width' => 320, 'height' => 320, 'disposition' => ['attached_pic' => 1]],
            ],
            'format' => ['duration' => '10.5'],
        ]);
        self::assertSame('hevc', $r['video_codec']);
        self::assertCount(2, $r['video_streams']);
        self::assertSame(7680, $r['width']);
        self::assertSame(3840, $r['height']);
        self::assertSame(10500, $r['duration_ms']);

        $s = MetadataExtractor::parseFfprobe(['streams' => [[
            'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 5760, 'height' => 2880,
            'side_data_list' => [['side_data_type' => 'Spherical Mapping', 'projection' => 'equirectangular'], ['side_data_type' => 'Display Matrix', 'rotation' => 0]],
        ]]]);
        self::assertSame('equirectangular', $s['spherical_projection']);
        self::assertSame(5760, $s['width']);
        // ungültige Codec-Namen werden verworfen
        self::assertNull(MetadataExtractor::parseFfprobe(['streams' => [['codec_type' => 'video', 'codec_name' => '<x>', 'width' => 1, 'height' => 1]]])['video_codec']);
    }
}
