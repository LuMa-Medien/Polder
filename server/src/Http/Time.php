<?php

declare(strict_types=1);

namespace Polder\Http;

/** Zeitpunkte für die API: ISO 8601 in UTC mit „Z“, ohne Sekundenbruchteile. */
final class Time
{
    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $dt = new \DateTimeImmutable((string) $value);
        } catch (\Exception) {
            return null;
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** Parst einen ISO-8601-Zeitpunkt aus der App; null bei ungültiger Angabe. */
    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '' || strlen($value) > 64) {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}(:?\d{2})?)?$/i', $value)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    public static function fromUnix(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
