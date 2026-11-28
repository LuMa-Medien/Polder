<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\Matching\FolderMatcher;
use Polder\Import\Matching\MatchResult;
use PHPUnit\Framework\TestCase;

/** Reine Unit-Tests des Zuordnungsalgorithmus (ohne DB). */
final class FolderMatcherTest extends TestCase
{
    /**
     * @param list<string> $media
     * @param list<string|array{0: string, 1: string|null}> $json Dateiname oder [Dateiname, title]
     * @return array{0: array<string, MatchResult>, 1: array<int, string>} Ergebnis je Mediendatei, JSON-Namen je ID
     */
    private function matchAll(array $media, array $json): array
    {
        $m = [];
        foreach ($media as $i => $name) {
            $m[$i + 1] = $name;
        }
        $j = [];
        $jn = [];
        foreach ($json as $i => $spec) {
            [$name, $title] = is_array($spec) ? $spec : [$spec, null];
            $j[100 + $i] = ['name' => $name, 'title' => $title];
            $jn[100 + $i] = $name;
        }
        $res = (new FolderMatcher())->match($m, $j);
        $byName = [];
        foreach ($res as $id => $r) {
            $byName[$m[$id]] = $r;
        }
        return [$byName, $jn];
    }

    /** @param array<int, string> $jn */
    private function jsonName(MatchResult $r, array $jn): ?string
    {
        return $r->jsonId === null ? null : $jn[$r->jsonId];
    }

    public function testTitleMatchesOriginalFilename(): void
    {
        [$r, $jn] = $this->matchAll(['IMG_1.jpg'], [['völlig-anders.json', 'IMG_1.jpg']]);
        self::assertSame('völlig-anders.json', $this->jsonName($r['IMG_1.jpg'], $jn));
        self::assertSame(MatchResult::HOW_TITLE, $r['IMG_1.jpg']->how);
    }

    public function testTitleComparedUnicodeNormalized(): void
    {
        $nfd = "Zu\u{0308}rich.jpg";   // u + kombinierendes Trema (NFD, wie auf macOS)
        $nfc = "Z\u{00FC}rich.jpg";
        [$r, $jn] = $this->matchAll([$nfd], [['x.json', $nfc]]);
        self::assertNotNull($r[$nfd]->jsonId);
        self::assertSame(MatchResult::HOW_TITLE, $r[$nfd]->how);
    }

    public function testExactNames(): void
    {
        [$r, $jn] = $this->matchAll(['a.jpg', 'b.jpg'], ['a.jpg.json', 'b.jpg.supplemental-metadata.json']);
        self::assertSame('a.jpg.json', $this->jsonName($r['a.jpg'], $jn));
        self::assertSame(MatchResult::HOW_EXACT, $r['a.jpg']->how);
        self::assertSame('b.jpg.supplemental-metadata.json', $this->jsonName($r['b.jpg'], $jn));
    }

    public function testBothExactFormsPreferSupplemental(): void
    {
        [$r, $jn] = $this->matchAll(['a.jpg'], ['a.jpg.json', 'a.jpg.supplemental-metadata.json']);
        self::assertSame('a.jpg.supplemental-metadata.json', $this->jsonName($r['a.jpg'], $jn));
    }

    public function testTruncatedSupplementalName(): void
    {
        [$r, $jn] = $this->matchAll(
            ['IMG_20190101_123456789_HDR.jpg'],
            ['IMG_20190101_123456789_HDR.jpg.supplemental-met.json'],
        );
        self::assertSame('IMG_20190101_123456789_HDR.jpg.supplemental-met.json', $this->jsonName($r['IMG_20190101_123456789_HDR.jpg'], $jn));
        self::assertSame(MatchResult::HOW_TRUNCATED, $r['IMG_20190101_123456789_HDR.jpg']->how);
    }

    public function testTruncatedMediaName(): void
    {
        $long = 'a_very_long_original_filename_that_google_cuts_off_somewhere.jpg';
        $cut = mb_substr($long, 0, 46) . '.json';
        [$r, $jn] = $this->matchAll([$long], [$cut]);
        self::assertSame($cut, $this->jsonName($r[$long], $jn));
        self::assertSame(MatchResult::HOW_TRUNCATED, $r[$long]->how);
    }

