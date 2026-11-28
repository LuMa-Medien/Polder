<?php

declare(strict_types=1);

namespace Polder\Import;

use Polder\Media\MediaTypes;

/**
 * Pfad- und Namenslogik für Takeout-Einträge (rein, ohne DB und Dateizugriff).
 */
final class TakeoutPaths
{
    /** Lokalisierte Namen des Produktordners unterhalb von „Takeout/“ (Präfixvergleich, case-insensitive). */
    public const PRODUCT_PATTERN = '/^Google[\s_]+(Photo|Foto|Fotos|Fotók|Fotografi|Zdj|Fotky|Kuva|Bild|Photographi|フォト|Фото|Φωτογραφ)/iu';

    /** Namen für Archiv- und Papierkorbordner (klein geschrieben, NFC). Leicht erweiterbar. */
    public const ARCHIVE_FOLDERS = ['archive', 'archiv', 'archives', 'archivo', 'archivio', 'archief', 'arkiv', 'arquivo', 'arşiv', 'arkiverade', 'アーカイブ'];
    public const TRASH_FOLDERS = ['trash', 'bin', 'papierkorb', 'corbeille', 'cestino', 'papelera', 'prullenbak', 'papperskorgen', 'papirkurv', 'lixeira', 'kosz', 'roskakori', 'koš', 'ごみ箱'];

    /** Bekannte Präfixe lokalisierter Jahresordner („Photos from 2019“, „Fotos von 2019“ …). */
    public const YEAR_PREFIXES = [
        'photos from', 'fotos von', 'photos de', 'foto dal', 'fotos de', "foto's van", "foto's uit", 'fotografias de', 'foton från',
        'zdjęcia z', 'fotky z roku', 'fotografii din', 'bilder fra', 'billeder fra', 'valokuvat vuodelta', 'foto del', 'fotos del',
    ];

    /** Allgemeine Jahresordner-Muster; gelten nur, wenn der Ordner keine Album-Metadaten hat. */
    public const YEAR_PATTERNS = ['/^\D*\s(19|20)\d{2}$/u', '/^(19|20)\d{2}\D*$/u'];

    /**
     * Lokalisierte Namen des Drive-Ordners unterhalb von „Takeout/“ (klein geschrieben, NFC, exakter Vergleich).
     * Ältere Exporte heißen „Google Drive“, aktuelle in den meisten Sprachen „Drive“.
     */
    public const DRIVE_FOLDERS = [
        'drive', 'google drive', 'ドライブ', 'google ドライブ', 'диск', 'google диск', 'dysk google',
        '드라이브', 'google 드라이브', '云端硬盘', 'google 云端硬盘', '雲端硬碟', 'google 雲端硬碟',
    ];

    /** Produktgruppen des Imports (import_runs.products, import_entries.product_group). */
    public const GROUP_PHOTOS = 'photos';
    public const GROUP_DRIVE = 'drive';
    public const GROUP_OTHER = 'other';
    public const GROUPS = [self::GROUP_PHOTOS, self::GROUP_DRIVE, self::GROUP_OTHER];

    /** Produktname für Dateien direkt im Takeout-Wurzelordner (archive_browser.html …). */
    public const PRODUCT_TAKEOUT = 'Takeout';
    /** Produktname für unerwartete Einträge außerhalb von „Takeout/“. */
    public const PRODUCT_MISC = 'Sonstiges';

    public const FOLDER_YEAR = 'year';
    public const FOLDER_ALBUM = 'album';
    public const FOLDER_ARCHIVE = 'archive';
    public const FOLDER_TRASH = 'trash';

