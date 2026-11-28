<?php

declare(strict_types=1);

namespace Polder\Http;

use Polder\I18n\Translator;
use Psr\Http\Message\ResponseInterface;

/** JSON-Antworten (camelCase, UTF-8, Zahlen mit Nachkommastelle bleiben Gleitkommazahlen). */
final class Json
{
    public const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public static function write(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(json_encode($data, self::FLAGS));
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    public static function noContent(ResponseInterface $response): ResponseInterface
    {
        return $response->withStatus(204)->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string, mixed> $extra */
    public static function error(ResponseInterface $response, int $status, string $code, string $message, array $extra = []): ResponseInterface
    {
        // Texte tragen Übersetzungsschlüssel (Polder\I18n\Translator) und erscheinen in der Sprache des Aufrufers
        if (isset($extra['fields']) && is_array($extra['fields'])) {
            $extra['fields'] = array_map(static fn ($v) => is_string($v) ? Translator::render($v) : $v, $extra['fields']);
        }
        return self::write($response, ['error' => ['code' => $code, 'message' => Translator::render($message)] + $extra], $status);
    }
}
