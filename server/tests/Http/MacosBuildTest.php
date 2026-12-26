<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Clients\MacosBuild;
use Polder\Config\Config;

/** macOS-App auf einem Mac bauen: Token, Skript, Quellstand, Upload in Teilen, Veröffentlichung. */
final class MacosBuildTest extends HttpTestCase
{
    private string $state;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = POLDER_TEST_TMP . '/clients-state';
        exec('rm -rf ' . escapeshellarg($this->state) . ' ' . escapeshellarg(POLDER_TEST_TMP . '/clients-www'));
        @mkdir($this->state, 0777, true);
        @mkdir(POLDER_TEST_TMP . '/clients-www', 0777, true);
        $this->c->set(Config::class, Config::fromArray(['CLIENTS_STATE_DIR' => $this->state, 'CLIENTS_DIR' => POLDER_TEST_TMP . '/clients-www'] + POLDER_TEST_ENV));
        $this->admin = $this->login($this->createUser('active', 'admin@example.org', true));
    }

    /** @return array<string, mixed> */
    private function token(): array
    {
        $res = $this->request('POST', '/admin/clients/macos-token', [], [], $this->admin);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @param array<string, string> $h */
    private function put(int $part, int $parts, string $body, string $token, string $sha, array $h = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('PUT', "/clients/macos/upload?part=$part&parts=$parts", $body, $h + [
            'X-Polder-Build-Token' => $token, 'X-Polder-Sha256' => $sha, 'X-Polder-Version' => 'v0.1.0-3-gabc1234',
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    public function testTokenOnlyForAdminsAndCommand(): void
    {
        $user = $this->login($this->createUser('active', 'user@example.org'));
        $this->assertError($this->request('POST', '/admin/clients/macos-token', [], [], $user), 404, 'not_found');
        $t = $this->token();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $t['token']);
        self::assertSame("curl -fsSL 'https://polder.example.org/api/v1/clients/macos/build.sh' | bash -s -- '{$t['token']}'", $t['command']);
        self::assertFalse($t['sourceReady']);
        self::assertNull($t['published']);
    }

    public function testScriptContainsServerUrl(): void
    {
        $res = $this->request('GET', '/clients/macos/build.sh');
        self::assertSame(200, $res->getStatusCode());
        $body = (string) $res->getBody();
        self::assertStringStartsWith('#!/bin/bash', $body);
        self::assertStringContainsString("SERVER='https://polder.example.org'", $body);
        self::assertStringNotContainsString('@POLDER_SERVER_URL@', $body);
    }

    public function testSourceNeedsValidToken(): void
    {
        $this->assertError($this->request('GET', '/clients/macos/source'), 403, 'build_token_invalid');
        $t = $this->token();
        $this->assertError($this->request('GET', '/clients/macos/source', null, ['X-Polder-Build-Token' => $t['token']]), 404, 'build_source_missing');
        file_put_contents($this->state . '/macos-src.tar.gz', 'quellstand');
        $res = $this->request('GET', '/clients/macos/source', null, ['X-Polder-Build-Token' => $t['token']]);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('quellstand', (string) $res->getBody());
        $this->assertError($this->request('GET', '/clients/macos/source', null, ['X-Polder-Build-Token' => $t['token'] . 'x']), 403, 'build_token_invalid');
        // ein neues Token ersetzt das alte
        $this->token();
        $this->assertError($this->request('GET', '/clients/macos/source', null, ['X-Polder-Build-Token' => $t['token']]), 403, 'build_token_invalid');
    }

    /** Gesamtprüfung (niedrig): Wiederholung eines Teils (Antwort verloren, curl --retry) bricht den Upload nicht ab. */
    public function testRetriedPartIsAcceptedOnce(): void
    {
        $pkg = 'xar!' . random_bytes(3000);
        $sha = hash('sha256', $pkg);
        [$a, $b, $c] = [substr($pkg, 0, 1000), substr($pkg, 1000, 1000), substr($pkg, 2000)];
        $t = $this->token()['token'];
        self::assertSame(202, $this->put(0, 3, $a, $t, $sha)->getStatusCode());
        self::assertSame(202, $this->put(0, 3, $a, $t, $sha)->getStatusCode(), 'Teil 0 wiederholt');
        self::assertSame(202, $this->put(1, 3, $b, $t, $sha)->getStatusCode());
        self::assertSame(202, $this->put(1, 3, $b, $t, $sha)->getStatusCode(), 'Teil 1 wiederholt');
        $this->assertError($this->put(0, 3, $a, $t, $sha), 409, 'build_part_order');
        $res = $this->put(2, 3, $c, $t, $sha);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(strlen($pkg), $this->json($res)['published']['size'], 'keine doppelten Daten');
        $res = $this->put(2, 3, $c, $t, $sha);
        self::assertSame(200, $res->getStatusCode(), 'letzter Teil wiederholt: schon veröffentlicht');
        self::assertSame($sha, $this->json($res)['published']['sha256']);
        $this->assertError($this->request('GET', '/clients/macos/source', null, ['X-Polder-Build-Token' => $t]), 403, 'build_token_invalid');
        $this->assertError($this->put(0, 1, $pkg, $t, $sha), 403, 'build_token_invalid');
    }

    /** Abgebrochener Teil (Grenze überschritten, Prozessende) hinterlässt Reste: der nächste Versuch schneidet sie ab. */
    public function testAbortedPartLeavesNoGarbage(): void
    {
        $pkg = 'xar!' . random_bytes(3000);
        $sha = hash('sha256', $pkg);
        [$a, $b] = [substr($pkg, 0, 1000), substr($pkg, 1000)];
        $t = $this->token()['token'];
        self::assertSame(202, $this->put(0, 2, $a, $t, $sha)->getStatusCode());
        file_put_contents($this->state . '/upload/' . MacosBuild::FILE . '.part', random_bytes(700), FILE_APPEND);
        $res = $this->put(1, 2, $b, $t, $sha);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(strlen($pkg), $this->json($res)['published']['size']);
    }

    public function testUploadInPartsPublishesAndConsumesToken(): void
    {
        $pkg = 'xar!' . random_bytes(3000);
        $sha = hash('sha256', $pkg);
        [$a, $b] = [substr($pkg, 0, 1000), substr($pkg, 1000)];
        $t = $this->token()['token'];

        // falsche Reihenfolge
        $this->assertError($this->put(1, 2, $b, $t, $sha), 409, 'build_part_order');
        self::assertSame(202, $this->put(0, 2, $a, $t, $sha)->getStatusCode());
        $res = $this->put(1, 2, $b, $t, $sha);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($sha, $this->json($res)['published']['sha256']);
        self::assertSame(strlen($pkg), $this->json($res)['published']['size']);

        // Token verbraucht
        $this->assertError($this->put(0, 1, $pkg, $t, $sha), 403, 'build_token_invalid');

        // Download und Liste bei „Gerät hinzufügen“
        $res = $this->request('GET', '/clients/macos/Polder.pkg');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($pkg, (string) $res->getBody());
        self::assertStringContainsString('attachment', $res->getHeaderLine('Content-Disposition'));
        $user = $this->login($this->createUser('active', 'user@example.org'));
        $files = $this->json($this->request('GET', '/clients', null, [], $user))['files'];
        self::assertSame([[
            'platform' => 'macos', 'kind' => 'desktop', 'arch' => 'universal', 'file' => 'Polder.pkg', 'sha256' => $sha,
            'size' => strlen($pkg), 'version' => 'v0.1.0-3-gabc1234', 'builtAt' => $files[0]['builtAt'], 'url' => '/api/v1/clients/macos/Polder.pkg',
        ]], $files);
    }

    public function testDamagedUploadIsRejected(): void
    {
        $pkg = 'xar!' . random_bytes(500);
        $t = $this->token()['token'];
        // Prüfsumme passt nicht
        $this->assertError($this->put(0, 1, $pkg, $t, str_repeat('0', 64)), 422, 'build_checksum');
        // kein macOS-Paket
        $this->assertError($this->put(0, 1, 'kein paket', $t, hash('sha256', 'kein paket')), 422, 'build_checksum');
        // ungültige Angaben
        $this->assertError($this->put(0, 1, $pkg, $t, 'kurz'), 422, 'validation_failed');
        $this->assertError($this->put(0, 1, $pkg, $t, hash('sha256', $pkg), ['X-Polder-Version' => '../x']), 422, 'validation_failed');
        self::assertFalse(is_file($this->state . '/macos/' . MacosBuild::FILE));
        $this->assertError($this->request('GET', '/clients/macos/Polder.pkg'), 404, 'not_found');
        // danach geht es mit demselben Token von vorn
        self::assertSame(200, $this->put(0, 1, $pkg, $t, hash('sha256', $pkg))->getStatusCode());
    }
}
