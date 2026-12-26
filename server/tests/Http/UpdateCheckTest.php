<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Maintenance\UpdateCheck;
use Polder\Notify\Notifier;
use Psr\Log\NullLogger;

/** Update-Prüfung: Abruf der neuesten Version, einmalige Benachrichtigung, Hinweis über GET /admin/update. */
final class UpdateCheckTest extends HttpTestCase
{
    private string $versionFile;
    /** @var list<array{method: string, uri: string}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->versionFile = POLDER_TEST_TMP . '/VERSION-update-test';
        file_put_contents($this->versionFile, "0.1.0\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->versionFile);
        parent::tearDown();
    }

    /** @param list<Response|\Throwable> $responses */
    private function check(array $responses): UpdateCheck
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $next) {
            return function ($req, array $opts) use ($next) {
                $this->requests[] = ['method' => $req->getMethod(), 'uri' => (string) $req->getUri()];
                return $next($req, $opts);
            };
        });
        $check = new UpdateCheck($this->c->get(Config::class), $this->c->get(Database::class), new Client(['handler' => $stack]),
            $this->c->get(Notifier::class), new NullLogger(), $this->versionFile);
        $this->c->set(UpdateCheck::class, $check);
        return $check;
    }

    /** @param array<string, mixed> $extra */
    private static function release(string $tag, array $extra = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($extra + [
            'tag_name' => $tag, 'name' => "Polder $tag", 'html_url' => "https://github.com/LuMa-Medien/polder/releases/tag/$tag",
            'draft' => false, 'prerelease' => false, 'published_at' => '2026-11-20T10:00:00Z',
        ]));
    }

    public function testVersionHelpers(): void
    {
        self::assertSame('1.2.3', UpdateCheck::normalize('v1.2.3'));
        self::assertSame('0.2.0-rc1', UpdateCheck::normalize(" 0.2.0-rc1\n"));
        self::assertNull(UpdateCheck::normalize('latest'));
        self::assertTrue(UpdateCheck::isNewer('0.2.0', '0.1.0'));
        self::assertTrue(UpdateCheck::isNewer('0.10.0', '0.9.1'));
        self::assertFalse(UpdateCheck::isNewer('0.1.0', '0.1.0'));
        self::assertFalse(UpdateCheck::isNewer('0.2.0-rc1', '0.2.0'));
        // Liste: Entwürfe und Vorabversionen überspringen
        $list = [
            ['tag_name' => 'v0.4.0', 'draft' => true],
            ['tag_name' => 'v0.3.0-rc1', 'prerelease' => true],
            ['tag_name' => 'v0.2.0', 'html_url' => 'https://example.org/r/0.2.0'],
        ];
        self::assertSame('0.2.0', UpdateCheck::parseRelease($list)['version'] ?? null);
        self::assertNull(UpdateCheck::parseRelease(['message' => 'Not Found']));
        self::assertNull(UpdateCheck::parseRelease(['tag_name' => 'v1', 'html_url' => 'javascript:alert(1)'])); // keine Versionsnummer
        self::assertNull(UpdateCheck::parseRelease(['tag_name' => 'v1.0.0', 'html_url' => 'http://x'])['url']);
    }

    public function testNewerVersionNotifiesAdminsOncePerVersion(): void
    {
        $check = $this->check([self::release('v0.2.0'), self::release('v0.2.0'), self::release('v0.3.0')]);
        self::assertSame('0.2.0', $check->run());
        self::assertCount(1, $this->notifier->sent);
        self::assertSame('Polder 0.2.0 is available', $this->notifier->sent[0]['title']);
        self::assertStringContainsString('Installed: 0.1.0', $this->notifier->sent[0]['body']);
        self::assertStringContainsString('https://github.com/LuMa-Medien/polder/releases/tag/v0.2.0', $this->notifier->sent[0]['body']);
        self::assertStringContainsString('polder-update', $this->notifier->sent[0]['body']);
        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame(UpdateCheck::DEFAULT_URL, $this->requests[0]['uri']);

        // dieselbe Version am nächsten Tag: keine zweite Benachrichtigung
        $check->run();
        self::assertCount(1, $this->notifier->sent);
        // neue Version: wieder einmal
        $check->run();
        self::assertCount(2, $this->notifier->sent);
        self::assertSame('Polder 0.3.0 is available', $this->notifier->sent[1]['title']);

        $s = $check->status();
        self::assertTrue($s['updateAvailable']);
        self::assertSame('0.1.0', $s['installed']);
        self::assertSame('0.3.0', $s['latest']['version'] ?? null);
        self::assertSame('polder-update', $s['command']);
    }

    /** Gesamtprüfung (niedrig): nicht angekommene Benachrichtigung gilt nicht als gemeldet – nächster Lauf versucht erneut. */
    public function testFailedNotificationIsRetried(): void
    {
        $check = $this->check([self::release('v0.2.0'), self::release('v0.2.0'), self::release('v0.2.0')]);
        $this->notifier->deliveredResult = false;
        $check->run();
        self::assertCount(1, $this->notifier->sent);
        $this->notifier->deliveredResult = true;
        $check->run();
        self::assertCount(2, $this->notifier->sent, 'erneuter Versuch');
        $check->run();
        self::assertCount(2, $this->notifier->sent, 'danach einmal genug');
    }

    public function testSameOrOlderVersionAndErrorsOnlyLog(): void
    {
        $check = $this->check([
            self::release('v0.1.0'),
            new Response(500, [], 'kaputt'),
            new \GuzzleHttp\Exception\ConnectException('keine Verbindung', new \GuzzleHttp\Psr7\Request('GET', UpdateCheck::DEFAULT_URL)),
            new Response(200, [], 'kein json'),
        ]);
        self::assertSame('0.1.0', $check->run());
        self::assertFalse($check->status()['updateAvailable']);
        self::assertNull($check->run());
        self::assertNull($check->run());
        self::assertNull($check->run());
        self::assertSame([], $this->notifier->sent);
        // der zuletzt bekannte Stand bleibt
        self::assertSame('0.1.0', $check->status()['latest']['version'] ?? null);
        // nach einem Update auf dem Server: kein Hinweis mehr
        file_put_contents($this->versionFile, "0.2.0\n");
        self::assertFalse($check->status()['updateAvailable']);
    }

    public function testDisabledAndOwnUrl(): void
    {
        $this->c->get(Config::class)->applyOverrides(['UPDATE_CHECK_ENABLED' => '0']);
        $check = $this->check([self::release('v9.0.0')]);
        self::assertNull($check->run());
        self::assertSame([], $this->requests, 'abgeschaltet: keine Anfrage');
        self::assertFalse($check->status()['enabled']);

        $this->c->get(Config::class)->applyOverrides(['UPDATE_CHECK_ENABLED' => '1', 'UPDATE_CHECK_URL' => 'https://updates.example.org/polder/releases']);
        $check = $this->check([new Response(200, [], (string) json_encode([['tag_name' => 'v0.5.0', 'html_url' => 'https://updates.example.org/0.5.0']]))]);
        self::assertSame('0.5.0', $check->run());
        self::assertSame('https://updates.example.org/polder/releases', $this->requests[0]['uri']);

        // nur https
        $this->c->get(Config::class)->applyOverrides(['UPDATE_CHECK_URL' => 'http://updates.example.org/x']);
        $this->requests = [];
        $check = $this->check([self::release('v9.0.0')]);
        self::assertNull($check->run());
        self::assertSame([], $this->requests);
    }

    public function testAdminEndpoint(): void
    {
        $admin = $this->login($this->createUser('active', 'admin@example.org', true));
        $user = $this->login($this->createUser('active', 'user@example.org'));
        $this->check([self::release('v0.2.0')])->run();

        $res = $this->request('GET', '/admin/update', null, [], $admin);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $body = $this->json($res);
        self::assertTrue($body['updateAvailable']);
        self::assertSame('0.2.0', $body['latest']['version']);
        self::assertSame('https://github.com/LuMa-Medien/polder/releases/tag/v0.2.0', $body['latest']['url']);
        self::assertSame('polder-update', $body['command']);
        $this->assertError($this->request('GET', '/admin/update', null, [], $user), 404, 'not_found');
    }

    public function testSettingsAreListed(): void
    {
        $admin = $this->login($this->createUser('active', 'admin@example.org', true));
        $res = $this->request('GET', '/admin/settings', null, [], $admin);
        $keys = array_column($this->json($res)['settings'], null, 'key');
        self::assertSame('1', $keys['UPDATE_CHECK_ENABLED']['value']);
        self::assertSame(UpdateCheck::DEFAULT_URL, $keys['UPDATE_CHECK_URL']['value']);
        self::assertSame('Updates', $keys['UPDATE_CHECK_URL']['groupLabel']);
        self::assertSame('1', $keys['CLIENT_BUILD_ON_UPDATE']['value']);
    }
}
