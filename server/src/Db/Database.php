<?php

declare(strict_types=1);

namespace Polder\Db;

use PDO;
use PDOStatement;

/**
 * Dünne PDO-Hülle. Alle Abfragen mit Platzhaltern; bytea-Werte über Database::bytes().
 */
final class Database
{
    private ?PDO $pdo = null;
    private int $txDepth = 0;

    public function __construct(
        private readonly string $dsn,
        private readonly ?string $user,
        private readonly ?string $password,
    ) {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ];
            // PHP 8.4+: PDO::connect() liefert Pdo\Pgsql (getNotify() ohne die ab 8.5 veralteten pgsql*-Methoden)
            $connect = 'PDO::connect';
            $pdo = is_callable($connect)
                ? $connect($this->dsn, $this->user, $this->password, $options)
                : new PDO($this->dsn, $this->user, $this->password, $options);
            if (!$pdo instanceof PDO) {
                throw new \RuntimeException('Datenbankverbindung fehlgeschlagen');
            }
            $pdo->exec("SET TIME ZONE 'UTC'");
            // Eine vergessene offene Transaktion hält den Änderungs-Feed (xmin) für alle an
            $pdo->exec("SET idle_in_transaction_session_timeout = '15min'");
            $this->pdo = $pdo;
        }
        return $this->pdo;
    }

    /** Verbindung schließen (langlaufende Worker nach Fehlern). */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->txDepth = 0;
    }

    /** @param array<string|int, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            if ($v instanceof Bytes) {
                $stmt->bindValue($name, $v->value, PDO::PARAM_LOB);
            } elseif (is_bool($v)) {
                $stmt->bindValue($name, $v, PDO::PARAM_BOOL);
            } elseif (is_int($v)) {
                $stmt->bindValue($name, $v, PDO::PARAM_INT);
            } elseif ($v === null) {
                $stmt->bindValue($name, null, PDO::PARAM_NULL);
            } elseif (is_array($v) || $v instanceof \stdClass || $v instanceof \JsonSerializable) {
                $stmt->bindValue($name, json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $stmt->bindValue($name, (string) $v);
            }
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : self::normalize($row);
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        return array_map(self::normalize(...), $this->run($sql, $params)->fetchAll());
    }

    /**
     * @param array<string|int, mixed> $params
     * @phpstan-impure
     */
    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_NUM);
        if (!is_array($row)) {
            return null;
        }
        $v = $row[0];
        if (is_resource($v)) {
            $v = stream_get_contents($v);
        }
        return $v === false ? null : $v;
    }

    /** @param array<string|int, mixed> $params */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * Transaktion; verschachtelte Aufrufe nutzen Savepoints.
     *
     * @template T
     * @param callable(Database): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $pdo = $this->pdo();
        $depth = $this->txDepth;
        if ($depth === 0) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT sp$depth");
        }
        $this->txDepth++;
        try {
            $result = $fn($this);
            $this->txDepth--;
            if ($depth === 0) {
                $pdo->commit();
            } else {
                $pdo->exec("RELEASE SAVEPOINT sp$depth");
            }
            return $result;
        } catch (\Throwable $e) {
            $this->txDepth--;
            if ($depth === 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec("ROLLBACK TO SAVEPOINT sp$depth");
            }
            throw $e;
        }
    }

    public static function bytes(string $value): Bytes
    {
        return new Bytes($value);
    }

    /**
     * bytea-Spalten kommen als Stream zurück → in Strings umwandeln.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_resource($v)) {
                $row[$k] = stream_get_contents($v);
            }
        }
        return $row;
    }
}