    public function testTruncatedPrefixAmbiguousMeansNoMatch(): void
    {
        $a = 'a_very_long_original_filename_that_google_cuts_off_A.jpg';
        $b = 'a_very_long_original_filename_that_google_cuts_off_B.jpg';
        $cut = mb_substr($a, 0, 46) . '.json';
        [$r] = $this->matchAll([$a, $b], [$cut]);
        foreach ([$a, $b] as $n) {
            self::assertNull($r[$n]->jsonId);
            self::assertSame(MatchResult::HOW_AMBIGUOUS, $r[$n]->how);
            self::assertNotNull($r[$n]->note);
        }
    }

    public function testTruncatedJsonDisambiguatedByTitle(): void
    {
        $a = 'a_very_long_original_filename_that_google_cuts_off_A.jpg';
        $b = 'a_very_long_original_filename_that_google_cuts_off_B.jpg';
        $cut = mb_substr($a, 0, 46);
        [$r, $jn] = $this->matchAll([$a, $b], [[$cut . '.json', $a], [$cut . '(1).json', $b]]);
        self::assertSame($cut . '.json', $this->jsonName($r[$a], $jn));
        self::assertSame($cut . '(1).json', $this->jsonName($r[$b], $jn));
    }

    public function testDuplicateCounter(): void
    {
        [$r, $jn] = $this->matchAll(
            ['IMG.jpg', 'IMG(1).jpg', 'IMG(2).jpg'],
            ['IMG.jpg.json', 'IMG.jpg(1).json', 'IMG.jpg.supplemental-metadata(2).json'],
        );
        self::assertSame('IMG.jpg.json', $this->jsonName($r['IMG.jpg'], $jn));
        self::assertSame('IMG.jpg(1).json', $this->jsonName($r['IMG(1).jpg'], $jn));
        self::assertSame(MatchResult::HOW_COUNTER, $r['IMG(1).jpg']->how);
        self::assertSame('IMG.jpg.supplemental-metadata(2).json', $this->jsonName($r['IMG(2).jpg'], $jn));
    }

    public function testDuplicateCounterWithSameTitleInAllJsons(): void
    {
        // Google schreibt in alle Zähler-JSONs den ursprünglichen Titel „IMG_3.jpg“
        [$r, $jn] = $this->matchAll(
            ['IMG_3.jpg', 'IMG_3(1).jpg'],
            [['IMG_3.jpg.json', 'IMG_3.jpg'], ['IMG_3.jpg(1).json', 'IMG_3.jpg']],
        );
        self::assertSame('IMG_3.jpg.json', $this->jsonName($r['IMG_3.jpg'], $jn));
        self::assertSame('IMG_3.jpg(1).json', $this->jsonName($r['IMG_3(1).jpg'], $jn));
    }

    public function testCounterJsonNotStolenByOriginalWhenOwnJsonMissing(): void
    {
        // IMG_3.jpg.json fehlt; IMG_3.jpg(1).json gehört zu IMG_3(1).jpg und darf IMG_3.jpg nicht zugeordnet werden
        [$r, $jn] = $this->matchAll(
            ['IMG_3.jpg', 'IMG_3(1).jpg'],
            [['IMG_3.jpg(1).json', 'IMG_3.jpg']],
        );
        self::assertNull($r['IMG_3.jpg']->jsonId);
        self::assertSame('IMG_3.jpg(1).json', $this->jsonName($r['IMG_3(1).jpg'], $jn));
    }

    public function testTruncatedCounterName(): void
    {
        $media = 'IMG_20190101_123456789_HDR(1).jpg';
        $json = 'IMG_20190101_123456789_HDR.jpg.supplemental-m(1).json';
        [$r, $jn] = $this->matchAll([$media, 'IMG_20190101_123456789_HDR.jpg'], [$json]);
        self::assertSame($json, $this->jsonName($r[$media], $jn));
        self::assertNull($r['IMG_20190101_123456789_HDR.jpg']->jsonId);
    }

    public function testEditedVersionsInheritJsonOfMainFile(): void
    {
        $names = ['IMG_1.jpg', 'IMG_1-bearbeitet.jpg', 'IMG_1-edited.jpg', 'IMG_1-modifié.jpg', 'IMG_1-bearbeitet(1).jpg', 'IMG_1-redigerad.jpg'];
        [$r, $jn] = $this->matchAll($names, ['IMG_1.jpg.json']);
        self::assertNull($r['IMG_1.jpg']->mainId);
        foreach (array_slice($names, 1) as $n) {
            self::assertSame('IMG_1.jpg.json', $this->jsonName($r[$n], $jn), $n);
            self::assertSame(MatchResult::VARIANT_EDITED, $r[$n]->variant, $n);
            self::assertSame(MatchResult::HOW_INHERITED, $r[$n]->how, $n);
        }
        self::assertSame(1, $r['IMG_1-bearbeitet.jpg']->mainId);
    }

