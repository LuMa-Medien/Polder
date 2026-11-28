<?php

declare(strict_types=1);

namespace Polder\Import\Matching;

/** Ergebnis der JSON-Zuordnung für eine Mediendatei. */
final class MatchResult
{
    public const HOW_TITLE = 'title';
    public const HOW_EXACT = 'exact';
    public const HOW_TRUNCATED = 'truncated';
    public const HOW_COUNTER = 'counter';
    public const HOW_INHERITED = 'inherited';
    public const HOW_NONE = 'none';
    public const HOW_AMBIGUOUS = 'ambiguous';

    public const VARIANT_EDITED = 'edited';
    public const VARIANT_MOTION = 'motion';

    public function __construct(
        /** zugeordnete JSON-Datei (eigene oder von der Hauptdatei geerbte), sonst null */
        public readonly ?int $jsonId,
        /** Hauptdatei, falls dies eine Begleitdatei ist (bearbeitete Version, Bewegungsfoto-Video) */
        public readonly ?int $mainId,
        /** 'edited' | 'motion' | null */
        public readonly ?string $variant,
        /** wie zugeordnet (HOW_*) */
        public readonly string $how,
        /** Hinweis für den Bericht (z. B. Mehrdeutigkeit) */
        public readonly ?string $note = null,
    ) {
    }

    public function hasJson(): bool
    {
        return $this->jsonId !== null;
    }
}
