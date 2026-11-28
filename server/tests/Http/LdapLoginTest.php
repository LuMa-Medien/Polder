<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Polder\App\Kernel;
use Polder\Auth\Ldap\LdapConnector;
use Polder\Config\Config;
use Polder\Tests\Support\FakeLdap;
use Psr\Log\LoggerInterface;

/** LDAP-Anmeldung über POST /auth/password mit einem Verzeichnis im Speicher (FakeLdap). */
final class LdapLoginTest extends HttpTestCase
{
    private const SERVICE_PW = 'svc-geheim-4711';
    private const USER_PW = 'Alice-Passwort-99';

    private FakeLdap $ldap;
    private TestHandler $logs;
    private string $adminToken;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        // Die Tabellen sind je Test leer: mitgelieferte Rollen (standard, betrachter, administrator) anlegen
        $this->c->get(\Polder\Access\AccessAdmin::class)->ensureBuiltin();
        $this->ldap = new FakeLdap();
        $this->logs = new TestHandler();
        $this->c->set(LdapConnector::class, $this->ldap);
        $this->c->set(LoggerInterface::class, new Logger('test', [$this->logs]));
        $this->ldap->add('cn=svc,dc=example,dc=org', ['objectClass' => 'organizationalRole'], self::SERVICE_PW);
        $this->ldap->add('uid=alice,ou=people,dc=example,dc=org', [
            'objectClass' => ['person', 'inetOrgPerson'], 'uid' => 'alice', 'mail' => 'alice@example.org', 'cn' => 'Alice Beispiel',
            'entryUUID' => '11111111-1111-4111-8111-111111111111',
        ], self::USER_PW);
        $this->ldap->add('uid=bob,ou=people,dc=example,dc=org', [
            'objectClass' => ['person'], 'uid' => 'bob', 'mail' => 'bob@example.org', 'cn' => 'Bob',
            'entryUUID' => '22222222-2222-4222-8222-222222222222',
        ], 'Bob-Passwort-99');
        $this->configure([]);
        $this->adminId = $this->createUser('active', 'admin@example.org', true);
        $this->adminToken = $this->login($this->adminId);
    }

    /** @param array<string, string> $extra */
    private function configure(array $extra): void
    {
        $this->c->get(Config::class)->applyOverrides($extra + [
            'LDAP_ENABLED' => '1',
            'LDAP_URI' => 'ldaps://ldap.example.org',
            'LDAP_BIND_DN' => 'cn=svc,dc=example,dc=org',
            'LDAP_BIND_PASSWORD' => self::SERVICE_PW,
            'LDAP_USER_BASE' => 'ou=people,dc=example,dc=org',
            'LDAP_AUTO_CREATE' => '1',
            'LDAP_GROUP_BASE' => 'ou=groups,dc=example,dc=org',
        ]);
    }

    /** @return \Psr\Http\Message\ResponseInterface */
    private function loginAs(string $name, string $password)
    {
        return $this->request('POST', '/auth/password', ['email' => $name, 'password' => $password, 'deviceName' => 'Test']);
    }

    private function addGroup(string $cn, string ...$memberDns): void
    {
        $this->ldap->add("cn=$cn,ou=groups,dc=example,dc=org", ['objectClass' => 'groupOfNames', 'cn' => $cn, 'member' => $memberDns]);
    }

    private const ALICE = 'uid=alice,ou=people,dc=example,dc=org';

    /** @return array<string, mixed> */
    private function user(string $email): array
    {
        return $this->db->one('SELECT u.*, r.key AS role_key FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE lower(u.email) = ?', [$email]) ?? [];
    }

    // --- Anmeldung -------------------------------------------------------------------------------------

    public function testLoginCreatesAccountAndIssuesSession(): void
    {
        $res = $this->loginAs('alice', self::USER_PW);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertSame('alice@example.org', $d['user']['email']);
        self::assertSame('Alice Beispiel', $d['user']['displayName']);
        self::assertSame('ldap', $d['user']['authSource']);
        self::assertFalse($d['user']['isAdmin']);
        $u = $this->user('alice@example.org');
        self::assertSame('ldap', $u['auth_source']);
        self::assertSame('11111111-1111-4111-8111-111111111111', $u['ldap_id']);
        self::assertSame('standard', $u['role_key']);
        self::assertNull($u['password_hash']);
        // Die Sitzung gilt
        $me = $this->request('GET', '/me', null, [], $d['token']);
        self::assertSame(200, $me->getStatusCode());
        $ev = $this->db->one("SELECT details FROM audit_log WHERE event = 'login' AND user_id = ?", [$u['id']]);
        self::assertStringContainsString('"method": "ldap"', (string) $ev['details']);
        // Zweite Anmeldung: dasselbe Konto
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
    }

    public function testWrongPasswordAndUnknownUserLookAlike(): void
    {
        $a = $this->loginAs('alice', 'falsch-falsch-1');
        $b = $this->loginAs('niemand', 'egal-egal-egal');
        $this->assertError($a, 401, 'invalid_credentials');
        $this->assertError($b, 401, 'invalid_credentials');
        self::assertSame((string) $a->getBody(), (string) $b->getBody());
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'password_login_failed'"));
    }

    public function testFailuresAreRateLimited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertError($this->loginAs('alice', 'falsch-falsch-1'), 401, 'invalid_credentials');
        }
        $res = $this->loginAs('alice', self::USER_PW);
        $this->assertError($res, 429, 'rate_limited');
        self::assertSame('900', $res->getHeaderLine('Retry-After'));
    }

    public function testBlockedPolderAccountStaysBlockedAndIsNotSynced(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $this->db->exec("UPDATE users SET status = 'blocked', display_name = 'Gesperrt' WHERE lower(email) = 'alice@example.org'");
        $this->assertError($this->loginAs('alice', self::USER_PW), 403, 'account_blocked');
        self::assertSame('Gesperrt', $this->user('alice@example.org')['display_name']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'login_blocked'"));
    }

    public function testPendingAccountWaits(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $this->db->exec("UPDATE users SET status = 'pending' WHERE lower(email) = 'alice@example.org'");
        $this->assertError($this->loginAs('alice', self::USER_PW), 403, 'account_pending');
    }

    public function testWithoutAutoCreateOnlyPreparedAccountsMayLogIn(): void
    {
        $this->configure(['LDAP_AUTO_CREATE' => '0']);
        $this->assertError($this->loginAs('alice', self::USER_PW), 403, 'ldap_no_account');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));

        // Administrator bereitet das Konto vor (Anmeldename im Verzeichnis)
        $res = $this->request('POST', '/admin/users', ['source' => 'ldap', 'email' => 'alice@example.org', 'ldapLogin' => 'alice', 'displayName' => 'Alice'], [], $this->adminToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('ldap', $this->json($res)['source']);
        self::assertFalse($this->json($res)['ldapLinked']);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $u = $this->user('alice@example.org');
        self::assertSame('11111111-1111-4111-8111-111111111111', $u['ldap_id']);
        // Bob bleibt draußen
        $this->assertError($this->loginAs('bob', 'Bob-Passwort-99'), 403, 'ldap_no_account');
    }

    public function testAccountFollowsStableIdWhenRenamedInDirectory(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $id = (int) $this->user('alice@example.org')['id'];
        // Im Verzeichnis umbenannt: anderer DN, anderer uid, andere Adresse – aber dieselbe entryUUID
        $this->ldap->remove(self::ALICE);
        $this->ldap->add('uid=alice.neu,ou=people,dc=example,dc=org', [
            'objectClass' => 'person', 'uid' => 'alice.neu', 'mail' => 'alice.neu@example.org', 'cn' => 'Alice Neu',
            'entryUUID' => '11111111-1111-4111-8111-111111111111',
        ], self::USER_PW);
        $res = $this->loginAs('alice.neu', self::USER_PW);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($id, $this->json($res)['user']['id']);
        $u = $this->user('alice.neu@example.org');
        self::assertSame($id, (int) $u['id']);
        self::assertSame('Alice Neu', $u['display_name']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
    }

    public function testEmailOfExistingAccountIsNeverTakenOver(): void
    {
        // Ein lokaler Konto-Inhaber (z. B. der Administrator) darf nicht über eine Adresse im Verzeichnis übernommen werden
        $this->ldap->add('uid=evil,ou=people,dc=example,dc=org', [
            'objectClass' => 'person', 'uid' => 'evil', 'mail' => 'ADMIN@example.org', 'cn' => 'Evil',
            'entryUUID' => '33333333-3333-4333-8333-333333333333',
        ], 'Evil-Passwort-99');
        $this->assertError($this->loginAs('evil', 'Evil-Passwort-99'), 409, 'email_taken');
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM users WHERE lower(email) = 'admin@example.org'"));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
    }

    public function testEntryWithoutEmailCannotBeCreated(): void
    {
        $this->ldap->add('uid=carl,ou=people,dc=example,dc=org', ['objectClass' => 'person', 'uid' => 'carl', 'cn' => 'Carl', 'entryUUID' => '44444444-4444-4444-8444-444444444444'], 'Carl-Passwort-99');
        $this->assertError($this->loginAs('carl', 'Carl-Passwort-99'), 403, 'ldap_no_email');
    }

    public function testLocalAccountsStillWorkAndLdapIsFallback(): void
    {
        $this->c->get(\Polder\Users\UserAdmin::class)->create('lokal@example.org', 'Lokal', 'Lokal-Passwort-1', 'active', false, null);
        self::assertSame(200, $this->loginAs('lokal@example.org', 'Lokal-Passwort-1')->getStatusCode());
        $this->assertError($this->loginAs('lokal@example.org', 'Falsch-Passwort-1'), 401, 'invalid_credentials');
        // LDAP nicht erreichbar: lokale Anmeldung unberührt
        $this->ldap->down = true;
        self::assertSame(200, $this->loginAs('lokal@example.org', 'Lokal-Passwort-1')->getStatusCode());
    }

    public function testDirectoryDownGives503WithoutLeakingSecrets(): void
    {
        $this->ldap->down = true;
        $res = $this->loginAs('alice', self::USER_PW);
        $this->assertError($res, 503, 'ldap_unavailable');
        self::assertStringNotContainsString(self::SERVICE_PW, (string) $res->getBody());
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'password_login_failed'"));
    }

    public function testDisabledLdapDoesNotTouchTheDirectory(): void
    {
        $this->configure(['LDAP_ENABLED' => '0']);
        $this->assertError($this->loginAs('alice', self::USER_PW), 401, 'invalid_credentials');
        self::assertSame([], $this->ldap->binds);
        self::assertSame(0, $this->ldap->opened);
    }

    public function testBlockLocalIgnoresPolderPasswordOfLdapAccounts(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $id = (int) $this->user('alice@example.org')['id'];
        $this->c->get(\Polder\Users\UserAdmin::class)->setPassword($id, 'Lokales-Passwort-1', null);
        // Zugelassen: das lokale Passwort gilt …
        $this->ldap->down = true;
        self::assertSame(200, $this->loginAs('alice@example.org', 'Lokales-Passwort-1')->getStatusCode());
        // … gesperrt: nur das Verzeichnis entscheidet
        $this->configure(['LDAP_BLOCK_LOCAL' => '1']);
        $this->assertError($this->loginAs('alice@example.org', 'Lokales-Passwort-1'), 503, 'ldap_unavailable');
        $this->ldap->down = false;
        $this->assertError($this->loginAs('alice@example.org', 'Lokales-Passwort-1'), 401, 'invalid_credentials');
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
    }

    public function testPlainTextConnectionNeedsExplicitConfirmation(): void
    {
        $this->configure(['LDAP_URI' => 'ldap://ldap.example.org', 'LDAP_START_TLS' => '0']);
        $this->assertError($this->loginAs('alice', self::USER_PW), 503, 'ldap_unavailable');
        self::assertSame([], $this->ldap->binds);
        $this->configure(['LDAP_URI' => 'ldap://ldap.example.org', 'LDAP_START_TLS' => '0', 'LDAP_ALLOW_PLAIN' => '1']);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        // StartTLS an: ohne Bestätigung in Ordnung
        $this->configure(['LDAP_URI' => 'ldap://ldap.example.org', 'LDAP_START_TLS' => '1']);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
    }

    public function testAmbiguousUserFilterIsRejected(): void
    {
        $this->ldap->add('uid=alice2,ou=people,dc=example,dc=org', ['objectClass' => 'person', 'uid' => 'alice', 'mail' => 'a2@example.org', 'entryUUID' => '55555555-5555-4555-8555-555555555555'], self::USER_PW);
        $this->assertError($this->loginAs('alice', self::USER_PW), 401, 'invalid_credentials');
        self::assertTrue($this->logs->hasWarningThatContains('mehrere Einträge'));
    }

    public function testEmptyAndOddPasswordsNeverBind(): void
    {
        // Leeres Passwort (anonymer Bind!) wird schon von der API abgelehnt, ein Passwort mit NUL vom Adapter
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'alice', 'password' => '']), 422, 'validation_failed');
        $this->assertError($this->loginAs('alice', "x\0y-passwort"), 401, 'invalid_credentials');
        self::assertNotContains('uid=alice,ou=people,dc=example,dc=org', $this->ldap->binds);
    }

    // --- Filter und Escaping ---------------------------------------------------------------------------

    public function testUsernameIsEscapedInTheFilter(): void
    {
        foreach (['*', 'a*', '*)(uid=*', 'alice)(|(uid=*', '\\2a', "al\0ice"] as $evil) {
            $res = $this->loginAs($evil, self::USER_PW);
            self::assertContains($res->getStatusCode(), [401, 422], $evil . ': ' . $res->getBody());
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
        self::assertContains('(&(objectClass=person)(uid=\\2a))', $this->ldap->filters);
        self::assertContains('(&(objectClass=person)(uid=\\2a\\29\\28uid=\\2a))', $this->ldap->filters);
        self::assertContains('(&(objectClass=person)(uid=alice\\29\\28|\\28uid=\\2a))', $this->ldap->filters);
        self::assertContains('(&(objectClass=person)(uid=\\5c2a))', $this->ldap->filters);
        // Kein Filter mit eingeschleusten Klammern
        foreach ($this->ldap->filters as $f) {
            self::assertSame(substr_count($f, '('), substr_count($f, ')'));
            self::assertStringNotContainsString('(uid=*)', $f);
        }
    }

    public function testCustomFilterAllowsLoginByEmail(): void
    {
        $this->configure(['LDAP_USER_FILTER' => '(&(objectClass=person)(|(uid={username})(mail={username})))']);
        self::assertSame(200, $this->loginAs('alice@example.org', self::USER_PW)->getStatusCode());
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"));
    }

    // --- Gruppen → Rolle / Organisation ---------------------------------------------------------------

    private function orgId(string $name = 'Team A'): int
    {
        return (int) $this->db->value('INSERT INTO orgs (name) VALUES (?) RETURNING id', [$name]);
    }

    /** @param list<array<string, mixed>> $map */
    private function groupMap(array $map): void
    {
        $this->configure(['LDAP_GROUP_MAP' => json_encode($map, JSON_THROW_ON_ERROR)]);
    }

    public function testGroupsMapToRoleAndOrganization(): void
    {
        $org = $this->orgId();
        $this->groupMap([
            ['group' => 'betrachter-gruppe', 'role' => 'betrachter'],
            ['group' => 'cn=team-a,ou=groups,dc=example,dc=org', 'org' => $org, 'orgRole' => 'admin'],
        ]);
        $this->addGroup('betrachter-gruppe', self::ALICE);
        $this->addGroup('team-a', self::ALICE);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $u = $this->user('alice@example.org');
        self::assertSame('betrachter', $u['role_key']);
        self::assertFalse((bool) $u['is_admin']);
        self::assertSame('admin', $this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$org, $u['id']]));
        self::assertTrue((bool) $this->db->value('SELECT ldap_managed FROM org_members WHERE org_id = ? AND user_id = ?', [$org, $u['id']]));
        $ev = $this->db->one("SELECT details FROM audit_log WHERE event = 'ldap_sync' AND user_id = ?", [$u['id']]);
        self::assertNotNull($ev, 'Änderung im Protokoll');
        self::assertStringContainsString('betrachter', (string) $ev['details']);

        // Aus beiden Gruppen entfernt: Rolle zurück auf „standard“, Mitgliedschaft entfällt
        $this->addGroup('betrachter-gruppe', self::ALICE . '-x');
        $this->addGroup('team-a', self::ALICE . '-x');
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $u = $this->user('alice@example.org');
        self::assertSame('standard', $u['role_key']);
        self::assertNull($this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$org, $u['id']]));
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'ldap_sync' AND user_id = ?", [$u['id']]));
    }

    public function testStrongestOrgRoleWinsAndManualMembershipIsKept(): void
    {
        $org = $this->orgId();
        $org2 = $this->orgId('Team B');
        $this->groupMap([
            ['group' => 'lesen', 'org' => $org, 'orgRole' => 'viewer'],
            ['group' => 'leiten', 'org' => $org, 'orgRole' => 'owner'],
            ['group' => 'b', 'org' => $org2, 'orgRole' => 'viewer'],
        ]);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $id = (int) $this->user('alice@example.org')['id'];
        // Von Hand eingetragene Mitgliedschaft: die Zuordnung rührt sie nie an
        $this->db->exec("INSERT INTO org_members (org_id, user_id, role) VALUES (?, ?, 'member')", [$org2, $id]);
        $this->addGroup('lesen', self::ALICE);
        $this->addGroup('leiten', self::ALICE);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertSame('owner', $this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$org, $id]));
        self::assertSame('member', $this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$org2, $id]));
        $this->addGroup('b', self::ALICE);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertSame('member', $this->db->value('SELECT role FROM org_members WHERE org_id = ? AND user_id = ?', [$org2, $id]));
    }

    public function testInstanceAdminOnlyThroughExplicitGroupMapping(): void
    {
        // Ohne Zuordnung: nie Administrator, auch nicht über eine Gruppe namens „admins“
        $this->addGroup('admins', self::ALICE);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertFalse((bool) $this->user('alice@example.org')['is_admin']);

        $this->groupMap([['group' => 'admins', 'instanceAdmin' => true]]);
        $res = $this->loginAs('alice', self::USER_PW);
        self::assertTrue($this->json($res)['user']['isAdmin']);
        $u = $this->user('alice@example.org');
        self::assertTrue((bool) $u['is_admin']);
        self::assertTrue((bool) $u['ldap_admin']);
        self::assertSame('administrator', $u['role_key']);

        // Gruppe verlassen: Recht wird mit der Gruppe entzogen (es gibt noch einen anderen Administrator)
        $this->addGroup('admins', self::ALICE . '-x');
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $u = $this->user('alice@example.org');
        self::assertFalse((bool) $u['is_admin']);
        self::assertSame('standard', $u['role_key']);
    }

    public function testLastAdministratorKeepsTheRight(): void
    {
        $this->groupMap([['group' => 'admins', 'instanceAdmin' => true]]);
        $this->addGroup('admins', self::ALICE);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $this->db->exec('UPDATE users SET is_admin = false WHERE id = ?', [$this->adminId]);
        $this->addGroup('admins', self::ALICE . '-x');
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertTrue((bool) $this->user('alice@example.org')['is_admin'], 'der letzte aktive Administrator bleibt');
        self::assertTrue($this->logs->hasWarningThatContains('letzte aktive Administrator'));
    }

    public function testManualAdminIsNotRevokedByMapping(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $this->db->exec("UPDATE users SET is_admin = true WHERE lower(email) = 'alice@example.org'");
        $this->groupMap([['group' => 'admins', 'instanceAdmin' => true]]);
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertTrue((bool) $this->user('alice@example.org')['is_admin'], 'nicht von LDAP vergeben, also nicht von LDAP entzogen');
    }

    public function testMemberOfAttributeWhenNoGroupBase(): void
    {
        $this->configure(['LDAP_GROUP_BASE' => '', 'LDAP_GROUP_MAP' => json_encode([['group' => 'Polder-Betrachter', 'role' => 'betrachter']])]);
        $this->ldap->add('uid=dora,ou=people,dc=example,dc=org', [
            'objectClass' => 'person', 'uid' => 'dora', 'mail' => 'dora@example.org', 'cn' => 'Dora',
            'entryUUID' => '66666666-6666-4666-8666-666666666666', 'memberOf' => ['CN=Polder-Betrachter,OU=Gruppen,DC=example,DC=org'],
        ], 'Dora-Passwort-99');
        self::assertSame(200, $this->loginAs('dora', 'Dora-Passwort-99')->getStatusCode());
        self::assertSame('betrachter', $this->user('dora@example.org')['role_key']);
    }

    public function testWithoutGroupMapRolesAreLeftAlone(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $this->db->exec("UPDATE users SET role_id = (SELECT id FROM roles WHERE key = 'betrachter') WHERE lower(email) = 'alice@example.org'");
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        self::assertSame('betrachter', $this->user('alice@example.org')['role_key']);
    }

    // --- Verwaltung ------------------------------------------------------------------------------------

    public function testSettingsApiHidesBindPasswordAndValidates(): void
    {
        $res = $this->request('PATCH', '/admin/settings', ['settings' => [
            'LDAP_URI' => 'ldaps://ldap.example.org:636', 'LDAP_BIND_DN' => 'cn=svc,dc=example,dc=org', 'LDAP_BIND_PASSWORD' => self::SERVICE_PW,
            'LDAP_USER_BASE' => 'ou=people,dc=example,dc=org', 'LDAP_ENABLED' => true,
        ]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringNotContainsString(self::SERVICE_PW, (string) $res->getBody());
        $by = [];
        foreach ($this->json($res)['settings'] as $s) {
            $by[$s['key']] = $s;
        }
        self::assertTrue($by['LDAP_BIND_PASSWORD']['secret']);
        self::assertTrue($by['LDAP_BIND_PASSWORD']['isSet']);
        self::assertNull($by['LDAP_BIND_PASSWORD']['value']);
        self::assertSame('ldap', $by['LDAP_URI']['group']);
        self::assertSame('1', $by['LDAP_ENABLED']['value']);
        $get = $this->request('GET', '/admin/settings', null, [], $this->adminToken);
        self::assertStringNotContainsString(self::SERVICE_PW, (string) $get->getBody());
        $info = $this->request('GET', '/admin/ldap', null, [], $this->adminToken);
        self::assertSame(200, $info->getStatusCode());
        self::assertStringNotContainsString(self::SERVICE_PW, (string) $info->getBody());
        self::assertTrue($this->json($info)['bindPasswordSet']);
        // In der Datenbank steht es verschlüsselt, im Protokoll gar nicht
        $row = $this->db->one("SELECT value, sealed IS NOT NULL AS sealed FROM instance_settings WHERE key = 'LDAP_BIND_PASSWORD'");
        self::assertNull($row['value']);
        self::assertTrue($row['sealed']);
        foreach ($this->db->all('SELECT details::text AS d FROM audit_log') as $r) {
            self::assertStringNotContainsString(self::SERVICE_PW, (string) $r['d']);
        }
        // Gespeicherte Werte wirken auf die Anmeldung (Kernel legt sie über polder.env)
        Kernel::applySettings($this->c);
        // (Auto-Anlage ist dort nicht eingeschaltet: Anmeldung am Verzeichnis gelingt mit dem entschlüsselten Bind-Passwort, Konto fehlt)
        $this->assertError($this->loginAs('alice', self::USER_PW), 403, 'ldap_no_account');
    }

    public function testSettingsValidation(): void
    {
        $bad = [
            'LDAP_URI' => 'http://ldap.example.org',
            'LDAP_USER_FILTER' => '(uid=alice)',
            'LDAP_GROUP_FILTER' => '(member={dn}',
            'LDAP_ATTR_LOGIN' => 'uid)(x',
            'LDAP_CA_CERT' => 'kein zertifikat',
            'LDAP_BIND_DN' => 'ohne gleichheitszeichen',
            'LDAP_GROUP_MAP' => '[{"group":"x"}]',
        ];
        foreach ($bad as $k => $v) {
            $res = $this->request('PATCH', '/admin/settings', ['settings' => [$k => $v]], [], $this->adminToken);
            $this->assertError($res, 422, 'validation_failed');
            self::assertArrayHasKey($k, $this->json($res)['error']['fields'] ?? $this->json($res)['fields'] ?? [], $k . ': ' . $res->getBody());
        }
        // Rolle bzw. Organisation der Zuordnung müssen existieren
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['LDAP_GROUP_MAP' => [['group' => 'x', 'role' => 'gibt-es-nicht']]]], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['LDAP_GROUP_MAP' => [['group' => 'x', 'org' => 999, 'orgRole' => 'member']]]], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
        // Gültig: Liste wird als JSON gespeichert
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['LDAP_GROUP_MAP' => [['group' => 'Admins', 'role' => 'betrachter'], ['group' => 'cn=x,dc=y', 'instanceAdmin' => true]]]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testEnablingWithPlainTextNeedsConfirmation(): void
    {
        $res = $this->request('PATCH', '/admin/settings', ['settings' => [
            'LDAP_ENABLED' => true, 'LDAP_URI' => 'ldap://ldap.example.org', 'LDAP_START_TLS' => false, 'LDAP_USER_BASE' => 'ou=people,dc=example,dc=org',
        ]], [], $this->adminToken);
        $this->assertError($res, 422, 'validation_failed');
        self::assertStringContainsString('unverschlüsselt', (string) $res->getBody());
        $res = $this->request('PATCH', '/admin/settings', ['settings' => [
            'LDAP_ENABLED' => true, 'LDAP_URI' => 'ldap://ldap.example.org', 'LDAP_START_TLS' => false, 'LDAP_ALLOW_PLAIN' => true, 'LDAP_USER_BASE' => 'ou=people,dc=example,dc=org',
        ]], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function testLdapAdminEndpointsNeedSettingsPermission(): void
    {
        $user = $this->login($this->createUser('active', 'user@example.org'));
        $this->assertError($this->request('GET', '/admin/ldap', null, [], $user), 404, 'not_found');
        $this->assertError($this->request('POST', '/admin/ldap/test', ['username' => 'alice'], [], $user), 404, 'not_found');
        $this->assertError($this->request('POST', '/admin/ldap/test', ['username' => 'alice']), 401, 'unauthorized');
    }

    public function testConnectionTestSuccessAndFailureNeverEchoPasswords(): void
    {
        $this->addGroup('team-a', self::ALICE);
        $res = $this->request('POST', '/admin/ldap/test', ['username' => 'alice', 'password' => self::USER_PW], [], $this->adminToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertTrue($d['ok'], (string) $res->getBody());
        self::assertSame(['connect', 'bind', 'search', 'attributes', 'groups', 'user_bind'], array_column($d['steps'], 'step'));
        self::assertSame('alice@example.org', $d['user']['email']);
        self::assertSame('team-a', $d['user']['groups'][0]['name']);
        self::assertStringNotContainsString(self::USER_PW, (string) $res->getBody());
        self::assertStringNotContainsString(self::SERVICE_PW, (string) $res->getBody());
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM users WHERE auth_source = 'ldap'"), 'Test legt kein Konto an');

        // Falsches Passwort des Testnutzers
        $d = $this->json($this->request('POST', '/admin/ldap/test', ['username' => 'alice', 'password' => 'falsch-falsch-1'], [], $this->adminToken));
        self::assertFalse($d['ok']);
        self::assertFalse(end($d['steps'])['ok']);
        // Unbekannter Nutzer
        $d = $this->json($this->request('POST', '/admin/ldap/test', ['username' => 'nobody'], [], $this->adminToken));
        self::assertFalse($d['ok']);
        self::assertSame('search', end($d['steps'])['step']);
        // Falsches Bind-Passwort
        $this->configure(['LDAP_BIND_PASSWORD' => 'ganz-falsch']);
        $res = $this->request('POST', '/admin/ldap/test', ['username' => 'alice'], [], $this->adminToken);
        $d = $this->json($res);
        self::assertFalse($d['ok']);
        self::assertSame('bind', end($d['steps'])['step']);
        self::assertStringNotContainsString('ganz-falsch', (string) $res->getBody());
        // Server weg
        $this->ldap->down = true;
        $d = $this->json($this->request('POST', '/admin/ldap/test', ['username' => 'alice'], [], $this->adminToken));
        self::assertSame('connect', end($d['steps'])['step']);
        self::assertFalse($d['ok']);

        // Weder Passwort noch Bind-Passwort in Protokoll und Audit
        $audit = json_encode($this->db->all('SELECT event, details::text AS d FROM audit_log'), JSON_THROW_ON_ERROR);
        $logs = json_encode(array_map(static fn ($r): string => $r['message'] . json_encode($r['context']), $this->logs->getRecords()), JSON_THROW_ON_ERROR);
        foreach ([self::USER_PW, self::SERVICE_PW, 'ganz-falsch', 'falsch-falsch-1'] as $secret) {
            self::assertStringNotContainsString($secret, $audit);
            self::assertStringNotContainsString($secret, $logs);
        }
    }

    public function testConnectionTestShowsMappingResult(): void
    {
        $this->groupMap([['group' => 'team-a', 'role' => 'betrachter', 'instanceAdmin' => true]]);
        $this->addGroup('team-a', self::ALICE);
        $d = $this->json($this->request('POST', '/admin/ldap/test', ['username' => 'alice'], [], $this->adminToken));
        self::assertTrue($d['ok']);
        self::assertSame('betrachter', $d['mapping']['role']);
        self::assertTrue($d['mapping']['instanceAdmin']);
    }

    public function testNoSecretsInLogsDuringLoginsAndFailures(): void
    {
        $this->loginAs('alice', self::USER_PW);
        $this->loginAs('alice', 'falsch-falsch-1');
        $this->ldap->down = true;
        $this->loginAs('alice', self::USER_PW);
        $logs = json_encode(array_map(static fn ($r): string => $r['message'] . json_encode($r['context']), $this->logs->getRecords()), JSON_THROW_ON_ERROR);
        $audit = json_encode($this->db->all('SELECT event, details::text AS d, ip FROM audit_log'), JSON_THROW_ON_ERROR);
        foreach ([self::USER_PW, self::SERVICE_PW, 'falsch-falsch-1'] as $secret) {
            self::assertStringNotContainsString($secret, $logs);
            self::assertStringNotContainsString($secret, $audit);
        }
    }

    public function testUserListShowsSource(): void
    {
        self::assertSame(200, $this->loginAs('alice', self::USER_PW)->getStatusCode());
        $users = $this->json($this->request('GET', '/admin/users', null, [], $this->adminToken))['users'];
        $by = array_column($users, null, 'email');
        self::assertSame('ldap', $by['alice@example.org']['source']);
        self::assertTrue($by['alice@example.org']['login']['ldap']);
        self::assertFalse($by['alice@example.org']['login']['password']);
        self::assertTrue($by['alice@example.org']['ldapLinked']);
        self::assertSame('local', $by['admin@example.org']['source']);
        self::assertFalse($by['admin@example.org']['login']['ldap']);
    }

    public function testPreparedAccountValidation(): void
    {
        $r = fn (array $b) => $this->request('POST', '/admin/users', ['source' => 'ldap'] + $b, [], $this->adminToken);
        $this->assertError($r(['email' => 'kaputt', 'ldapLogin' => 'x']), 422, 'validation_failed');
        $this->assertError($r(['email' => 'x@example.org', 'ldapLogin' => '']), 422, 'validation_failed');
        $this->assertError($r(['email' => 'admin@example.org', 'ldapLogin' => 'x']), 409, 'email_taken');
        self::assertSame(201, $r(['email' => 'x@example.org', 'ldapLogin' => 'xx'])->getStatusCode());
        $this->assertError($r(['email' => 'y@example.org', 'ldapLogin' => 'XX']), 409, 'ldap_login_taken');
        $this->assertError($r(['email' => 'z@example.org', 'ldapLogin' => 'zz', 'isAdmin' => true]), 422, 'validation_failed');
    }

    public function testAuthConfigAnnouncesLdap(): void
    {
        self::assertTrue($this->json($this->request('GET', '/auth/config'))['login']['ldap']);
        $this->configure(['LDAP_ENABLED' => '0']);
        self::assertFalse($this->json($this->request('GET', '/auth/config'))['login']['ldap']);
    }
}
