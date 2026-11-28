<?php

declare(strict_types=1);

namespace Polder\Db;

use Polder\Crypto\Uuid;

/** Kleine SQL-Hilfen. */
final class Sql
{
    /**
     * PostgreSQL-Array-Literal für uuid[] (nur geprüfte UUIDs).
     *
     * @param list<string> $ids
     */
    public static function uuidArray(array $ids): string
    {
        foreach ($ids as $id) {
            if (!Uuid::isValid($id)) {
                throw new \InvalidArgumentException('Ungültige UUID');
            }
        }
        return '{' . implode(',', $ids) . '}';
    }

    /** SQLSTATE 23505 (unique_violation)? */
    public static function isUniqueViolation(\Throwable $e): bool
    {
        return $e instanceof \PDOException && $e->getCode() === '23505';
    }
}
