<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Polder\Files\FileNames;
use Polder\Http\ApiException;
use PHPUnit\Framework\TestCase;

final class FileNamesTest extends TestCase
{
    public function testNormalizeAndProblems(): void
    {
        self::assertSame("\u{00E4}rger.txt", FileNames::normalize("a\u{0308}rger.txt"));
        self::assertSame(' leer am Rand ', FileNames::normalize(' leer am Rand '));
        foreach (['', '.', '..', 'a/b', 'a\\b', "x\x00", "x\x7F", str_repeat('x', 256), null, 5] as $bad) {
            try {
                FileNames::normalize($bad);
                self::fail('Ungültiger Name angenommen: ' . var_export($bad, true));
            } catch (ApiException $e) {
                self::assertSame(422, $e->status);
            }
        }
        self::assertNull(FileNames::problem('...'));
        self::assertNull(FileNames::problem(str_repeat('x', 255)));
    }

    public function testVariantsAndPaths(): void
    {
        self::assertSame('Rechnung (2).pdf', FileNames::variant('Rechnung.pdf', 2, false));
        self::assertSame('archiv.tar (3).gz', FileNames::variant('archiv.tar.gz', 3, false));
        self::assertSame('Belege.2023 (2)', FileNames::variant('Belege.2023', 2, true));
        self::assertSame('.bashrc (2)', FileNames::variant('.bashrc', 2, false));
        $long = FileNames::variant(str_repeat('ä', 127) . '.txt', 12, false);
        self::assertLessThanOrEqual(255, strlen($long));
        self::assertTrue(mb_check_encoding($long, 'UTF-8'));
        self::assertStringEndsWith(' (12).txt', $long);

        self::assertSame(['Geräte', 'Galaxy S24', 'Download'], FileNames::splitPath('/Geräte//Galaxy S24/Download/'));
        self::assertSame([], FileNames::splitPath('///'));
        $this->expectException(ApiException::class);
        FileNames::splitPath('a/../b');
    }

    public function testMime(): void
    {
        self::assertSame('application/pdf', FileNames::guessMime('x.PDF'));
        self::assertSame('image/jpeg', FileNames::guessMime('foto.jpg'));
        self::assertSame('application/octet-stream', FileNames::guessMime('ohne'));
        self::assertSame('text/plain', FileNames::mime('TEXT/Plain', 'x.bin'));
        self::assertSame('application/zip', FileNames::mime('kaputt', 'x.zip'));
    }
}