    public function testEditedWithOtherExtensionAndWithoutMainJson(): void
    {
        [$r] = $this->matchAll(['IMG_2.heic', 'IMG_2-bearbeitet.jpg'], []);
        self::assertSame(MatchResult::VARIANT_EDITED, $r['IMG_2-bearbeitet.jpg']->variant);
        self::assertSame(1, $r['IMG_2-bearbeitet.jpg']->mainId);
        self::assertNull($r['IMG_2-bearbeitet.jpg']->jsonId);
        self::assertNull($r['IMG_2.heic']->jsonId);
        self::assertSame(MatchResult::HOW_NONE, $r['IMG_2.heic']->how);
    }

    public function testEditedSuffixWithoutMainIsNormalFile(): void
    {
        [$r] = $this->matchAll(['Foto-edited.jpg'], []);
        self::assertNull($r['Foto-edited.jpg']->mainId);
        self::assertNull($r['Foto-edited.jpg']->variant);
    }

    public function testOwnJsonOfEditedVersionIsKept(): void
    {
        [$r, $jn] = $this->matchAll(['IMG_1.jpg', 'IMG_1-edited.jpg'], ['IMG_1.jpg.json', ['x.json', 'IMG_1-edited.jpg']]);
        self::assertSame('x.json', $this->jsonName($r['IMG_1-edited.jpg'], $jn));
        self::assertSame(MatchResult::VARIANT_EDITED, $r['IMG_1-edited.jpg']->variant);
    }

    public function testMotionPhotoVideos(): void
    {
        [$r, $jn] = $this->matchAll(
            ['x.jpg', 'x.mp4', 'PXL_1.MP.jpg', 'PXL_1.MP', 'IMG_9.HEIC', 'IMG_9.MOV', 'solo.mp4'],
            ['x.jpg.json', 'PXL_1.MP.jpg.json', 'IMG_9.HEIC.json'],
        );
        foreach ([['x.mp4', 'x.jpg.json'], ['PXL_1.MP', 'PXL_1.MP.jpg.json'], ['IMG_9.MOV', 'IMG_9.HEIC.json']] as [$video, $json]) {
            self::assertSame(MatchResult::VARIANT_MOTION, $r[$video]->variant, $video);
            self::assertSame($json, $this->jsonName($r[$video], $jn), $video);
            self::assertNotNull($r[$video]->mainId);
        }
        self::assertNull($r['solo.mp4']->variant);
        self::assertNull($r['solo.mp4']->jsonId);
    }

    public function testUnmatchedHasNote(): void
    {
        [$r] = $this->matchAll(['lonely.jpg'], ['other.jpg.json']);
        self::assertNull($r['lonely.jpg']->jsonId);
        self::assertSame(MatchResult::HOW_NONE, $r['lonely.jpg']->how);
        self::assertNotNull($r['lonely.jpg']->note);
    }

    public function testJsonOfAnotherNameIsNotUsedForShortPrefix(): void
    {
        // kurzer Präfix („a.jpg“ vs „a.jpg.json“ eines anderen Namens) darf nicht greifen
        [$r] = $this->matchAll(['IMG_12.jpg'], ['IMG_1.jpg.json']);
        self::assertNull($r['IMG_12.jpg']->jsonId);
    }

    public function testManyFilesPerformance(): void
    {
        $media = [];
        $json = [];
        for ($i = 0; $i < 5000; $i++) {
            $n = sprintf('IMG_%08d_%s.jpg', $i, str_repeat('x', 20));
            $media[$i + 1] = $n;
            $json[$i + 1] = ['name' => $n . '.supplemental-metadata.json', 'title' => $n];
        }
        $t = microtime(true);
        $res = (new FolderMatcher())->match($media, $json);
        self::assertLessThan(5.0, microtime(true) - $t);
        self::assertCount(5000, array_filter($res, fn (MatchResult $r): bool => $r->jsonId !== null));
    }
}
