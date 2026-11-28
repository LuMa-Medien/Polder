<?php

declare(strict_types=1);

namespace Polder\Storage;

/**
 * Wahl der Storage Box für Neues und Pfade je Box (mehrere Storage Boxen, „nur auffüllen“).
 */
interface BoxPlacement
{
    /** Box für ein neues Objekt mit ungefähr $bytes Größe (0 = unbekannt). Wirft StorageUnavailableException, wenn keine Box Platz hat oder erreichbar ist. */
    public function placeNew(int $bytes = 0): int;

    /** Wurzelverzeichnis der restic-Repositories auf Box $boxId, z. B. /mnt/storagebox/restic (ohne Schrägstrich am Ende). */
    public function resticDir(int $boxId): string;

    /** Ist Box $boxId gerade eingebunden und erreichbar (Watchdog-Zustand)? */
    public function isAvailable(int $boxId): bool;
}
