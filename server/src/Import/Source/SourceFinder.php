<?php

declare(strict_types=1);

namespace Polder\Import\Source;

/**
 * Findet die Quellen eines Importverzeichnisses: alle ZIPs (rekursiv, natürlich sortiert,
 * also -001, -002 …) plus – falls vorhanden – lose Dateien eines entpackten Takeout-Ordners.
 */
use Polder\I18n\Translator;

final class SourceFinder
{
    /** Name der Arbeitsfläche für die übrigen Produkte innerhalb der Quelle (wird beim Lesen übersprungen). */
    public const STAGING_DIR = '.luma-staging';

    /** @var array<string, ImportSource> */
    private array $open = [];

    public function __construct(private readonly string $root, private readonly int $maxOpen = 8)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    /** @return list<ImportSource> */
    public function discover(): array
    {
        if (is_file($this->root)) {
            return [new ZipSource($this->root, basename($this->root))];
        }
        if (!is_dir($this->root)) {
            throw new \RuntimeException(Translator::t('import.err.dir_gone', ['dir' => $this->root]));
        }
        $zips = [];
        $hasLoose = false;
        $it = new \RecursiveIteratorIterator(
            self::withoutStaging(new \RecursiveDirectoryIterator(rtrim($this->root, '/'), \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $prefix = strlen(rtrim($this->root, '/')) + 1;
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            if (strtolower($f->getExtension()) === 'zip') {
                $zips[] = substr($f->getPathname(), $prefix);
            } else {
                $hasLoose = true;
            }
        }
        usort($zips, static fn (string $a, string $b): int => strnatcasecmp($a, $b));
        $sources = [];
        foreach ($zips as $rel) {
            $sources[] = new ZipSource(rtrim($this->root, '/') . '/' . $rel, $rel);
        }
        if ($hasLoose) {
            $sources[] = new DirectorySource($this->root);
        }
        return $sources;
    }

    /**
     * Verzeichnisbaum ohne die Arbeitsfläche des Imports (Ordner „.luma-staging“ liegt standardmäßig in der Quelle) und
     * ohne versteckte Ordner direkt im Importverzeichnis: Snapshot-Ordner einer Freigabe („.zfs“ der Hetzner Storage Box,
     * „.snapshot“), Papierkörbe („.Trash-1000“) – sonst würde jede ZIP-Datei aus jedem Snapshot noch einmal gelesen.
     * Tiefer liegende versteckte Ordner (z. B. „.git“ in einer Drive-Computer-Sicherung) bleiben Teil des Exports.
     *
     * @param \RecursiveDirectoryIterator $it
     * @return \RecursiveCallbackFilterIterator<string, \SplFileInfo, \RecursiveDirectoryIterator>
     */
    public static function withoutStaging(\RecursiveDirectoryIterator $it): \RecursiveCallbackFilterIterator
    {
        $root = rtrim($it->getPath(), '/');
        return new \RecursiveCallbackFilterIterator(
            $it,
            static fn (\SplFileInfo $f): bool => !($f->isDir() && ($f->getFilename() === self::STAGING_DIR
                || (str_starts_with($f->getFilename(), '.') && rtrim($f->getPath(), '/') === $root))),
        );
    }

    /** Quelle zu einer gespeicherten Kennung (import_entries.zip_path); wenige Quellen bleiben offen. */
    public function get(string $id): ImportSource
    {
        if (isset($this->open[$id])) {
            $s = $this->open[$id];
            unset($this->open[$id]);
            $this->open[$id] = $s; // ans Ende = zuletzt benutzt
            return $s;
        }
        while (count($this->open) >= $this->maxOpen) {
            $oldest = array_key_first($this->open);
            $this->open[$oldest]->close();
            unset($this->open[$oldest]);
        }
        if (is_file($this->root)) {
            $src = new ZipSource($this->root, basename($this->root));
        } elseif ($id === DirectorySource::ID) {
            $src = new DirectorySource($this->root);
        } else {
            $src = new ZipSource(rtrim($this->root, '/') . '/' . $id, $id);
        }
        return $this->open[$id] = $src;
    }

    /**
     * Ist die Quelle (noch) da? Schlägt das Lesen eines Eintrags fehl, unterscheidet das einen defekten Eintrag (Quelle da)
     * von einer weggefallenen Freigabe (Quelle weg) – Letzteres darf nicht als Fehler der Datei verbucht werden.
     */
    public function reachable(string $id): bool
    {
        clearstatcache();
        if (is_file($this->root)) {
            return true;
        }
        if ($id === DirectorySource::ID) {
            return is_dir($this->root) && array_diff(scandir($this->root) ?: [], ['.', '..', self::STAGING_DIR]) !== [];
        }
        return is_file(rtrim($this->root, '/') . '/' . $id);
    }

    /** @throws \Polder\Import\ImportFailed wenn die Quelle nicht mehr erreichbar ist */
    public function assertReachable(string $id): void
    {
        if (!$this->reachable($id)) {
            throw new \Polder\Import\ImportFailed(Translator::t('import.err.source_gone', ['path' => $this->root . '/' . $id]));
        }
    }

    public function closeAll(): void
    {
        foreach ($this->open as $s) {
            $s->close();
        }
        $this->open = [];
    }
}
