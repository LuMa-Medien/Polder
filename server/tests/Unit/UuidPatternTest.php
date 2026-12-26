<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Polder\Http\ApiException;
use Polder\Files\FileRepository;
use Polder\Media\MediaRepository;

/** Gesamtprüfung (niedrig): Cursor mit „UUID“ aus Bindestrichen werden abgelehnt (vorher DB-Fehler statt 400). */
final class UuidPatternTest extends TestCase
{
    private static function cursor(array $v): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($v)), '+/', '-_'), '=');
    }

    public function testCursorsRejectHyphenOnlyIds(): void
    {
        $bad = str_repeat('-', 36);
        foreach ([
            static fn () => FileRepository::decodeCursor(self::cursor(['a', $bad]), 2),
            static fn () => MediaRepository::decodeCursor(self::cursor(['2026-01-01T00:00:00Z', $bad])),
        ] as $i => $f) {
            try {
                $f();
                self::fail('Cursor ' . $i . ' nicht abgelehnt');
            } catch (ApiException) {
                self::addToAssertionCount(1);
            }
        }
        $ok = '0f8fad5b-d9cb-469f-a165-70867728950e';
        self::assertSame(['a', $ok], FileRepository::decodeCursor(self::cursor(['a', $ok]), 2));
        self::assertSame(['2026-01-01T00:00:00Z', $ok], MediaRepository::decodeCursor(self::cursor(['2026-01-01T00:00:00Z', $ok])));
    }
}
