<?php

declare(strict_types=1);

namespace Polder\Tests;

use DI\Container;
use Polder\App\Kernel;
use Polder\Config\Config;
use Polder\Crypto\KeyRing;
use Polder\Db\Database;
use Polder\Db\Migrator;
use Polder\Storage\Spool;
use Polder\Storage\StorageBox;

/**
 * Basis für Integrationstests: frisches Schema je Testklasse, leere Tabellen je Test.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected static bool $schemaReady = false;
    protected Container $c;
    protected Database $db;

    protected function setUp(): void
    {
        \Polder\I18n\Translator::resetAll(); // Tests laufen standardmäßig auf Englisch
        $this->c = Kernel::container(Config::fromArray(POLDER_TEST_ENV));
        $this->db = $this->c->get(Database::class);
        if (!self::$schemaReady) {
            $this->db->pdo()->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public;');
            (new Migrator($this->db, dirname(__DIR__) . '/migrations'))->migrate();
            self::$schemaReady = true;
        }
        $this->db->pdo()->exec("DO \$\$ DECLARE r record; BEGIN
            FOR r IN SELECT tablename FROM pg_tables WHERE schemaname = 'public'
                AND tablename NOT IN ('schema_migrations', 'source_rules', 'storage_boxes') LOOP
                EXECUTE 'TRUNCATE TABLE ' || quote_ident(r.tablename) || ' RESTART IDENTITY CASCADE';
            END LOOP; END \$\$;");
        // Speicherpool: nur Box 1 (aus der Konfiguration), ohne gecachte Messwerte
        $this->db->exec('DELETE FROM storage_boxes WHERE id <> 1');
        $this->db->exec('UPDATE storage_boxes SET accepts_new = true, capacity_bytes = NULL, used_bytes = NULL, stats_at = NULL');
        // Spool und Box je Test leeren (Dateien früherer Tests verfälschen sonst Aufräum-Prüfungen)
        exec('rm -rf ' . escapeshellarg(POLDER_TEST_TMP . '/spool') . ' ' . escapeshellarg(POLDER_TEST_TMP . '/box'));
        $this->c->get(Spool::class)->ensureDirs();
        $this->c->get(StorageBox::class)->initialize();
        @unlink(POLDER_TEST_TMP . '/storage.state');
        if (!is_file(POLDER_TEST_TMP . '/keys/kek-1')) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 1);
        }
    }

    protected function createUser(string $status = 'active', string $email = 'test@example.org', bool $admin = false): int
    {
        return (int) $this->db->value(
            'INSERT INTO users (google_sub, email, display_name, status, is_admin) VALUES (?, ?, ?, ?, ?) RETURNING id',
            ['sub-' . bin2hex(random_bytes(6)), $email, 'Test', $status, $admin],
        );
    }

    /**
     * Legt eine Datei mit Zufallsinhalt im Spool-tmp an und liefert [Pfad, sha256 binär].
     *
     * @return array{0: string, 1: string}
     */
    protected function spoolFile(int $bytes = 3_000_000, string $name = 'x'): array
    {
        $p = $this->c->get(Spool::class)->path('tmp', $name . '-' . bin2hex(random_bytes(4)));
        file_put_contents($p, random_bytes($bytes));
        return [$p, hash_file('sha256', $p, true)];
    }
}
