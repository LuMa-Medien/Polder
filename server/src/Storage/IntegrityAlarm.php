<?php

declare(strict_types=1);

namespace Polder\Storage;

use Polder\I18n\Translator;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Kritischer Alarm bei Integritätsproblemen gespeicherter Dateien. Details (Pfade, Fehlertexte)
 * nur ins Log; Push/Mail enthalten nur Blob-ID, Art und Fehlerklasse (keine Dateinamen).
 */
final class IntegrityAlarm
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @param string $title kurzer Titel (ohne Inhalte)
     * @param string $body Klartext für Push/Mail (ohne Dateinamen/Pfade)
     * @param array<string, mixed> $logContext Details nur fürs Log
     */
    public function raise(string $blobId, string $title, string $body, array $logContext = [], string $dedupePrefix = 'integrity'): void
    {
        $this->log->critical(Translator::render($title, 'en'), ['blob' => $blobId] + $logContext);
        $this->notifier->send(Notifier::CRITICAL, $title, $body, $dedupePrefix . ':' . $blobId, 86400);
    }

    /** Hauptschlüssel nicht lesbar: Speichern/Prüfen pausiert (kein Defekt der Dateien). */
    public function keyUnavailable(\Throwable $e): void
    {
        $this->log->critical('Hauptschlüssel nicht lesbar', ['error' => $e->getMessage()]);
        $this->notifier->send(
            Notifier::CRITICAL,
            Translator::m('notify.kek_unreadable.title'),
            Translator::m('notify.kek_unreadable.body'),
            'kek-unreadable',
            3600,
        );
    }

    /** Fehlerklasse ohne Namespace (für Push/Mail). */
    public static function errorClass(\Throwable $e): string
    {
        $c = get_class($e);
        $p = strrpos($c, '\\');
        return $p === false ? $c : substr($c, $p + 1);
    }
}
