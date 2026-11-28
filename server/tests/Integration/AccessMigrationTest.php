<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Polder\Access\Permissions;
use Polder\Access\Policy;
use Polder\App\Kernel;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Db\Migrator;

/**
 * Migration 0031 (Organisationen, Rollen, Limits) auf einer bestehenden Installation (Stand 0030, mit Konten und Geräten):
 * Das Verhalten bleibt gleich – alle Konten sind Mitglied der Standard-Organisation (Administratoren als Eigentümer), normale
 * Konten bekommen die Rolle „Standard“ (= bisherige Rechte), Geräte bleiben persönlich.
 */
final class AccessMigrationTest extends TestCase
{
    private const SCHEMA = 'access_migration_test';

    private Database $db;
    private string $oldDir;

    protected function setUp(): void
    {
        $this->db = Kernel::container(Config::fromArray(POLDER_TEST_ENV))->get(Database::class);
        $pdo = $this->db->pdo();
        $pdo->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE; CREATE SCHEMA ' . self::SCHEMA);
        $pdo->exec('SET search_path TO ' . self::SCHEMA . ', public');
        $this->oldDir = POLDER_TEST_TMP . '/migrations-0030';
        @mkdir($this->oldDir, 0700, true);
        array_map('unlink', glob($this->oldDir . '/*.sql') ?: []);
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $f) {
            if (basename($f) < '0031') {
                copy($f, $this->oldDir . '/' . basename($f));
            }
        }
    }

    protected function tearDown(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET search_path TO "$user", public');
        $pdo->exec('DROP SCHEMA IF EXISTS ' . self::SCHEMA . ' CASCADE');
    }

    /** @return array<string, mixed> */
    private function seedOldInstance(?string $startChoice = null, ?string $instanceName = 'Archiv'): array
    {
        (new Migrator($this->db, $this->oldDir))->migrate();
        $this->db->exec("INSERT INTO users (google_sub, email, status, is_admin) VALUES ('s1', 'admin@example.org', 'active', true)");
        $this->db->exec("INSERT INTO users (google_sub, email, status) VALUES ('s2', 'user@example.org', 'active')");
        $this->db->exec("INSERT INTO users (google_sub, email, status) VALUES ('s3', 'wartet@example.org', 'pending')");
        $admin = (int) $this->db->value("SELECT id FROM users WHERE email = 'admin@example.org'");
        $user = (int) $this->db->value("SELECT id FROM users WHERE email = 'user@example.org'");
        $this->db->exec("INSERT INTO devices (user_id, name, platform, kind, settings) VALUES (?, 'Server', 'linux', 'server', '{}'::jsonb)", [$user]);
        if ($instanceName !== null) {
            $this->db->exec("INSERT INTO instance_settings (key, value) VALUES ('instance_name', ?)", [$instanceName]);
        }
        if ($startChoice !== null) {
            $this->db->exec("INSERT INTO instance_settings (key, value) VALUES ('START_PAGE_USER_CHOICE', ?)", [$startChoice]);
        }
        return ['admin' => $admin, 'user' => $user];
    }

    private function migrate(): void
    {
        $applied = (new Migrator($this->db, dirname(__DIR__, 2) . '/migrations'))->migrate();
        self::assertContains('0031_orgs_roles_limits.sql', $applied);
    }

    /** @return array<string, array<string, mixed>> */
    private function roles(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT * FROM roles ORDER BY id') as $r) {
            $out[(string) $r['key']] = $r;
        }
        return $out;
    }

    public function testExistingAccountsKeepTheirBehaviour(): void
    {
        $ids = $this->seedOldInstance();
        $this->migrate();
        $roles = $this->roles();
        self::assertSame(['standard', 'betrachter', 'administrator'], array_keys($roles));
        self::assertTrue($roles['standard']['builtin']);
        // Rollen entsprechen dem Katalog
        self::assertSame(Permissions::standardSet(), json_decode((string) $roles['standard']['permissions'], true));
        self::assertSame(Permissions::viewerSet(), json_decode((string) $roles['betrachter']['permissions'], true));
        self::assertSame(Permissions::everything(), json_decode((string) $roles['administrator']['permissions'], true));
        foreach (Policy::builtinRoles() as $key => $b) {
            self::assertSame($b['permissions'], json_decode((string) $roles[$key]['permissions'], true), $key);
            self::assertSame($b['name'], $roles[$key]['name']);
        }
        // Konten
        $role = fn (int $id): string => (string) $this->db->value('SELECT r.key FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$id]);
        self::assertSame('administrator', $role($ids['admin']));
        self::assertSame('standard', $role($ids['user']));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM users WHERE role_id IS NULL'));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE permission_overrides <> '{}'::jsonb OR limit_overrides <> '{}'::jsonb"));
        // Standard-Organisation: Name der Instanz, alle Konten Mitglied, Administratoren als Eigentümer
        self::assertSame('Archiv', $this->db->value('SELECT name FROM orgs'));
        $members = [];
        foreach ($this->db->all('SELECT u.email, m.role FROM org_members m JOIN users u ON u.id = m.user_id ORDER BY u.email') as $m) {
            $members[$m['email']] = $m['role'];
        }
        self::assertSame(['admin@example.org' => 'owner', 'user@example.org' => 'member', 'wartet@example.org' => 'member'], $members);
        // Geräte bleiben persönlich
        self::assertNull($this->db->value('SELECT org_id FROM devices'));
    }

    public function testStandardRoleGivesNormalAccountsExactlyTheOldRights(): void
    {
        $this->seedOldInstance();
        $this->migrate();
        $c = Kernel::container(Config::fromArray(POLDER_TEST_ENV));
        $policy = $c->get(Policy::class);
        $row = $this->db->one('SELECT u.id, u.is_admin, ' . Policy::USER_COLUMNS . ' FROM users u ' . Policy::ROLE_JOIN . " WHERE u.email = 'user@example.org'");
        $access = $policy->forRow($row);
        foreach (Permissions::all() as $key) {
            self::assertSame(!Permissions::isAdminKey($key), in_array($key, Permissions::effective(Permissions::standardSet()), true), $key);
        }
        self::assertTrue($access->can('dashboard.ops.processes'));
        self::assertTrue($access->can('backup.delete_snapshots'));
        self::assertFalse($access->can('admin.users'));
        self::assertSame(array_fill_keys(\Polder\Access\Limits::all(), null), $access->limits(), 'keine Limits für bestehende Konten');
        $adminRow = $this->db->one('SELECT u.id, u.is_admin, ' . Policy::USER_COLUMNS . ' FROM users u ' . Policy::ROLE_JOIN . " WHERE u.email = 'admin@example.org'");
        self::assertTrue($policy->forRow($adminRow)->can('admin.audit'));
    }

    public function testDefaultsWithoutInstanceNameAndWithLockedStartPageChoice(): void
    {
        $this->seedOldInstance('0', null);
        $this->migrate();
        self::assertSame('Polder', $this->db->value('SELECT name FROM orgs'));
        $std = json_decode((string) $this->roles()['standard']['permissions'], true);
        self::assertNotContains('startpage.choose', $std, 'bisher abgeschaltete Wahl der Startseite bleibt abgeschaltet');
        self::assertSame(array_values(array_diff(Permissions::standardSet(), ['startpage.choose'])), $std);
        // andere Rollen behalten das Recht
        self::assertContains('startpage.choose', json_decode((string) $this->roles()['administrator']['permissions'], true));
    }

    public function testStartPageChoiceStaysAllowedByDefault(): void
    {
        $this->seedOldInstance('1');
        $this->migrate();
        self::assertContains('startpage.choose', json_decode((string) $this->roles()['standard']['permissions'], true));
    }

    public function testCascadesKeepConsistency(): void
    {
        $ids = $this->seedOldInstance();
        $this->migrate();
        // Gerät in der Organisation, Organisation löschen → Gerät wird wieder persönlich
        $org = (int) $this->db->value('SELECT id FROM orgs');
        $this->db->exec('UPDATE devices SET org_id = ?', [$org]);
        $this->db->exec('DELETE FROM orgs WHERE id = ?', [$org]);
        self::assertNull($this->db->value('SELECT org_id FROM devices'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM org_members'));
        // eine benutzte Rolle lässt sich nicht löschen
        $this->expectException(\PDOException::class);
        $this->db->exec("DELETE FROM roles WHERE key = 'standard'");
        unset($ids);
    }
}
