<?php

declare(strict_types=1);

namespace Polder\Notify;

use Psr\Log\LoggerInterface;

/** Platzhalter/Fallback: schreibt Benachrichtigungen nur ins Log. */
final class LogNotifier implements Notifier
{
    public function __construct(private readonly LoggerInterface $log)
    {
    }

    public function send(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): void
    {
        $this->log->log($level === self::CRITICAL ? 'critical' : ($level === self::WARNING ? 'warning' : 'info'), \Polder\I18n\Translator::render($title, 'en') . ': ' . \Polder\I18n\Translator::render($body, 'en'));
    }

    public function sendReported(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): bool
    {
        $this->send($level, $title, $body, $dedupeKey, $dedupeSeconds);
        return true;
    }
}
