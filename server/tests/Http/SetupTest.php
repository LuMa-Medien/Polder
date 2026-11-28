<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Setup\SetupService;

/** Einrichtung (GET /setup, POST /setup/verify, POST /setup), Anmeldewege (GET /auth/config), Passwort-Anmeldung. */
final class SetupTest extends HttpTestCase
{
    private ?string $keyValue = null;

    /** Einrichtungs-Key (beim ersten Zugriff erzeugt – erst nach useConfig(), damit die Dienste die Testkonfiguration sehen). */
    private function key(): string
    {
        return $this->keyValue ??= $this->setupService()->newKey();
    }

    private function setupService(): SetupService
    {
        return $this->c->get(SetupService::class);
    }

    /** @param array<string, string> $extra */
    private function useConfig(array $extra): void
    {
        $this->c->set(Config::class, Config::fromArray($extra + POLDER_TEST_ENV));
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function setupBody(array $override = []): array
    {
        return $override + [
            'setupKey' => array_key_exists('setupKey', $override) ? null : $this->key(),
            'name' => 'Ada Admin',
            'email' => 'Ada@Example.org',
            'password' => 'sehr-geheimes-passwort',
            'instanceName' => 'Familienarchiv',
            'deviceName' => 'Browser (Firefox, Linux)',
        ];
    }

    public function testNewInstanceSetupCreatesAdminOnceAndThenDisappears(): void
    {
        $this->key();
        $status = $this->request('GET', '/setup');
        self::assertSame(200, $status->getStatusCode(), (string) $status->getBody());
        self::assertSame(['required' => true, 'keyConfigured' => true, 'passwordMinLength' => 10], $this->json($status));
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertTrue($cfg['setupRequired']);
        self::assertSame('Polder', $cfg['instanceName']);

        $v = $this->request('POST', '/setup/verify', ['setupKey' => $this->key()]);
        self::assertSame(200, $v->getStatusCode(), (string) $v->getBody());
        self::assertSame('new', $this->json($v)['mode']);
        self::assertSame([], $this->json($v)['admins']);
        self::assertSame('https://polder.example.org', $this->json($v)['settings']['publicUrl']);

        $res = $this->request('POST', '/setup', $this->setupBody(['registrationMode' => 'closed']));
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $data = $this->json($res);
        self::assertMatchesRegularExpression('/^lmc_[A-Za-z0-9_-]{43}$/', $data['token']);
        self::assertTrue($data['user']['isAdmin']);
        self::assertSame('active', $data['user']['status']);
        self::assertSame('Ada Admin', $data['user']['displayName']);

        $user = $this->db->one('SELECT * FROM users');
        self::assertNotNull($user);
        self::assertNull($user['google_sub']);
        self::assertTrue(password_verify('sehr-geheimes-passwort', (string) $user['password_hash']));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'setup_completed'"));
        self::assertSame(200, $this->request('GET', '/me', null, [], $data['token'])->getStatusCode());

        // danach: Status 404, zweiter Versuch 409, Key ungültig, Grundeinstellungen gespeichert
        $this->assertError($this->request('GET', '/setup'), 404, 'not_found');
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['email' => 'zweiter@example.org'])), 409, 'setup_completed');
        $this->assertError($this->request('POST', '/setup/verify', ['setupKey' => $this->key()]), 409, 'setup_completed');
        self::assertNull($this->db->value("SELECT 1 FROM instance_settings WHERE key = 'setup_key_hash'"));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM users'));
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertFalse($cfg['setupRequired']);
        self::assertSame('Familienarchiv', $cfg['instanceName']);
        self::assertSame('closed', $this->db->value("SELECT value FROM instance_settings WHERE key = 'REGISTRATION_MODE'"));
        // kein neuer Key mehr
        $this->expectException(\RuntimeException::class);
        $this->setupService()->newKey();
    }

    public function testSetupKeyFormatAndTolerantInput(): void
    {
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{5}(-[0-9A-HJKMNP-TV-Z]{5}){4}$/', $this->key());
        // nur der Hash steht in der DB
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM instance_settings WHERE value LIKE ?', ['%' . substr($this->key(), 0, 5) . '%']));
        $typed = strtolower(str_replace('-', ' ', $this->key()));
        self::assertSame(201, $this->request('POST', '/setup', $this->setupBody(['setupKey' => $typed]))->getStatusCode());
    }

    public function testSetupRequiresValidKeyAndIsRateLimited(): void
    {
        $this->key();
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['setupKey' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE'])), 403, 'setup_key_invalid');
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['setupKey' => null])), 422, 'validation_failed');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM users'));
        for ($i = 1; $i < 10; $i++) {
            $this->assertError($this->request('POST', '/setup/verify', ['setupKey' => 'falsch-' . $i]), 403, 'setup_key_invalid');
        }
        // 10 Fehlversuche je IP: auch der richtige Key wartet
        $this->assertError($this->request('POST', '/setup/verify', ['setupKey' => $this->key()]), 429, 'rate_limited');
        $this->assertError($this->request('POST', '/setup', $this->setupBody()), 429, 'rate_limited');
        $this->db->exec("UPDATE audit_log SET created_at = now() - interval '20 minutes'");
        self::assertSame(201, $this->request('POST', '/setup', $this->setupBody())->getStatusCode());
    }

    public function testSetupWithoutKeyAndKeyReplacement(): void
    {
        $this->db->exec('DELETE FROM instance_settings');
        self::assertFalse($this->json($this->request('GET', '/setup'))['keyConfigured']);
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['setupKey' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE'])), 403, 'setup_key_missing');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM users'));
        $old = $this->setupService()->newKey();
        $new = $this->setupService()->newKey();
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['setupKey' => $old])), 403, 'setup_key_invalid');
        self::assertSame(201, $this->request('POST', '/setup', $this->setupBody(['setupKey' => $new]))->getStatusCode());
    }

    public function testSetupValidatesInput(): void
    {
        $res = $this->request('POST', '/setup', $this->setupBody(['password' => 'kurz', 'email' => 'keine-adresse', 'name' => ' ', 'publicUrl' => 'http://x']));
        $this->assertError($res, 422, 'validation_failed');
        $fields = $this->json($res)['error']['fields'] ?? [];
        foreach (['password', 'email', 'name', 'publicUrl'] as $f) {
            self::assertArrayHasKey($f, $fields);
        }
    }

    public function testRunningInstanceWithAdminShowsNoWizardWithoutKey(): void
    {
        $this->db->exec('DELETE FROM instance_settings');
        $this->createUser('active', 'alt@example.org', true);
        $this->assertError($this->request('GET', '/setup'), 404, 'not_found');
        $this->assertError($this->request('POST', '/setup', $this->setupBody(['setupKey' => 'AAAAA-BBBBB-CCCCC-DDDDD-EEEEE'])), 409, 'setup_completed');
        self::assertFalse($this->json($this->request('GET', '/auth/config'))['setupRequired']);
        // erst ein auf dem Server erzeugter Key öffnet die Übernahme-Einrichtung
        $this->key();
        self::assertSame(200, $this->request('GET', '/setup')->getStatusCode());
    }

    public function testAdoptionWithGoogleOnlyAdminSetsPassword(): void
    {
        // Übernommene Datenbank: Administrator nur mit Google, dazu ein normales Konto
        $admin = $this->createUser('active', 'alt@example.org', true);
        $this->createUser('active', 'nutzer@example.org');
        $this->key();
        self::assertSame(200, $this->request('GET', '/setup')->getStatusCode());

        $v = $this->json($this->request('POST', '/setup/verify', ['setupKey' => $this->key()]));
        self::assertSame('adopt', $v['mode']);
        self::assertCount(1, $v['admins']);
        self::assertSame($admin, $v['admins'][0]['id']);
        self::assertSame('alt@example.org', $v['admins'][0]['email']);
        self::assertFalse($v['admins'][0]['hasPassword']);

        // Nur ein vorhandener Administrator ist wählbar, kein neues Konto
        $this->assertError($this->request('POST', '/setup', ['setupKey' => $this->key(), 'password' => 'sehr-geheimes-passwort']), 422, 'validation_failed');
        $other = (int) $this->db->value("SELECT id FROM users WHERE email = 'nutzer@example.org'");
        $this->assertError($this->request('POST', '/setup', ['setupKey' => $this->key(), 'adminId' => $other, 'password' => 'sehr-geheimes-passwort']), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/setup', ['setupKey' => $this->key(), 'adminId' => $admin, 'password' => 'kurz']), 422, 'validation_failed');

        $res = $this->request('POST', '/setup', ['setupKey' => $this->key(), 'adminId' => $admin, 'password' => 'neues-admin-passwort', 'instanceName' => 'Übernommen']);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($admin, $this->json($res)['user']['id']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM users'));
        self::assertNotNull($this->db->value('SELECT google_sub FROM users WHERE id = ?', [$admin]));
        // danach Anmeldung mit dem neuen Passwort, Einrichtung abgeschlossen
        self::assertSame(200, $this->request('POST', '/auth/password', ['email' => 'alt@example.org', 'password' => 'neues-admin-passwort'])->getStatusCode());
        $this->assertError($this->request('GET', '/setup'), 404, 'not_found');
        self::assertSame('Übernommen', $this->json($this->request('GET', '/auth/config'))['instanceName']);
    }

    public function testAdoptionWithPasswordAdminRequiresHisPassword(): void
    {
        $admin = $this->createUser('active', 'alt@example.org', true);
        $this->db->exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash('bisheriges-passwort', PASSWORD_DEFAULT), $admin]);
        $this->key();
        $this->assertError($this->request('POST', '/setup', ['setupKey' => $this->key(), 'adminId' => $admin, 'password' => 'falsches-passwort']), 401, 'invalid_credentials');
        self::assertSame(200, $this->request('GET', '/setup')->getStatusCode(), 'Einrichtung bleibt offen');
        self::assertSame(201, $this->request('POST', '/setup', ['setupKey' => $this->key(), 'adminId' => $admin, 'password' => 'bisheriges-passwort'])->getStatusCode());
        self::assertTrue(password_verify('bisheriges-passwort', (string) $this->db->value('SELECT password_hash FROM users WHERE id = ?', [$admin])));
    }

    public function testAuthConfigListsOnlyConfiguredMethods(): void
    {
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertTrue($cfg['login']['password']);
        self::assertSame('approval', $cfg['login']['registration']);
        self::assertSame(['webClientId' => 'test-web-client.apps.googleusercontent.com'], $cfg['login']['google']);
        self::assertNull($cfg['push']['fcm']);
        self::assertStringNotContainsString('setup_key', (string) json_encode($cfg));
    }

    public function testAuthConfigWithFcmAndWithoutGoogle(): void
    {
        $this->useConfig(['GOOGLE_WEB_CLIENT_ID' => '', 'FCM_PROJECT_ID' => 'p-1', 'FCM_ANDROID_APP_ID' => '1:2:android:3',
            'FCM_ANDROID_API_KEY' => 'k', 'FCM_SENDER_ID' => '2']);
        $cfg = $this->json($this->request('GET', '/auth/config'));
        self::assertNull($cfg['login']['google']);
        self::assertSame(['projectId' => 'p-1', 'applicationId' => '1:2:android:3', 'apiKey' => 'k', 'senderId' => '2'], $cfg['push']['fcm']);
    }

    public function testPasswordLogin(): void
    {
        $this->request('POST', '/setup', $this->setupBody());

        $res = $this->request('POST', '/auth/password', ['email' => ' ada@example.ORG ', 'password' => 'sehr-geheimes-passwort', 'deviceName' => 'Pixel']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('ada@example.org', strtolower($this->json($res)['user']['email']));

        $this->assertError($this->request('POST', '/auth/password', ['email' => 'ada@example.org', 'password' => 'falsch-falsch']), 401, 'invalid_credentials');
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'niemand@example.org', 'password' => 'falsch-falsch']), 401, 'invalid_credentials');
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'ada@example.org']), 422, 'validation_failed');

        $this->db->exec("UPDATE users SET status = 'blocked'");
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'ada@example.org', 'password' => 'sehr-geheimes-passwort']), 403, 'account_blocked');
    }

    public function testPasswordLoginIsThrottled(): void
    {
        $this->request('POST', '/setup', $this->setupBody());
        for ($i = 0; $i < 10; $i++) {
            $this->assertError($this->request('POST', '/auth/password', ['email' => 'ada@example.org', 'password' => 'falsch-' . $i . '-xxxx']), 401, 'invalid_credentials');
        }
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'ada@example.org', 'password' => 'sehr-geheimes-passwort']), 429, 'rate_limited');
        $this->db->exec("UPDATE audit_log SET created_at = now() - interval '20 minutes' WHERE event = 'password_login_failed'");
        self::assertSame(200, $this->request('POST', '/auth/password', ['email' => 'ada@example.org', 'password' => 'sehr-geheimes-passwort'])->getStatusCode());
    }

    public function testSelfRegistrationNeedsApprovalByDefault(): void
    {
        $body = ['email' => 'neu@example.org', 'password' => 'mein-passwort-123', 'displayName' => 'Neu'];
        $this->assertError($this->request('POST', '/auth/register', $body), 403, 'account_pending');
        self::assertSame('pending', $this->db->value("SELECT status FROM users WHERE email = 'neu@example.org'"));
        self::assertSame(['New account waiting'], $this->notifier->titles());
        $this->assertError($this->request('POST', '/auth/register', $body), 409, 'email_taken');
        $this->assertError($this->request('POST', '/auth/password', ['email' => 'neu@example.org', 'password' => 'mein-passwort-123']), 403, 'account_pending');
    }

    public function testSelfRegistrationOpen(): void
    {
        $this->useConfig(['REGISTRATION_MODE' => 'open']);
        $res = $this->request('POST', '/auth/register', ['email' => 'offen@example.org', 'password' => 'mein-passwort-123']);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('active', $this->json($res)['user']['status']);
    }

    public function testSelfRegistrationClosed(): void
    {
        $this->useConfig(['REGISTRATION_MODE' => 'closed']);
        $this->assertError($this->request('POST', '/auth/register', ['email' => 'zu@example.org', 'password' => 'mein-passwort-123']), 403, 'registration_closed');
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM users'));
    }
}
