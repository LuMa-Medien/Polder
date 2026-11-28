<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\Media\Insta360Trailer;
use Polder\Media\Mp4Boxes;
use Polder\Tests\Unit\Insta360TrailerTest;
use PHPUnit\Framework\Assert;

/**
 * Kleine synthetische MP4-Dateien (ffmpeg) mit dem Aufbau großer Kameradateien: moov am Ende hinter dem mdat,
 * davor eine Füllbox (Daten der ersten Sekunden liegen nicht am Dateianfang), dahinter ein Insta360-Anhang mit
 * großen „Bewegungsdaten“ (moov liegt nicht am Dateiende).
 */
final class Mp4Fixture
{
    /**
     * @param int $tracks Videospuren (2 = je Linse eine quadratische Spur wie Insta360 X4/X5)
     */
    public static function video(string $dir, int $width, int $height, int $tracks = 1, float $seconds = 4.0): string
    {
        $out = $dir . '/fixture-' . bin2hex(random_bytes(4)) . '.mp4';
        $cmd = ['ffmpeg', '-v', 'error', '-nostdin'];
        for ($t = 0; $t < $tracks; $t++) {
            array_push($cmd, '-f', 'lavfi', '-i', sprintf('testsrc=duration=%s:size=%dx%d:rate=10', $seconds, $width, $height));
        }
        array_push($cmd, '-f', 'lavfi', '-i', sprintf('sine=frequency=440:duration=%s', $seconds));
        for ($t = 0; $t <= $tracks; $t++) {
            array_push($cmd, '-map', (string) $t);
        }
        // ein Schlüsselbild am Anfang: das Standbild bei 1 s braucht alle Bilder davor
        array_push($cmd, '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-g', '100', '-c:a', 'aac', '-y', $out);
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $o, $rc);
        Assert::assertSame(0, $rc, implode("\n", $o));
        $data = (string) file_get_contents($out);
        unlink($out);
        return $data;
    }

    /** Füllbox („free“, $bytes) direkt hinter ftyp einfügen und die Chunk-Positionen (stco/co64) nachziehen. */
    public static function withFiller(string $mp4, int $bytes): string
    {
        $read = static fn (int $o, int $l): string => substr($mp4, $o, $l);
        $boxes = Mp4Boxes::topLevel($read, strlen($mp4));
        Assert::assertSame('ftyp', $boxes[0]['type']);
        foreach ($boxes as $b) {
            if ($b['type'] !== 'moov') {
                continue;
            }
            $moov = ['start' => $b['offset'] + $b['header'], 'end' => $b['offset'] + $b['size']];
            foreach (Mp4Boxes::children($mp4, $moov['start'], $moov['end']) as $trak) {
                if ($trak['type'] !== 'trak') {
                    continue;
                }
                $stbl = Mp4Boxes::find($mp4, $trak, 'mdia', 'minf', 'stbl');
                Assert::assertNotNull($stbl);
                foreach (Mp4Boxes::children($mp4, $stbl['start'], $stbl['end']) as $c) {
                    if ($c['type'] !== 'stco' && $c['type'] !== 'co64') {
                        continue;
                    }
                    $n = (int) unpack('N', $mp4, $c['start'] + 4)[1];
                    for ($i = 0; $i < $n; $i++) {
                        if ($c['type'] === 'stco') {
                            $p = $c['start'] + 8 + 4 * $i;
                            $mp4 = substr_replace($mp4, pack('N', (int) unpack('N', $mp4, $p)[1] + $bytes), $p, 4);
                        } else {
                            $p = $c['start'] + 8 + 8 * $i;
                            $mp4 = substr_replace($mp4, pack('J', (int) unpack('J', $mp4, $p)[1] + $bytes), $p, 8);
                        }
                    }
                }
            }
        }
        $at = $boxes[0]['size'];
        return substr($mp4, 0, $at) . pack('N', $bytes) . 'free' . random_bytes($bytes - 8) . substr($mp4, $at);
    }

    /** Insta360-Anhang (Metadaten der Kamera, $motionBytes „Bewegungsdaten“) anhängen. */
    public static function withInsta360Trailer(string $mp4, int $motionBytes, string $camera = 'Insta360 X5'): string
    {
        return $mp4 . Insta360Trailer::build([0x101 => Insta360TrailerTest::meta($camera), 0x300 => random_bytes($motionBytes), 0x400 => random_bytes(32)]);
    }
}
