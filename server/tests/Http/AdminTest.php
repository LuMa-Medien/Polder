<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\App\Kernel;
use Polder\Config\Config;
use Polder\Setup\InstanceSettings;

/** Verwaltung: Einstellungen (GET/PATCH /admin/settings) und Konten (/admin/users). */
final class AdminTest extends HttpTestCase
{
    private int $admin;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('active', 'admin@example.org', true);
        $this->token = $this->login($this->admin);
    }

    /** @return array<string, array<string, mixed>> */
    private function settingsByKey(array $data): array
    {
        $out = [];
        foreach ($data['settings'] as $s) {
            $out[$s['key']] = $s;
        }
        return $out;
    }

    public function testNonAdminsSeeNothing(): void
    {
        $user = $this->login($this->createUser('active', 'user@example.org'));
        foreach ([['GET', '/admin/settings', null], ['PATCH', '/admin/settings', ['settings' => ['MAIL_FROM' => 'x@example.org']]],
            ['GET', '/admin/users', null], ['POST', '/admin/users', ['email' => 'n@example.org', 'password' => 'xxxxxxxxxxxx']],
            ['PATCH', '/admin/users/' . $this->admin, ['status' => 'blocked']]] as [$m, $p, $b]) {
            $this->assertError($this->request($m, $p, $b, [], $user), 404, 'not_found');
        }
        $this->assertError($this->request('GET', '/admin/settings'), 401, 'unauthorized');
    }

    public function testSettingsListUpdateAndSecretsStayHidden(): void
    {
        $res = $this->request('GET', '/admin/settings', null, [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $s = $this->settingsByKey($this->json($res));
        self::assertSame('https://polder.example.org', $s['PUBLIC_URL']['value']);
        self::assertSame('env', $s['PUBLIC_URL']['source']);
        self::assertSame('30', $s['TRASH_RETENTION_DAYS']['value']);
        self::assertTrue($s['SMTP_DSN']['secret']);
        self::assertFalse($s['SMTP_DSN']['isSet']);

        $dsn = 'smtp://user:geheim-123@smtp.example.org:587';
        $res = $this->request('PATCH', '/admin/settings', ['settings' => [
            'SMTP_DSN' => $dsn, 'MAIL_FROM' => 'polder@example.org', 'TRASH_RETENTION_DAYS' => 14, 'REGISTRATION_MODE' => 'closed',
            'CLIENT_BUILD_WINDOWS' => true, 'instance_name' => 'Archiv',
        ]], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $body = (string) $res->getBody();
        self::assertStringNotContainsString('geheim-123', $body, 'Geheimnisse nie zurückgeben');
        $s = $this->settingsByKey($this->json($res));
        self::assertTrue($s['SMTP_DSN']['isSet']);
        self::assertNull($s['SMTP_DSN']['value']);
        self::assertSame('admin', $s['MAIL_FROM']['source']);
        self::assertSame('14', $s['TRASH_RETENTION_DAYS']['value']);
        self::assertSame('1', $s['CLIENT_BUILD_WINDOWS']['value']);

        // in der DB nur verschlüsselt; Protokoll ohne Geheimnis
        self::assertNull($this->db->value("SELECT value FROM instance_settings WHERE key = 'SMTP_DSN'"));
        self::assertStringNotContainsString('geheim-123', (string) $this->db->value("SELECT sealed FROM instance_settings WHERE key = 'SMTP_DSN'"));
        $audit = (string) $this->db->value("SELECT details::text FROM audit_log WHERE event = 'settings_changed'");
        self::assertStringNotContainsString('geheim-123', $audit);
        self::assertStringContainsString('SMTP_DSN', $audit);
        self::assertStringContainsString('polder@example.org', $audit);
        self::assertSame($this->admin, (int) $this->db->value("SELECT user_id FROM audit_log WHERE event = 'settings_changed'"));

        // Werte der Verwaltung überlagern polder.env (Kernel::applySettings), Geheimnisse entschlüsselt
        $c = Kernel::container(Config::fromArray(POLDER_TEST_ENV));
        Kernel::applySettings($c);
        $cfg = $c->get(Config::class);
        self::assertSame($dsn, $cfg->get('SMTP_DSN'));
        self::assertSame('14', $cfg->get('TRASH_RETENTION_DAYS'));
        self::assertSame('closed', $cfg->get('REGISTRATION_MODE'));
        self::assertSame('Archiv', $c->get(InstanceSettings::class)->instanceName());

        // null entfernt den Wert der Verwaltung: wieder polder.env/Standard
        $res = $this->request('PATCH', '/admin/settings', ['settings' => ['TRASH_RETENTION_DAYS' => null, 'SMTP_DSN' => null]], [], $this->token);
        $s = $this->settingsByKey($this->json($res));
        self::assertSame('30', $s['TRASH_RETENTION_DAYS']['value']);
        self::assertFalse($s['SMTP_DSN']['isSet']);
    }

    public function testSettingsValidation(): void
    {
        $res = $this->request('PATCH', '/admin/settings', ['settings' => [
            'PUBLIC_URL' => 'http://unsicher.example.org', 'MAIL_FROM' => 'keine', 'TRASH_RETENTION_DAYS' => 0,
            'REGISTRATION_MODE' => 'alle', 'DB_DSN' => 'pgsql:host=evil', 'FCM_SERVICE_ACCOUNT_JSON' => '{"x":1}',
        ]], [], $this->token);
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'];
        foreach (['PUBLIC_URL', 'MAIL_FROM', 'TRASH_RETENTION_DAYS', 'REGISTRATION_MODE', 'DB_DSN', 'FCM_SERVICE_ACCOUNT_JSON'] as $k) {
            self::assertArrayHasKey($k, $fields);
        }
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM instance_settings'));
        $this->assertError($this->request('PATCH', '/admin/settings', ['settings' => ['a', 'b']], [], $this->token), 400, 'bad_request');
    }

    public function testUsersListActivateBlockAndCreate(): void
    {
        $pending = (int) $this->db->value("INSERT INTO users (google_sub, email, status) VALUES ('sub-p', 'wartet@example.org', 'pending') RETURNING id");
        $res = $this->request('GET', '/admin/users', null, [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $users = $this->json($res)['users'];
        self::assertSame('wartet@example.org', $users[0]['email'], 'Wartende zuerst');
        self::assertSame(['google' => true, 'password' => false, 'ldap' => false], $users[0]['login']);
        self::assertCount(1, $this->json($this->request('GET', '/admin/users?status=pending', null, [], $this->token))['users']);

        // freischalten
        $res = $this->request('PATCH', "/admin/users/$pending", ['status' => 'active'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('active', $this->json($res)['status']);
        self::assertNotNull($this->db->value('SELECT activated_at FROM users WHERE id = ?', [$pending]));

        // sperren beendet die Sitzungen
        $t = $this->login($pending);
        $this->request('PATCH', "/admin/users/$pending", ['status' => 'blocked'], [], $this->token);
        $this->assertError($this->request('GET', '/me', null, [], $t), 401, 'unauthorized');
        $this->request('PATCH', "/admin/users/$pending", ['status' => 'active', 'isAdmin' => true, 'displayName' => 'Petra'], [], $this->token);
        self::assertTrue((bool) $this->db->value('SELECT is_admin FROM users WHERE id = ?', [$pending]));

        // anlegen mit Passwort, danach Anmeldung möglich
        $res = $this->request('POST', '/admin/users', ['email' => 'neu@example.org', 'displayName' => 'Neu', 'password' => 'start-passwort-1'], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['google' => false, 'password' => true, 'ldap' => false], $this->json($res)['login']);
        self::assertSame(200, $this->request('POST', '/auth/password', ['email' => 'neu@example.org', 'password' => 'start-passwort-1'])->getStatusCode());
        $this->assertError($this->request('POST', '/admin/users', ['email' => 'neu@example.org', 'password' => 'start-passwort-1'], [], $this->token), 409, 'email_taken');
        $this->assertError($this->request('POST', '/admin/users', ['email' => 'x@example.org', 'password' => 'kurz'], [], $this->token), 422, 'validation_failed');

        // Passwort zurücksetzen beendet dessen Sitzungen
        $newId = (int) $this->json($res)['id'];
        $t2 = $this->login($newId);
        self::assertSame(204, $this->request('POST', "/admin/users/$newId/password", ['password' => 'anderes-passwort'], [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', '/me', null, [], $t2), 401, 'unauthorized');

        self::assertGreaterThanOrEqual(4, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event IN ('account_changed', 'account_created_by_admin', 'password_set') AND user_id = ?", [$this->admin]));
        self::assertStringNotContainsString('start-passwort', (string) $this->db->value("SELECT string_agg(details::text, ' ') FROM audit_log"));
    }

    public function testAdminCannotLockHimselfOutOrRemoveLastAdmin(): void
    {
        $this->assertError($this->request('PATCH', "/admin/users/{$this->admin}", ['status' => 'blocked'], [], $this->token), 409, 'self_change_forbidden');
        $this->assertError($this->request('PATCH', "/admin/users/{$this->admin}", ['isAdmin' => false], [], $this->token), 409, 'self_change_forbidden');
        // zweiter Admin, der den ersten herabstufen will: geht, solange einer bleibt
        $second = $this->createUser('active', 'zwei@example.org', true);
        $t2 = $this->login($second);
        self::assertSame(200, $this->request('PATCH', "/admin/users/{$this->admin}", ['isAdmin' => false], [], $t2)->getStatusCode());
        $this->assertError($this->request('PATCH', '/admin/users/999999', ['status' => 'active'], [], $t2), 404, 'not_found');
    }

    public function testClientsListOnlyValidEntries(): void
    {
        $dir = POLDER_TEST_TMP . '/clients';
        @mkdir($dir, 0777, true);
        $sha = str_repeat('ab', 32);
        file_put_contents($dir . '/manifest.json', json_encode(['files' => [
            ['platform' => 'windows', 'kind' => 'desktop', 'file' => 'Polder-Setup.exe', 'sha256' => $sha, 'size' => 123, 'version' => '0.1.0', 'builtAt' => '2026-11-01T00:00:00Z'],
            ['platform' => 'windows', 'file' => '../../etc/passwd', 'sha256' => $sha],
            ['platform' => 'beos', 'file' => 'x', 'sha256' => $sha],
            ['platform' => 'linux', 'file' => 'polder-agent-linux-amd64', 'sha256' => 'kurz'],
        ], 'notices' => ['file' => 'THIRD_PARTY_NOTICES.txt', 'sha256' => $sha]]));
        $this->c->set(Config::class, Config::fromArray(['CLIENTS_DIR' => $dir] + POLDER_TEST_ENV));
        $user = $this->login($this->createUser('active', 'user@example.org'));
        $res = $this->request('GET', '/clients', null, [], $user);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $files = $this->json($res)['files'];
        self::assertCount(1, $files);
        self::assertSame('Polder-Setup.exe', $files[0]['file']);
        self::assertSame(123, $files[0]['size']);
        self::assertSame(['file' => 'THIRD_PARTY_NOTICES.txt', 'sha256' => $sha], $this->json($res)['notices']);
        // ungültige Angabe → null
        file_put_contents($dir . '/manifest.json', json_encode(['files' => [], 'notices' => ['file' => '../x', 'sha256' => $sha]]));
        self::assertNull($this->json($this->request('GET', '/clients', null, [], $user))['notices']);
        $this->assertError($this->request('GET', '/clients'), 401, 'unauthorized');
    }
}
