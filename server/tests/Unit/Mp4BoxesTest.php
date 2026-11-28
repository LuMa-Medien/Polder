<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Media\Insta360Trailer;
use Polder\Media\Mp4Boxes;
use Polder\Media\Mp4Exception;
use Polder\Tests\Support\Mp4Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MP4/MOV-Aufbau für die gezielte Teil-Entschlüsselung: Top-Level-Boxen (64-Bit-Größe, Größe 0, Anhang dahinter),
 * Probenbereiche aus dem moov (gegen ffprobe geprüft), beschädigte Boxen → Mp4Exception statt Endlosschleife.
 */
final class Mp4BoxesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/polder-mp4-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)) . $type . $payload;
    }

    private static function box64(string $type, string $payload): string
    {
        return pack('N', 1) . $type . pack('J', 16 + strlen($payload)) . $payload;
    }

    /** @return list<array{type: string, offset: int, header: int, size: int}> */
    private static function top(string $data, ?int $end = null): array
    {
        return Mp4Boxes::topLevel(static fn (int $o, int $l): string => substr($data, $o, $l), $end ?? strlen($data));
    }

    public function testTopLevelWith64BitSizeSizeZeroAndTrailer(): void
    {
        $data = self::box('ftyp', 'isom0000') . self::box64('mdat', str_repeat("\x01", 1000)) . self::box('moov', str_repeat("\x02", 50));
        $boxes = self::top($data);
        self::assertSame(['ftyp', 'mdat', 'moov'], array_column($boxes, 'type'));
        self::assertSame([16, 16, 1016], [$boxes[1]['offset'], $boxes[1]['header'], $boxes[1]['size']]);
        self::assertSame(1032, $boxes[2]['offset']);

        // Größe 0: bis zum Ende
        $zero = self::box('ftyp', 'qt  0000') . pack('N', 0) . 'mdat' . str_repeat("\0", 500);
        self::assertSame(['type' => 'mdat', 'offset' => 16, 'header' => 8, 'size' => 508], self::top($zero)[1]);

        // Fremdes hinter der letzten Box (z. B. Kamera-Anhang ohne Boxaufbau) beendet die Liste
        $trailer = Insta360Trailer::build([0x101 => 'x', 0x300 => random_bytes(300)]);
        self::assertSame(['ftyp', 'mdat', 'moov'], array_column(self::top($data . "\0\0\0\0\0\0\0\0" . $trailer), 'type'));
        // mit bekannter Anhanglänge endet die Suche genau davor
        self::assertCount(3, self::top($data . $trailer, strlen($data)));

        // Insta360 X5: Anhang hinter dem moov beginnt wie ein Boxkopf („inst“), dessen Größe über das Ende reicht
        $inst = pack('N', 0x7fffffff) . 'inst' . random_bytes(200);
        self::assertSame(['ftyp', 'mdat', 'moov'], array_column(self::top($data . $inst), 'type'));

        // abgebrochene Aufnahme: mdat über das Ende wird gekürzt
        $cut = substr(self::box('ftyp', 'isom0000') . self::box('mdat', str_repeat("\x01", 1000)), 0, 700);
        self::assertSame(684, self::top($cut)[1]['size']);
    }

    /** @return array<string, array{0: string}> */
    public static function brokenFiles(): array
    {
        return [
            'kein MP4' => [random_bytes(4) . 'abc' . "\x01" . random_bytes(100)],
            'erste Box zu klein' => [pack('N', 4) . 'ftyp' . str_repeat("\0", 20)],
            '64-Bit-Größe kleiner als Kopf' => [pack('N', 1) . 'ftyp' . pack('J', 8) . str_repeat("\0", 20)],
            '64-Bit-Größe ab 2^63' => [pack('N', 1) . 'ftyp' . "\x80\0\0\0\0\0\0\0" . str_repeat("\0", 20)],
            'moov über das Ende' => [self::box('ftyp', 'isom0000') . pack('N', 5000) . 'moov' . str_repeat("\0", 100)],
            'zu viele Boxen' => [str_repeat(self::box('free', ''), 5000)],
        ];
    }

    #[DataProvider('brokenFiles')]
    public function testBrokenTopLevelGivesCleanError(string $data): void
    {
        $this->expectException(Mp4Exception::class);
        self::top($data);
    }

    public function testBrokenChildrenGiveCleanError(): void
    {
        $moov = self::box('moov', self::box('trak', pack('N', 3) . 'mdia'));
        try {
            Mp4Boxes::children($moov, 16, strlen($moov));
            self::fail('Kind-Box mit Größe 3');
        } catch (Mp4Exception) {
            $this->addToAssertionCount(1);
        }
        // Kind größer als die Elternbox
        $moov = self::box('moov', self::box('trak', pack('N', 400) . 'mdia'));
        $this->expectException(Mp4Exception::class);
        Mp4Boxes::children($moov, 16, strlen($moov));
    }

    public function testSampleRangesMatchFfprobePackets(): void
    {
        $mp4 = Mp4Fixture::withFiller(Mp4Fixture::video($this->dir, 160, 160, 2, 6.0), 100_000);
        file_put_contents($this->dir . '/v.mp4', $mp4);
        $moov = null;
        foreach (self::top($mp4) as $b) {
            if ($b['type'] === 'moov') {
                $moov = substr($mp4, $b['offset'], $b['size']);
            }
        }
        self::assertNotNull($moov);
        $ranges = Mp4Boxes::sampleRanges($moov, 3.0, 1 << 30);
        self::assertNotSame([], $ranges);

        exec('ffprobe -v error -show_entries packet=stream_index,dts_time,size,pos -of csv=p=0 ' . escapeshellarg($this->dir . '/v.mp4'), $lines, $rc);
        self::assertSame(0, $rc);
        $inside = static function (int $from, int $to) use ($ranges): bool {
            foreach ($ranges as [$a, $b]) {
                if ($from >= $a && $to <= $b) {
                    return true;
                }
            }
            return false;
        };
        $videoIn = 0;
        $after = 0;
        foreach ($lines as $line) {
            [$stream, $dts, $size, $pos] = explode(',', $line);
            $range = [(int) $pos, (int) $pos + (int) $size];
            if ($stream !== '2' && (float) $dts < 3.0) {
                // jedes Bild beider Videospuren der ersten 3 s ist enthalten
                self::assertTrue($inside(...$range), "Bild Spur $stream bei $dts s fehlt");
                $videoIn++;
            } elseif ((float) $dts > 3.2 && $inside(...$range)) {
                $after++;
            }
        }
        self::assertSame(60, $videoIn, '2 Spuren × 30 Bilder');
        self::assertSame(0, $after, 'nichts hinter dem Fenster');
        self::assertLessThan(strlen($mp4), array_sum(array_map(static fn (array $r): int => $r[1] - $r[0], $ranges)));
        // Budget je Spur begrenzt
        $small = Mp4Boxes::sampleRanges($moov, 3.0, 1);
        self::assertLessThan(array_sum(array_map(static fn (array $r): int => $r[1] - $r[0], $ranges)), array_sum(array_map(static fn (array $r): int => $r[1] - $r[0], $small)));
    }

    public function testDamagedSampleTablesGiveCleanError(): void
    {
        $mp4 = Mp4Fixture::video($this->dir, 64, 64, 1, 1.0);
        $moov = null;
        foreach (self::top($mp4) as $b) {
            if ($b['type'] === 'moov') {
                $moov = substr($mp4, $b['offset'], $b['size']);
            }
        }
        self::assertNotNull($moov);
        // Eintragszahl von stsc/stco/stts riesig → Tabelle abgeschnitten, kein Lesen außerhalb, keine Schleife
        foreach (['stsc', 'stco', 'stts', 'stsz'] as $type) {
            $p = strpos($moov, $type);
            self::assertNotFalse($p);
            $bad = substr_replace($moov, "\x7f\xff\xff\xff", $p + 4 + ($type === 'stsz' ? 8 : 4), 4);
            try {
                Mp4Boxes::sampleRanges($bad, 3.0, 1 << 30);
                self::fail("beschädigte $type ohne Fehler");
            } catch (Mp4Exception) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(Mp4Exception::class);
        Mp4Boxes::sampleRanges(self::box('free', ''), 3.0, 1 << 30);
    }
}
