<?php

declare(strict_types=1);

namespace Polder\Http;

/**
 * Fachlicher API-Fehler mit HTTP-Status und Fehlercode aus docs/API.md.
 * Wird zentral von ErrorMiddleware in JSON übersetzt.
 */
final class ApiException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $extra zusätzliche Felder im error-Objekt (z. B. fields, offset)
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message = 'err.bad_request'): self
    {
        return new self(400, 'bad_request', $message);
    }

    public static function unauthorized(string $message = 'err.not_signed_in'): self
    {
        return new self(401, 'unauthorized', $message);
    }

    public static function notFound(string $message = 'err.not_found'): self
    {
        return new self(404, 'not_found', $message);
    }

    public static function conflict(string $message = 'err.conflict'): self
    {
        return new self(409, 'conflict', $message);
    }

    public static function payloadTooLarge(string $message = 'err.content_too_large'): self
    {
        return new self(413, 'payload_too_large', $message);
    }

    /** @param array<string, string> $fields */
    public static function validation(array $fields, string $message = 'err.invalid_fields'): self
    {
        return new self(422, 'validation_failed', $message, ['fields' => $fields]);
    }

    public static function storageUnavailable(int $retryAfter = 30): self
    {
        return new self(503, 'storage_unavailable', 'err.storage_currently_unreachable', [], ['Retry-After' => (string) $retryAfter]);
    }
}
