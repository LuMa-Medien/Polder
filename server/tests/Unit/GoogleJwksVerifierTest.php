<?php

declare(strict_types=1);

namespace Polder\Tests\Unit;

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Polder\Auth\GoogleJwksVerifier;
use Polder\Auth\InvalidGoogleTokenException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class GoogleJwksVerifierTest extends TestCase
{
    private const WEB = 'web.apps.googleusercontent.com';
    private const ANDROID = 'android.apps.googleusercontent.com';

    private static string $privatePem = '';
    /** @var array<string, mixed> */
    private static array $jwk = [];

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::$privatePem = (string) $pem;
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        self::$jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'kid-1', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])];
    }

    private function verifier(int $jwksResponses = 1): GoogleJwksVerifier
    {
        $mock = new MockHandler(array_fill(0, $jwksResponses, new Response(200, [], (string) json_encode(['keys' => [self::$jwk]]))));
        return new GoogleJwksVerifier(self::WEB, [self::ANDROID], new Client(['handler' => HandlerStack::create($mock)]), new HttpFactory(), new ArrayAdapter());
    }

    /** @param array<string, mixed> $override */
    private static function token(array $override = [], string $kid = 'kid-1'): string
    {
        $claims = array_merge([
            'iss' => 'https://accounts.google.com', 'aud' => self::WEB, 'azp' => self::ANDROID,
            'sub' => '1234567890', 'email' => 'max@example.org', 'email_verified' => true,
            'name' => 'Max', 'picture' => 'https://lh3.googleusercontent.com/a/x',
            'iat' => time() - 10, 'exp' => time() + 3600,
        ], $override);
        return JWT::encode(array_filter($claims, fn ($v) => $v !== null), self::$privatePem, 'RS256', $kid);
    }

    public function testValidToken(): void
    {
        $id = $this->verifier()->verify(self::token());
        self::assertSame('1234567890', $id->sub);
        self::assertSame('max@example.org', $id->email);
        self::assertSame('Max', $id->name);
        self::assertSame('https://lh3.googleusercontent.com/a/x', $id->picture);
        // Web-Client als azp und Ablauf innerhalb der Toleranz
        self::assertSame('1234567890', $this->verifier()->verify(self::token(['azp' => self::WEB, 'exp' => time() - 30, 'iss' => 'accounts.google.com']))->sub);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'falscher Aussteller' => [['iss' => 'https://evil.example']],
            'falsche Zielgruppe' => [['aud' => 'other.apps.googleusercontent.com']],
            'fremde App (azp)' => [['azp' => 'fremd.apps.googleusercontent.com']],
            'abgelaufen' => [['exp' => time() - 300]],
            'E-Mail unbestätigt' => [['email_verified' => false]],
            'ohne email_verified' => [['email_verified' => null]],
            'ohne sub' => [['sub' => null]],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalid')]
    public function testInvalidClaimsAreRejected(array $override): void
    {
        $this->expectException(InvalidGoogleTokenException::class);
        $this->verifier()->verify(self::token($override));
    }

    public function testForeignSignatureIsRejected(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        openssl_pkey_export($other, $pem);
        $forged = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => self::WEB, 'azp' => self::ANDROID, 'sub' => '1',
            'email' => 'x@example.org', 'email_verified' => true, 'exp' => time() + 60], (string) $pem, 'RS256', 'kid-1');
        $this->expectException(InvalidGoogleTokenException::class);
        $this->verifier()->verify($forged);
    }

    public function testGarbageAndUnknownKid(): void
    {
        try {
            $this->verifier()->verify('kein.jwt');
            self::fail('Ausnahme erwartet');
        } catch (InvalidGoogleTokenException) {
        }
        $this->expectException(InvalidGoogleTokenException::class);
        $this->verifier(2)->verify(self::token([], 'kid-unbekannt'));
    }
}
