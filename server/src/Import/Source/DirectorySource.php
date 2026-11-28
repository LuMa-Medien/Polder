<?php

declare(strict_types=1);

namespace Polder\Import\Source;

/**
 * Bereits entpackter Takeout-Ordner; ZIP-Dateien darin sind eigene Quellen und werden übersprungen.
 * Symbolische Links zählen nie (weder Dateien noch Ordner): ein entpacktes, präpariertes ZIP (unzip legt Links an)
 * könnte sonst z. B. /etc/polder/kek-1 als „Datei“ in die Dateien des Nutzers holen.
 */
use Polder\I18n\Translator;

final class DirectorySource implements ImportSource
{
    public const ID = '.';

    private readonly string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
    }

    public function id(): string
    {
        return self::ID;
    }

    public function entries(bool $withDirs = false): \Generator
    {
        if (!is_dir($this->root)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            SourceFinder::withoutStaging(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)),
            $withDirs ? \RecursiveIteratorIterator::SELF_FIRST : \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $files = [];
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if ($f->isLink()) {
                continue;
            }
            if ($f->isDir()) {
                if ($withDirs) {
                    $files[] = $f->getPathname() . '/';
                }
                continue;
            }
            if (!$f->isFile() || strtolower($f->getExtension()) === 'zip') {
                continue;
            }
            $files[] = $f->getPathname();
        }
        // deterministische Reihenfolge (Wiederaufnahme!)
        sort($files, SORT_STRING);
        $prefix = strlen($this->root) + 1;
        foreach ($files as $p) {
            if (str_ends_with($p, '/')) {
                yield new SourceEntry(substr($p, $prefix), 0, (int) filemtime(rtrim($p, '/')));
                continue;
            }
            yield new SourceEntry(substr($p, $prefix), (int) filesize($p), (int) filemtime($p));
        }
    }

    public function rawName(string $entryName): string
    {
        if (in_array('..', explode('/', $entryName), true)) {
            throw new \RuntimeException(Translator::t('import.io.bad_path', ['name' => $entryName]));
        }
        if (is_file($this->root . '/' . $entryName)) {
            return $entryName;
        }
        // Nicht-UTF-8-Dateiname (Latin-1 o. ä.): beim Indizieren ISO-8859-1 → UTF-8, hier zurück
        $back = mb_convert_encoding($entryName, 'ISO-8859-1', 'UTF-8');
        return is_file($this->root . '/' . $back) ? $back : $entryName;
    }

    private function resolve(string $entryName): string
    {
        $path = $this->root . '/' . $this->rawName($entryName);
        // auch kein Link als Ordner auf dem Weg dorthin
        for ($p = $path; strlen($p) > strlen($this->root); $p = dirname($p)) {
            if (is_link($p)) {
                throw new \RuntimeException(Translator::t('import.io.symlink', ['name' => $entryName]));
            }
        }
        return $path;
    }

    public function open(string $entryName)
    {
        $fh = @fopen($this->resolve($entryName), 'rb');
        if ($fh === false) {
            throw new \RuntimeException(Translator::t('import.io.file_unreadable', ['name' => $entryName]));
        }
        return $fh;
    }

    public function stat(string $entryName): ?SourceEntry
    {
        try {
            $p = $this->resolve($entryName);
        } catch (\RuntimeException) {
            return null;
        }
        return is_file($p) ? new SourceEntry($entryName, (int) filesize($p), (int) filemtime($p)) : null;
    }

    public function close(): void
    {
    }
}
