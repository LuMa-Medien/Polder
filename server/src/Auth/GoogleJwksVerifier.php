<?php

declare(strict_types=1);

namespace Polder\Auth;

use Firebase\JWT\CachedKeySet;
use Firebase\JWT\JWT;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;

/**
 * Prüft Google-ID-Tokens: Signatur über Googles JWKS (gecacht), iss, aud, azp, exp, email_verified.
 */
final class GoogleJwksVerifier implements GoogleTokenVerifier
{
    public const JWKS_URI = 'https://www.googleapis.com/oauth2/v3/certs';
    public const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];
    public const LEEWAY = 60;

    private ?CachedKeySet $keySet = null;

    /** @param list<string> $androidClientIds */
    public function __construct(
        private readonly string $webClientId,
        private readonly array $androidClientIds,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $jwksUri = self::JWKS_URI,
    ) {
    }

    public function verify(string $idToken): GoogleIdentity
    {
        if ($this->webClientId === '') {
            throw new InvalidGoogleTokenException('GOOGLE_WEB_CLIENT_ID ist nicht konfiguriert');
        }
        if (strlen($idToken) > 8192 || substr_count($idToken, '.') !== 2) {
            throw new InvalidGoogleTokenException('Token hat kein JWT-Format');
        }
        $this->keySet ??= new CachedKeySet($this->jwksUri, $this->http, $this->requestFactory, $this->cache, 3600, true, 'RS256');
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;
        try {
            $claims = (array) JWT::decode($idToken, $this->keySet);
        } catch (\Throwable $e) {
            throw new InvalidGoogleTokenException('Signatur/Gültigkeit: ' . $e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        if (!in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new InvalidGoogleTokenException('iss ungültig');
        }
        $aud = $claims['aud'] ?? null;
        if (!(is_string($aud) && $aud === $this->webClientId) && !(is_array($aud) && in_array($this->webClientId, $aud, true))) {
            throw new InvalidGoogleTokenException('aud ungültig');
        }
        $allowedAzp = array_merge($this->androidClientIds, [$this->webClientId]);
        if (!in_array($claims['azp'] ?? null, $allowedAzp, true)) {
            throw new InvalidGoogleTokenException('azp ungültig');
        }
        if (!isset($claims['exp']) || !is_numeric($claims['exp'])) {
            throw new InvalidGoogleTokenException('exp fehlt');
        }
        $verified = $claims['email_verified'] ?? false;
        if ($verified !== true && $verified !== 'true') {
            throw new InvalidGoogleTokenException('E-Mail-Adresse nicht bestätigt');
        }
        $sub = $claims['sub'] ?? null;
        $email = $claims['email'] ?? null;
        if (!is_string($sub) || $sub === '' || strlen($sub) > 255 || !is_string($email) || $email === '') {
            throw new InvalidGoogleTokenException('sub/email fehlt');
        }
        $name = isset($claims['name']) && is_string($claims['name']) ? mb_substr($claims['name'], 0, 200) : null;
        $picture = isset($claims['picture']) && is_string($claims['picture']) && str_starts_with($claims['picture'], 'https://')
            ? mb_substr($claims['picture'], 0, 2000) : null;
        return new GoogleIdentity($sub, mb_substr($email, 0, 320), $name, $picture);
    }
}
