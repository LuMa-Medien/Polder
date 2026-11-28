<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Auth\GoogleIdentity;
use Polder\Auth\GoogleTokenVerifier;
use Polder\Tests\Support\FakeGoogleVerifier;

final class AuthTest extends HttpTestCase
{
    private FakeGoogleVerifier $google;

    protected function setUp(): void
    {
        parent::setUp();
        $this->google = new FakeGoogleVerifier();
        $this->google->add('tok-new', new GoogleIdentity('sub-1', 'neu@example.org', 'Neu', null));
        $this->c->set(GoogleTokenVerifier::class, $this->google);
    }

    public function testUnknownAccountBecomesPendingAndNotifiesAdmins(): void
    {
        $res = $this->request('POST', '/auth/google', ['idToken' => 'tok-new', 'deviceName' => 'Pixel']);
        $this->assertError($res, 403, 'account_pending');
        $user = $this->db->one('SELECT * FROM users WHERE google_sub = ?', ['sub-1']);
        self::assertNotNull($user);
        self::assertSame('pending', $user['status']);
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'account_created'"));
        self::assertSame(['New account waiting'], $this->notifier->titles());
        self::assertStringNotContainsString('neu@example.org', $this->notifier->sent[0]['body']);
        self::assertSame('account-pending:' . $user['id'], $this->notifier->sent[0]['dedupe']);

        // erneuter Versuch: weiterhin pending, kein zweites Konto
        $this->assertError($this->request('POST', '/auth/google', ['idToken' => 'tok-new']), 403, 'account_pending');
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM users'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM sessions'));
    }

    public function testLanguageChoiceAccountBeforeAcceptLanguageBeforeInstanceDefault(): void
    {
        $uid = $this->createUser('active', 'sprache@example.org');
        $token = $this->login($uid);

        // ohne alles: Englisch; Accept-Language wirkt auf Fehlermeldungen, der Code bleibt gleich
        $res = $this->request('GET', '/gibt-es-nicht');
        self::assertSame('Not found', $this->json($res)['error']['message']);
        $res = $this->request('GET', '/gibt-es-nicht', null, ['Accept-Language' => 'fr;q=0.9, de-AT;q=0.8']);
        self::assertSame('not_found', $this->json($res)['error']['code']);
        self::assertSame('Nicht gefunden', $this->json($res)['error']['message']);

        // /auth/config nennt den Standard der Instanz; /me das Konto (null = Standard)
        self::assertSame('en', $this->json($this->request('GET', '/auth/config'))['locale']);
        $me = $this->json($this->request('GET', '/me', null, [], $token));
        self::assertNull($me['locale']);
        self::assertSame('en', $me['effectiveLocale']);

        // Konto-Sprache hat Vorrang vor Accept-Language
        $res = $this->request('PATCH', '/me', ['locale' => 'de'], ['Accept-Language' => 'en'], $token);
        self::assertSame('de', $this->json($res)['locale']);
        self::assertSame('de', $this->db->value('SELECT locale FROM users WHERE id = ?', [$uid]));
        $res = $this->request('GET', '/files/nodes/00000000-0000-0000-0000-000000000000', null, ['Accept-Language' => 'en'], $token);
        self::assertStringNotContainsString('Not found', (string) $res->getBody());

        // ungültige Sprache, Zurücksetzen
        $this->assertError($this->request('PATCH', '/me', ['locale' => 'fr'], [], $token), 422, 'validation_failed');
        $res = $this->request('PATCH', '/me', ['locale' => null], [], $token);
        self::assertNull($this->json($res)['locale']);

        // Standard der Instanz über die Einstellung DEFAULT_LOCALE
        $this->db->exec("INSERT INTO instance_settings (key, value) VALUES ('DEFAULT_LOCALE', 'de')");
        \Polder\App\Kernel::applySettings($this->c);
        self::assertSame('de', $this->json($this->request('GET', '/auth/config'))['locale']);
        self::assertSame('Nicht gefunden', $this->json($this->request('GET', '/gibt-es-nicht'))['error']['message']);
    }

    public function testBlockedAccount(): void
    {
        $this->request('POST', '/auth/google', ['idToken' => 'tok-new']);
        $this->db->exec("UPDATE users SET status = 'blocked'");
        $this->assertError($this->request('POST', '/auth/google', ['idToken' => 'tok-new']), 403, 'account_blocked');
    }

    public function testInvalidGoogleToken(): void
    {
        $this->assertError($this->request('POST', '/auth/google', ['idToken' => 'falsch']), 401, 'invalid_google_token');
        $this->assertError($this->request('POST', '/auth/google', ['deviceName' => 'x']), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/auth/google', '{kaputt'), 400, 'bad_request');
    }

    public function testActiveLoginIssuesTokenAndUpdatesProfile(): void
    {
        $this->request('POST', '/auth/google', ['idToken' => 'tok-new']);
        $this->db->exec("UPDATE users SET status = 'active'");
        $this->google->add('tok-new2', new GoogleIdentity('sub-1', 'geaendert@example.org', 'Neuer Name', 'https://lh3.example/a.png'));

        $res = $this->request('POST', '/auth/google', ['idToken' => 'tok-new2', 'deviceName' => 'Galaxy S24', 'deviceModel' => 'SM-S921B', 'appVersion' => '1.0.0']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $data = $this->json($res);
        self::assertMatchesRegularExpression('/^lmc_[A-Za-z0-9_-]{43}$/', $data['token']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['expiresAt']);
        self::assertSame('geaendert@example.org', $data['user']['email']);
        self::assertSame('Neuer Name', $data['user']['displayName']);
        self::assertSame('https://lh3.example/a.png', $data['user']['avatarUrl']);
        self::assertSame('active', $data['user']['status']);
        self::assertIsInt($data['user']['id']);

        // Nur der Hash steht in der DB
        $hash = $this->db->value('SELECT token_hash FROM sessions');
        self::assertSame(hash('sha256', $data['token'], true), $hash);
        self::assertNotNull($this->db->value('SELECT last_login_at FROM users'));
        self::assertGreaterThan(175, (int) $this->db->value("SELECT extract(day FROM expires_at - now()) FROM sessions"));

        $me = $this->request('GET', '/me', null, [], $data['token']);
        self::assertSame(200, $me->getStatusCode());
        self::assertSame('geaendert@example.org', $this->json($me)['email']);
    }

    public function testTokenChecks(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        self::assertSame(200, $this->request('GET', '/me', null, [], $token)->getStatusCode());

        $this->assertError($this->request('GET', '/me'), 401, 'unauthorized');
        $this->assertError($this->request('GET', '/me', null, [], 'lmc_' . str_repeat('A', 43)), 401, 'unauthorized');
        $this->assertError($this->request('GET', '/me', null, ['Authorization' => 'Basic abc']), 401, 'unauthorized');
        // Token in der URL wird nie akzeptiert
        $this->assertError($this->request('GET', '/me?access_token=' . $token . '&token=' . $token), 401, 'unauthorized');

        // abgelaufen
        $this->db->exec("UPDATE sessions SET expires_at = now() - interval '1 second'");
        $this->assertError($this->request('GET', '/me', null, [], $token), 401, 'unauthorized');
    }

    public function testRevocationAndBlockingTakeEffectImmediately(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $other = $this->login($uid, 'Tablet');
        self::assertSame(200, $this->request('GET', '/me', null, [], $token)->getStatusCode());

        $this->db->exec("UPDATE users SET status = 'blocked' WHERE id = ?", [$uid]);
        $this->assertError($this->request('GET', '/me', null, [], $token), 403, 'account_blocked');
        $this->db->exec("UPDATE users SET status = 'pending' WHERE id = ?", [$uid]);
        $this->assertError($this->request('GET', '/me', null, [], $token), 403, 'account_pending');
        $this->db->exec("UPDATE users SET status = 'active' WHERE id = ?", [$uid]);

        self::assertSame(204, $this->request('POST', '/auth/logout', null, [], $token)->getStatusCode());
        $this->assertError($this->request('GET', '/me', null, [], $token), 401, 'unauthorized');
        self::assertSame(200, $this->request('GET', '/me', null, [], $other)->getStatusCode());
    }

    public function testSlidingExpiryWrittenAtMostHourly(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $this->db->exec("UPDATE sessions SET last_used_at = now() - interval '2 hours', expires_at = now() + interval '10 days'");
        $this->request('GET', '/me', null, [], $token);
        $s = $this->db->one("SELECT last_used_at > now() - interval '1 minute' AS fresh, expires_at > now() + interval '179 days' AS extended FROM sessions");
        self::assertTrue($s['fresh']);
        self::assertTrue($s['extended']);

        // innerhalb der Stunde: keine Schreibzugriffe
        $this->db->exec("UPDATE sessions SET last_used_at = now() - interval '10 minutes', expires_at = now() + interval '10 days'");
        $this->request('GET', '/me', null, [], $token);
        self::assertTrue((bool) $this->db->value("SELECT expires_at < now() + interval '11 days' FROM sessions"));
    }

    public function testSessionsListDeleteAndFcmToken(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid, 'Handy');
        $this->login($uid, 'Tablet');
        $data = $this->json($this->request('GET', '/sessions', null, [], $token));
        self::assertCount(2, $data['sessions']);
        $current = array_values(array_filter($data['sessions'], fn ($s) => $s['current']));
        self::assertCount(1, $current);
        self::assertSame('Handy', $current[0]['deviceName']);
        $tablet = array_values(array_filter($data['sessions'], fn ($s) => !$s['current']))[0];

        self::assertSame(204, $this->request('PUT', '/sessions/current/fcm-token', ['token' => 'fcm-123'], [], $token)->getStatusCode());
        self::assertSame('fcm-123', $this->db->value('SELECT fcm_token FROM sessions WHERE device_name = ?', ['Handy']));
        $this->assertError($this->request('PUT', '/sessions/current/fcm-token', ['token' => 5], [], $token), 422, 'validation_failed');

        self::assertSame(204, $this->request('DELETE', '/sessions/' . $tablet['id'], null, [], $token)->getStatusCode());
        $this->assertError($this->request('DELETE', '/sessions/' . $tablet['id'], null, [], $token), 404, 'not_found');
        self::assertCount(1, $this->json($this->request('GET', '/sessions', null, [], $token))['sessions']);
    }

    public function testRepeatedLoginOfSameInstallationReplacesSession(): void
    {
        $this->request('POST', '/auth/google', ['idToken' => 'tok-new']);
        $this->db->exec("UPDATE users SET status = 'active'");
        $inst = '6f1c2d3e-4a5b-4c6d-8e9f-0a1b2c3d4e5f';
        $body = ['idToken' => 'tok-new', 'deviceName' => 'Galaxy S24', 'deviceModel' => 'SM-S921B'];
        // Alte App-Version ohne Installations-ID: zwei Sitzungen desselben Geräts
        $legacy = $this->json($this->request('POST', '/auth/google', $body))['token'];
        $this->json($this->request('POST', '/auth/google', $body));
        // Anderes Gerät bleibt unberührt
        $other = $this->json($this->request('POST', '/auth/google', ['idToken' => 'tok-new', 'deviceName' => 'Tablet', 'deviceModel' => 'SM-X710']))['token'];
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM sessions WHERE revoked_at IS NULL'));

        $first = $this->json($this->request('POST', '/auth/google', $body + ['installationId' => strtoupper($inst)]))['token'];
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM sessions WHERE revoked_at IS NULL'));
        $this->assertError($this->request('GET', '/me', null, [], $legacy), 401, 'unauthorized');

        $second = $this->json($this->request('POST', '/auth/google', $body + ['installationId' => $inst]))['token'];
        $this->assertError($this->request('GET', '/me', null, [], $first), 401, 'unauthorized');
        self::assertSame(200, $this->request('GET', '/me', null, [], $second)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/me', null, [], $other)->getStatusCode());
        $devices = array_column($this->json($this->request('GET', '/sessions', null, [], $second))['sessions'], 'deviceName');
        sort($devices);
        self::assertSame(['Galaxy S24', 'Tablet'], $devices);

        $this->assertError($this->request('POST', '/auth/google', $body + ['installationId' => 'keine-uuid']), 422, 'validation_failed');
    }

    public function testHealthWithoutAuth(): void
    {
        $res = $this->request('GET', '/health');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['status' => 'ok'], $this->json($res));
        file_put_contents(POLDER_TEST_TMP . '/storage.state', "down 1 3\n");
        $res = $this->request('GET', '/health');
        self::assertSame(503, $res->getStatusCode());
        self::assertSame(['status' => 'degraded'], $this->json($res));
    }

    public function testUnknownRouteIsJson404(): void
    {
        $this->assertError($this->request('GET', '/gibtsnicht'), 404, 'not_found');
        $this->assertError($this->request('GET', '/media/keine-uuid'), 404, 'not_found');
    }
}
