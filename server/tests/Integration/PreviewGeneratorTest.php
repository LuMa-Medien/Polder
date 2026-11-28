<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Media\PreviewException;
use Polder\Media\PreviewGenerator;
use Polder\Storage\Spool;
use Polder\Tests\Http\MediaFlowTest;
use Polder\Tests\TestCase;

final class PreviewGeneratorTest extends TestCase
{
    private function gen(): PreviewGenerator
    {
        return $this->c->get(PreviewGenerator::class);
    }

    private function tmp(string $name): string
    {
        return $this->c->get(Spool::class)->path('tmp', $name . '-' . bin2hex(random_bytes(4)));
    }

    public function testImageVariants(): void
    {
        $src = $this->tmp('src');
        file_put_contents($src, MediaFlowTest::jpeg(3000, 2000, 7));
        $thumb = $this->tmp('thumb');
        $r = $this->gen()->generate($src, 'jpg', 'image/jpeg', 'thumb', $thumb);
        self::assertSame(['width' => 320, 'height' => 213], ['width' => $r['width'], 'height' => $r['height']]);
        self::assertSame(filesize($thumb), $r['size']);
        self::assertSame('WEBP', (string) file_get_contents($thumb, false, null, 8, 4));

        $large = $this->tmp('large');
        $r = $this->gen()->generate($src, 'jpg', 'image/jpeg', 'large', $large);
        self::assertSame(2048, $r['width']);
        self::assertSame(1365, $r['height']);

        // kleine Bilder werden nicht vergrößert
        file_put_contents($src, MediaFlowTest::jpeg(200, 100));
        $r = $this->gen()->generate($src, 'jpg', 'image/jpeg', 'thumb', $thumb);
        self::assertSame(200, $r['width']);
        // keine Reste im tmp-Verzeichnis
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/tmp/pv-*') ?: []);
    }

    public function testShortVideoUsesFirstFrame(): void
    {
        $src = $this->tmp('clip') . '.mp4';
        exec('ffmpeg -v error -f lavfi -i testsrc=duration=1:size=640x360:rate=10 -y ' . escapeshellarg($src));
        $out = $this->tmp('vthumb');
        $r = $this->gen()->generate($src, 'mp4', 'video/mp4', 'thumb', $out);
        self::assertSame(320, $r['width']);
        self::assertSame(180, $r['height']);
    }

    public function testBrokenFileThrowsPreviewException(): void
    {
        $src = $this->tmp('broken');
        file_put_contents($src, 'kein Bild');
        $this->expectException(PreviewException::class);
        $this->gen()->generate($src, 'jpg', 'image/jpeg', 'thumb', $this->tmp('x'));
    }
}
