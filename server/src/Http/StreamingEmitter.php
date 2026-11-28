<?php

declare(strict_types=1);

namespace Polder\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Gibt eine PSR-7-Antwort aus und streamt den Body in Stücken: Ausgabepuffer werden
 * abgebaut und nach jedem Stück geleert, damit große Dateien nicht im Speicher landen.
 */
final class StreamingEmitter
{
    public function __construct(private readonly int $chunkSize = 1048576)
    {
    }

    public function emit(ResponseInterface $response, bool $withBody = true): void
    {
        if (!headers_sent()) {
            header(sprintf('HTTP/%s %d %s', $response->getProtocolVersion(), $response->getStatusCode(), $response->getReasonPhrase()), true, $response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                $first = strtolower((string) $name) !== 'set-cookie';
                foreach ($values as $value) {
                    header("$name: $value", $first);
                    $first = false;
                }
            }
        }
        $status = $response->getStatusCode();
        if (!$withBody || $status === 204 || $status === 304 || ($status >= 100 && $status < 200)) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            $data = $body->read($this->chunkSize);
            if ($data === '') {
                break;
            }
            echo $data;
            flush();
            if (connection_status() !== CONNECTION_NORMAL) {
                break;
            }
        }
        $body->close();
    }
}
