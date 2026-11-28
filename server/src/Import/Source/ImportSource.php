<?php

declare(strict_types=1);

namespace Polder\Import\Source;

/**
 * Quelle für den Takeout-Import: ein ZIP oder ein bereits entpackter Ordner.
 * Einträge werden nie komplett entpackt, sondern einzeln als Stream gelesen.
 */
interface ImportSource
{
    /** Kennung, wie sie in import_entries.zip_path steht (relativ zum Quellverzeichnis). */
    public function id(): string;

    /**
     * Alle Dateien; mit $withDirs zusätzlich Verzeichnisse (Name endet auf „/“, Größe 0) – für leere Ordner
     * in Drive und den übrigen Produkten. Die Arbeitsfläche des Imports („.luma-staging“) gehört nie dazu.
     *
     * @return \Generator<int, SourceEntry>
     */
    public function entries(bool $withDirs = false): \Generator;

    /**
     * Lesestrom eines Eintrags.
     *
     * @return resource
     * @throws \RuntimeException wenn der Eintrag fehlt oder nicht gelesen werden kann
     */
    public function open(string $entryName);

    /** Größe/Zeit eines einzelnen Eintrags (für Dateizeit-Fallback), null wenn unbekannt. */
    public function stat(string $entryName): ?SourceEntry;

    /**
     * Name des Eintrags, wie ihn die Quelle selbst führt. Weicht ab, wenn der Name kein gültiges UTF-8 war und
     * beim Indizieren umgewandelt wurde (ISO-8859-1 → UTF-8, umkehrbar); sonst identisch mit $entryName.
     */
    public function rawName(string $entryName): string;

    public function close(): void;
}
