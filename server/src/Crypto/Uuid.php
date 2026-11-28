<?php

declare(strict_types=1);

namespace Polder\Crypto;

final class Uuid
{
    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::fromBytes($b);
    }

    public static function isValid(string $s): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s);
    }

    public static function toBytes(string $uuid): string
    {
        if (!self::isValid($uuid)) {
            throw new \InvalidArgumentException("Ungültige UUID: $uuid");
        }
        return (string) hex2bin(str_replace('-', '', $uuid));
    }

    public static function fromBytes(string $b): string
    {
        $h = bin2hex($b);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
    }
}
