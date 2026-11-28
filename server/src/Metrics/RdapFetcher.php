<?php

declare(strict_types=1);

namespace Polder\Metrics;

use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Holt RDAP-Antworten (JSON) per HTTPS – kurze Zeitlimits, Antwort höchstens 1 MB, Fehler → null. Austauschbar für Tests.
 */
class RdapFetcher
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly LoggerInterface $log,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function fetch(string $url): ?array
    {
        if (!str_starts_with($url, 'https://')) {
            return null;
        }
        try {
            $res = $this->http->request('GET', $url, [
                'timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']],
                'headers' => ['Accept' => 'application/rdap+json, application/json'],
            ]);
            if ($res->getStatusCode() !== 200) {
                return null;
            }
            $body = $res->getBody()->read(1 << 20);
            $data = json_decode($body, true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            $this->log->debug('RDAP-Abfrage fehlgeschlagen', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }
    }
}
