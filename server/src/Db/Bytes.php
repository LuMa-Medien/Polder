<?php

declare(strict_types=1);

namespace Polder\Db;

/** Markiert einen Binärwert (bytea) für Database::run(). */
final class Bytes
{
    public function __construct(public readonly string $value)
    {
    }
}
