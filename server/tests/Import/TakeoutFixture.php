<?php

declare(strict_types=1);

namespace Polder\Tests\Import;

/**
 * Erzeugt synthetische Google-Takeout-Archive für die Tests (kleine echte JPEGs per GD, Zufallsbytes für Videos).
 */
final class TakeoutFixture
{
    public const FOTOS = 'Takeout/Google Fotos/';

    /** Kleines, echtes JPEG; $seed bestimmt Farbe und Muster (also den Hash). */
    public static function jpeg(int $seed, int $w = 48, int $h = 32): string
    {
        $im = imagecreatetruecolor($w, $h);
        mt_srand($seed);
        imagefilledrectangle($im, 0, 0, $w, $h, (int) imagecolorallocate($im, ($seed * 37) % 256, ($seed * 91) % 256, ($seed * 53) % 256));
        for ($i = 0; $i < 12; $i++) {
            imageline($im, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), (int) imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
        ob_start();
        imagejpeg($im, null, 80);
        return (string) ob_get_clean();
    }

    /**
     * Takeout-JSON einer Mediendatei.
     *
     * @param array<string, mixed> $extra
     */
    public static function json(?string $title, int $timestamp, array $extra = []): string
    {
        $d = [
            'description' => '',
            'imageViews' => '3',
            'creationTime' => ['timestamp' => (string) ($timestamp + 100), 'formatted' => 'x'],
            'photoTakenTime' => ['timestamp' => (string) $timestamp, 'formatted' => 'x'],
            'geoData' => ['latitude' => 0.0, 'longitude' => 0.0, 'altitude' => 0.0, 'latitudeSpan' => 0.0, 'longitudeSpan' => 0.0],
            'url' => 'https://photos.google.com/photo/xyz',
        ];
        if ($title !== null) {
            $d = ['title' => $title] + $d;
        }
        return json_encode($extra + $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** Album-metadata.json (hat title, aber keine photoTakenTime). */
    public static function albumMeta(string $title, string $description = ''): string
    {
        return json_encode(['title' => $title, 'description' => $description, 'access' => 'protected', 'date' => ['timestamp' => '1560000000']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * ZIP schreiben. Werte: Inhalt oder ['data' => …, 'mtime' => int]. Alle Einträge unkomprimiert (STORE),
     * damit Prüfsummen-/Defekt-Tests deterministisch sind. Namen mit „/“ am Ende werden Verzeichniseinträge.
     *
     * @param array<string, string|array{data: string, mtime?: int}> $entries
     */
    public static function zip(string $path, array $entries): void
    {
        @mkdir(dirname($path), 0777, true);
        @unlink($path);
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("ZIP nicht anlegbar: $path");
        }
        foreach ($entries as $name => $e) {
            if (str_ends_with($name, '/')) {
                $zip->addEmptyDir(rtrim($name, '/'));
                continue;
            }
            $data = is_array($e) ? $e['data'] : $e;
            $zip->addFromString($name, $data);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            if (is_array($e) && isset($e['mtime'])) {
                $zip->setMtimeName($name, $e['mtime']);
            }
        }
        $zip->close();
    }

    /** Ein Byte der gespeicherten Nutzdaten kippen → CRC-Fehler beim Lesen. */
    public static function corrupt(string $zipPath, string $payload): void
    {
        $bytes = (string) file_get_contents($zipPath);
        $pos = strpos($bytes, $payload);
        if ($pos === false) {
            throw new \RuntimeException('Nutzdaten im ZIP nicht gefunden');
        }
        $bytes[$pos + 100] = chr(ord($bytes[$pos + 100]) ^ 0xFF);
        file_put_contents($zipPath, $bytes);
    }

    /**
     * Standard-Export mit allen Sonderfällen (zwei ZIPs). Rückgabe: Zeitstempel/Bytes, auf die Tests prüfen.
     *
     * @return array<string, mixed>
     */
    public static function standard(string $dir): array
    {
        $f = self::FOTOS;
        $y = $f . 'Fotos von 2019/';
        $album = $f . 'Urlaub 2019/';
        $broken = random_bytes(3000);
        $mp4 = random_bytes(5000);
        $mtime = 1_500_000_000;

        $zip1 = [
            // 1) normal, mit allen Metadaten; auch im Album
            $y . 'IMG_0001.jpg' => self::jpeg(1),
            $y . 'IMG_0001.jpg.json' => self::json('IMG_0001.jpg', 1_546_300_800, [
                'description' => 'Strand',
                'favorited' => true,
                'geoDataExif' => ['latitude' => 48.1, 'longitude' => 11.5, 'altitude' => 520.0],
                'people' => [['name' => 'Lisa'], ['name' => 'Max']],
                'googlePhotosOrigin' => ['mobileUpload' => ['deviceType' => 'ANDROID_PHONE', 'deviceFolder' => ['localFolderName' => 'WhatsApp Images']]],
            ]),
            // 2) JSON liegt im anderen ZIP (supplemental-metadata)
            $y . 'IMG_0002.jpg' => self::jpeg(2),
            // 3) gekürzter JSON-Name (im anderen ZIP), ohne title-Feld
            $y . 'IMG_20190101_123456789_HDR.jpg' => self::jpeg(3),
            // 4) Duplikatzähler
            $y . 'IMG_0003.jpg' => self::jpeg(4),
            $y . 'IMG_0003(1).jpg' => self::jpeg(5),
            $y . 'IMG_0003.jpg.json' => self::json('IMG_0003.jpg', 1_551_000_000),
            $y . 'IMG_0003.jpg(1).json' => self::json('IMG_0003.jpg', 1_552_000_000),
            // 5) bearbeitete Version ohne eigenes JSON
            $y . 'IMG_0004.jpg' => self::jpeg(6),
            $y . 'IMG_0004-bearbeitet.jpg' => self::jpeg(7),
            $y . 'IMG_0004.jpg.json' => self::json('IMG_0004.jpg', 1_553_000_000, ['description' => 'Original']),
            // 6) Bewegungsfoto
            $y . 'PXL_20190505_101010.jpg' => self::jpeg(8),
            $y . 'PXL_20190505_101010.mp4' => $mp4,
            $y . 'PXL_20190505_101010.jpg.json' => self::json('PXL_20190505_101010.jpg', 1_557_050_000),
            // 7) ohne JSON (Dateizeit im ZIP)
            $y . 'NOJSON.jpg' => ['data' => self::jpeg(9), 'mtime' => $mtime],
            // 8) defekter Eintrag
            $y . 'BROKEN.jpg' => $broken,
            $y . 'BROKEN.jpg.json' => self::json('BROKEN.jpg', 1_540_000_000),
            $y . 'notes.txt' => 'keine Mediendatei',
            // Album mit Metadaten; gleiches Foto wie im Jahresordner
            $album . 'metadata.json' => self::albumMeta('Urlaub Sommer', 'Schöne Zeit'),
            $album . 'IMG_0001.jpg' => self::jpeg(1),
            $album . 'IMG_0001.jpg.json' => self::json('IMG_0001.jpg', 1_546_300_800, ['description' => 'Anderes', 'favorited' => false]),
            $album . 'ALB_ONLY.jpg' => self::jpeg(10),
            $album . 'ALB_ONLY.jpg.json' => self::json('ALB_ONLY.jpg', 1_560_000_000),
            // Archiv und Papierkorb
            $f . 'Archive/ARCH.jpg' => self::jpeg(11),
            $f . 'Archive/ARCH.jpg.json' => self::json('ARCH.jpg', 1_561_000_000, ['archived' => true]),
            $f . 'Papierkorb/TRASH.jpg' => self::jpeg(12),
            $f . 'Papierkorb/TRASH.jpg.json' => self::json('TRASH.jpg', 1_562_000_000, ['trashed' => true]),
            'Takeout/archive_browser.html' => '<html></html>',
        ];
        $zip2 = [
            $y . 'IMG_0002.jpg.supplemental-metadata.json' => self::json('IMG_0002.jpg', 1_547_000_000),
            $y . 'IMG_20190101_123456789_HDR.jpg.supplemental-met.json' => self::json(null, 1_548_000_000),
            $y . 'ORPHAN.jpg.json' => self::json('ORPHAN.jpg', 1_549_000_000),
        ];
        self::zip($dir . '/takeout-20250101T000000Z-001.zip', $zip1);
        self::zip($dir . '/takeout-20250101T000000Z-002.zip', $zip2);
        self::corrupt($dir . '/takeout-20250101T000000Z-001.zip', $broken);

        return ['mtime' => $mtime, 'mp4_sha' => hash('sha256', $mp4), 'jpeg' => fn (int $seed): string => hash('sha256', self::jpeg($seed))];
    }

    public const DRIVE = 'Takeout/Drive/';
    /** Dateiname mit mehr als 255 Byte (wird in „Dateien“ gekürzt). */
    public const LONG_NAME = 'Sehr langer Dateiname mit Umlauten äöü und noch mehr Text, damit er wirklich über zweihundertfünfundfünfzig Byte lang wird – '
        . 'Wiederholung: Sehr langer Dateiname mit Umlauten äöü und noch mehr Text, damit er wirklich über zweihundertfünfundfünfzig Byte lang wird.txt';

    /**
     * Export mit allen drei Produktgruppen in zwei ZIP-Teilen: Fotos, Drive (Unterordner, „Computer“, leerer Ordner,
     * NFD-Umlaut, ungültige („\\“) und zu lange Namen, Groß-/Kleinschreibung, Datei/Ordner gleichen Namens, gleicher Pfad
     * in beiden Teilen mit gleichem bzw. anderem Inhalt) und übrige Produkte über beide Teile verteilt.
     *
     * @return array<string, string> Inhalte, auf die Tests prüfen
     */
    public static function products(string $dir): array
    {
        $d = self::DRIVE;
        $pdf = '%PDF-1.4 ' . random_bytes(4000);
        $mbox1 = str_repeat("From a@example.org\nSubject: Hallo\n\nText der Mail\n", 400);
        $mbox2 = str_repeat("From b@example.org\nSubject: Zweiter Teil\n\nNoch mehr Text\n", 300);
        $clip = random_bytes(3000);
        $zip1 = [
            self::FOTOS . 'Fotos von 2020/A.jpg' => self::jpeg(21),
            self::FOTOS . 'Fotos von 2020/A.jpg.json' => self::json('A.jpg', 1_590_000_000),
            $d . 'Meine Ablage/Belege/Rechnung.pdf' => ['data' => $pdf, 'mtime' => 1_600_000_000],
            $d . 'Meine Ablage/Leer/' => '',
            $d . 'Computer/Mein Laptop/Dokumente/notiz.txt' => ['data' => 'Notiz vom Laptop', 'mtime' => 1_610_000_000],
            $d . "Meine Ablage/Mu\u{0308}ller.txt" => 'NFD-Name',
            $d . 'Meine Ablage/Bericht.docx' => 'Bericht groß geschrieben',
            $d . 'Meine Ablage/Rück\\Schritt.txt' => 'Backslash im Namen',
            $d . 'Meine Ablage/' . self::LONG_NAME => 'langer Name',
            $d . 'Meine Ablage/Projekt' => 'Datei namens Projekt',
            $d . 'Meine Ablage/Version.txt' => ['data' => 'Fassung 1', 'mtime' => 1_620_000_000],
            'Takeout/Mail/Alle Mails.mbox' => ['data' => $mbox1, 'mtime' => 1_630_000_000],
            'Takeout/Mail/Leerer Ordner/' => '',
            'Takeout/Kalender/Privat.ics' => ['data' => "BEGIN:VCALENDAR\nVERSION:1\n", 'mtime' => 1_640_000_000],
            'Takeout/archive_browser.html' => '<html>Übersicht</html>',
            'Takeout/Chrome/Lesezeichen.html' => '<html>Lesezeichen</html>',
            'Takeout/YouTube und YouTube Music/Videos/clip.mp4' => $clip,
        ];
        $zip2 = [
            $d . 'Meine Ablage/Belege/Rechnung.pdf' => ['data' => $pdf, 'mtime' => 1_600_000_000],
            $d . 'Meine Ablage/bericht.docx' => 'bericht klein geschrieben',
            $d . 'Meine Ablage/Projekt/plan.txt' => 'Plan im Ordner Projekt',
            $d . 'Meine Ablage/Version.txt' => ['data' => 'Fassung 2', 'mtime' => 1_620_000_100],
            'Takeout/Mail/Teil2.mbox' => $mbox2,
            'Takeout/archive_browser.html' => '<html>Übersicht</html>',
            'Takeout/Kalender/Privat.ics' => ['data' => "BEGIN:VCALENDAR\nVERSION:2\n", 'mtime' => 1_639_000_000],
            'Unerwartet/liesmich.txt' => 'außerhalb von Takeout',
        ];
        self::zip($dir . '/takeout-20250101T000000Z-001.zip', $zip1);
        self::zip($dir . '/takeout-20250101T000000Z-002.zip', $zip2);
        return ['pdf' => $pdf, 'mbox1' => $mbox1, 'mbox2' => $mbox2, 'clip' => $clip];
    }

    /** Verzeichnis rekursiv löschen. */
    public static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
