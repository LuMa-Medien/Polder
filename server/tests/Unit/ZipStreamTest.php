<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Files\ZipStream;
use PHPUnit\Framework\TestCase;

final class ZipStreamTest extends TestCase
{
    private function write(ZipStream $zip): string
    {
        $path = sys_get_temp_dir() . '/zipstream-' . bin2hex(random_bytes(4)) . '.zip';
        $fh = fopen($path, 'wb');
        self::assertNotFalse($fh);
        foreach ($zip->stream() as $chunk) {
            fwrite($fh, $chunk);
        }
        fclose($fh);
        self::assertSame($zip->size(), filesize($path));
        return $path;
    }

    public function testSmallArchiveWithCrcTimesAndAttributes(): void
    {
        $zip = new ZipStream(new \DateTimeZone('Europe/Berlin'));
        $mtime = (new \DateTimeImmutable('2024-05-01T08:00:10Z'))->getTimestamp();
        $zip->addDirectory('Ordner', $mtime);
        $zip->addFile('Ordner/ä.txt', 11, $mtime, fn (): array => ['Hallo ', '', 'Welt', '!']);
        $zip->addFile('leer', 0, 0, fn (): array => []);
        $path = $this->write($zip);
        $z = new \ZipArchive();
        self::assertTrue($z->open($path, \ZipArchive::CHECKCONS) === true);
        self::assertSame(3, $z->numFiles);
        self::assertSame('Hallo Welt!', $z->getFromName('Ordner/ä.txt'));
        $stat = $z->statName('Ordner/ä.txt');
        self::assertIsArray($stat);
        self::assertSame(crc32('Hallo Welt!'), $stat['crc']);
        // DOS-Zeit in Ortszeit (2024-05-01 10:00:10 MESZ) im ersten lokalen Kopf, UTF-8-Flag gesetzt
        $head = unpack('Vsig/vversion/vflags/vmethod/vtime/vdate', (string) file_get_contents($path, false, null, 0, 14));
        self::assertIsArray($head);
        self::assertSame(0x04034b50, $head['sig']);
        self::assertSame(0x0800, $head['flags'] & 0x0800);
        self::assertSame((10 << 11) | (0 << 5) | 5, $head['time']);
        self::assertSame((44 << 9) | (5 << 5) | 1, $head['date']);
        self::assertSame('', $z->getFromName('leer'));
        self::assertNotFalse($z->statName('Ordner/'));
        $z->close();
        unlink($path);
    }

    public function testWrongLengthAborts(): void
    {
        $zip = new ZipStream(new \DateTimeZone('UTC'));
        $zip->addFile('x', 5, 0, fn (): array => ['abc']);
        $this->expectException(\RuntimeException::class);
        foreach ($zip->stream() as $_) {
            // nichts
        }
    }

    public function testZip64EndOfCentralDirectoryForManyEntries(): void
    {
        $zip = new ZipStream(new \DateTimeZone('UTC'));
        $n = 70_000;
        for ($i = 0; $i < $n; $i++) {
            $zip->addFile("f$i", 1, 0, fn (): array => ['x']);
        }
        $path = $this->write($zip);
        $z = new \ZipArchive();
        self::assertTrue($z->open($path) === true);
        self::assertSame($n, $z->numFiles);
        self::assertSame('x', $z->getFromName('f69999'));
        $z->close();
        unlink($path);
    }
}
