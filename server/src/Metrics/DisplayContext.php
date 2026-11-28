<?php

declare(strict_types=1);

namespace Polder\Metrics;

/** Gültiges Dashboard-Display der aktuellen Anfrage (Request-Attribut „display“, ohne Sitzung). */
final class DisplayContext
{
    public const ATTRIBUTE = 'display';

    public function __construct(
        public readonly string $id,
        public readonly int $userId,
        public readonly bool $isAdmin,
        public readonly bool $includeDesktops,
        public readonly string $label,
        /** Schlüssel der undurchsichtigen Referenzen (HMAC), nur für dieses Display */
        public readonly string $refKey,
        public readonly bool $needsTouch,
        /** Auswahl „device:<uuid>“ / „box:<Kennung>“; null = alle (Server, mit includeDesktops auch PCs, und Boxen) */
        public readonly ?array $items = null,
        /** Kacheln je Seite (null = alle auf einer Seite) */
        public readonly ?int $perPage = null,
        /** Sekunden bis zur nächsten Seite */
        public readonly int $rotateSeconds = 30,
        /** Rechte des Erstellers zum Abrufzeitpunkt: das Display zeigt nie mehr, als er sehen dürfte */
        public readonly ?\Polder\Access\Access $access = null,
        /** Sprache des Erstellers (null = Standard der Instanz): Display-Seite und Fehlermeldungen */
        public readonly ?string $locale = null,
    ) {
    }

    /** Ist das Objekt (Gerät bzw. Storage Box) in diesem Display ausgewählt? */
    public function shows(string $type, string $id): bool
    {
        return $this->items === null || in_array($type . ':' . $id, $this->items, true);
    }
}
