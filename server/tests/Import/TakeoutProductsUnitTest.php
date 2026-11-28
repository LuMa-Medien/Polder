<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

use Polder\Files\FileNames;
use Polder\Import\ImportOptions;
use Polder\Import\ImportRunner;
use Polder\Import\TakeoutPacker;
use Polder\Import\TakeoutPaths;
use Polder\Import\TarWriter;
use Polder\Import\XzCompressor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Reine Unit-Tests: Produkterkennung, Namensbereinigung, TAR-Köpfe (gegen GNU tar), xz-Aufruf. */
final class TakeoutProductsUnitTest extends TestCase
{
    /** @return array<string, array{string, string, string, string, bool}> */
    public static function products(): array
    {
        return [
            'Fotos de' => ['Takeout/Google Fotos/Fotos von 2019/a.jpg', 'photos', 'Google Fotos', '', false],
            'Fotos en' => ['Takeout/Google Photos/Photos from 2019/a.jpg', 'photos', 'Google Photos', '', false],
            'Drive' => ['Takeout/Drive/Meine Ablage/a.pdf', 'drive', 'Drive', 'Meine Ablage/a.pdf', false],
            'Drive alt' => ['Takeout/Google Drive/My Drive/a.pdf', 'drive', 'Google Drive', 'My Drive/a.pdf', false],
            'Drive ja' => ['Takeout/ドライブ/a.pdf', 'drive', 'ドライブ', 'a.pdf', false],
            'Drive Computer' => ['Takeout/Drive/Computer/Laptop/C/x.txt', 'drive', 'Drive', 'Computer/Laptop/C/x.txt', false],
            'Drive-Ordner' => ['Takeout/Drive/Leer/', 'drive', 'Drive', 'Leer', true],
            'Drive selbst' => ['Takeout/Drive/', 'drive', 'Drive', '', true],
            'Drive mit Fotos-Unterordner' => ['Takeout/Drive/Google Fotos/a.jpg', 'drive', 'Drive', 'Google Fotos/a.jpg', false],
            'Mail' => ['Takeout/Mail/Alle Mails.mbox', 'other', 'Mail', 'Mail/Alle Mails.mbox', false],
            'YouTube-Video' => ['Takeout/YouTube und YouTube Music/Videos/a.mp4', 'other', 'YouTube und YouTube Music', 'YouTube und YouTube Music/Videos/a.mp4', false],
            'Wurzel' => ['Takeout/archive_browser.html', 'other', 'Takeout', 'archive_browser.html', false],
            'Wurzel de' => ['Takeout/Archiv_browser.html', 'other', 'Takeout', 'Archiv_browser.html', false],
            'Drive Wurzeldatei' => ['Takeout/Drive/Steuer 2023.pdf', 'drive', 'Drive', 'Steuer 2023.pdf', false],
            'Kalender de' => ['Takeout/Kalender/Privat.ics', 'other', 'Kalender', 'Kalender/Privat.ics', false],
            'Standortverlauf de' => ['Takeout/Standortverlauf (Zeitachse)/Records.json', 'other', 'Standortverlauf (Zeitachse)', 'Standortverlauf (Zeitachse)/Records.json', false],
            'Meine Aktivitäten' => ['Takeout/Meine Aktivitäten/Suche/MeineAktivitäten.html', 'other', 'Meine Aktivitäten', 'Meine Aktivitäten/Suche/MeineAktivitäten.html', false],
            'Google Fit (kein Fotos-Präfix)' => ['Takeout/Google Fit/Aktivitäten/a.tcx', 'other', 'Google Fit', 'Google Fit/Aktivitäten/a.tcx', false],
            'Google Play Filme' => ['Takeout/Google Play Filme & Serien/a.json', 'other', 'Google Play Filme & Serien', 'Google Play Filme & Serien/a.json', false],
            'Google Pay' => ['Takeout/Google Pay/a.pdf', 'other', 'Google Pay', 'Google Pay/a.pdf', false],
            'Takeout selbst' => ['Takeout/', 'other', 'Takeout', '', true],
            'außerhalb' => ['Unerwartet/liesmich.txt', 'other', 'Sonstiges', 'Unerwartet/liesmich.txt', false],
            'außerhalb, Datei Takeout' => ['Takeout', 'other', 'Sonstiges', 'Takeout', false],
            'ohne Rahmen Fotos' => ['Fotos von 2020/b.jpg', 'photos', '', '', false],
            'ohne Rahmen JSON' => ['Fotos von 2020/b.jpg.json', 'photos', '', '', false],
            'ohne Rahmen Fotos-Ordner' => ['Google Fotos/Fotos von 2020/notes.txt', 'photos', 'Google Fotos', '', false],
        ];
    }

