<?php

declare(strict_types=1);

namespace Polder\Import\Source;

/** Ein Takeout-ZIP; Einträge werden per ZipArchive::getStream gestreamt. */
use Polder\I18n\Translator;

final class ZipSource implements ImportSource
{
    private ?\ZipArchive $zip = null;

    public function __construct(private readonly string $path, private readonly string $id)
    {
    }

    public function id(): string
    {
        return $this->id;
    }

    private function zip(): \ZipArchive
    {
        if ($this->zip === null) {
            $zip = new \ZipArchive();
            $rc = $zip->open($this->path, \ZipArchive::RDONLY);
            if ($rc !== true) {
                throw new \RuntimeException(Translator::t('import.io.zip_open', ['path' => $this->path, 'rc' => (string) $rc]));
            }
            $this->zip = $zip;
        }
        return $this->zip;
    }

    public function entries(bool $withDirs = false): \Generator
    {
        $zip = $this->zip();
        $n = $zip->numFiles;
        for ($i = 0; $i < $n; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                continue;
            }
            $name = (string) $st['name'];
            if ($name === '' || (str_ends_with($name, '/') && !$withDirs)) {
                continue;
            }
            if (str_ends_with($name, '/')) {
                yield new SourceEntry($name, 0, (int) $st['mtime']);
                continue;
            }
            yield new SourceEntry($name, (int) $st['size'], (int) $st['mtime'], (int) $st['crc']);
        }
    }

    public function open(string $entryName)
    {
        $stream = $this->zip()->getStream($entryName);
        if ($stream === false) {
            throw new \RuntimeException(Translator::t('import.io.zip_entry', ['name' => $entryName]));
        }
        return $stream;
    }

    public function stat(string $entryName): ?SourceEntry
    {
        $st = $this->zip()->statName($entryName);
        return $st === false ? null : new SourceEntry((string) $st['name'], (int) $st['size'], (int) $st['mtime'], (int) $st['crc']);
    }

    public function rawName(string $entryName): string
    {
        // libzip wandelt Nicht-UTF-8-Namen selbst (CP437 → UTF-8) und findet sie unter dem umgewandelten Namen
        return $entryName;
    }

    public function close(): void
    {
        if ($this->zip !== null) {
            @$this->zip->close();
            $this->zip = null;
        }
    }
}
