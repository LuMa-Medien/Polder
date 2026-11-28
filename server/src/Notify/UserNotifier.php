<?php

declare(strict_types=1);

namespace Polder\Notify;

/**
 * Push an die Geräte eines bestimmten Kontos (nicht nur Admins), z. B. „N Dateien über ‚Workspace‘ hochgeladen“.
 * Entprellen/Sammeln übernimmt der Aufrufer. Keine Dateinamen oder Bilder. Fehler stören nie den Ablauf.
 */
interface UserNotifier
{
    /**
     * @param array<string, string> $data zusätzliche Data-Felder (neben „type“)
     * @return int erfolgreich zugestellte Pushes
     */
    public function notifyUser(int $userId, string $type, string $title, string $body, array $data = []): int;
}