    #[DataProvider('products')]
    public function testProductClassification(string $entry, string $group, string $product, string $rest, bool $dir): void
    {
        self::assertSame(['group' => $group, 'product' => $product, 'rest' => $rest, 'dir' => $dir], TakeoutPaths::product($entry));
    }

    public function testSafeNamesAreValidInFiles(): void
    {
        $long = str_repeat('ä', 200) . '.docx';
        $cases = [
            "Mu\u{0308}ller.txt" => "M\u{00FC}ller.txt",
            "a\x01b\x7F.txt" => 'a_b_.txt',
            'a\\b' => "a\u{FF3C}b",
            '.' => '_',
            '..' => '__',
            'normal (1).pdf' => 'normal (1).pdf',
        ];
        foreach ($cases as $in => $want) {
            self::assertSame($want, TakeoutPaths::safeName((string) $in));
        }
        $short = TakeoutPaths::safeName($long);
        self::assertGreaterThanOrEqual(250, strlen($short));
        self::assertLessThanOrEqual(255, strlen($short));
        self::assertStringEndsWith('….docx', $short);
        self::assertTrue(mb_check_encoding($short, 'UTF-8'));
        foreach ([...array_values($cases), $short] as $n) {
            self::assertNull(FileNames::problem($n), $n);
        }
        self::assertSame(['path' => 'A/M' . "\u{00FC}" . 'ller.txt', 'changed' => false], TakeoutPaths::safePath("A/Mu\u{0308}ller.txt"));
        self::assertTrue(TakeoutPaths::safePath("A/b\x02")['changed']);
    }

    public function testProductsOptionIsValidated(): void
    {
        self::assertSame(['photos', 'drive', 'other'], ImportRunner::normalizeProducts(['other', 'Drive', 'photos', 'drive']));
        self::assertSame(['drive'], ImportRunner::normalizeProducts([' drive ']));
        self::assertSame(['photos', 'other'], ImportRunner::parseProducts('{photos,other}'));
        $this->expectException(\InvalidArgumentException::class);
        ImportRunner::normalizeProducts(['fotos']);
    }

    public function testStagingPaths(): void
    {
        self::assertSame('/mnt/import/.luma-staging/r1', TakeoutPacker::defaultStagingDir('/mnt/import/', 'r1'));
        $a = TakeoutPacker::tarFile('/s', 'YouTube und YouTube Music', 1);
        $b = TakeoutPacker::tarFile('/s', 'YouTube_und_YouTube_Music', 1);
        self::assertNotSame($a, $b, 'eindeutig je Produkt');
        self::assertMatchesRegularExpression('#^/s/[A-Za-z0-9._-]+\.1\.tar$#', $a);
    }

