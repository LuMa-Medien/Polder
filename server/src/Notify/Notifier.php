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
}
