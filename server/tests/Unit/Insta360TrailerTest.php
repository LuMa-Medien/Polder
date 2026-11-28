<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Media\Insta360Trailer;
use PHPUnit\Framework\TestCase;

final class Insta360TrailerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/insta-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public static function meta(string $camera = 'Insta360 X5', string $offset = '2_1920.000_1920.000_1900.000_0.000_0.000_90.000_5760.000_1920.000_1900.000_0.100_-0.200_-90.000_7680_3840_7'): string
    {
        return Insta360Trailer::protoString(1, 'IXSE1234567')
            . Insta360Trailer::protoString(2, $camera)
            . Insta360Trailer::protoString(3, 'v1.2.3')
            // varint-Feld und fixed64-Feld werden übersprungen
            . Insta360Trailer::encodeVarint(4 << 3) . Insta360Trailer::encodeVarint(300)
            . Insta360Trailer::encodeVarint((6 << 3) | 1) . str_repeat("\x01", 8)
            . Insta360Trailer::protoString(5, $offset)
            . Insta360Trailer::protoString(44, Insta360Trailer::encodeVarint(1 << 3) . Insta360Trailer::encodeVarint(7680) . Insta360Trailer::encodeVarint(2 << 3) . Insta360Trailer::encodeVarint(3840));
    }

    public function testReadsMetadataRecordBehindOtherRecords(): void
    {
        // Datei = Medieninhalt ‖ Anhang mit Bewegungsdaten (0x300), Metadaten (0x101), Belichtung (0x400)
        $trailer = Insta360Trailer::build([0x101 => self::meta(), 0x300 => random_bytes(56 * 20), 0x400 => random_bytes(32)]);
        file_put_contents($this->file, random_bytes(5000) . $trailer);
        $r = Insta360Trailer::read($this->file);
        self::assertNotNull($r);
        self::assertSame('Insta360 X5', $r['camera']);
        self::assertSame('v1.2.3', $r['firmware']);
        self::assertSame([7680, 3840], $r['resolution']);
        $cal = Insta360Trailer::parseOffset($r['offset']);
        self::assertNotNull($cal);
        self::assertCount(2, $cal['lenses']);
        self::assertSame(90.0, $cal['lenses'][0]['roll']);
        self::assertSame(-90.0, $cal['lenses'][1]['roll']);
        self::assertSame(7680, $cal['width']);
        self::assertSame(3840, $cal['height']);
    }

    public function testNoTrailerOrBrokenTrailerGivesNull(): void
    {
        file_put_contents($this->file, random_bytes(500));
        self::assertNull(Insta360Trailer::read($this->file));
        file_put_contents($this->file, 'kurz');
        self::assertNull(Insta360Trailer::read($this->file));
        self::assertNull(Insta360Trailer::read($this->file . '-fehlt'));

        $trailer = Insta360Trailer::build([0x101 => self::meta()]);
        // Anhanglänge größer als die Datei
        $bad = substr_replace($trailer, pack('V', 0x7fffffff), -40, 4);
        file_put_contents($this->file, $bad);
        self::assertNull(Insta360Trailer::read($this->file));
        // Anhanglänge kleiner als die Fußzeile
        file_put_contents($this->file, substr_replace($trailer, pack('V', 10), -40, 4));
        self::assertNull(Insta360Trailer::read($this->file));
        // Eintragslänge reicht vor den Anhang
        file_put_contents($this->file, substr_replace($trailer, pack('vV', 0x101, 0x7ffffff0), -78, 6));
        self::assertNull(Insta360Trailer::read($this->file));
    }

    public function testManipulatedRecordChainStopsSafely(): void
    {
        // Metadateneintrag fehlt: Anhang erkannt, aber ohne Angaben
        file_put_contents($this->file, random_bytes(100) . Insta360Trailer::build([0x300 => random_bytes(112), 0x700 => random_bytes(53)]));
        self::assertSame(['camera' => null, 'firmware' => null, 'offset' => null, 'resolution' => null], Insta360Trailer::read($this->file));
        // Kaputtes Protobuf (Länge über das Ende hinaus, Steuerzeichen): nichts Falsches, kein Fehler
        $proto = Insta360Trailer::protoString(2, "Insta\x00360\x07 X5") . "\x2a\xff\xff\xff\x0f" . 'abc';
        $second = $this->file . '-b';
        file_put_contents($second, Insta360Trailer::build([0x101 => $proto]));
        $r = Insta360Trailer::read($second);
        @unlink($second);
        self::assertNotNull($r);
        self::assertSame('Insta360 X5', $r['camera']);
        self::assertNull($r['offset']);
        // Zufallsdaten als Protobuf
        for ($i = 0; $i < 50; $i++) {
            $meta = Insta360Trailer::parseMeta(random_bytes(200));
            self::assertArrayHasKey('camera', $meta);
        }
    }

    public function testParseOffsetRejectsInvalid(): void
    {
        self::assertNull(Insta360Trailer::parseOffset(null));
        self::assertNull(Insta360Trailer::parseOffset(''));
        self::assertNull(Insta360Trailer::parseOffset('x_1_2'));
        self::assertNull(Insta360Trailer::parseOffset('2_1_2_3'));
        self::assertNull(Insta360Trailer::parseOffset('9_1_2_3_4_5_6'));
        self::assertNull(Insta360Trailer::parseOffset('1_1_2_3_4_5_NAN'));
        self::assertNull(Insta360Trailer::parseOffset('1_1_2_3_4_5_1e99'));
        self::assertNull(Insta360Trailer::parseOffset(str_repeat('1_', 2000)));
        $one = Insta360Trailer::parseOffset('1_10_20_30_0_0_0');
        self::assertNotNull($one);
        self::assertNull($one['width']);
    }
}
