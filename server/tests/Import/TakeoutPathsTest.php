<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Import\ExifDateProbe;
use Polder\Import\Source\SourceFinder;
use Polder\Import\TakeoutMetadata;
use Polder\Import\TakeoutPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Reine Unit-Tests: Pfade, Ordnerarten, JSON-Metadaten, EXIF-Parsing, Quellenerkennung. */
final class TakeoutPathsTest extends TestCase
{
    public function testParseLocalizedProductFolders(): void
    {
        self::assertSame(['in_product' => true, 'folder' => 'Photos from 2019', 'basename' => 'a.jpg'], TakeoutPaths::parse('Takeout/Google Photos/Photos from 2019/a.jpg'));
        self::assertSame(['in_product' => true, 'folder' => 'Fotos von 2019', 'basename' => 'a.jpg'], TakeoutPaths::parse('Takeout/Google Fotos/Fotos von 2019/a.jpg'));
        self::assertSame(['in_product' => true, 'folder' => "Foto's", 'basename' => 'a.jpg'], TakeoutPaths::parse("Takeout/Google Foto's/Foto's/a.jpg"));
        self::assertSame(['in_product' => true, 'folder' => '', 'basename' => 'a.json'], TakeoutPaths::parse('Takeout/Google Photos/a.json'));
        self::assertFalse(TakeoutPaths::parse('Takeout/Drive/bild.jpg')['in_product']);
        self::assertFalse(TakeoutPaths::parse('Takeout/archive_browser.html')['in_product']);
        // entpackter Ordner ohne Takeout-Rahmen
        self::assertSame(['in_product' => true, 'folder' => 'Fotos von 2020', 'basename' => 'b.jpg'], TakeoutPaths::parse('Fotos von 2020/b.jpg'));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function folders(): iterable
    {
        foreach (['Photos from 2019', 'Fotos von 2019', 'Photos de 2019', 'Foto dal 2019', 'Fotos de 2019', 'Fotografias de 2019'] as $f) {
            yield $f => [$f, false, TakeoutPaths::FOLDER_YEAR];
        }
        yield 'unbekannte Sprache ohne Meta' => ['Zdjęcia 2019', false, TakeoutPaths::FOLDER_YEAR];
        yield 'Album mit Jahr im Namen' => ['Urlaub 2019', true, TakeoutPaths::FOLDER_ALBUM];
        yield 'Album ohne Jahr' => ['Hochzeit', false, TakeoutPaths::FOLDER_ALBUM];
        yield 'Archive' => ['Archive', false, TakeoutPaths::FOLDER_ARCHIVE];
        yield 'Archiv' => ['Archiv', false, TakeoutPaths::FOLDER_ARCHIVE];
        yield 'Trash' => ['Trash', false, TakeoutPaths::FOLDER_TRASH];
        yield 'Bin' => ['Bin', false, TakeoutPaths::FOLDER_TRASH];
        yield 'Papierkorb' => ['Papierkorb', false, TakeoutPaths::FOLDER_TRASH];
        yield 'Produktwurzel' => ['', false, TakeoutPaths::FOLDER_YEAR];
    }

    #[DataProvider('folders')]
    public function testClassifyFolder(string $folder, bool $hasMeta, string $expected): void
    {
        self::assertSame($expected, TakeoutPaths::classifyFolder($folder, $hasMeta));
    }

    public function testAlbumsNamedLikeTrashOrArchiveAreStillAlbums(): void
    {
        // Album-Metadaten vorhanden → immer Album (sonst würde das Album nach 30 Tagen gelöscht)
        foreach (['Bin', 'Trash', 'Papierkorb', 'Archiv', 'Archive'] as $name) {
            self::assertSame(TakeoutPaths::FOLDER_ALBUM, TakeoutPaths::classifyFolder($name, true), $name);
        }
        // Unterordner zählen nicht: nur direkt unter dem Produktordner
        foreach (['Urlaub/Trash', 'Urlaub/Archiv', 'Reise/Papierkorb/Tag1'] as $folder) {
            self::assertSame(TakeoutPaths::FOLDER_ALBUM, TakeoutPaths::classifyFolder($folder, false), $folder);
        }
        // echte Spezialordner bleiben erkannt
        self::assertSame(TakeoutPaths::FOLDER_TRASH, TakeoutPaths::classifyFolder('Papierkorb', false));
        self::assertSame(TakeoutPaths::FOLDER_ARCHIVE, TakeoutPaths::classifyFolder('Archiv', false));
    }

    public function testMediaExtensions(): void
    {
        self::assertTrue(TakeoutPaths::isMedia('PXL_1.MP'));
        self::assertTrue(TakeoutPaths::isMedia('PXL_1.MP~2'));
        self::assertTrue(TakeoutPaths::isMedia('IMG.HEIC'));
        self::assertTrue(TakeoutPaths::isMedia('IMG.DNG'));
        self::assertFalse(TakeoutPaths::isMedia('notes.txt'));
        self::assertSame('mp', TakeoutPaths::mediaExt('PXL_1.MP~2'));
        self::assertSame('PXL_1.MP', TakeoutPaths::ingestFilename('PXL_1.MP~2'));
        self::assertSame('a.jpg', TakeoutPaths::ingestFilename('a.jpg'));
    }

    public function testMetadataMapping(): void
    {
        $md = TakeoutMetadata::fromArray([
            'title' => 'IMG_1.jpg', 'description' => 'Hallo', 'favorited' => true, 'archived' => false, 'trashed' => true,
            'photoTakenTime' => ['timestamp' => '1546300800'],
            'geoData' => ['latitude' => 10.0, 'longitude' => 20.0, 'altitude' => 5.0],
            'geoDataExif' => ['latitude' => 48.1, 'longitude' => 11.5, 'altitude' => 520.0],
            'people' => [['name' => ' Lisa '], ['name' => 'Lisa'], ['name' => ''], ['x' => 1]],
            'googlePhotosOrigin' => ['mobileUpload' => ['deviceFolder' => ['localFolderName' => 'Camera']]],
        ]);
        self::assertSame('IMG_1.jpg', $md->title);
        self::assertSame(1_546_300_800, $md->takenTimestamp);
        self::assertSame([48.1, 11.5, 520.0], [$md->latitude, $md->longitude, $md->altitude]);
        self::assertSame(['Lisa'], $md->people);
        self::assertTrue($md->favorited);
        self::assertTrue($md->trashed);
        self::assertFalse($md->archived);
        self::assertSame('Camera', $md->deviceFolder);
    }

    public function testGeoZeroIsNoLocationAndFallsBackToGeoData(): void
    {
        $none = TakeoutMetadata::fromArray(['geoData' => ['latitude' => 0.0, 'longitude' => 0.0, 'altitude' => 0.0], 'geoDataExif' => ['latitude' => 0, 'longitude' => 0]]);
        self::assertNull($none->latitude);
        self::assertNull($none->altitude);
        $fallback = TakeoutMetadata::fromArray(['geoData' => ['latitude' => 10.5, 'longitude' => 20.5, 'altitude' => 3], 'geoDataExif' => ['latitude' => 0.0, 'longitude' => 0.0]]);
        self::assertSame([10.5, 20.5, 3.0], [$fallback->latitude, $fallback->longitude, $fallback->altitude]);
        self::assertNull(TakeoutMetadata::fromArray(['photoTakenTime' => ['timestamp' => '0']])->takenTimestamp);
    }

    public function testExifParsing(): void
    {
        $r = ExifDateProbe::parse('[{"SourceFile":"x","DateTimeOriginal":"2018-07-04T12:00:00","OffsetTimeOriginal":"+02:00"}]');
        self::assertSame(['taken_at' => '2018-07-04T10:00:00Z', 'offset_min' => 120], $r);
        $r = ExifDateProbe::parse('[{"SourceFile":"x","CreateDate":"2020-01-01T00:00:00"}]');
        self::assertSame(['taken_at' => '2020-01-01T00:00:00Z', 'offset_min' => null], $r);
        self::assertNull(ExifDateProbe::parse('[{"SourceFile":"x","CreateDate":"0000:00:00 00:00:00"}]'));
        self::assertNull(ExifDateProbe::parse('[{"SourceFile":"x","MediaCreateDate":"1904-01-01T00:00:00"}]'));
        self::assertNull(ExifDateProbe::parse(''));
    }

    public function testSourceFinderOrdersZipsNaturallyAndFindsLooseFiles(): void
    {
        $dir = sys_get_temp_dir() . '/polder-finder-' . bin2hex(random_bytes(4));
        mkdir($dir . '/sub/deep', 0777, true);
        foreach (['takeout-2-010.zip', 'takeout-2-002.zip', 'sub/takeout-1-001.zip', 'sub/deep/x.ZIP'] as $z) {
            file_put_contents("$dir/$z", '');
        }
        try {
            $ids = array_map(fn ($s) => $s->id(), (new SourceFinder($dir))->discover());
            self::assertSame(['sub/deep/x.ZIP', 'sub/takeout-1-001.zip', 'takeout-2-002.zip', 'takeout-2-010.zip'], $ids);
            mkdir("$dir/Takeout/Google Fotos/Fotos von 2019", 0777, true);
            file_put_contents("$dir/Takeout/Google Fotos/Fotos von 2019/a.jpg", 'x');
            $ids = array_map(fn ($s) => $s->id(), (new SourceFinder($dir))->discover());
            self::assertSame('.', end($ids));

            // Snapshot-/Papierkorb-Ordner der Freigabe (versteckt, direkt im Importverzeichnis) nie lesen,
            // versteckte Ordner tiefer im Export (Drive-Computer-Sicherung mit .git) schon
            mkdir("$dir/.zfs/snapshot/daily", 0777, true);
            file_put_contents("$dir/.zfs/snapshot/daily/takeout-2-002.zip", '');
            mkdir("$dir/.Trash-1000/files", 0777, true);
            file_put_contents("$dir/.Trash-1000/files/alt.zip", '');
            file_put_contents("$dir/.Trash-1000/files/notiz.txt", 'x');
            mkdir("$dir/Takeout/Drive/Computer/PC/projekt/.git", 0777, true);
            file_put_contents("$dir/Takeout/Drive/Computer/PC/projekt/.git/HEAD", 'ref');
            $ids = array_map(fn ($s) => $s->id(), (new SourceFinder($dir))->discover());
            self::assertSame(['sub/deep/x.ZIP', 'sub/takeout-1-001.zip', 'takeout-2-002.zip', 'takeout-2-010.zip', '.'], $ids);
            $loose = array_map(fn ($e) => $e->name, iterator_to_array((new \Polder\Import\Source\DirectorySource($dir))->entries(), false));
            self::assertSame(['Takeout/Drive/Computer/PC/projekt/.git/HEAD', 'Takeout/Google Fotos/Fotos von 2019/a.jpg'], $loose);
        } finally {
            TakeoutFixture::rmrf($dir);
        }
    }

    /**
     * Entpacktes, präpariertes ZIP (unzip legt symbolische Links an): Links auf Dateien außerhalb (Hauptschlüssel,
     * polder.env) bzw. auf Ordner werden weder gefunden noch gelesen.
     */
    public function testDirectorySourceIgnoresSymlinks(): void
    {
        $dir = sys_get_temp_dir() . '/polder-links-' . bin2hex(random_bytes(4));
        $outside = sys_get_temp_dir() . '/polder-geheim-' . bin2hex(random_bytes(4));
        mkdir("$dir/Takeout/Drive", 0777, true);
        mkdir("$outside/ordner", 0777, true);
        file_put_contents("$outside/kek-1", 'GEHEIM');
        file_put_contents("$outside/ordner/x.txt", 'GEHEIM');
        file_put_contents("$outside/takeout-9.zip", '');
        file_put_contents("$dir/Takeout/Drive/echt.txt", 'ok');
        symlink("$outside/kek-1", "$dir/Takeout/Drive/kek-1");
        symlink("$outside/ordner", "$dir/Takeout/Drive/ordner");
        symlink("$outside/takeout-9.zip", "$dir/takeout-9.zip");
        try {
            $src = new \Polder\Import\Source\DirectorySource($dir);
            $all = array_map(fn ($e) => $e->name, iterator_to_array($src->entries(true), false));
            self::assertSame(['Takeout/', 'Takeout/Drive/', 'Takeout/Drive/echt.txt'], $all);
            self::assertSame(['.'], array_map(fn ($s) => $s->id(), (new SourceFinder($dir))->discover()));
            foreach (['Takeout/Drive/kek-1', 'Takeout/Drive/ordner/x.txt'] as $name) {
                self::assertNull($src->stat($name), $name);
                try {
                    $src->open($name);
                    self::fail("$name wurde gelesen");
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('Link', $e->getMessage());
                }
            }
            self::assertSame('ok', stream_get_contents($src->open('Takeout/Drive/echt.txt')));
        } finally {
            foreach (['Takeout/Drive/kek-1', 'Takeout/Drive/ordner', 'takeout-9.zip'] as $link) {
                unlink("$dir/$link");
            }
            TakeoutFixture::rmrf($dir);
            TakeoutFixture::rmrf($outside);
        }
    }
}
