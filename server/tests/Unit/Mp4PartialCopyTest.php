<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Crypto\KeyRing;
use Polder\Crypto\LmcFormat;
use Polder\Crypto\LmcReader;
use Polder\Crypto\Uuid;
use Polder\Media\Insta360Trailer;
use Polder\Media\Mp4Boxes;
use Polder\Media\Mp4Exception;
use Polder\Media\Mp4PartialCopy;
use Polder\Tests\Support\Mp4Fixture;
use PHPUnit\Framework\TestCase;

/**
 * Gezielte Teil-Entschlüsselung (kleine Chunks, damit die Grenzen greifen): moov hinter dem mdat und vor einem
 * großen Insta360-Anhang, erste Bilder nicht am Dateianfang – Metadaten, Anhang und Standbild stimmen trotzdem.
 */
final class Mp4PartialCopyTest extends TestCase
{
    private const CHUNK = 16384;
    private string $dir;
    private KeyRing $keys;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-mp4c-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        KeyRing::generate($this->dir . '/keys', 1);
        $this->keys = new KeyRing($this->dir . '/keys', 1);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function encrypted(string $plain): LmcReader
    {
        file_put_contents($this->dir . '/plain', $plain);
        $fh = fopen($this->dir . '/enc', 'wb');
        self::assertNotFalse($fh);
        LmcFormat::encrypt($this->dir . '/plain', $fh, Uuid::v4(), [], $this->keys, self::CHUNK);
        fclose($fh);
        return new LmcReader($this->dir . '/enc', $this->keys);
    }

    /** @param list<string> $args */
    private static function shell(array $args): int
    {
        exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null', $o, $rc);
        return $rc;
    }

    public function testMoovTrailerAndFirstFramesAreDecrypted(): void
    {
        $mp4 = Mp4Fixture::withInsta360Trailer(Mp4Fixture::withFiller(Mp4Fixture::video($this->dir, 160, 160, 2, 6.0), 300_000), 400_000);
        $target = $this->dir . '/work.insv';
        $r = Mp4PartialCopy::write($this->encrypted($mp4), $target, 2 * self::CHUNK, 2 * self::CHUNK, 64 * self::CHUNK);
        self::assertNotNull($r);
        self::assertTrue($r['frames']);
        self::assertTrue($r['insta360']);
        self::assertLessThanOrEqual(64 * self::CHUNK, $r['bytes']);
        clearstatcache();
        $stat = stat($target);
        self::assertNotFalse($stat);
        self::assertSame(strlen($mp4), $stat['size'], 'volle Größe');
        self::assertLessThanOrEqual($r['bytes'] + 32 * 4096, $stat['blocks'] * 512, 'lückenhaft (sparse)');
        $work = (string) file_get_contents($target);

        // moov vollständig, Füllbox und Bewegungsdaten bleiben Lücke
        foreach (Mp4Boxes::topLevel(static fn (int $o, int $l): string => substr($mp4, $o, $l), strlen($mp4) - (int) Insta360Trailer::length(static fn (int $o, int $l): string => substr($mp4, $o, $l), strlen($mp4))) as $b) {
            if ($b['type'] === 'moov') {
                self::assertSame(substr($mp4, $b['offset'], $b['size']), substr($work, $b['offset'], $b['size']));
            }
        }
        self::assertSame(str_repeat("\0", 1000), substr($work, 200_000, 1000));
        self::assertSame(str_repeat("\0", 1000), substr($work, strlen($mp4) - 200_000, 1000));
        $insta = Insta360Trailer::read($target);
        self::assertNotNull($insta);
        self::assertSame('Insta360 X5', $insta['camera']);

        // ffprobe sieht beide Spuren und die Dauer; das Standbild bei 1 s gleicht dem aus dem Original
        exec('ffprobe -v error -show_entries stream=codec_type,width:format=duration -of csv=p=0 ' . escapeshellarg($target), $probe, $rc);
        self::assertSame(0, $rc);
        self::assertSame(['video,160', 'video,160', 'audio'], array_slice($probe, 0, 3));
        self::assertEqualsWithDelta(6.0, (float) $probe[3], 0.1);
        file_put_contents($this->dir . '/orig.mp4', $mp4);
        foreach (['orig.mp4' => 'a.png', 'work.insv' => 'b.png'] as $src => $png) {
            self::assertSame(0, self::shell(['ffmpeg', '-v', 'error', '-nostdin', '-ss', '1', '-i', $this->dir . '/' . $src,
                '-filter_complex', '[0:v:1][0:v:0]hstack=inputs=2[v]', '-map', '[v]', '-frames:v', '1', '-y', $this->dir . '/' . $png]));
        }
        self::assertSame(md5_file($this->dir . '/a.png'), md5_file($this->dir . '/b.png'), 'gleiches Standbild');
    }

    public function testBudgetTooSmallForMoovAndNonMp4(): void
    {
        $mp4 = Mp4Fixture::withFiller(Mp4Fixture::video($this->dir, 64, 64, 1, 1.0), 100_000);
        $target = $this->dir . '/work.mp4';
        try {
            Mp4PartialCopy::write($this->encrypted($mp4), $target, self::CHUNK, self::CHUNK, 2 * self::CHUNK);
            self::fail('moov passt nicht ins Budget');
        } catch (Mp4Exception) {
            self::assertFileDoesNotExist($target, 'Arbeitsdatei entfernt');
        }
        self::assertNull(Mp4PartialCopy::write($this->encrypted(random_bytes(100_000)), $target, self::CHUNK, self::CHUNK, 64 * self::CHUNK));
        self::assertFileDoesNotExist($target);
        // beschädigtes moov (Box über das Ende) → sauberer Fehler
        $broken = substr($mp4, 0, strlen($mp4) - 10);
        $this->expectException(Mp4Exception::class);
        Mp4PartialCopy::write($this->encrypted($broken), $target, self::CHUNK, self::CHUNK, 64 * self::CHUNK);
    }
}
