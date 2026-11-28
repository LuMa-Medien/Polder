<?php

declare(strict_types=1);

namespace Polder\Import\Source;

/** Ein Eintrag einer Importquelle (ZIP-Eintrag oder Datei eines entpackten Ordners). */
final class SourceEntry
{
    public function __construct(
        /** Pfad innerhalb der Quelle, immer mit „/“ getrennt */
        public readonly string $name,
        public readonly int $size,
        public readonly int $mtime,
        /** CRC-32 des Inhalts (nur ZIP), zur Prüfung beim Kopieren */
        public readonly ?int $crc = null,
    ) {
    }
}
