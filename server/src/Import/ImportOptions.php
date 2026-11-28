<?php

declare(strict_types=1);

namespace Polder\Import;

/** Laufzeitoptionen eines Importlaufs (CLI, Job oder Test). */
final class ImportOptions
{
    /** Kleiner Server (40 GB SSD): höchstens so viel Import im Spool */
    public const DEFAULT_MAX_PENDING_GB = 5;
    /** Übrige Produkte: größter TAR-Teil (unkomprimiert), danach „<Produkt> Teil N.tar.xz“ */
    public const DEFAULT_PART_GB = 20;

    /**
     * @param int|null $maxPendingBytes Drosselung: so viele Bytes dürfen in blobs.state='spooled' warten (null = Wert aus dem Lauf, sonst 5 GB)
     * @param callable(string): void|null $progress Fortschrittszeilen (CLI)
     * @param callable(int): void|null $sleep Wartefunktion (Sekunden); Standard sleep()
     * @param callable(array<string, mixed>): void|null $afterIngest Test-Haken: direkt nach IngestService::ingest bzw. FileImportService::importFile (Drive, gepackter Teil der übrigen Produkte), vor dem Statusvermerk
     * @param callable(array<string, mixed>): void|null $afterEntry Test-Haken: nach vollständig verbuchter Datei
     * @param callable(): bool|null $shouldStop wird zwischen Dateien geprüft (SIGTERM/SIGINT im CLI)
     * @param int|null $partBytes übrige Produkte: höchstens so viele Bytes (unkomprimiert) je TAR-Teil (null = Wert aus dem Lauf, sonst 20 GB)
     * @param int|null $xzTimeoutSeconds Zeitlimit je xz-Aufruf (null = 1 h + 1 s je 256 KiB)
     * @param int $xzStallSeconds xz abbrechen, wenn so lange weder Eingabe verbraucht noch Ausgabe geliefert wird
     * @param int|null $spoolFileBytes Test: größte gepackte Datei, die als Ganzes in den Spool darf (größere werden in Stücke
     *                                 dieser Größe geteilt); null = nach dem freien Platz des Spools
     */
    public function __construct(
        public readonly bool $retryErrors = false,
        public readonly ?int $maxPendingBytes = null,
        public readonly int $waitSeconds = 30,
        public readonly mixed $progress = null,
        public readonly mixed $sleep = null,
        public readonly mixed $afterIngest = null,
        public readonly mixed $afterEntry = null,
        public readonly mixed $shouldStop = null,
        public readonly ?int $partBytes = null,
        public readonly ?int $xzTimeoutSeconds = null,
        public readonly int $xzStallSeconds = 1800,
        public readonly ?int $spoolFileBytes = null,
    ) {
    }

    public function log(string $line): void
    {
        if (is_callable($this->progress)) {
            ($this->progress)($line);
        }
    }

    public function sleep(int $seconds): void
    {
        if (is_callable($this->sleep)) {
            ($this->sleep)($seconds);
        } else {
            sleep($seconds);
        }
    }

    public function stopRequested(): bool
    {
        return is_callable($this->shouldStop) && (bool) ($this->shouldStop)();
    }
}
