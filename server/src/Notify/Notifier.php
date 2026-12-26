<?php

declare(strict_types=1);

namespace Polder\Notify;

/**
 * Benachrichtigungen an Admins: FCM-Push an Geräte von Konten mit is_admin,
 * kritische Meldungen zusätzlich per Mail (ALERT_MAIL_TO). Keine Inhalte (Dateinamen, Bilder).
 */
interface Notifier
{
    public const INFO = 'info';
    public const WARNING = 'warning';
    public const CRITICAL = 'critical';

    /**
     * @param string $dedupeKey gleiche Schlüssel werden innerhalb von $dedupeSeconds nur einmal gesendet
     */
    public function send(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): void;

    /**
     * Wie send(), meldet aber zurück, ob die Meldung erledigt ist: true = zugestellt, schon zuvor zugestellt (entprellt)
     * oder kein Kanal eingerichtet; false = nicht angekommen (z. B. Versand gescheitert, Mengenbegrenzung) – erneut versuchen.
     */
    public function sendReported(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): bool;
}
