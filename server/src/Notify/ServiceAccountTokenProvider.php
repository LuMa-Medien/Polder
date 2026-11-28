<?php

declare(strict_types=1);

namespace Polder\Notify;

use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * OAuth2-Access-Token für ein Google-Service-Konto (JWT-Bearer-Grant, RS256).
 * Token wird bis kurz vor Ablauf im Speicher und im Datei-Cache gehalten.
 */
final class ServiceAccountTokenProvider
{
    public const TOKEN_URI = 'https://oauth2.googleapis.com/token';
    public const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private ?string $token = null;
    private int $expiresAt = 0;

    public function __construct(
        private readonly ClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $serviceAccountFile,
        private readonly ?string $serviceAccountJson = null,
    ) {
    }

    public function token(): string
    {
        if ($this->token !== null && $this->expiresAt > time() + 60) {
            return $this->token;
        }
        $account = $this->account();
        $cacheKey = 'fcm_token_' . md5((string) $account['client_email']);
        $item = $this->cache->getItem($cacheKey);
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_array($cached) && isset($cached['token'], $cached['exp']) && (int) $cached['exp'] > time() + 60) {
                $this->token = (string) $cached['token'];
                $this->expiresAt = (int) $cached['exp'];
                return $this->token;
            }
        }
        $now = time();
        $assertion = JWT::encode([
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => $account['token_uri'] ?? self::TOKEN_URI,
            'iat' => $now,
            'exp' => $now + 3600,
        ], (string) $account['private_key'], 'RS256', isset($account['private_key_id']) ? (string) $account['private_key_id'] : null);

        $response = $this->http->request('POST', (string) ($account['token_uri'] ?? self::TOKEN_URI), [
            'form_params' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion],
            'http_errors' => false,
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data) || !isset($data['access_token'])) {
            throw new \RuntimeException('OAuth2-Token für FCM nicht erhalten (HTTP ' . $response->getStatusCode() . ')');
        }
        $this->token = (string) $data['access_token'];
        $this->expiresAt = $now + (int) ($data['expires_in'] ?? 3600);
        $item->set(['token' => $this->token, 'exp' => $this->expiresAt]);
        $item->expiresAfter(max(60, $this->expiresAt - $now - 60));
        $this->cache->save($item);
        return $this->token;
    }

    /** @return array<string, mixed> */
    private function account(): array
    {
        $raw = $this->serviceAccountJson ?? @file_get_contents($this->serviceAccountFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['client_email'], $data['private_key'])) {
            throw new \RuntimeException('Service-Account-Datei für FCM fehlt oder ist ungültig');
        }
        return $data;
    }
}
