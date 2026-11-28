<?php

declare(strict_types=1);

namespace Polder\Backup;

/**
 * restic ist mit Fehler beendet. $exitCode laut restic: 1 Fehler, 3 unvollständig, 10 kein Repository,
 * 11 Sperre nicht erhalten (läuft ein Backup?), 12 falsches Passwort, 130 abgebrochen; -1 Zeitlimit/Abbruch.
 * Die Meldung enthält nur einen gekürzten Auszug aus stderr (nie das Passwort).
 */
final class ResticException extends \RuntimeException
{
    public const NO_REPOSITORY = 10;
    public const LOCKED = 11;
    public const WRONG_PASSWORD = 12;

    public function __construct(string $message, public readonly int $exitCode, public readonly string $stderr = '')
    {
        parent::__construct($message);
    }

    public function isLocked(): bool
    {
        return $this->exitCode === self::LOCKED
            || (bool) preg_match('/repository is already locked|unable to create lock/i', $this->stderr);
    }

    public function isWrongPassword(): bool
    {
        return $this->exitCode === self::WRONG_PASSWORD || str_contains($this->stderr, 'wrong password');
    }
}