    /** Unicode-Normalisierung NFC (Vergleich von Dateinamen aus ZIP und JSON). */
    public static function nfc(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if ($n !== false) {
                return $n;
            }
        }
        return $s;
    }

    /**
     * Zerlegt einen Eintragspfad.
     *
     * @return array{in_product: bool, folder: string, basename: string}
     *   in_product=false: gehört nicht zu Google Fotos (z. B. andere Takeout-Produkte)
     */
    public static function parse(string $entryName): array
    {
        $segs = array_values(array_filter(explode('/', str_replace('\\', '/', $entryName)), static fn (string $s): bool => $s !== ''));
        $basename = $segs === [] ? '' : (string) array_pop($segs);
        $idx = null;
        foreach ($segs as $i => $s) {
            if (preg_match(self::PRODUCT_PATTERN, $s) === 1) {
                $idx = $i;
                break;
            }
        }
        if ($idx !== null) {
            return ['in_product' => true, 'folder' => implode('/', array_slice($segs, $idx + 1)), 'basename' => $basename];
        }
        if (isset($segs[0]) && strcasecmp($segs[0], 'Takeout') === 0) {
            return ['in_product' => false, 'folder' => implode('/', $segs), 'basename' => $basename];
        }
        // Kein Takeout-Rahmen (z. B. direkt der Ordner „Google Fotos“ gewählt): Pfad relativ zur Quelle
        return ['in_product' => true, 'folder' => implode('/', $segs), 'basename' => $basename];
    }

    /**
     * Ordnet einen Eintrag einer Produktgruppe zu (lokalisierungsfest, ohne Dateizugriff).
     *
     * - `Takeout/<Fotos-Ordner>/…` → photos (wie bisher, PRODUCT_PATTERN)
     * - `Takeout/<Drive-Ordner>/<rest>` → drive, rest = Pfad unterhalb des Drive-Ordners
     * - `Takeout/<Produkt>/…` → other, Produkt = Ordnername, rest = Pfad im TAR („<Produkt>/…“)
     * - Dateien direkt in `Takeout/` → other, Produkt „Takeout“
     * - außerhalb von `Takeout/`: wie bisher Fotos, wenn ein Fotos-Ordner im Pfad vorkommt oder es eine
     *   Mediendatei/JSON ist (ausgewählter Ordner „Google Fotos“ ohne Takeout-Rahmen); sonst other, Produkt „Sonstiges“
     *
     * Getrennt wird nur an „/“ (ZIP-Standard): ein „\“ ist in Drive-Namen ein gewöhnliches Zeichen.
     *
     * @return array{group: string, product: string, rest: string, dir: bool}
     *   dir: Verzeichniseintrag (Name endet auf „/“); rest ohne abschließenden Schrägstrich
     */
    public static function product(string $entryName): array
    {
        $dir = str_ends_with($entryName, '/');
        $segs = array_values(array_filter(explode('/', $entryName), static fn (string $s): bool => $s !== ''));
        if ($segs === []) {
            return ['group' => self::GROUP_OTHER, 'product' => self::PRODUCT_MISC, 'rest' => '', 'dir' => true];
        }
        if (strcasecmp($segs[0], 'Takeout') === 0 && (count($segs) > 1 || $dir)) {
            if (count($segs) === 1) {
                return ['group' => self::GROUP_OTHER, 'product' => self::PRODUCT_TAKEOUT, 'rest' => '', 'dir' => true];
            }
            $p = $segs[1];
            if (count($segs) === 2 && !$dir) {
                return ['group' => self::GROUP_OTHER, 'product' => self::PRODUCT_TAKEOUT, 'rest' => $p, 'dir' => false];
            }
            if (preg_match(self::PRODUCT_PATTERN, $p) === 1) {
                return ['group' => self::GROUP_PHOTOS, 'product' => $p, 'rest' => '', 'dir' => $dir];
            }
            if (self::isDriveFolder($p)) {
                return ['group' => self::GROUP_DRIVE, 'product' => $p, 'rest' => implode('/', array_slice($segs, 2)), 'dir' => $dir];
            }
            return ['group' => self::GROUP_OTHER, 'product' => $p, 'rest' => implode('/', array_slice($segs, 1)), 'dir' => $dir];
        }
        foreach ($segs as $s) {
            if (preg_match(self::PRODUCT_PATTERN, $s) === 1) {
                return ['group' => self::GROUP_PHOTOS, 'product' => $s, 'rest' => '', 'dir' => $dir];
            }
        }
        $base = (string) end($segs);
        if (!$dir && (self::isMedia($base) || strtolower(pathinfo($base, PATHINFO_EXTENSION)) === 'json')) {
            return ['group' => self::GROUP_PHOTOS, 'product' => '', 'rest' => '', 'dir' => false];
        }
        return ['group' => self::GROUP_OTHER, 'product' => self::PRODUCT_MISC, 'rest' => implode('/', $segs), 'dir' => $dir];
    }

    public static function isDriveFolder(string $name): bool
    {
        return in_array(mb_strtolower(self::nfc(trim($name))), self::DRIVE_FOLDERS, true);
    }

    /**
     * Name so bereinigen, dass er in „Dateien“ gültig ist (Regeln wie Polder\Files\FileNames): NFC,
     * Steuerzeichen → „_“, Backslash → „＼“, „.“/„..“ → „_“/„__“, höchstens 255 Byte (Endung bleibt erhalten).
     */
    public static function safeName(string $name): string
    {
        $n = self::nfc($name);
        // Steuerzeichen wie FileNames::FORBIDDEN_CHARS (auch C1 und U+2028/2029); kein gültiges UTF-8 → nur ASCII-Steuerzeichen
        $n = (string) (preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}]/u', '_', $n) ?? preg_replace('/[\x00-\x1F\x7F]/', '_', $n));
        $n = str_replace(['/', '\\'], ['_', '＼'], $n);
        if ($n === '' || $n === '.' || $n === '..') {
            return str_repeat('_', max(1, strlen($n)));
        }
        if (strlen($n) > 255) {
            $ext = '';
            $dot = strrpos($n, '.');
            if ($dot !== false && $dot > 0 && strlen($n) - $dot <= 16) {
                $ext = substr($n, $dot);
                $n = substr($n, 0, $dot);
            }
            $n = mb_strcut($n, 0, 255 - strlen($ext) - strlen('…'), 'UTF-8') . '…' . $ext;
        }
        return $n;
    }

    /**
     * Pfad (mit „/“ getrennt) teilweise bereinigen, siehe safeName().
     *
     * @return array{path: string, changed: bool} changed: mehr als nur NFC-Normalisierung war nötig
     */
    public static function safePath(string $path): array
    {
        $out = [];
        $changed = false;
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') {
                continue;
            }
            $safe = self::safeName($seg);
            $changed = $changed || $safe !== self::nfc($seg);
            $out[] = $safe;
        }
        return ['path' => implode('/', $out), 'changed' => $changed];
    }

    /**
     * Ordnerart. $hasAlbumMeta: im Ordner liegt eine Album-metadata.json.
     *
     * Reihenfolge: bekannte lokalisierte Jahresordner → Album-Metadaten vorhanden = immer Album →
     * Archiv/Papierkorb (nur direkt unter dem Produktordner, ohne Album-Metadaten) → allgemeine Jahresmuster → Album.
     * So wird ein Album „Bin“ oder „Archiv“ (mit metadata.json) oder ein Unterordner namens „Trash“ nie als Papierkorb behandelt.
     */
    public static function classifyFolder(string $folder, bool $hasAlbumMeta): string
    {
        $segs = $folder === '' ? [] : explode('/', $folder);
        if ($segs === []) {
            return self::FOLDER_YEAR; // lose Dateien im Produktordner: kein Album
        }
        $last = self::nfc((string) end($segs));
        $lower = mb_strtolower($last);
        foreach (self::YEAR_PREFIXES as $p) {
            if (preg_match('/^' . preg_quote($p, '/') . '\s+(19|20)\d{2}$/u', $lower) === 1) {
                return self::FOLDER_YEAR;
            }
        }
        if ($hasAlbumMeta) {
            return self::FOLDER_ALBUM;
        }
        if (count($segs) === 1) {
            if (in_array($lower, self::ARCHIVE_FOLDERS, true)) {
                return self::FOLDER_ARCHIVE;
            }
            if (in_array($lower, self::TRASH_FOLDERS, true)) {
                return self::FOLDER_TRASH;
            }
            foreach (self::YEAR_PATTERNS as $re) {
                if (preg_match($re, $last) === 1) {
                    return self::FOLDER_YEAR;
                }
            }
        }
        return self::FOLDER_ALBUM;
    }

    /** Standardtitel eines Albums ohne metadata.json: letzter Ordnername. */
    public static function folderTitle(string $folder): string
    {
        $p = strrpos($folder, '/');
        return $p === false ? $folder : substr($folder, $p + 1);
    }

    /** Endung in Kleinbuchstaben; Pixel-„.MP~2“ zählt als „mp“. */
    public static function mediaExt(string $basename): string
    {
        $e = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        if (preg_match('/^(mp)~\d+$/', $e, $m) === 1) {
            return $m[1];
        }
        return $e;
    }

    public static function isMedia(string $basename): bool
    {
        return MediaTypes::isSupported(self::mediaExt($basename));
    }

    /** Dateiname für den Ingest: „.MP~2“ → „.MP“, damit Typ/Endung erkannt werden. */
    public static function ingestFilename(string $basename): string
    {
        return preg_replace('/\.(mp)~\d+$/i', '.$1', $basename) ?? $basename;
    }
}
