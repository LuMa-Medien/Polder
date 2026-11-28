<?php

declare(strict_types=1);

namespace Polder\Db;

/**
 * Führt server/migrations/NNNN_name.sql der Reihe nach genau einmal aus.
 *
 * Jede Migration wartet höchstens LOCK_TIMEOUT auf Tabellensperren: Eine wartende ALTER TABLE würde sonst alle
 * folgenden Anfragen auf die Tabelle hinter sich einreihen (z. B. hinter einem laufenden pg_dump eines Backups)
 * und die Cloud blockieren. Nach einer Zeitüberschreitung wird sie nach einer Pause erneut versucht.
 */
final class Migrator
{
    private const LOCK_TIMEOUT = '10s';
    private const ATTEMPTS = 6;

    /** @param int $retryDelaySeconds Pause vor einem erneuten Versuch nach Sperr-Zeitüberschreitung */
    public function __construct(private readonly Database $db, private readonly string $dir, private readonly int $retryDelaySeconds = 10)
    {
    }

    /** @return list<string> ausgeführte Migrationen */
    public function migrate(): array
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
        // Nur ein Prozess migriert gleichzeitig
        $this->db->pdo()->exec('SELECT pg_advisory_lock(7461001)');
        try {
            $done = array_column($this->db->all('SELECT name FROM schema_migrations'), 'name');
            $files = glob($this->dir . '/*.sql') ?: [];
            sort($files, SORT_STRING);
            $applied = [];
            foreach ($files as $file) {
                $name = basename($file);
                if (in_array($name, $done, true)) {
                    continue;
                }
                $sql = (string) file_get_contents($file);
                $this->applyWithRetry($sql, $name);
                $applied[] = $name;
            }
            return $applied;
        } finally {
            $this->db->pdo()->exec('SELECT pg_advisory_unlock(7461001)');
        }
    }

    private function applyWithRetry(string $sql, string $name): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->db->transaction(function (Database $db) use ($sql, $name): void {
                    $db->pdo()->exec("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");
                    $db->pdo()->exec($sql);
                    $db->exec('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
                });
                return;
            } catch (\PDOException $e) {
                // 55P03 = lock_not_available (lock_timeout überschritten)
                if ($e->getCode() !== '55P03' || $attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                fwrite(STDERR, "Migration {$name}: Tabelle gesperrt, neuer Versuch in {$this->retryDelaySeconds} s ({$attempt}/" . self::ATTEMPTS . ")\n");
                sleep($this->retryDelaySeconds);
            }
        }
    }
}
