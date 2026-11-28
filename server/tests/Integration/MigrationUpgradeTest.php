<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\App\Kernel;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Db\Migrator;
use PHPUnit\Framework\TestCase;

/**
 * Update einer bestehenden Installation (Stand 0006 mit Daten) auf den aktuellen Stand, in einem eigenen
 * Schema. Prüft insbesondere den Übergang: polder-update spielt die Migrationen ein, während die Worker noch
 * mit dem alten Code laufen – ein alter Storage-Worker kennt blobs.box_id nicht.
 */
final class MigrationUpgradeTest extends TestCase
{
    private const SCHEMA = 'upgrade_test';

    private Database $db;
    private string $oldDir;

    protected function setUp(): void
    {
        $this->db = Kernel::container(Config::fromArray(POLDER_TEST_ENV))->get(Database::class);
        $pdo = $this->db->pdo();
        $pdo->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE; CREATE SCHEMA ' . self::SCHEMA);
        // public bleibt im Suchpfad (Erweiterungen wie pg_trgm liegen dort); neue Objekte landen im Testschema
        $pdo->exec('SET search_path TO ' . self::SCHEMA . ', public');

        $all = dirname(__DIR__, 2) . '/migrations';
        $this->oldDir = POLDER_TEST_TMP . '/migrations-0006';
        @mkdir($this->oldDir, 0700, true);
        array_map('unlink', glob($this->oldDir . '/*.sql') ?: []);
        foreach (glob($all . '/000[1-6]_*.sql') ?: [] as $f) {
            copy($f, $this->oldDir . '/' . basename($f));
        }
    }

    protected function tearDown(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET search_path TO "$user", public');
        $pdo->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
    }

    public function testUpgradeFrom0006WithDataAndOldWorkers(): void
    {
        $applied = (new Migrator($this->db, $this->oldDir))->migrate();
        self::assertCount(6, $applied);

        // Daten wie auf dem Produktivserver (Stand 0006)
        $this->db->exec("INSERT INTO users (google_sub, email, status) VALUES ('sub-1', 'a@example.org', 'active')");
        $uid = (int) $this->db->value('SELECT id FROM users');
        foreach (['spooled' => 'b0000000-0000-0000-0000-000000000001', 'verified' => 'b0000000-0000-0000-0000-000000000002',
                     'stored' => 'b0000000-0000-0000-0000-000000000003', 'deleted' => 'b0000000-0000-0000-0000-000000000004'] as $state => $id) {
            $this->db->exec(
                "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path) VALUES (?, ?, ?, 'original', 10, ?, ?)",
                [$id, $uid, 'data/b0/' . $id, $state, $state === 'spooled' ? '/var/lib/polder/spool/objects/x' : null],
            );
        }
        $this->db->exec(
            "INSERT INTO import_runs (id, user_id, source_dir, state) VALUES ('11111111-1111-1111-1111-111111111111', ?, '/mnt/import', 'importing')",
            [$uid],
        );
        $this->db->exec(
            "INSERT INTO import_entries (run_id, zip_path, entry_name, folder, basename, size, kind, state)
             VALUES ('11111111-1111-1111-1111-111111111111', 'a.zip', 'Takeout/Google Fotos/x.jpg', 'f', 'x', 1, 'media', 'matched')",
        );

        $applied = (new Migrator($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        self::assertContains('0007_storage_pool.sql', $applied);
        self::assertContains('0010_import_products.sql', $applied);

        $box = fn (string $id): ?int => ($v = $this->db->value('SELECT box_id FROM blobs WHERE id = ?', [$id])) === null ? null : (int) $v;
        self::assertNull($box('b0000000-0000-0000-0000-000000000001'), 'Spool-Blob hat noch keine Box');
        self::assertSame(1, $box('b0000000-0000-0000-0000-000000000002'));
        self::assertSame(1, $box('b0000000-0000-0000-0000-000000000003'));
        self::assertSame('{photos}', $this->db->value('SELECT products FROM import_runs'));
        self::assertSame('photos', $this->db->value('SELECT product_group FROM import_entries'));

        // Alter Storage-Worker (Code vor 0007) beendet nach der Migration seinen Job: Update ohne box_id muss
        // scheitern (Job wird wiederholt, der neue Worker speichert regulär) – nie stored/verified ohne Box.
        foreach (["state = 'stored', stored_at = now(), size_enc = 20, kek_version = 1", "state = 'verified', spool_path = NULL"] as $set) {
            try {
                $this->db->exec("UPDATE blobs SET $set WHERE id = 'b0000000-0000-0000-0000-000000000001' AND state IN ('spooled', 'stored', 'failed')");
                self::fail('Blob ohne Box darf nicht gespeichert/geprüft sein');
            } catch (\PDOException $e) {
                self::assertSame('23514', $e->getCode());
            }
        }
        self::assertSame('spooled', $this->db->value("SELECT state FROM blobs WHERE id = 'b0000000-0000-0000-0000-000000000001'"));

        // Neuer Code: ein nie gespeicherter Spool-Blob, der gelöscht wird, bleibt ohne Box
        $this->db->exec(
            "INSERT INTO blobs (id, user_id, storage_key, kind, size_plain, state, spool_path)
             VALUES ('b0000000-0000-0000-0000-000000000005', ?, 'data/b0/5', 'file', 1, 'spooled', '/x')",
            [$uid],
        );
        $this->db->exec("UPDATE blobs SET state = 'deleted' WHERE id = 'b0000000-0000-0000-0000-000000000005'");
        self::assertNull($box('b0000000-0000-0000-0000-000000000005'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE box_id IS NULL AND state IN ('stored', 'verified')"));
    }
}
