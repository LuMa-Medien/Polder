<?php

declare(strict_types=1);

namespace Polder\Metrics;

use Polder\Http\ApiException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Öffentlicher Abruf eines Dashboard-Displays (GET /display/…): ohne Sitzung, nur mit dem Header
 * „X-Display-Token: ldd_…“ (nie aus der URL, nie protokolliert). Nur lesende Anfragen; ungültig oder
 * widerrufen → 401. lastUsedAt wird höchstens minütlich geschrieben.
 */
final class DisplayMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-Display-Token';

    public function __construct(private readonly DashboardDisplays $displays)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            throw new ApiException(405, 'method_not_allowed', 'err.read_only_access', [], ['Allow' => 'GET']);
        }
        $ctx = $this->displays->lookup(trim($request->getHeaderLine(self::HEADER)));
        if ($ctx === null) {
            throw ApiException::unauthorized('err.display_link_invalid_or_revoked');
        }
        \Polder\I18n\Translator::setUser($ctx->locale);
        if ($ctx->needsTouch) {
            $this->displays->touch($ctx->id);
        }
        return $handler->handle($request->withAttribute(DisplayContext::ATTRIBUTE, $ctx));
    }

    public static function context(ServerRequestInterface $request): DisplayContext
    {
        $ctx = $request->getAttribute(DisplayContext::ATTRIBUTE);
        if (!$ctx instanceof DisplayContext) {
            throw ApiException::unauthorized();
        }
        return $ctx;
    }
}