    public function testTarHeadersAreReadByGnuTar(): void
    {
        $dir = sys_get_temp_dir() . '/tar-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $tar = "$dir/t.tar";
        $longName = 'Produkt/' . str_repeat('Unterordner mit Ümlauten/', 6) . 'Datei mit sehr langem Namen – ' . str_repeat('x', 120) . '.txt';
        $entries = [
            ['Produkt/', '', 1_600_000_000, true],
            ['Produkt/kurz.txt', 'kurz', 1_600_000_002, false],
            [$longName, str_repeat('L', 1000), 1_600_000_004, false],
            ["Produkt/Mu\u{0308}ller.txt", '', 1_600_000_006, false],
            ['Produkt/Leer/', '', 1_600_000_008, true],
        ];
        $fh = fopen($tar, 'wb');
        self::assertIsResource($fh);
        $expectedBytes = 0;
        foreach ($entries as [$name, $data, $mtime, $isDir]) {
            $chunk = TarWriter::header($name, strlen($data), $mtime, $isDir) . $data . ($isDir ? '' : TarWriter::padding(strlen($data)));
            self::assertSame(TarWriter::entryBytes($name, strlen($data), $mtime, $isDir), strlen($chunk));
            self::assertSame(0, strlen($chunk) % 512);
            fwrite($fh, $chunk);
            $expectedBytes += strlen($chunk);
        }
        fwrite($fh, TarWriter::end());
        fclose($fh);
        self::assertSame($expectedBytes + 1024, filesize($tar));

        $out = "$dir/x";
        mkdir($out);
        $p = proc_open(['tar', '-xf', $tar, '-C', $out], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        $err = (string) stream_get_contents($pipes[2]);
        stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($p), $err);
        self::assertSame('', $err);
        self::assertSame('kurz', file_get_contents("$out/Produkt/kurz.txt"));
        self::assertSame(1_600_000_002, filemtime("$out/Produkt/kurz.txt"));
        self::assertSame(str_repeat('L', 1000), file_get_contents("$out/$longName"));
        self::assertSame(1_600_000_004, filemtime("$out/$longName"));
        self::assertSame('', file_get_contents("$out/Produkt/Mu\u{0308}ller.txt"), 'Name bytegenau (UTF-8, NFD)');
        self::assertDirectoryExists("$out/Produkt/Leer");
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testTarHeaderForHugeEntryUsesPaxSize(): void
    {
        $h = TarWriter::header('Produkt/riesig.bin', 9_000_000_000, 1_600_000_000, false);
        self::assertSame(1536, strlen($h), 'pax-Kopf + pax-Daten + ustar-Kopf');
        self::assertStringContainsString("size=9000000000\n", $h);
        self::assertSame('x', $h[156], 'pax-Kopf');
        self::assertSame('0', $h[1024 + 156]);
        self::assertSame('00000000000', substr($h, 1024 + 124, 11), 'Größe steht im pax-Kopf');
        self::assertSame(1536 + 9_000_000_000, TarWriter::entryBytes('Produkt/riesig.bin', 9_000_000_000, 1_600_000_000, false)); // 9e9 = 17578125 × 512
        self::assertSame(1536 + 9_000_000_512, TarWriter::entryBytes('Produkt/riesig.bin', 9_000_000_001, 1_600_000_000, false));
    }

    public function testXzCompressesWithSuffixAndHash(): void
    {
        $xz = new XzCompressor(new \Psr\Log\NullLogger());
        if (!$xz->available()) {
            self::markTestSkipped('xz ist nicht installiert');
        }
        $dir = sys_get_temp_dir() . '/xz-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $in = "$dir/in";
        $payload = str_repeat("Zeile mit Text\n", 200_000) . random_bytes(300_000);
        file_put_contents($in, $payload . 'NICHT MEHR');
        $progress = [];
        $res = $xz->compress($in, strlen($payload), 'ENDE', "$dir/out.xz", new ImportOptions(), function (int $fed, int $total) use (&$progress): void {
            $progress[] = [$fed, $total];
        });
        self::assertSame(hash_file('sha256', "$dir/out.xz"), $res['sha256']);
        self::assertSame(filesize("$dir/out.xz"), $res['bytes']);
        $p = proc_open(['xz', '-dc', "$dir/out.xz"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        $plain = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        self::assertSame($payload . 'ENDE', $plain, 'nur die angegebene Länge plus Anhang');

        // schnelle Stufe (schon komprimierter Inhalt): gültiges xz mit gleichem Inhalt
        $fast = $xz->compress($in, strlen($payload), 'ENDE', "$dir/fast.xz", new ImportOptions(), null, true);
        self::assertSame(hash_file('sha256', "$dir/fast.xz"), $fast['sha256']);
        $p = proc_open(['xz', '-dc', "$dir/fast.xz"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($p);
        $plain = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        self::assertSame($payload . 'ENDE', $plain);

        // Abbruchwunsch: Ausgabe wird entfernt
        try {
            $xz->compress($in, strlen($payload), '', "$dir/out2.xz", new ImportOptions(shouldStop: fn (): bool => true));
            self::fail('Abbruch erwartet');
        } catch (\Polder\Import\ImportInterrupted) {
        }
        self::assertFileDoesNotExist("$dir/out2.xz");

        // fehlendes Programm
        self::assertFalse((new XzCompressor(new \Psr\Log\NullLogger(), '/nicht/vorhanden/xz'))->available());
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
